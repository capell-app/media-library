<?php

declare(strict_types=1);

use Capell\Admin\Actions\Media\DeleteMediaAction;
use Capell\Admin\Actions\ReplaceMediaFileAction;
use Capell\Admin\Data\Media\MediaUseData;
use Capell\Admin\Support\Media\MediaUseFinder;
use Capell\Core\Actions\ContentGraph\RebuildContentGraphForModelAction;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\MediaLibrary\Actions\CopyMediaPictureAction;
use Capell\MediaLibrary\Actions\Usage\RebuildStructuredMediaUsageAction;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\FileNameTurn;
use Capell\MediaLibrary\Support\MediaUsageReferenceChecker;
use Capell\MediaLibrary\Tests\Fixtures\SiteScopedMediaUser;
use Capell\MediaLibrary\Tests\Fixtures\WindowPicture;
use Filament\Notifications\Notification;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    config()->set('filesystems.disks.public.visibility', 'public');
    $this->site = Site::factory()->createOne();
    $this->otherSite = Site::factory()->createOne();
    $this->editor = new SiteScopedMediaUser([$this->site->id]);
    $this->both = new SiteScopedMediaUser([$this->site->id, $this->otherSite->id]);
    $this->actingAs($this->both);
    $this->picture = WindowPicture::of($this->site, 'Harbour', ['mime_type' => 'image/jpeg']);
});

function copyOf(Media $picture, string $disk = 'public'): CuratorMedia
{
    return CopyMediaPictureAction::run($picture, $disk, null, 'public');
}

function showsOnPage(CuratorMedia $copy, Site $site, string $name): Page
{
    return Page::factory()->createOne(['site_id' => $site->id, 'name' => $name, 'meta' => ['image_id' => $copy->id]]);
}

/** @return list<string> */
function placesOf(Media $picture): array
{
    return array_column(resolve(MediaUseFinder::class)->fresh($picture)->places, 'title');
}

function replaceWith(Media $picture, int $width): void
{
    // The file goes when nothing holds it any more.
    $file = UploadedFile::fake()->image('new.jpg', $width, 30);
    ReplaceMediaFileAction::run($picture->refresh(), $file->getPathname());
}

function widthOnDisk(CuratorMedia $copy): int
{
    return getimagesizefromstring((string) Storage::disk($copy->disk)->get($copy->path))[0] ?? 0;
}

it('names the pages that show a copy, only those of sites the person may see, and refuses the delete', function (): void {
    $copy = copyOf($this->picture);
    showsOnPage($copy, $this->site, 'Our port');
    showsOnPage($copy, $this->otherSite, 'Secret port');

    expect(placesOf($this->picture))->toEqualCanonicalizing(['Our port', 'Secret port']);

    $this->actingAs($this->editor);
    $use = resolve(MediaUseFinder::class)->fresh($this->picture);
    expect(array_column($use->places, 'title'))->toBe(['Our port'])->and($use->hidden)->toBe(1);

    $refusal = DeleteMediaAction::run($this->picture);
    expect($refusal)->toBeInstanceOf(MediaUseData::class)
        ->and($refusal instanceof MediaUseData ? $refusal->reason(true) : null)->toContain('2')
        ->and(Media::query()->whereKey($this->picture->id)->exists())->toBeTrue();
});

it('names the page when the picture stands in its text, and a layout', function (): void {
    $copy = copyOf($this->picture);
    $page = Page::factory()->createOne(['site_id' => $this->site->id, 'name' => 'Our port']);
    Translation::factory()->language($this->site->language)->translatable($page)->createOne([
        'title' => 'T', 'meta' => ['slug' => 't'],
        'content' => json_encode([['type' => 'image', 'data' => ['image_id' => $copy->id]]]),
    ]);
    Layout::factory()->createOne(['site_id' => $this->site->id, 'name' => 'Wide', 'meta' => ['image_id' => $copy->id]]);

    expect(placesOf($this->picture))->toEqualCanonicalizing(['Our port', 'Wide']);
});

it('forgets a page that no longer shows the copy or is gone, and then the picture can be deleted', function (): void {
    $copy = copyOf($this->picture);
    $page = showsOnPage($copy, $this->site, 'Our port');
    $gone = showsOnPage($copy, $this->site, 'Gone');
    $page->update(['meta' => []]);
    $gone->forceDelete();

    expect(placesOf($this->picture))->toBe([]);
    DeleteMediaAction::run($this->picture);
    expect(Media::query()->whereKey($this->picture->id)->exists())->toBeFalse();
});

it('forgets the page when the last copy was removed for good', function (): void {
    $copy = copyOf($this->picture);
    $page = showsOnPage($copy, $this->site, 'Our port');
    $copy->forceDelete();
    // The next request.
    app()->forgetScopedInstances();
    $page->update(['meta' => []]);

    expect(placesOf($this->picture))->toBe([]);
});

