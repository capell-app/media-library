<?php

declare(strict_types=1);

use Awcodes\Curator\Facades\Curator;
use Capell\Core\Models\Page;
use Capell\Core\Support\TableName;
use Capell\Frontend\Contracts\FrontendOutputCacheInvalidator;
use Capell\MediaLibrary\Actions\PurgeQuarantinedMediaAction;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\MediaUsageReferenceChecker;
use Filament\Actions\DeleteAction;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

function removablePicture(string $name = 'lighthouse'): CuratorMedia
{
    Storage::disk('public')->put('media/' . $name . '.jpg', 'bytes');

    return CuratorMedia::query()->create([
        'disk' => 'public', 'directory' => 'media', 'visibility' => 'public', 'name' => $name, 'path' => 'media/' . $name . '.jpg',
        'width' => 16, 'height' => 9, 'size' => 5, 'type' => 'image/jpeg', 'ext' => 'jpg',
    ]);
}

it('keeps the file of a removed picture until the picture is gone for good', function (): void {
    $picture = removablePicture();

    $picture->delete();
    Storage::disk('public')->assertExists('media/lighthouse.jpg');

    $picture->restore();
    Storage::disk('public')->assertExists('media/lighthouse.jpg');

    $picture->forceDelete();
    Storage::disk('public')->assertMissing('media/lighthouse.jpg');
});

it('says before the removal that a picture is in use, and only then', function (): void {
    $used = removablePicture('used');
    $unused = removablePicture('unused');
    Page::factory()->createOne(['meta' => ['image_id' => $used->id]]);
    // Every button that removes library files goes through here: in the list, on the file's page and in the picker.
    $question = static fn (CuratorMedia $picture): string => e(Curator::configureDeleteAction(DeleteAction::make())->record($picture)->getModalDescription());

    $inUse = e(trans_choice('capell-media-library::package.remove_used', 1));
    // Somebody who removes a file that nobody may see any more has to know that its address still works.
    $address = e(trans_choice('capell-media-library::package.remove_address', 30, ['count' => 30]));

    expect($question($used))->toContain($inUse)->toContain($address)
        ->and($question($unused))->toContain($address)->not->toContain($inUse);
});

it('counts a picture that a widget or a section shows as in use', function (string $table): void {
    $name = TableName::resolve($table);

    if (! Schema::hasTable($name)) {
        Schema::create($name, static function (Blueprint $columns): void {
            $columns->id();
            $columns->json('meta')->nullable();
        });
    }

    $image = removablePicture('image');
    $background = removablePicture('background');
    $unused = removablePicture('unused');
    // A site with a config file of its own from before these pictures were shown.
    config()->set('capell.media_library.structured_reference_columns', [['table' => 'pages', 'column' => 'meta']]);
    DB::table($name)->insert(['meta' => json_encode(['image_id' => $image->id, 'background_image_id' => $background->id])]);

    expect(resolve(MediaUsageReferenceChecker::class)->referencedMediaIds(collect([$image, $background, $unused])))
        ->toEqualCanonicalizing([$image->id, $background->id]);
})->with(['widgets', 'sections']);

it('never brings a picture back to a page after somebody removed it, and deletes its file in the end', function (): void {
    $picture = removablePicture('gone');
    $page = Page::factory()->createOne(['meta' => ['image_id' => $picture->id]]);
    $picture->delete();

    $this->travel(31)->days();
    PurgeQuarantinedMediaAction::run();

    expect(Page::query()->whereKey($page->id)->sole()->image)->toBeNull();
    Storage::disk('public')->assertMissing('media/gone.jpg');
});

it('brings a picture back that was not in use when it was removed and is used by the time it would go', function (): void {
    $picture = removablePicture('wanted');
    $picture->delete();
    Page::factory()->createOne(['meta' => ['image_id' => $picture->id]]);

    $this->travel(31)->days();
    PurgeQuarantinedMediaAction::run();

    expect(CuratorMedia::query()->find($picture->id))->not->toBeNull();
    Storage::disk('public')->assertExists('media/wanted.jpg');
});

it('does not show a broken picture for one that was removed while its file still went at once', function (): void {
    $picture = removablePicture('before-the-update');
    $page = Page::factory()->createOne(['meta' => ['image_id' => $picture->id]]);
    // As the release before this one left it: no file, and no word of the picture being in use.
    CuratorMedia::query()->whereKey($picture->id)->toBase()->update(['deleted_at' => now()->subDays(31)]);
    Storage::disk('public')->delete('media/before-the-update.jpg');

    PurgeQuarantinedMediaAction::run();

    expect(Page::query()->whereKey($page->id)->sole()->image)->toBeNull();
});

it('shows a picture that comes back on the stored pages that were made without it', function (Closure $away, Closure $back, bool $used): void {
    // Bug caught: a page stored while the picture was away stayed without it after the picture was restored.
    $stored = new class implements FrontendOutputCacheInvalidator
    {
        public bool $outdated = false;

        public function invalidateAll(): void
        {
            $this->outdated = true;
        }
    };
    app()->instance(FrontendOutputCacheInvalidator::class, $stored);

    $picture = removablePicture();

    if ($used) {
        Page::factory()->create(['meta' => ['image_id' => $picture->id]]);
    }

    $away($picture);
    $stored->outdated = false;
    $back($picture);

    expect(CuratorMedia::query()->find($picture->id)?->visibility)->toBe('public')
        ->and($stored->outdated)->toBe($used);
})->with([
    'restored' => [static fn (CuratorMedia $picture): ?bool => $picture->delete(), static fn (CuratorMedia $picture) => $picture->restore(), true],
    'public again' => [static fn (CuratorMedia $picture) => $picture->update(['visibility' => 'private']), static fn (CuratorMedia $picture) => $picture->update(['visibility' => 'public']), true],
    'brought back by the clean-up' => [
        static fn (CuratorMedia $picture) => CuratorMedia::query()->whereKey($picture->id)->toBase()->update(['deleted_at' => now()->subYear()]),
        static fn (): mixed => PurgeQuarantinedMediaAction::run(),
        true,
    ],
    'restored, and nothing uses it' => [static fn (CuratorMedia $picture): ?bool => $picture->delete(), static fn (CuratorMedia $picture) => $picture->restore(), false],
]);
