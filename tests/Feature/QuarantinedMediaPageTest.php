<?php

declare(strict_types=1);

use Capell\MediaLibrary\Actions\RestoreQuarantinedMediaAction;
use Capell\MediaLibrary\Enums\MediaLibraryPermission;
use Capell\MediaLibrary\Filament\Pages\MediaHealthPage;
use Capell\MediaLibrary\Filament\Pages\QuarantinedMediaPage;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonInterface;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Storage::fake('public');
    $configuredRole = config('capell.roles.super_admin', 'super_admin');
    Role::findOrCreate(is_string($configuredRole) ? $configuredRole : 'super_admin');

    foreach (MediaLibraryPermission::cases() as $permission) {
        Permission::findOrCreate($permission->value);
    }
});

/** @param list<MediaLibraryPermission> $permissions */
function quarantineViewer(array $permissions): User
{
    $user = test()->createUserWithPermission(array_map(static fn (MediaLibraryPermission $permission): string => $permission->value, $permissions));

    return capell_test_instance($user, User::class)->assignRole('super_admin');
}

function quarantinedFile(string $name, bool $stored = true): CuratorMedia
{
    if ($stored) {
        Storage::disk('public')->put('media/' . $name . '.jpg', 'picture');
    }

    $id = DB::table('curator')->insertGetId([
        'disk' => 'public', 'directory' => 'media', 'visibility' => 'public', 'name' => $name,
        'path' => 'media/' . $name . '.jpg', 'size' => 2048, 'type' => 'image/jpeg', 'ext' => 'jpg',
        'created_at' => now()->subYear(), 'updated_at' => now()->subYear(), 'deleted_at' => now()->subDays(4),
    ]);

    return CuratorMedia::withTrashed()->findOrFail($id);
}

it('lists what is in quarantine with the day it is deleted for good, and restores it', function (): void {
    config()->set('capell.media_library.quarantine_retention_days', 10);
    $this->actingAs(quarantineViewer(MediaLibraryPermission::cases()));
    $file = quarantinedFile('harbour');
    $movedAt = capell_test_instance($file->getAttribute('deleted_at'), CarbonInterface::class);
    $other = quarantinedFile('lighthouse');
    $kept = quarantinedFile('kept');
    $kept->restore();

    Livewire::test(MediaHealthPage::class)->assertActionHasUrl('quarantine', QuarantinedMediaPage::getUrl());
    Livewire::test(QuarantinedMediaPage::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$file, $other])
        ->assertCanNotSeeTableRecords([$kept])
        ->assertTableColumnStateSet('deleted_for_good_at', $movedAt->copy()->addDays(10), $file)
        ->callAction(TestAction::make('restore')->table($file))
        ->assertCanNotSeeTableRecords([$file]);

    expect(CuratorMedia::query()->pluck('name')->sort()->values()->all())->toBe(['harbour', 'kept']);
});

it('restores several files at once and leaves one that is no longer in storage', function (): void {
    $this->actingAs(quarantineViewer(MediaLibraryPermission::cases()));
    $files = [quarantinedFile('harbour'), quarantinedFile('lighthouse')];
    $gone = quarantinedFile('gone', stored: false);

    Livewire::test(QuarantinedMediaPage::class)
        ->selectTableRecords([...$files, $gone])
        ->callAction(TestAction::make('restore_selected')->table()->bulk())
        ->assertCanSeeTableRecords([$gone])
        ->assertCanNotSeeTableRecords($files);
});

it('opens for whoever may delete media', function (): void {
    $user = quarantineViewer([MediaLibraryPermission::ViewMediaHealth]);
    $this->actingAs($user);
    $file = quarantinedFile('harbour');

    Livewire::test(MediaHealthPage::class)->assertActionHidden('quarantine');
    Livewire::test(QuarantinedMediaPage::class)->assertForbidden();

    expect(fn () => RestoreQuarantinedMediaAction::run($user, array_filter(CuratorMedia::onlyTrashed()->pluck('id')->all(), is_int(...))))->toThrow(AuthorizationException::class)
        ->and($file->refresh()->trashed())->toBeTrue();
});
