<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Support;

use Capell\Admin\Actions\Publishing\NamePagePublishersAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Support\Media\StoredText;
use Capell\Core\Support\Publishing\MediaReviewGuard;
use Capell\Core\Support\TableName;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\UsageResolvers\OwnerForeignKeyUsageResolver;
use Capell\MediaLibrary\Support\UsageResolvers\StructuredColumnUsageResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

/**
 * Pictures on live pages follow the same review as the page. Curator keeps no owner on a file, so what shows it is
 * read from the same places as its sites: content graph edges, owner columns and stored JSON and text.
 */
final class CuratorMediaReview
{
    /** @var array<string, bool> answers for one request, because a list asks for every row and every button */
    private array $answers = [];

    public function __construct(
        private readonly CuratorMediaSiteAccess $siteAccess,
        private readonly OwnerForeignKeyUsageResolver $owners,
        private readonly StructuredColumnUsageResolver $stored,
    ) {}

    public static function required(?Authenticatable $actor, CuratorMedia $media): bool
    {
        return resolve(self::class)->answer($actor, $media);
    }

    /**
     * Asked for every write, and never answered from memory.
     *
     * @throws AuthorizationException
     */
    public static function refuseUnreviewedChange(CuratorMedia $media): void
    {
        $actor = auth()->user();

        if ($actor instanceof Authenticatable && resolve(self::class)->ask($actor, $media)) {
            throw new AuthorizationException((string) __('capell::message.media_change_needs_review'));
        }
    }

    /** One sentence saying who can change a file visitors see, or null when its review does not stand in the way. */
    public static function notice(?Authenticatable $actor, CuratorMedia $media): ?string
    {
        if (! self::required($actor, $media)) {
            return null;
        }

        $record = MediaReviewGuard::firstNeedingReview($actor, resolve(self::class)->holders($media));
        $page = $record instanceof Pageable || ! $record instanceof Model ? $record : MediaReviewGuard::pageOnItsSite($record);
        $people = $page instanceof Model ? NamePagePublishersAction::run($page) : null;

        return $people === null
            ? (string) __('capell-admin::media.review_body')
            : (string) __('capell-admin::media.review_ask', ['people' => $people]);
    }

    public function answer(?Authenticatable $actor, CuratorMedia $media): bool
    {
        $person = $actor?->getAuthIdentifier();
        $key = $media->getKey();

        if ((! is_int($person) && ! is_string($person)) || (! is_int($key) && ! is_string($key))) {
            return $this->ask($actor, $media);
        }

        return $this->answers[$person . ':' . $key] ??= $this->ask($actor, $media);
    }

    private function ask(?Authenticatable $actor, CuratorMedia $media): bool
    {
        return MediaReviewGuard::firstNeedingReview($actor, $this->holders($media)) instanceof Model;
    }

    /** @return iterable<Model> */
    private function holders(CuratorMedia $media): iterable
    {
        $key = $media->getKey();

        if (! is_numeric($key)) {
            return;
        }

        foreach (DB::table(TableName::resolve('content_graph_edges'))
            ->whereIn('target_type', $this->siteAccess->curatorTargetTypes())
            ->where('target_id', (int) $key)
            ->distinct()
            ->get(['source_type', 'source_id']) as $edge) {
            ['source_type' => $type, 'source_id' => $id] = get_object_vars($edge);
            $class = is_string($type) ? (Relation::getMorphedModel($type) ?? $type) : null;

            if ($class !== null && is_a($class, Model::class, true)) {
                yield from $this->find(new $class, [$id]);
            }
        }

        foreach ($this->owners->ownerForeignKeys(null) as $owner) {
            $model = StoredText::modelFor($owner->table);

            if ($model instanceof Model) {
                yield from $this->find($model, DB::table($owner->table)->where($owner->column, (int) $key)->pluck($model->getKeyName())->all());
            }
        }

        foreach ($this->stored->rowsUsing($media) as $table => $ids) {
            $model = StoredText::modelFor($table);

            if ($model instanceof Model) {
                yield from $this->find($model, $ids);
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return iterable<Model>
     */
    private function find(Model $model, array $ids): iterable
    {
        return $ids === [] ? [] : $model->newQueryWithoutScopes()->whereKey($ids)->get();
    }
}
