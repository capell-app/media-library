<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Listeners;

use Capell\Core\Models\PageDraft;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\CuratorMediaSiteAccess;
use Capell\MediaLibrary\Support\NewMediaWithinReach;
use Capell\MediaLibrary\Support\UsageResolvers\StructuredColumnUsageResolver;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use WeakMap;

/**
 * Text, blocks and settings name library files by number, and a site that names a file is a user of it. So a file that is
 * new to a record is saved only by somebody who may use it. Files the record already names stay, whoever saves it.
 */
final class AskWhoMayUseAChosenFile
{
    /** @var WeakMap<Model, Model> each new copy and the stored record it was made from */
    private WeakMap $copies;

    public function __construct(private readonly StructuredColumnUsageResolver $resolver)
    {
        $this->copies = new WeakMap;
    }

    /**
     * Whoever copies a layout chooses none of its files, so what the stored original names counts as held.
     *
     * @param  array<int, mixed>  $payload
     */
    public function remember(array $payload): void
    {
        [$copy, $original] = [$payload[0] ?? null, $payload[1] ?? null];

        if ($copy instanceof Model && $original instanceof Model && $original->exists) {
            $this->copies[$copy] = $original;
        }
    }

    /** @param  array<int, mixed>  $payload */
    public function handle(array $payload): void
    {
        $model = $payload[0] ?? null;
        $actor = auth()->user();

        if (! $model instanceof Model || ! $actor instanceof Authenticatable) {
            return;
        }

        $new = $this->newFiles($model);

        // Asked before the row is written, so the answer never rests on the file being added.
        if ($new === [] || SiteAccess::forActor($actor)->allowedSiteIds() === null) {
            return;
        }

        $refused = NewMediaWithinReach::refused($new);

        // A colleague of two sites can have put a copy from the other one here. Duplicating that page chooses nothing.
        if ($refused === [] || CuratorMedia::query()->whereKey($refused)->get()
            ->every(static fn (CuratorMedia $file): bool => resolve(CuratorMediaSiteAccess::class)->isShownOnOwnSite($actor, $file))) {
            return;
        }

        $message = (string) __('capell-media-library::package.validation.not_in_your_library');

        // The form has no field of this name to show the message at.
        if (Filament::getCurrentPanel() !== null) {
            Notification::make()->title($message)->danger()->send();
        }

        throw ValidationException::withMessages(['media' => $message]);
    }

    /** @return list<int> the files that the record names now and did not name before */
    private function newFiles(Model $model): array
    {
        $new = [];

        foreach ($this->resolver->referenceColumns() as [$table, $column]) {
            if ($table !== $model->getTable() || ! $model->isDirty($column)) {
                continue;
            }

            $now = $model->getAttributes()[$column] ?? null;
            $before = ($model->exists ? $model : $this->copies[$model] ?? $model)->getRawOriginal($column);

            $chosen = is_string($now) ? $this->resolver->mediaIdsIn($now) : [];

            foreach ([$before, ...($chosen !== [] && $model instanceof PageDraft ? $this->liveTexts($model) : [])] as $text) {
                $chosen = is_string($text) && $chosen !== [] ? array_diff($chosen, $this->resolver->mediaIdsIn($text)) : $chosen;
            }

            $new = [...$new, ...$chosen];
        }

        // A file in quarantine is in nobody's list, and a copy of a page may still name it.
        $known = $new === [] ? collect() : CuratorMedia::query()->whereKey($new)->pluck('id');

        return array_values(array_filter($new, static fn (int $id): bool => $known->contains($id)));
    }

    /**
     * What is live where a draft changes it: a draft repeats those texts, and nobody chose their files for it.
     *
     * @return list<mixed>
     */
    private function liveTexts(PageDraft $draft): array
    {
        $texts = [];

        // The visual editor keeps each row it changes as what was live and what is now in the draft.
        foreach ($this->changesIn($draft->parts) as $was) {
            $texts[] = json_encode($was, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        $class = Relation::getMorphedModel($draft->record_type) ?? $draft->record_type;
        $record = is_a($class, Model::class, true) ? $class::query()->find($draft->record_id) : null;

        if (! $record instanceof Model) {
            return $texts;
        }

        $rows = [
            $record->getTable() => ['id' => $record->getKey()],
            TableName::resolve('layouts') => ['id' => $record->getAttribute('layout_id')],
            TableName::resolve('translations') => ['translatable_type' => $record->getMorphClass(), 'translatable_id' => $record->getKey()],
        ];

        foreach ($this->resolver->referenceColumns() as [$table, $column]) {
            if (isset($rows[$table])) {
                $texts = [...$texts, ...array_values(DB::table($table)->where($rows[$table])->pluck($column)->all())];
            }
        }

        return $texts;
    }

    /**
     * @param  array<array-key, mixed>  $parts
     * @return list<array<array-key, mixed>>
     */
    private function changesIn(array $parts): array
    {
        $live = [];

        foreach ($parts as $part) {
            if (! is_array($part)) {
                continue;
            }

            if (count($part) === 2 && array_key_exists('was', $part) && array_key_exists('now', $part)) {
                $live = is_array($part['was']) ? [...$live, $part['was']] : $live;
            } else {
                $live = [...$live, ...$this->changesIn($part)];
            }
        }

        return $live;
    }
}
