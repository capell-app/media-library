<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\MediaLibrary\Filament\Components\SiteAwareCuratorPicker;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\CuratorMediaListContext;
use Capell\MediaLibrary\Support\CuratorMediaSiteAccess;
use Capell\MediaLibrary\Support\MediaPicture;
use Capell\MediaLibrary\Support\NewMediaWithinReach;
use Capell\MediaLibrary\Tests\Fixtures\PageMediaPickerForm;
use Capell\MediaLibrary\Tests\Fixtures\SiteScopedMediaUser;
use Capell\MediaLibrary\Tests\Fixtures\WindowPicture;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/** @param  array<string, mixed>  $settings */
function pictureWindow(array $settings = []): Testable
{
    return Livewire::test('curator-panel', ['settings' => ['diskName' => 'public', 'acceptedFileTypes' => ['image/jpeg', 'image/png', 'application/pdf'], 'statePath' => 'data.image', ...$settings]]);
}

/** @return list<string> */
function windowNames(Testable $window): array
{
    $files = $window->get('files');

    return array_map(strval(...), array_column(is_array($files) ? $files : [], 'pretty_name'));
}

/** What the browser sends for a chosen picture: only the number counts. */
function choose(Testable $window, Media|string ...$pictures): Testable
{
    return $window
        ->set('selected', array_map(static fn (Media|string $picture): array => ['id' => $picture instanceof Media ? MediaPicture::keyFor($picture) : $picture], $pictures))
        ->callAction('insertMedia');
}

function uploadedToLibrary(string $title, DateTimeInterface $at): CuratorMedia
{
    $file = CuratorMedia::query()->create([
        'disk' => 'public', 'visibility' => 'public', 'name' => $title, 'title' => $title, 'path' => $title . '.jpg',
        'size' => 10, 'type' => 'image/jpeg', 'ext' => 'jpg',
    ]);
    CuratorMedia::query()->whereKey($file->id)->update(['created_at' => $at]);

    return $file;
}

beforeEach(function (): void {
    config()->set('filesystems.disks.public.visibility', 'public');
    $this->site = Site::factory()->createOne();
    $this->otherSite = Site::factory()->createOne();
    $this->editor = new SiteScopedMediaUser([$this->site->id]);
    $this->otherEditor = new SiteScopedMediaUser([$this->otherSite->id]);
    $this->actingAs($this->editor);
});

it('shows the pictures of Media and of the library in one list, the newest first', function (): void {
    $page = Page::factory()->createOne(['site_id' => $this->site->id]);
    WindowPicture::of($this->site, 'old', ['created_at' => now()->subDays(3)]);
    uploadedToLibrary('middle', now()->subDays(2));
    WindowPicture::of($page, 'new', ['created_at' => now()->subDay()]);

    expect(windowNames(pictureWindow()))->toBe(['new', 'middle', 'old']);
});

it('loads more and searches through both, and finds a picture by its description', function (): void {
    foreach (range(4, 1) as $day) {
        WindowPicture::of($this->site, 'media ' . $day, ['created_at' => now()->subDays($day * 2)]);
        uploadedToLibrary('library ' . $day, now()->subDays($day * 2 + 1));
    }

    Translation::factory()->language($this->site->language)->translatable(Media::query()->where('name', 'media 3')->firstOrFail())
        ->createOne(['title' => null, 'meta' => ['alt' => 'A Lighthouse at 100% dusk']]);

    $window = pictureWindow(['defaultLimit' => 3]);
    expect(windowNames($window))->toBe(['media 1', 'library 1', 'media 2'])->and($window->get('mediaCount'))->toBe(8);

    $window->call('loadMoreFiles')->call('loadMoreFiles');
    expect(windowNames($window))->toBe(['media 1', 'library 1', 'media 2', 'library 2', 'media 3', 'library 3', 'media 4', 'library 4'])
        ->and($window->get('currentPage'))->toBe($window->get('lastPage'));

    expect(windowNames($window->set('search', 'lighthouse 100%')))->toBe(['media 3'])
        ->and(windowNames($window->set('search', '%')))->toBe(['media 3'])
        // The names of the fields around the words are not words.
        ->and(windowNames($window->set('search', 'alt')))->toBe([])
        ->and(windowNames($window->set('search', '4')))->toBe(['media 4', 'library 4']);

    expect(windowNames($window->set('search', 'media')))->toHaveCount(3)
        ->and(windowNames($window->call('loadMoreFiles')))->toHaveCount(4);
});