it('still knows it after Core made the edges of the page anew', function (): void {
    $page = showsOnPage(copyOf($this->picture), $this->site, 'Our port');
    RebuildContentGraphForModelAction::run($page->fresh());

    expect(placesOf($this->picture))->toBe(['Our port']);
});

it('the daily run finds what was written without a model, and forgets what is gone', function (): void {
    $copy = copyOf($this->picture);
    $gone = showsOnPage($copy, $this->site, 'Gone');
    $page = Page::factory()->createOne(['site_id' => $this->site->id, 'name' => 'Our port']);
    DB::table('pages')->where('id', $page->id)->update(['meta' => json_encode(['image_id' => $copy->id])]);
    DB::table('pages')->where('id', $gone->id)->delete();
    RebuildStructuredMediaUsageAction::run();

    expect(placesOf($this->picture))->toBe(['Our port'])
        ->and(DB::table('content_graph_edges')->where('source_package', 'capell-app/media-library')->count())->toBe(1);
});

it('does not take the number of a picture in Media for the number of a file here', function (): void {
    $copy = copyOf($this->picture);
    showsOnPage($copy, $this->site, 'Our port');
    $unused = CuratorMedia::query()->forceCreate([
        'id' => $this->picture->id + 500, 'disk' => 'public', 'visibility' => 'public', 'name' => 'x', 'path' => 'x.jpg', 'size' => 1, 'type' => 'image/jpeg', 'ext' => 'jpg',
    ]);
    $moved = DB::table('content_graph_edges')->where('source_package', 'capell-app/media-library')->update(['target_id' => $unused->id]);

    expect($moved)->toBe(1)->and(resolve(MediaUsageReferenceChecker::class)->referencedMediaIds(collect([$unused])))->toBe([]);
});

it('replacing the picture renews its copies at the same address, on other disks too', function (): void {
    Storage::fake('far', ['visibility' => 'public']);
    $copy = copyOf($this->picture);
    $far = copyOf($this->picture, 'far');
    showsOnPage($copy, $this->site, 'Our port');
    $address = $copy->getUrl();
    replaceWith($this->picture, 90);

    foreach ([$copy, $far] as $one) {
        $renewed = CuratorMedia::query()->findOrFail($one->id);
        expect([$renewed->path, $renewed->width, widthOnDisk($renewed)])->toBe([$one->path, 90, 90]);
    }

    expect($copy->fresh()?->getUrl())->toBe($address)
        ->and(copyOf($this->picture->refresh())->id)->toBe($copy->id)
        ->and(CuratorMedia::query()->count())->toBe(2);
});

it('leaves a copy that got a file of its own', function (): void {
    $copy = copyOf($this->picture);
    Storage::disk('public')->put($copy->path, (string) UploadedFile::fake()->image('own.jpg', 55, 30)->getContent());
    replaceWith($this->picture, 90);

    expect(widthOnDisk($copy))->toBe(55);
});

it('keeps the old picture and says so when a copy cannot be renewed', function (): void {
    $copy = copyOf($this->picture);
    CuratorMedia::updating(static fn (): never => throw new RuntimeException('The database is away.'));
    replaceWith($this->picture, 90);

    expect(widthOnDisk($copy))->toBe(40)->and($copy->fresh()?->width)->toBe(40);
    Notification::assertNotified(__('capell-media-library::package.copies.not_renewed'));
});

it('does not touch the copies when only the words of a replaced picture change', function (): void {
    $copy = copyOf($this->picture);
    replaceWith($this->picture, 90);
    WindowPicture::write($this->picture->refresh(), 70);
    $this->picture->setCustomProperty('alt', 'New words')->save();

    expect(widthOnDisk($copy))->toBe(90);
});

it('cleans a renewed drawing', function (): void {
    $drawing = static fn (string $inside): string => '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10">' . $inside . '</svg>';
    $picture = WindowPicture::of($this->site, 'Logo', ['file_name' => 'logo.svg', 'mime_type' => 'image/svg+xml']);
    Storage::disk('public')->put($picture->getPathRelativeToRoot(), $drawing('<circle r="1"/>'));
    $copy = copyOf($picture);
    Storage::disk('public')->put($picture->getPathRelativeToRoot(), $drawing('<rect width="2" height="2"/><script>alert(1)</script>'));
    $picture->setCustomProperty('replaced_at', now()->toIso8601String())->save();

    expect(Storage::disk('public')->get($copy->path))->toContain('<rect')->not->toContain('script')->not->toContain('circle');
});

