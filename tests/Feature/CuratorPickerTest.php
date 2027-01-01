<?php

declare(strict_types=1);

use Awcodes\Curator\Components\Forms\CuratorPicker;
use Awcodes\Curator\Facades\Curator;
use Awcodes\Curator\Facades\Glide;
use Awcodes\Curator\Resources\Media\Schemas\MediaForm;
use Capell\Core\Models\Page;
use Capell\Core\Support\TableName;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Tests\Fixtures\PageMediaPickerForm;
use Capell\MediaLibrary\Tests\Fixtures\SiteScopedMediaUser;
use Capell\MediaLibrary\Tests\Fixtures\TestCuratorOwner;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Role::findOrCreate('super_admin')->givePermissionTo(Permission::findOrCreate('Create:Media'));
    $this->actingAsAdmin();
});

it('opens the page image picker with its real validation rules and lists existing media', function (): void {
    $owner = TestCuratorOwner::query()->create(['name' => 'Uploader']);
    $media = $owner->addMediaFromUploadedFile(UploadedFile::fake()->image('shared-hero.jpg'), 'image');
    throw_unless($media instanceof CuratorMedia, RuntimeException::class);
    $page = Page::factory()->create();

    $form = Livewire::test(PageMediaPickerForm::class, ['record' => $page])
        ->mountAction(TestAction::make('launchPanel')->schemaComponent('page-image'))
        ->assertActionMounted(TestAction::make('launchPanel')->schemaComponent('page-image'));
    $picker = pageMediaPickerField($form->instance());
    $settings = pageMediaPickerSettings($picker);

    Livewire::test('curator-panel', ['settings' => $settings])
        ->set('search', 'shared')
        ->assertSee('shared-hero')
        ->assertSet('files.0.id', $media->getKey());

    expect(CuratorMedia::query()->count())->toBe(1);
});

it('attaches one library item to two pages through the panel and picker without moving it', function (): void {
    $owner = TestCuratorOwner::query()->create(['name' => 'Uploader']);
    $media = $owner->addMediaFromUploadedFile(UploadedFile::fake()->image('reusable-hero.jpg'), 'image');
    throw_unless($media instanceof CuratorMedia, RuntimeException::class);
    $pages = Page::factory()->count(2)->create();

    foreach ($pages as $page) {
        $form = Livewire::test(PageMediaPickerForm::class, ['record' => $page]);
        $picker = pageMediaPickerField($form->instance());
        $settings = pageMediaPickerSettings($picker);
        $panel = Livewire::test('curator-panel', ['settings' => $settings])
            ->set('search', 'reusable')
            ->assertSee('reusable-hero')
            ->set('selected', [['id' => $media->getKey()]])
            ->callAction('insertMedia');
        $payload = [];
        $panel->assertDispatched('insert-media', function (string $event, array $parameters) use (&$payload, $media): bool {
            $payload = $parameters[0];

            return data_get($payload, 'media.0.id') === $media->getKey();
        });

        $form->call('callSchemaComponentMethod', $picker->getKey(), 'updateState', [$payload])
            ->call('save');

        expect(data_get($page->refresh()->meta, 'image_id'))->toBe($media->getKey());
    }

    expect(CuratorMedia::query()->count())->toBe(1)
        ->and($owner->refresh()->image_id)->toBe($media->getKey())
        ->and($pages[0]->fresh()?->meta['image_id'])->toBe($pages[1]->fresh()?->meta['image_id']);
});

it('keeps picker selection validation on the server and file validation in panel snapshots', function (): void {
    $page = Page::factory()->create();
    $form = Livewire::test(PageMediaPickerForm::class, ['record' => $page]);
    $picker = pageMediaPickerField($form->instance());
    $picker->rules(['dimensions:min_width=100', 'image']);

    $settings = pageMediaPickerSettings($picker);

    $rules = $settings['rules'];
    throw_unless(is_array($rules), RuntimeException::class);
    // Curator hands the panel only the string file rules; the selection closure stays on the server.
    expect($rules)->toContain('dimensions:min_width=100', 'image')
        ->and(collect($rules)->contains(fn (mixed $rule): bool => $rule instanceof Closure))->toBeFalse();

    Livewire::test('curator-panel', ['settings' => $settings])
        ->assertSet('validationRules', ['dimensions:min_width=100', 'image'])
        ->assertSet('rules', ['dimensions:min_width=100', 'image'])
        ->assertSet('settings.rules', ['dimensions:min_width=100', 'image'])
        ->set('search', 'round trip');

    $owner = TestCuratorOwner::query()->create(['name' => 'Validation uploader']);
    $owner->addMediaFromUploadedFile(UploadedFile::fake()->image('validation.jpg'), 'image');

    $invalidSelection = CuratorMedia::query()->sole()->toArray();
    $invalidSelection['id'] = 999999;

    $form->set('data.meta.image_id', [$invalidSelection])
        ->call('save')
        ->assertHasErrors('data.meta.image_id');

    expect(data_get($page->refresh()->meta, 'image_id'))->toBeNull();
});