it('copies a chosen picture with its description, credit and focal point, and the page keeps it when Media loses it', function (): void {
    $picture = WindowPicture::of($this->site, 'Harbour wall');
    $picture->setFocalPoint(20, 70)->save();
    $german = Language::factory()->createOne();
    Translation::factory()->language($this->site->language)->translatable($picture)->createOne(['meta' => ['alt' => 'The harbour', 'caption' => 'At noon', 'credit' => 'Ann']]);
    Translation::factory()->language($german)->translatable($picture)->createOne(['meta' => ['alt' => 'Der Hafen']]);
    $page = Page::factory()->createOne(['site_id' => $this->site->id]);

    choose(pictureWindow(), $picture)->assertDispatched('insert-media');
    $copy = CuratorMedia::query()->sole();

    expect($copy->only(['alt', 'caption', 'title', 'width', 'height', 'type', 'disk']))
        ->toBe(['alt' => 'The harbour', 'caption' => 'At noon', 'title' => 'Harbour wall', 'width' => 40, 'height' => 30, 'type' => 'image/jpeg', 'disk' => 'public'])
        ->and($copy->exif)->toBe(['copyright' => 'Ann'])
        ->and($copy->getFocalPoint())->toBe(['x' => 20, 'y' => 70])
        ->and($copy->path)->not->toBe($picture->getPathRelativeToRoot())
        ->and($copy->toArray())->not->toHaveKeys([CuratorMedia::ORIGIN, CuratorMedia::ORIGIN_SITE]);

    $form = Livewire::test(PageMediaPickerForm::class, ['record' => $page]);
    $component = $form->instance();
    throw_unless($component instanceof PageMediaPickerForm, RuntimeException::class);
    $field = $component->form->getComponent('page-image');
    throw_unless($field instanceof SiteAwareCuratorPicker, RuntimeException::class);
    $form->call('callSchemaComponentMethod', $field->getKey(), 'updateState', [['statePath' => $field->getStatePath(), 'media' => [['id' => $copy->id]]]])
        ->call('save')->assertHasNoErrors();
    $picture->forceDelete();

    expect(Page::query()->whereKey($page->id)->sole()->getRelationValue('image'))->toBeInstanceOf(CuratorMedia::class);
    Storage::disk('public')->assertExists($copy->path);
});

it('lists a picture once after it was chosen, and uses the first copy again', function (): void {
    $picture = WindowPicture::of($this->site, 'Harbour');
    choose(pictureWindow(), $picture);
    choose(pictureWindow(), $picture);
    $copy = CuratorMedia::query()->sole();

    expect(array_column((array) pictureWindow()->get('files'), 'id'))->toBe([MediaPicture::keyFor($picture)])
        // A field that holds the copy shows it as chosen.
        ->and(array_column((array) pictureWindow(['selected' => [$copy->toArray()]])->get('files'), 'id'))->toBe([$copy->id]);

    $picture->delete();
    expect(array_column((array) pictureWindow()->get('files'), 'id'))->toBe([$copy->id]);
});

it('copies the new file when the picture was replaced in Media since', function (): void {
    $picture = WindowPicture::of($this->site, 'Harbour');
    choose(pictureWindow(), $picture);
    WindowPicture::write($picture, 90);
    choose(pictureWindow(), $picture);

    expect(CuratorMedia::query()->orderBy('id')->pluck('width')->all())->toBe([40, 90]);
});