it('leaves the copy of a drawing that got a file of its own in the library', function (string $ext): void {
    $drawing = static fn (string $inside): string => '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10">' . $inside . '</svg>';
    $picture = WindowPicture::of($this->site, 'Logo', ['file_name' => 'logo.svg', 'mime_type' => 'image/svg+xml']);
    Storage::disk('public')->put($picture->getPathRelativeToRoot(), $drawing('<circle r="1"/>'));
    $copy = copyOf($picture);
    $own = $ext === 'svg' ? $drawing('<rect width="7" height="7"/>') : (string) UploadedFile::fake()->image('own.png', 55, 30)->getContent();
    Storage::disk('public')->put('own.' . $ext, $own);
    // What the Replace tab of the library hands to Curator.
    $copy->setAttribute('file', [
        'disk' => 'public', 'directory' => null, 'visibility' => 'public', 'name' => 'own', 'path' => 'own.' . $ext,
        'size' => strlen($own), 'type' => $ext === 'svg' ? 'image/svg+xml' : 'image/png', 'ext' => $ext,
    ]);
    $copy->save();
    Storage::disk('public')->put($picture->getPathRelativeToRoot(), $drawing('<ellipse rx="3" ry="2"/>'));
    $picture->setCustomProperty('replaced_at', now()->toIso8601String())->save();

    expect(Storage::disk('public')->get(CuratorMedia::query()->findOrFail($copy->id)->path) === $own)->toBeTrue();
})->with(['svg', 'png']);

it('puts no file into a copy that visitors may no longer see in Media', function (): void {
    $copy = copyOf($this->picture);
    WindowPicture::write($this->picture, 90);
    Storage::disk('public')->setVisibility($this->picture->getPathRelativeToRoot(), 'private');
    $this->picture->setCustomProperty('replaced_at', now()->toIso8601String())->save();

    expect(widthOnDisk($copy))->toBe(40);
});

/** @param  list<string>  $names */
function uploadInWindow(array $names): Testable
{
    return Livewire::test('curator-panel', ['settings' => ['diskName' => 'public', 'isMultiple' => true, 'acceptedFileTypes' => ['image/jpeg'], 'statePath' => 'data.image']])
        ->set('panelData.files_to_add', array_map(static fn (string $name): UploadedFile => UploadedFile::fake()->image($name, 40, 30), $names))
        ->callAction('addFiles')
        ->assertHasNoFormErrors();
}

it('keeps the name of a file uploaded in the window, cleaned, and two of one name stay two', function (): void {
    uploadInWindow(['Über den Häfen (2).jpg', 'Über den Häfen (2).jpg']);
    uploadInWindow(['Über den Häfen (2).jpg', '§§§.jpg', str_repeat('lang ', 48) . '.jpg']);
    $files = CuratorMedia::query()->orderBy('id')->get();
    $names = $files->map(static fn (CuratorMedia $file): string => $file->name)->all();

    expect($names)->toHaveCount(5)
        ->and($names[0])->toBe('uber-den-hafen-2')
        ->and($names[1])->toStartWith('uber-den-hafen-2-')
        ->and($names[2])->toStartWith('uber-den-hafen-2-')
        ->and($names[3])->toMatch('/^[0-9a-f-]{36}$/')
        ->and(strlen($names[4]))->toBeLessThanOrEqual(100)
        ->and($files->pluck('path')->unique())->toHaveCount(5)
        ->and($files->every(static fn (CuratorMedia $file): bool => Storage::disk('public')->exists($file->path)))->toBeTrue();
});

/**
 * Somebody else's request tries to write its own file right after this one asked whether the name is free, before it writes.
 *
 * @return Closure(): (bool|null) whether it got its turn; null when nobody asked for a name
 */
function somebodyElseWrites(string $path): Closure
{
    $theirs = null;
    DB::listen(static function (QueryExecuted $query) use (&$theirs, $path): void {
        if ($theirs === null && str_contains(strtolower($query->sql), 'lower(name)')) {
            $turn = Cache::lock(FileNameTurn::lockName('harbour'), 5);
            $theirs = $turn->get();

            if ($theirs) {
                Storage::disk('public')->put($path, 'the picture of somebody else');
                $turn->release();
            }
        }
    });

    return static function () use (&$theirs): ?bool {
        return is_bool($theirs) ? $theirs : null;
    };
}

it('keeps two files of one name apart when two people upload them at the same moment', function (): void {
    $theirs = somebodyElseWrites('media/harbour.jpg');
    uploadInWindow(['Harbour.jpg']);

    // They have to wait, so nothing of theirs is there to be overwritten.
    expect($theirs())->toBeFalse()->and(CuratorMedia::query()->sole()->name)->toBe('harbour');
});

it('keeps a copy from Media and an upload of the same name apart at the same moment', function (): void {
    $theirs = somebodyElseWrites('harbour.jpg');
    $copy = copyOf($this->picture);

    expect($theirs())->toBeFalse()->and($copy->name)->toBe('harbour')->and(widthOnDisk($copy))->toBe(40);

    // The turn is over once the file is there.
    expect(Cache::lock(FileNameTurn::lockName('harbour'), 5)->get())->toBeTrue();
});
