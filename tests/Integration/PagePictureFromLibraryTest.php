<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\MediaLibrary\Actions\DashboardReports\BuildOrphanMediaQueryAction;
use Capell\MediaLibrary\Actions\Usage\RebuildStructuredMediaUsageAction;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\UsageResolvers\StructuredColumnUsageResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/** The picture visitors get for the page, read again from the database. */
function pictureOfPage(Page $page): ?CuratorMedia
{
    $image = Page::query()->with('image')->whereKey($page->id)->firstOrFail()->getRelation('image');

    return $image instanceof CuratorMedia ? $image : null;
}

/** @param array<string, mixed> $values */
function libraryPhoto(array $values = []): CuratorMedia
{
    return CuratorMedia::query()->create([
        'disk' => 'public', 'directory' => 'media', 'visibility' => 'public', 'name' => 'lighthouse', 'path' => 'media/lighthouse.jpg',
        'width' => 1600, 'height' => 900, 'size' => 12345, 'type' => 'image/jpeg', 'ext' => 'jpg', 'alt' => 'The lighthouse at dusk', ...$values,
    ]);
}

beforeEach(function (): void {
    config()->set('filesystems.disks.public.visibility', 'public');
});

it('is the picture of the page that names it, with its text and focal point', function (): void {
    $photo = libraryPhoto();
    $photo->setFocalPoint(25, 40)->save();
    $page = Page::factory()->createOne(['meta' => ['image_source' => ['type' => 'media'], 'image_id' => $photo->id]]);

    $image = pictureOfPage($page);
    throw_unless($image instanceof CuratorMedia, RuntimeException::class, 'The page has no library picture.');

    expect($image->getCustomProperty('alt'))->toBe('The lighthouse at dusk')
        // The square sizes are cut around the point the editor chose.
        ->and($image->getUrl('medium'))->toContain('crop-25-40')
        ->and($image->getUrl('thumbnail'))->toContain('crop-25-40');
});

it('gives a share card a whole address', function (): void {
    expect(libraryPhoto()->getAvailableFullUrl(['large']))->toStartWith('http');
});

it('is gone from the page while it is set aside in the library, and back when it is restored', function (): void {
    $photo = libraryPhoto();
    $page = Page::factory()->createOne(['meta' => ['image_id' => $photo->id]]);

    $photo->delete();
    expect(pictureOfPage($page))->toBeNull();

    $photo->restore();
    expect(pictureOfPage($page))->not->toBeNull();
});

it('can be renamed and removed when it has a focal point', function (): void {
    Storage::fake('public');
    Storage::disk('public')->put('media/lighthouse.jpg', 'picture');
    $photo = libraryPhoto();
    $photo->setFocalPoint(25, 40)->save();
    $page = Page::factory()->createOne(['meta' => ['image_id' => $photo->id]]);

    CuratorMedia::query()->findOrFail($photo->id)->update(['name' => 'harbour-light']);
    $renamed = pictureOfPage($page);
    throw_unless($renamed instanceof CuratorMedia, RuntimeException::class, 'The page has no library picture.');
    Storage::disk('public')->assertExists($renamed->path);
    expect($renamed->name)->toBe('harbour-light')
        ->and($renamed->getFocalPoint())->toBe(['x' => 25, 'y' => 40]);

    $renamed->delete();
    expect(pictureOfPage($page))->toBeNull();

    $renamed->restore();
    expect(pictureOfPage($page)?->getFocalPoint())->toBe(['x' => 25, 'y' => 40]);
});

it('is never shown to visitors when it is private', function (): void {
    $page = Page::factory()->createOne(['meta' => ['image_id' => libraryPhoto(['visibility' => 'private'])->id]]);

    expect(pictureOfPage($page))->toBeNull();
});

it('counts as used by a page of another kind, such as an article, so it is not offered for deletion', function (): void {
    // A package's own kind of page has its own table.
    $article = new class extends Page
    {
        protected $table = 'library_test_articles';
    };
    Schema::create('library_test_articles', static function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('site_id');
        $table->json('meta')->nullable();
    });
    CapellCore::registerModels([$article::class]);
    $used = libraryPhoto();
    $unused = libraryPhoto(['name' => 'harbour', 'path' => 'media/harbour.jpg']);
    DB::table('library_test_articles')->insert(['site_id' => 7, 'meta' => json_encode(['image_id' => $used->id], JSON_THROW_ON_ERROR)]);

    $resolver = resolve(StructuredColumnUsageResolver::class);

    expect($resolver->referencedMediaIds(collect([$used, $unused])))->toBe([$used->id])
        ->and($resolver->siteUsage($used)['siteIds'])->toBe([7]);

    RebuildStructuredMediaUsageAction::run();
    expect(BuildOrphanMediaQueryAction::run(useCache: false)->pluck('id')->all())->toBe([$unused->id]);
});