it('neither shows nor finds nor copies a picture of another site, whatever number the browser sends', function (): void {
    $foreign = WindowPicture::of($this->otherSite, 'secret');
    $foreignPage = WindowPicture::of(Page::factory()->createOne(['site_id' => $this->otherSite->id]), 'secret page');
    $ownerless = Media::factory()->createOne(['name' => 'secret ownerless', 'model_type' => 'unknown', 'model_id' => 1]);

    $window = pictureWindow();
    expect(windowNames($window))->toBe([])->and($window->get('mediaCount'))->toBe(0)
        ->and(windowNames($window->set('search', 'secret')))->toBe([]);

    foreach ([$foreign, $foreignPage, $ownerless, 'media:999999', 'media:1 or 1=1', 'media:', 'media:99999999999999999999'] as $sent) {
        choose(pictureWindow(), $sent)->assertNotDispatched('insert-media')->assertNotified();
    }

    expect(CuratorMedia::query()->count())->toBe(0);
});

it('shows a copy that nothing uses yet only to those who see the picture in Media', function (): void {
    $picture = WindowPicture::of($this->site, 'Harbour');
    choose(pictureWindow(), $picture);
    $copy = CuratorMedia::query()->sole();
    $sees = fn (SiteScopedMediaUser $person): array => [
        resolve(CuratorMediaListContext::class)->during(function () use ($person): bool {
            $this->actingAs($person);

            return CuratorMedia::query()->exists();
        }),
        CuratorMediaSiteAccess::canUse($person, $copy),
        CuratorMediaSiteAccess::canUse($person, CuratorMedia::query()->select(['id', 'path'])->sole()),
        NewMediaWithinReach::refused([$copy->id]) === [],
    ];
    $nobody = new SiteScopedMediaUser([]);

    expect($sees($this->editor))->toBe([true, true, true, true])
        ->and($sees($this->otherEditor))->toBe([false, false, false, false])
        ->and($sees($nobody))->toBe([false, false, false, false]);

    // A page of the other site that shows it does not open it to that site's editors either.
    $this->actingAs(new SiteScopedMediaUser([], true));
    Page::factory()->createOne(['site_id' => $this->otherSite->id, 'meta' => ['image_id' => $copy->id]]);
    expect($sees($this->otherEditor))->toBe([false, false, false, false]);

    // In the bin, and then gone for good, it stays with the site it came from.
    foreach (['delete', 'forceDelete'] as $removal) {
        $picture->{$removal}();
        expect($sees($this->editor))->toBe([true, true, true, true])
            ->and($sees($this->otherEditor))->toBe([false, false, false, false])
            ->and($sees($nobody))->toBe([false, false, false, false]);
    }
});

it('neither shows nor copies a picture that is private, or no picture', function (): void {
    config()->set('filesystems.disks.hidden', ['driver' => 'local', 'root' => storage_path('hidden'), 'visibility' => 'private']);
    Storage::fake('hidden');
    $private = WindowPicture::of($this->site, 'private', ['disk' => 'hidden', 'conversions_disk' => 'hidden']);
    $original = WindowPicture::of($this->site, 'private original', ['disk' => 'hidden', 'conversions_disk' => 'public']);
    $sizes = WindowPicture::of($this->site, 'private sizes', ['conversions_disk' => 'hidden']);
    $document = WindowPicture::of($this->site, 'document', ['mime_type' => 'application/pdf']);
    $film = WindowPicture::of($this->site, 'film', ['mime_type' => 'video/mp4']);
    $notTaken = WindowPicture::of($this->site, 'not taken here', ['mime_type' => 'image/gif']);

    expect(windowNames(pictureWindow()))->toBe([]);

    foreach ([$private, $original, $sizes, $document, $film, $notTaken] as $picture) {
        choose(pictureWindow(), $picture)->assertNotDispatched('insert-media');
    }

    // On a public disk one file can still be private.
    $file = WindowPicture::of($this->site, 'private file');
    Storage::disk('public')->setVisibility($file->getPathRelativeToRoot(), 'private');
    choose(pictureWindow(), $file)->assertNotDispatched('insert-media')->assertNotified();

    expect(CuratorMedia::query()->count())->toBe(0);
});