it('rejects uploads that violate the picker file rules through the panel adapter', function (): void {
    $page = Page::factory()->create();
    $form = Livewire::test(PageMediaPickerForm::class, ['record' => $page]);
    $picker = pageMediaPickerField($form->instance());
    $picker->rules(['dimensions:min_width=100', 'image']);

    $storedFiles = Storage::disk('public')->allFiles();

    Livewire::test('curator-panel', ['settings' => pageMediaPickerSettings($picker)])
        ->set('search', 'round trip')
        ->set('panelData.files_to_add', [UploadedFile::fake()->image('too-small.jpg', 50, 50)])
        ->callAction('addFiles')
        ->assertHasErrors(['panelData.files_to_add' => __('validation.dimensions', ['attribute' => mb_strtolower(__('curator::forms.fields.file'))])]);

    expect(CuratorMedia::query()->count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe($storedFiles);
});

it('stores picker uploads publicly even when the application default disk is private and serves their thumbnails', function (): void {
    config()->set('filesystems.default', 'local');
    Storage::fake('local');
    $page = Page::factory()->create();
    $form = Livewire::test(PageMediaPickerForm::class, ['record' => $page]);
    $picker = pageMediaPickerField($form->instance());

    Livewire::test('curator-panel', ['settings' => pageMediaPickerSettings($picker)])
        ->set('panelData.files_to_add', [UploadedFile::fake()->image('public-picker.png')])
        ->callAction('addFiles')
        ->assertHasNoErrors();

    $media = CuratorMedia::query()->sole();
    expect($media->disk)->toBe('public')
        ->and($media->visibility)->toBe('public')
        ->and(Storage::disk('public')->getVisibility($media->path))->toBe('public');
    Storage::disk('public')->assertExists($media->path);
    Storage::disk('local')->assertMissing($media->path);

    $this->get($media->thumbnail_url)->assertOk()->assertHeader('Content-Type', 'image/webp');
    $this->get('/curator/' . $media->path)->assertForbidden();
});

it('applies configured storage to library upload fields and standalone panel uploads', function (string $visibility): void {
    config()->set('capell.media_library.default_disk', 'media-assets');
    config()->set('capell.media_library.default_visibility', $visibility);
    Storage::fake('media-assets');

    $uploader = MediaForm::getUploaderField();
    expect($uploader->getDiskName())->toBe('media-assets')
        ->and($uploader->getVisibility())->toBe($visibility);

    $page = Page::factory()->create();
    $form = Livewire::test(PageMediaPickerForm::class, ['record' => $page]);
    $picker = pageMediaPickerField($form->instance());
    expect($picker->getDiskName())->toBe('media-assets')
        ->and($picker->getVisibility())->toBe($visibility);

    Livewire::test('curator-panel', ['settings' => ['acceptedFileTypes' => ['image/png']]])
        ->set('panelData.files_to_add', [UploadedFile::fake()->image('configured.png')])
        ->callAction('addFiles')
        ->assertHasNoErrors();

    $media = CuratorMedia::query()->sole();
    expect($media->disk)->toBe('media-assets')
        ->and($media->visibility)->toBe($visibility)
        ->and(Storage::disk('media-assets')->getVisibility($media->path))->toBe($visibility);
    $thumbnail = $media->thumbnail_url;
    $response = $this->get($thumbnail)->assertOk()->assertHeader('Content-Type', 'image/webp');

    if ($visibility === 'private') {
        expect($response->headers->get('Cache-Control'))->toContain('private')->not->toContain('public');
        $this->get(Glide::getUrl($media->path))->assertNotFound();
        $this->travel(6)->minutes();
        $this->get($thumbnail)->assertForbidden();
    }
})->with(['public', 'private']);

it('can explicitly delegate the upload disk to Curator configuration', function (): void {
    config()->set('capell.media_library.default_disk');
    config()->set('curator.default_disk', 'curator-assets');

    $page = Page::factory()->create();
    $form = Livewire::test(PageMediaPickerForm::class, ['record' => $page]);
    expect(pageMediaPickerField($form->instance())->getDiskName())->toBe('curator-assets')
        ->and(MediaForm::getUploaderField()->getDiskName())->toBe('curator-assets');
});

it('respects host Curator defaults and explicit picker and panel storage overrides', function (): void {
    Curator::disk('host-assets')->visibility('private');
    $page = Page::factory()->create();
    $form = Livewire::test(PageMediaPickerForm::class, ['record' => $page]);
    $picker = pageMediaPickerField($form->instance());
    expect($picker->getDiskName())->toBe('host-assets')
        ->and($picker->getVisibility())->toBe('private');
    $picker->disk('public')->visibility('public');
    expect(pageMediaPickerSettings($picker))->toMatchArray(['diskName' => 'public', 'visibility' => 'public']);

    Livewire::test('curator-panel', ['settings' => ['diskName' => 'public', 'visibility' => 'public', 'acceptedFileTypes' => ['image/png']]])
        ->set('panelData.files_to_add', [UploadedFile::fake()->image('explicit.png')])
        ->callAction('addFiles')
        ->assertHasNoErrors();

    $media = CuratorMedia::query()->sole();
    expect($media->disk)->toBe('public')->and($media->visibility)->toBe('public');
});

it('keeps saved local media visible with its original visibility and disk', function (string $visibility): void {
    Storage::fake('local');
    $owner = TestCuratorOwner::query()->create(['name' => 'Legacy uploader']);
    $media = $owner->addMediaFromUploadedFile(UploadedFile::fake()->image('legacy.png'), 'image', 'private');
    throw_unless($media instanceof CuratorMedia, RuntimeException::class);
    // Reproduce rows uploaded to local before the public upload defaults existed.
    Storage::disk('local')->setVisibility($media->path, $visibility);
    $media->update(['visibility' => $visibility]);
    $page = Page::factory()->create(['meta' => ['image_id' => $media->getKey()]]);
    $form = Livewire::test(PageMediaPickerForm::class, ['record' => $page]);
    $picker = pageMediaPickerField($form->instance());
    $state = $picker->getState();
    throw_unless(is_array($state), RuntimeException::class);
    expect(array_column($state, 'id'))->toBe([$media->getKey()]);
    $item = array_values($state)[0];
    throw_unless(is_array($item), RuntimeException::class);
    $thumbnail = $item['thumbnail_url'];
    throw_unless(is_string($thumbnail), RuntimeException::class);
    $this->get($thumbnail)->assertOk()->assertHeader('Content-Type', 'image/webp');
    $this->get(Glide::getUrl($media->path))->assertStatus($visibility === 'private' ? 404 : 200);
    $form->call('save')->assertHasNoErrors();

    Livewire::test('curator-panel', ['settings' => pageMediaPickerSettings($picker)])
        ->assertDontSee('legacy')
        ->assertSet('files', []);
    expect($media->refresh()->disk)->toBe('local')
        ->and($media->visibility)->toBe($visibility)
        ->and(Storage::disk('local')->getVisibility($media->path))->toBe($visibility)
        ->and(data_get($page->refresh()->meta, 'image_id'))->toBe($media->getKey());
})->with(['public', 'private']);

function pageMediaPickerField(mixed $component): CuratorPicker
{
    throw_unless($component instanceof PageMediaPickerForm, RuntimeException::class);
    $picker = $component->form->getComponent('page-image');
    throw_unless($picker instanceof CuratorPicker, RuntimeException::class);

    return $picker;
}

/** @return array<string, mixed> */
function pageMediaPickerSettings(CuratorPicker $picker): array
{
    $action = $picker->getAction('launchPanel');
    throw_unless($action instanceof Action, RuntimeException::class);
    $content = $action->getModalContent();
    throw_unless($content instanceof View, RuntimeException::class);
    $settings = $content->getData()['settings'];
    throw_unless(is_array($settings), RuntimeException::class);

    return capell_string_keyed_array($settings);
}

it('keeps a saved reference and lists shared media once an accessible site uses it', function (): void {
    $owner = TestCuratorOwner::query()->create(['name' => 'Uploader']);
    $media = $owner->addMediaFromUploadedFile(UploadedFile::fake()->image('shared-with-b.jpg'), 'image');
    throw_unless($media instanceof CuratorMedia, RuntimeException::class);
    $otherPage = Page::factory()->create();
    DB::table(TableName::resolve('content_graph_edges'))->insert([
        'source_type' => 'page', 'source_id' => $otherPage->getKey(), 'target_type' => CuratorMedia::class, 'target_id' => $media->getKey(),
        'kind' => 'uses_media', 'strength' => 'weak', 'source_package' => 'test', 'site_id' => $otherPage->site_id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $page = Page::factory()->create();
    Relation::morphMap(['media-picker-user' => SiteScopedMediaUser::class]);
    $this->actingAs(new SiteScopedMediaUser([$page->site_id]));

    Livewire::test('curator-panel', ['settings' => ['diskName' => $media->disk]])
        ->set('search', 'shared')
        ->assertSet('files', []);

    // Somebody who works on both sites chose it.
    Auth::forgetUser();
    $page->update(['meta' => ['image_id' => $media->getKey()]]);
    $this->actingAs(new SiteScopedMediaUser([$page->site_id]));

    $form = Livewire::test(PageMediaPickerForm::class, ['record' => $page]);
    $picker = pageMediaPickerField($form->instance());
    $state = $picker->getState();
    throw_unless(is_array($state), RuntimeException::class);
    $form->call('save')->assertHasNoErrors();

    Livewire::test('curator-panel', ['settings' => pageMediaPickerSettings($picker)])
        ->set('search', 'shared')
        ->assertSet('files', fn (array $files): bool => array_column($files, 'id') === [$media->getKey()]);
    expect(array_column($state, 'id'))->toBe([$media->getKey()])
        ->and(data_get($page->refresh()->meta, 'image_id'))->toBe($media->getKey());
});

it('takes what the window to choose from offers, and keeps what the page already has', function (): void {
    $owner = TestCuratorOwner::query()->create(['name' => 'Uploader']);
    [$offered, $elsewhere] = array_map(static fn (string $name) => $owner->addMediaFromUploadedFile(UploadedFile::fake()->image($name), 'image'), ['offered.jpg', 'elsewhere.jpg']);
    throw_unless($offered instanceof CuratorMedia && $elsewhere instanceof CuratorMedia, RuntimeException::class);
    Page::factory()->create(['meta' => ['image_id' => $elsewhere->getKey()]]);
    $page = Page::factory()->create();
    Relation::morphMap(['media-picker-user' => SiteScopedMediaUser::class]);
    $this->actingAs(new SiteScopedMediaUser([$page->site_id]));

    $form = Livewire::test(PageMediaPickerForm::class, ['record' => $page]);
    $form->set('data.meta.image_id', [$elsewhere->refresh()->toArray()])->call('save')->assertHasErrors('data.meta.image_id');
    expect(data_get($page->refresh()->meta, 'image_id'))->toBeNull();

    $form->set('data.meta.image_id', [$offered->refresh()->toArray()])->call('save')->assertHasNoErrors();
    expect(data_get($page->refresh()->meta, 'image_id'))->toBe($offered->getKey());

    // Somebody of the other site put it there; whoever saves the page now leaves it.
    Page::withoutEvents(static fn (): bool => $page->update(['meta' => ['image_id' => $elsewhere->getKey()]]));
    Livewire::test(PageMediaPickerForm::class, ['record' => $page])->call('save')->assertHasNoErrors();
    expect(data_get($page->refresh()->meta, 'image_id'))->toBe($elsewhere->getKey());
});

it('takes a file from the sites of the person', function (string $way): void {
    $owner = TestCuratorOwner::query()->create(['name' => 'Uploader']);
    $media = $owner->addMediaFromUploadedFile(UploadedFile::fake()->image('another-site.jpg'), 'image');
    throw_unless($media instanceof CuratorMedia, RuntimeException::class);
    $otherPage = Page::factory()->create();
    DB::table(TableName::resolve('content_graph_edges'))->insert([
        'source_type' => 'page', 'source_id' => $otherPage->getKey(), 'target_type' => CuratorMedia::class, 'target_id' => $media->getKey(),
        'kind' => 'uses_media', 'strength' => 'weak', 'source_package' => 'test', 'site_id' => $otherPage->site_id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $page = Page::factory()->create();
    Relation::morphMap(['media-picker-user' => SiteScopedMediaUser::class]);
    $this->actingAs(new SiteScopedMediaUser([$page->site_id]));
    $form = Livewire::test(PageMediaPickerForm::class, ['record' => $page]);
    $picker = pageMediaPickerField($form->instance());

    if ($way === 'window') {
        Livewire::test('curator-panel', ['settings' => pageMediaPickerSettings($picker)])
            ->set('selected', [['id' => $media->getKey()]])
            ->callAction('insertMedia')
            ->assertDispatched('insert-media', static fn (string $event, array $parameters): bool => data_get($parameters[0], 'media') === []);
    }

    if ($way === 'field') {
        $form->call('callSchemaComponentMethod', $picker->getKey(), 'updateState', [['statePath' => $picker->getStatePath(), 'media' => [['id' => $media->getKey()]]]]);
        expect($form->get('data.meta.image_id'))->toBeEmpty();
    }

    if ($way === 'save') {
        $form->set('data.meta.image_id', [$media->refresh()->toArray()])->call('save')->assertHasErrors('data.meta.image_id');
    }

    expect(data_get($page->refresh()->meta, 'image_id'))->toBeNull();
})->with(['window', 'field', 'save']);

it('stores picker uploads on the environment Curator disk', function (): void {
    $environmentDisk = getenv('CURATOR_DEFAULT_DISK');
    $disk = $environmentDisk === false ? 'public' : $environmentDisk;
    Storage::fake($disk);
    $page = Page::factory()->create();
    $form = Livewire::test(PageMediaPickerForm::class, ['record' => $page]);
    $picker = pageMediaPickerField($form->instance());

    Livewire::test('curator-panel', ['settings' => pageMediaPickerSettings($picker)])
        ->set('panelData.files_to_add', [UploadedFile::fake()->image('environment.png')])
        ->callAction('addFiles')->assertHasNoErrors();

    $media = CuratorMedia::query()->sole();
    expect($media->disk)->toBe($disk)
        ->and($media->visibility)->toBe('public');
    Storage::disk($disk)->assertExists($media->path);
    if ($disk !== 'public') {
        Storage::disk('public')->assertMissing($media->path);
    }
});

it('keeps an explicit local Curator config for real picker uploads', function (): void {
    $configDirectory = sys_get_temp_dir() . '/capell-curator-config-' . bin2hex(random_bytes(6));
    mkdir($configDirectory);
    file_put_contents($configDirectory . '/curator.php', "<?php\ndeclare(strict_types=1);\nreturn ['default_disk' => 'local'];\n");
    $originalConfigPath = app()->configPath();
    try {
        app()->useConfigPath($configDirectory);
        config()->set('curator.default_disk', 'local');
        config()->set('capell.media_library', require dirname(__DIR__, 2) . '/config/media-library.php');
    } finally {
        app()->useConfigPath($originalConfigPath);
        unlink($configDirectory . '/curator.php');
        rmdir($configDirectory);
    }

    Storage::fake('local');
    $page = Page::factory()->create();
    $form = Livewire::test(PageMediaPickerForm::class, ['record' => $page]);
    $picker = pageMediaPickerField($form->instance());
    expect($picker->getDiskName())->toBe('local');
    Livewire::test('curator-panel', ['settings' => pageMediaPickerSettings($picker)])
        ->set('panelData.files_to_add', [UploadedFile::fake()->image('explicit-local.png')])
        ->callAction('addFiles')->assertHasNoErrors();

    $media = CuratorMedia::query()->sole();
    expect($media->disk)->toBe('local');
    Storage::disk('local')->assertExists($media->path);
    Storage::disk('public')->assertMissing($media->path);
});

it('asks for optional alt text beside a picker upload and saves it on the new image', function (): void {
    $page = Page::factory()->create();
    $form = Livewire::test(PageMediaPickerForm::class, ['record' => $page]);
    $picker = pageMediaPickerField($form->instance());

    $panel = Livewire::test('curator-panel', ['settings' => pageMediaPickerSettings($picker)])
        ->assertDontSee(__('capell-media-library::package.fields.upload_alt_help'))
        ->set('panelData.files_to_add', [UploadedFile::fake()->image('harbour.jpg')])
        ->assertSee(__('capell-media-library::package.fields.upload_alt_help'))
        ->set('panelData.alt', 'Fishing boats in a harbour at dawn')
        ->callAction('addFiles')
        ->assertHasNoErrors();

    $media = CuratorMedia::query()->sole();
    expect($media->alt)->toBe('Fishing boats in a harbour at dawn')
        ->and($panel->get('selected.0.alt'))->toBe('Fishing boats in a harbour at dawn');
});

it('uploads through the picker without alt text because it is optional', function (): void {
    $page = Page::factory()->create();
    $form = Livewire::test(PageMediaPickerForm::class, ['record' => $page]);
    $picker = pageMediaPickerField($form->instance());

    Livewire::test('curator-panel', ['settings' => pageMediaPickerSettings($picker)])
        ->set('panelData.files_to_add', [UploadedFile::fake()->image('harbour.jpg')])
        ->callAction('addFiles')
        ->assertHasNoErrors();

    expect(CuratorMedia::query()->sole()->alt)->toBeNull();
});
