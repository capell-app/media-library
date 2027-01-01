<?php

declare(strict_types=1);

use Capell\Admin\Actions\ReplicateLayoutAction;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Site;
use Capell\Core\Support\TableName;
use Capell\MediaLibrary\Actions\Usage\SyncStructuredMediaUsageAction;
use Capell\MediaLibrary\Filament\Resources\CuratorMediaResource;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\CuratorMediaSiteAccess;
use Capell\MediaLibrary\Support\MediaUsageReferenceChecker;
use Capell\MediaLibrary\Tests\Fixtures\SiteScopedMediaUser;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Cache::flush();
    Relation::morphMap(['structured-usage-user' => SiteScopedMediaUser::class]);
});

function structuredUsageMedia(string $name): CuratorMedia
{
    $id = DB::table('curator')->insertGetId([
        'disk' => 'public', 'directory' => 'media', 'visibility' => 'public', 'name' => $name,
        'path' => 'media/' . $name . '.jpg', 'width' => 8, 'height' => 8, 'size' => 10, 'type' => 'image/jpeg',
        'ext' => 'jpg', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return CuratorMedia::query()->findOrFail($id);
}

function structuredUsageNumber(CuratorMedia $media): string
{
    $number = $media->getKey();
    assert(is_int($number));

    return (string) $number;
}

/** @return list<string> */
function structuredUsageListedNames(): array
{
    return array_values(array_map(strval(...), array_filter(
        CuratorMediaResource::getEloquentQuery()->orderBy('name')->pluck('name')->all(),
        is_string(...),
    )));
}

it("hides media referenced only from another site's layout JSON from the picker list", function (): void {
    $siteA = Site::factory()->create();
    $siteB = Site::factory()->create();
    $byId = structuredUsageMedia('layout-hero');
    $byPath = structuredUsageMedia('layout-banner');
    structuredUsageMedia('unused');
    $layout = Layout::factory()->site($siteB)->create();
    $layout->forceFill(['containers' => [['widgets' => [['data' => ['image' => $byId->getKey(), 'background' => '/storage/media/layout-banner.jpg']]]]]])->save();

    $this->actingAs(new SiteScopedMediaUser([$siteA->getKey()]));
    expect(structuredUsageListedNames())->toBe(['unused']);

    $this->actingAs(new SiteScopedMediaUser([$siteB->getKey()]));
    expect(structuredUsageListedNames())->toBe(['layout-banner', 'layout-hero', 'unused']);

    Auth::forgetUser();
    $layout->forceFill(['containers' => []])->save();
    $this->actingAs(new SiteScopedMediaUser([$siteA->getKey()]));
    expect(structuredUsageListedNames())->toBe(['layout-banner', 'layout-hero', 'unused'])
        ->and($byPath->exists)->toBeTrue();
});

it('indexes block content written without model events when the index is rebuilt', function (): void {
    $siteA = Site::factory()->create();
    $siteB = Site::factory()->create();
    $media = structuredUsageMedia('block-logo');
    $page = Page::factory()->site($siteB)->create();
    $translationId = DB::table(TableName::resolve('translations'))->insertGetId([
        'language_id' => $siteB->language_id, 'translatable_type' => $page->getMorphClass(), 'translatable_id' => $page->getKey(),
        'title' => 'Blocks', 'content' => json_encode([['type' => 'logos', 'data' => ['logo' => ['id' => $media->getKey()]]]], JSON_THROW_ON_ERROR),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->actingAs(new SiteScopedMediaUser([$siteA->getKey()]));

    expect(structuredUsageListedNames())->toBe(['block-logo']);

    $this->artisan('capell:media-rebuild-structured-usage')->assertSuccessful();

    expect(structuredUsageListedNames())->toBe([])
        ->and(DB::table(SyncStructuredMediaUsageAction::table())->where('source_id', $translationId)->value('site_id'))->toBe($siteB->getKey());

    DB::table(TableName::resolve('translations'))->where('id', $translationId)->delete();
    $this->artisan('capell:media-rebuild-structured-usage')->assertSuccessful();

    expect(structuredUsageListedNames())->toBe(['block-logo']);
});

/** @return array{SiteScopedMediaUser, Page, CuratorMedia} a person of one site, a page there, and a file that another site uses */
function structuredUsageOfAnotherSite(): array
{
    $site = Site::factory()->create();
    $media = structuredUsageMedia('team');
    Page::factory()->withTranslations()->create()->translations()->firstOrFail()->update(['content' => '<img data-id="' . structuredUsageNumber($media) . '">']);

    return [new SiteScopedMediaUser([$site->getKey()]), Page::factory()->site($site)->withTranslations()->create(), $media];
}

it('counts a file as used by a site when it was chosen there, and not when its number stands in the text', function (string $text): void {
    [$person, $page, $media] = structuredUsageOfAnotherSite();
    $page->translations()->firstOrFail()->update(['content' => str_replace('#', structuredUsageNumber($media), $text)]);
    $this->actingAs($person);

    expect(structuredUsageListedNames())->toBe([])
        ->and(resolve(CuratorMediaSiteAccess::class)->allows($person, $media))->toBeFalse();
})->with([
    'a sentence' => ['<p>Part data-id=# is in stock</p>'],
    'words of a block' => ['[{"type":"content","data":{"content":"<p>Part data-id=# is in stock</p>"}}]'],
    'a mentioned person' => ['<p><span data-type="mention" data-id="#">Ada</span></p>'],
    'a size beside a picture' => ['[{"type":"hero","data":{"image_width":#}}]'],
]);

it('puts a draft live with the file that somebody else chose for it', function (): void {
    [$person, $page, $media] = structuredUsageOfAnotherSite();
    $content = '<p><img data-id="' . structuredUsageNumber($media) . '"></p>';
    $draft = new PageDraft;
    $draft->forceFill([
        'site_id' => $page->site_id, 'record_type' => $page->getMorphClass(), 'record_id' => $page->getKey(),
        'revision' => (string) str()->uuid(), 'parts' => ['form' => ['content' => $content]], 'saved_at' => now(),
    ]);

    // Asked of the person who chooses the file, when the draft is saved.
    $this->actingAs($person);
    expect(fn () => $draft->save())->toThrow(ValidationException::class);

    $this->actingAs(new SiteScopedMediaUser(global: true));
    $draft->save();

    $this->actingAs($person);
    $page->translations()->firstOrFail()->update(['content' => $content]);

    expect($page->translations()->firstOrFail()->content)->toBe($content);
});

it('lets somebody copy a layout of all sites with the files it names, and choose no other', function (): void {
    // Bug caught: "own layout for this page" was refused with "A chosen file is not in your library", though nobody chose one.
    [$person, , $media] = structuredUsageOfAnotherSite();
    $other = structuredUsageMedia('boat');
    Page::factory()->withTranslations()->create()->translations()->firstOrFail()->update(['content' => '<img data-id="' . structuredUsageNumber($other) . '">']);
    $layout = Layout::factory()->create(['site_id' => null]);
    $layout->forceFill(['containers' => [['widgets' => [['data' => ['image' => $media->getKey()]]]]]])->save();
    $this->actingAs($person);

    $copy = ReplicateLayoutAction::run($layout);

    expect(json_encode($copy->fresh()?->containers, JSON_THROW_ON_ERROR))->toContain('"image":' . structuredUsageNumber($media))
        ->and(fn () => ReplicateLayoutAction::run($layout, ['name' => 'Boats', 'key' => 'boats', 'containers' => [['widgets' => [['data' => ['image' => $other->getKey()]]]]]]))->toThrow(ValidationException::class);
});

it('keeps a draft that repeats the files that are live, and asks about a file chosen in it', function (Closure $parts, bool $kept): void {
    // Bug caught: a change to a shared layout was refused with "A chosen file is not in your library", though nobody chose one.
    [$person, $page, $live] = structuredUsageOfAnotherSite();
    $other = structuredUsageMedia('boat');
    Page::factory()->withTranslations()->create()->translations()->firstOrFail()->update(['content' => '<img data-id="' . structuredUsageNumber($other) . '">']);
    $areas = static fn (CuratorMedia $media): string => json_encode([['widgets' => [['data' => ['image' => $media->getKey()]]]]], JSON_THROW_ON_ERROR);
    $layout = Layout::factory()->create(['site_id' => null]);
    $layout->forceFill(['containers' => json_decode($areas($live), true)])->save();
    $page->forceFill(['layout_id' => $layout->id])->save();
    $draft = new PageDraft;
    $draft->forceFill([
        'site_id' => $page->site_id, 'record_type' => $page->getMorphClass(), 'record_id' => $page->getKey(), 'revision' => (string) str()->uuid(), 'saved_at' => now(),
        'parts' => ['editor' => [Layout::class => [1 => $parts($areas($live), $areas($other))]]],
    ]);
    $this->actingAs($person);

    $kept
        ? expect($draft->save())->toBeTrue()
        : expect(fn () => $draft->save())->toThrow(ValidationException::class);
})->with([
    'a changed layout' => [fn (string $live, string $other): array => ['was' => ['containers' => $live], 'now' => ['containers' => $live]], true],
    'an own copy of the layout of the page' => [fn (string $live, string $other): array => ['was' => null, 'now' => ['containers' => $live]], true],
    'a file chosen in a changed layout' => [fn (string $live, string $other): array => ['was' => ['containers' => $live], 'now' => ['containers' => $other]], false],
    'a file chosen in an own copy' => [fn (string $live, string $other): array => ['was' => null, 'now' => ['containers' => $other]], false],
]);

it('counts a file that a waiting draft of the visual editor names in the settings of a widget', function (): void {
    // Bug caught: the draft keeps those settings as text, so the file was listed as unused and could be deleted.
    $media = structuredUsageMedia('draft-hero');
    $page = Page::factory()->create();
    $draft = new PageDraft;
    $draft->forceFill([
        'site_id' => $page->site_id, 'record_type' => $page->getMorphClass(), 'record_id' => $page->getKey(), 'revision' => (string) str()->uuid(), 'saved_at' => now(),
        'parts' => ['editor' => ['rows' => [['meta' => json_encode(['image' => ['id' => $media->getKey()]], JSON_THROW_ON_ERROR)]]]],
    ])->save();

    expect(resolve(MediaUsageReferenceChecker::class)->referencedMediaIds(collect([$media])))->toBe([$media->getKey()]);
});

it('saves a chosen file for whoever may use it', function (string $content): void {
    [$person, $page, $media] = structuredUsageOfAnotherSite();
    $translation = $page->translations()->firstOrFail();
    $before = $translation->content;
    $chosen = str_replace('#', structuredUsageNumber($media), $content);
    $this->actingAs($person);

    expect(fn () => $translation->update(['content' => $chosen]))->toThrow(ValidationException::class)
        ->and($translation->refresh()->content)->toBe($before)
        ->and(resolve(CuratorMediaSiteAccess::class)->allows($person, $media))->toBeFalse();

    $free = structuredUsageMedia('free');
    $translation->update(['content' => str_replace('#', structuredUsageNumber($free), $content)]);
    expect($translation->refresh()->content)->toContain(structuredUsageNumber($free));

    $this->actingAs(new SiteScopedMediaUser(global: true));
    $translation->update(['content' => $chosen]);
    $this->actingAs($person);

    expect(structuredUsageListedNames())->toContain('team');
    $translation->update(['title' => 'Our team', 'content' => $chosen . ' ']);
    expect($translation->refresh()->title)->toBe('Our team');
})->with([
    'in text' => ['<p><img data-id="#"></p>'],
    'in a block' => ['[{"type":"hero","data":{"image":{"id":#}}}]'],
]);