it('says so and keeps the window open when the file is missing or no picture', function (): void {
    $missing = WindowPicture::of($this->site, 'missing');
    Storage::disk('public')->delete($missing->getPathRelativeToRoot());
    $broken = WindowPicture::of($this->site, 'broken');
    Storage::disk('public')->put($broken->getPathRelativeToRoot(), '<?php echo 1;');

    foreach ([$missing, $broken] as $picture) {
        choose(pictureWindow(), $picture)
            ->assertNotDispatched('insert-media')
            ->assertNotified(__('capell-media-library::package.window.not_added'));
    }

    expect(CuratorMedia::query()->count())->toBe(0);
});

it('copies between disks that have no local path', function (): void {
    foreach (['cloud', 'pages'] as $disk) {
        config()->set('filesystems.disks.' . $disk, ['driver' => 's3', 'visibility' => 'public']);
        Storage::fake($disk, ['visibility' => 'public']);
    }

    $picture = WindowPicture::of($this->site, 'Harbour', ['disk' => 'cloud', 'conversions_disk' => 'cloud']);
    choose(pictureWindow(['diskName' => 'pages', 'directory' => 'photos']), $picture)->assertDispatched('insert-media');
    $copy = CuratorMedia::query()->sole();

    expect($copy->path)->toBe('photos/harbour.jpg')
        ->and(Storage::disk('pages')->get($copy->path))->toBe(Storage::disk('cloud')->get($picture->getPathRelativeToRoot()));
});

it('makes a drawing safe before a page gets it', function (): void {
    $drawing = WindowPicture::of($this->site, 'drawing', ['mime_type' => 'image/svg+xml', 'file_name' => 'drawing.svg']);
    Storage::disk('public')->put($drawing->getPathRelativeToRoot(), '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 9 9"><script>alert(1)</script><rect width="9" height="9"/></svg>');

    choose(pictureWindow(['acceptedFileTypes' => ['image/*']]), $drawing)->assertDispatched('insert-media');

    expect(Storage::disk('public')->get(CuratorMedia::query()->sole()->path))->toContain('<rect')->not->toContain('script');
});

it('offers nothing of Media to somebody who may not open it, or before the update has run', function (): void {
    $picture = WindowPicture::of($this->site, 'Harbour');
    expect(windowNames(pictureWindow()))->toBe(['Harbour']);

    // Somebody whose permissions are asked one by one, so the policy answers.
    $this->actingAs(new SiteScopedMediaUser([$this->site->id], withoutPermission: 'Delete:Media'));
    $answer = new class
    {
        public bool $mayOpen = false;
    };
    Gate::before(static fn (mixed $person, string $ability, array $about): ?bool => ! $answer->mayOpen && $ability === 'viewAny' && ($about[0] ?? null) === Media::class ? false : null);
    expect(windowNames(pictureWindow()))->toBe([]);
    choose(pictureWindow(), $picture)->assertNotDispatched('insert-media');

    $answer->mayOpen = true;
    Schema::table('curator', function ($table): void {
        $table->dropIndex('capell_media_site_id_lookup');
        $table->dropColumn(CuratorMedia::ORIGIN_SITE);
    });
    resolve(RuntimeSchemaState::class)->flush();

    expect(windowNames(pictureWindow()))->toBe([]);
    choose(pictureWindow(), $picture)->assertNotDispatched('insert-media');
    expect(CuratorMedia::query()->count())->toBe(0);
});

it('does not let the window change or remove a picture in Media', function (): void {
    $picture = WindowPicture::of($this->site, 'Harbour');
    $item = ['item' => ['id' => MediaPicture::keyFor($picture)]];

    pictureWindow()
        ->assertActionHidden('editItem', $item)
        ->assertActionHidden('destroyItem', $item)
        ->assertActionHidden('downloadItem', $item);
});

it('says plainly that there are no pictures and offers the upload, and says something else when a search finds none', function (): void {
    $window = pictureWindow()->assertSee('no pictures')->assertSeeHtml('data-upload-first');
    $window->set('search', 'boat')->assertSee('boat')->assertDontSee('no pictures')->assertDontSeeHtml('data-upload-first');

    app()->setLocale('de');
    pictureWindow()->assertSee('keine Bilder')->assertSee('Hochladen');
});
