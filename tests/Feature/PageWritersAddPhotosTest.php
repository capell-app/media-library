<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Actions\Users\ApplyRoleTemplateAction;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Tests\Fixtures\PageTextForm;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    AssignPermissionsToRole::run(resources: ResourceEnum::cases());
    SeedDefaultRolesAction::run();
});

/** @return array{Page, Translation} */
function photoPage(): array
{
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Html)->create();
    $page = Page::factory()->recycle($language)->type($type)->create(['visible_from' => now()->subDay()]);
    $text = Translation::factory()->language($language)->translatable($page)->state(['content' => '<p>Text</p>'])->create();

    return [$page, $text];
}

/** Somebody given a role the way the admin gives it: on one site. */
function photoPerson(RolePreset $role, Page $page): User
{
    $person = User::factory()->createOne();
    $owner = User::factory()->createOne()->assignRole('super_admin');
    ApplyRoleTemplateAction::run($owner, $person, $role, $page->site()->firstOrFail());

    return $person->refresh();
}

/** What the owner does on the Roles screen to stop a role from adding media. */
function takePhotoRightFrom(RolePreset $role): void
{
    Role::findByName($role->roleName())->revokePermissionTo(ResourceEnum::Media->permission('create'));
}

/** Adds a photo to a text box as the browser does: the upload first, then the picture in the text. */
function addPhotoToText(Testable $form, string $path): void
{
    $key = (string) Str::uuid();
    $form->set(sprintf('componentFileAttachments.%s.%s', $path, $key), UploadedFile::fake()->image('door.jpg', 20, 20));
    $form->set($path, ['type' => 'doc', 'content' => [
        ['type' => 'image', 'attrs' => ['id' => $key, 'src' => 'https://example.test/door.jpg', 'alt' => 'A red door']],
    ]]);
}

it('lets everybody who writes pages add a photo in the picker', function (RolePreset $role): void {
    [$page] = photoPage();
    $this->actingAs(photoPerson($role, $page));

    Livewire::test('curator-panel', ['settings' => ['acceptedFileTypes' => ['image/jpeg']]])
        ->set('panelData.files_to_add', [UploadedFile::fake()->image('harbour.jpg')])
        ->callAction('addFiles')
        ->assertHasNoErrors();

    Storage::disk('public')->assertExists(CuratorMedia::query()->sole()->path);
})->with(RolePreset::cases());

it('takes no photo in the picker from somebody without the right', function (RolePreset $role): void {
    [$page] = photoPage();
    $person = photoPerson($role, $page);
    takePhotoRightFrom($role);
    $this->actingAs($person->refresh());

    Livewire::test('curator-panel', ['settings' => ['acceptedFileTypes' => ['image/jpeg']]])
        ->assertDontSeeHtml('type="file"')
        ->set('panelData.files_to_add', [UploadedFile::fake()->image('harbour.jpg')])
        ->call('mountAction', 'addFiles')
        ->call('callMountedAction');

    expect(CuratorMedia::query()->count())->toBe(0);
})->with(RolePreset::cases());

it('lets everybody who writes pages add a photo to the text of a page', function (RolePreset $role): void {
    [$page, $text] = photoPage();
    $this->actingAs(photoPerson($role, $page));

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertOk();
    $path = sprintf('data.translations.record-%d.content', $text->id);
    expect(data_get($editor->instance(), $path))->not->toBeNull();
    addPhotoToText($editor, $path);
    $form = $editor->instance();
    throw_unless($form instanceof EditPage, RuntimeException::class);
    $form->getSchema('form')?->getState();

    expect(array_filter(Storage::disk('public')->allFiles(), static fn (string $file): bool => str_ends_with($file, '.jpg')))->not->toBeEmpty();
})->with(RolePreset::cases());

it('keeps the page form, and so its photos, from somebody who may not write pages', function (): void {
    [$page] = photoPage();
    $person = photoPerson(RolePreset::Author, $page);
    Role::findByName(RolePreset::Author->roleName())->syncPermissions([ResourceEnum::Page->permission('view'), ResourceEnum::Page->permission('view_any')]);
    $this->actingAs($person->refresh());

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertForbidden();
});

it('lets everybody who writes pages add a photo to text that keeps its photos in the library', function (RolePreset $role): void {
    [$page] = photoPage();
    $this->actingAs(photoPerson($role, $page));

    $form = Livewire::test(PageTextForm::class);
    addPhotoToText($form, 'data.content');
    $form->call('save')->assertHasNoErrors();

    Storage::disk('public')->assertExists(CuratorMedia::query()->sole()->path);
})->with(RolePreset::cases());

it('takes no photo for the library through text from somebody without the right', function (RolePreset $role): void {
    [$page] = photoPage();
    $person = photoPerson($role, $page);
    takePhotoRightFrom($role);
    $this->actingAs($person->refresh());

    $form = Livewire::test(PageTextForm::class);
    addPhotoToText($form, 'data.content');
    $form->call('save');

    expect(CuratorMedia::query()->count())->toBe(0);
})->with(RolePreset::cases());
