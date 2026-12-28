<?php

declare(strict_types=1);

use Awcodes\Curator\Resources\Media\Pages\ListMedia;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Core\Support\TableName;
use Capell\MediaLibrary\Filament\Resources\CuratorMediaResource;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Policies\CuratorMediaPolicy;
use Capell\MediaLibrary\Tests\Fixtures\SiteScopedMediaUser;
use Filament\Actions\Action;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    Cache::flush();
    $this->site = Site::factory()->withTranslations()->createOne();
});

function curatorPicture(string $name): CuratorMedia
{
    $id = DB::table('curator')->insertGetId([
        'disk' => 'public', 'directory' => 'media', 'visibility' => 'public', 'name' => $name,
        'path' => 'media/' . $name . '.jpg', 'width' => 8, 'height' => 8, 'size' => 10, 'type' => 'image/jpeg',
        'ext' => 'jpg', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return CuratorMedia::query()->whereKey($id)->firstOrFail();
}

function curatorPage(Site $site, bool $isLive): Page
{
    return Page::factory()->site($site)->withTranslations()->createOne(['visible_from' => $isLive ? now()->subDay() : PublishSentinel::draftValue()]);
}

it('has a library picture on a live page follow the same review, wherever the page stores it', function (string $use): void {
    [$onLive, $onDraft] = array_map(function (bool $isLive) use ($use): CuratorMedia {
        $page = curatorPage($this->site, $isLive);
        $picture = curatorPicture($isLive ? 'on-live' : 'on-draft');
        $key = $picture->getKey();
        throw_unless(is_int($key), RuntimeException::class, 'Expected an integer key.');
        match ($use) {
            'text' => $page->translations()->firstOrFail()->update(['content' => '<img data-media-id="' . $key . '">']),
            'recorded use' => DB::table(TableName::resolve('content_graph_edges'))->insert([
                'source_type' => $page->getMorphClass(), 'source_id' => $page->getKey(), 'target_type' => CuratorMedia::class, 'target_id' => $key,
                'kind' => 'uses_media', 'strength' => 'weak', 'source_package' => 'test', 'site_id' => $page->site_id, 'created_at' => now(), 'updated_at' => now(),
            ]),
            default => DB::table(TableName::resolve('page_property_values'))->insert([
                'site_id' => $page->site_id, 'page_id' => $page->getKey(), 'property_definition_id' => 1, 'media_id' => $key, 'created_at' => now(), 'updated_at' => now(),
            ]),
        };

        return $picture;
    }, [true, false]);
    $person = new SiteScopedMediaUser([(int) $this->site->getKey()], withoutPermission: 'Publish:Page');
    $person->forceFill(['id' => 71]);
    test()->actingAs($person);
    $policy = new CuratorMediaPolicy;

    expect($policy->update($person, $onLive))->toBeFalse()
        ->and($policy->delete($person, $onLive))->toBeFalse()
        ->and($policy->view($person, $onLive))->toBeTrue()
        ->and($policy->update($person, $onDraft))->toBeTrue()
        ->and(fn (): mixed => $onLive->update(['alt' => 'New words']))->toThrow(AuthorizationException::class)
        ->and(fn (): mixed => $onLive->delete())->toThrow(AuthorizationException::class)
        ->and($onDraft->update(['alt' => 'New words']))->toBeTrue();

    $editor = new SiteScopedMediaUser([(int) $this->site->getKey()]);
    $editor->forceFill(['id' => 72]);
    test()->actingAs($editor);

    expect($policy->update($editor, $onLive))->toBeTrue()
        ->and($onLive->refresh()->update(['alt' => 'New words']))->toBeTrue();
})->with(['text', 'recorded use', 'page property']);

it('says in the library list who can change a picture on a live page', function (): void {
    [$onLive, $onDraft] = array_map(function (bool $isLive): CuratorMedia {
        $picture = curatorPicture($isLive ? 'on-live' : 'on-draft');
        $key = $picture->getKey();
        throw_unless(is_int($key), RuntimeException::class, 'Expected an integer key.');
        curatorPage($this->site, $isLive)->translations()->firstOrFail()->update(['content' => '<img data-media-id="' . $key . '">']);

        return $picture;
    }, [true, false]);
    $person = new SiteScopedMediaUser([(int) $this->site->getKey()], withoutPermission: 'Publish:Page');
    $person->forceFill(['id' => 71]);
    test()->actingAs($person);
    $asked = static function (CuratorMedia $picture): Action {
        $action = CuratorMediaResource::table(Table::make(new ListMedia))->getAction('whoCanChangeIt');
        throw_unless($action instanceof Action, RuntimeException::class, 'Expected the action.');

        return $action->record($picture);
    };

    expect($asked($onLive)->isVisible())->toBeTrue()
        ->and($asked($onLive)->getModalDescription())->toBe(__('capell-admin::media.review_body'))
        ->and($asked($onDraft)->isVisible())->toBeFalse();
});
