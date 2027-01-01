<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Actions\Usage;

use Capell\Core\Actions\ContentGraph\StoreContentGraphEdgeAction;
use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Models\Media;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\Media\StoredText;
use Capell\MediaLibrary\MediaLibraryServiceProvider;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\ContentGraph\PictureOriginEdges;
use Capell\MediaLibrary\Support\CuratorMediaSiteListConstraint;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Tells Media which of its pictures one stored record shows through a copy. It reads the structured usage index, so
 * that is brought up to date first.
 *
 * @method static void run(string $table, int $id)
 */
final class SyncPictureOriginUsesAction
{
    use AsFake;
    use AsObject;

    /** @var array<string, class-string<Model>> */
    private array $sources = [];

    /** Forgets the records of a table that are gone although no model event said so. */
    public function forgetMissing(string $table): void
    {
        $source = $this->sourceOf($table);

        if ($source === null) {
            return;
        }

        $edges = new ContentGraphEdge()->getTable();
        DB::table($edges)
            ->where('source_type', $source)
            ->where('source_package', MediaLibraryServiceProvider::$packageName)
            ->whereNotExists(static fn ($query) => $query->select(DB::raw('1'))->from($table)->whereColumn($table . '.id', $edges . '.source_id'))
            ->delete();
    }

    public function handle(string $table, int $id): void
    {
        $source = $this->sourceOf($table);

        if ($source === null) {
            return;
        }

        DB::transaction(static function () use ($source, $table, $id): void {
            ContentGraphEdge::query()
                ->where('source_type', $source)
                ->where('source_id', $id)
                ->where('source_package', MediaLibraryServiceProvider::$packageName)
                ->delete();

            foreach (PictureOriginEdges::of($source, $table, $id)->edges as $edge) {
                StoreContentGraphEdgeAction::run($edge);
            }
        });
    }

    /**
     * Finding the model of a table starts every model there is, so it is done once a request, and only when it is needed.
     *
     * @return class-string<Model>|null
     */
    private function sourceOf(string $table): ?string
    {
        if (isset($this->sources[$table])) {
            return $this->sources[$table];
        }

        if (! CuratorMediaSiteListConstraint::knowsOrigins()
            || ! resolve(RuntimeSchemaState::class)->hasTable(new ContentGraphEdge()->getTable())
            || (! $this->copiesExist() && ! $this->usesAreKnown())) {
            return null;
        }

        $model = StoredText::modelFor($table);

        return $model instanceof Model ? $this->sources[$table] = $model::class : null;
    }

    private function copiesExist(): bool
    {
        return DB::table(new CuratorMedia()->getTable())->whereNotNull(CuratorMedia::ORIGIN)->exists();
    }

    /** Some may be left to forget after the last copy is gone. */
    private function usesAreKnown(): bool
    {
        return ContentGraphEdge::query()
            ->where('target_type', Media::class)
            ->where('source_package', MediaLibraryServiceProvider::$packageName)
            ->exists();
    }
}
