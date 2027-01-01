<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Actions;

use Capell\MediaLibrary\Data\MigrateSpatieMediaInput;
use Capell\MediaLibrary\Data\MigrateSpatieMediaResult;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\MediaLibrary\MediaCollections\Models\Media as SpatieMedia;
use stdClass;
use Throwable;

/**
 * Migrates existing Spatie MediaLibrary rows into the Curator single-FK model.
 *
 * For each Spatie `media` row it:
 *   1. Derives the target FK column name from the collection name.
 *   2. Resolves the owner's table name via the model class.
 *   3. Skips rows whose target column does not exist on the owner table.
 *   4. Resolves the Spatie disk-relative path using MediaLibrary path generation.
 *   5. Idempotently creates (or reuses) a `curator` row.
 *   6. Updates the owner FK only when currently null.
 *
 * Pass `dryRun=true` to perform all checks and counts without writing.
 *
 * @method static MigrateSpatieMediaResult run(MigrateSpatieMediaInput $input)
 */
final class MigrateSpatieMediaToCuratorAction
{
    use AsFake;
    use AsObject;

    public function handle(MigrateSpatieMediaInput $input): MigrateSpatieMediaResult
    {
        $processed = 0;
        $created = 0;
        $skipped = 0;
        $ownersUpdated = 0;
        $warnings = [];

        if (! Schema::hasTable('media')) {
            return new MigrateSpatieMediaResult(
                processed: 0,
                created: 0,
                skipped: 0,
                ownersUpdated: 0,
                warnings: ['Spatie media table "media" does not exist — nothing to migrate.'],
            );
        }

        if (! Schema::hasTable('curator')) {
            return new MigrateSpatieMediaResult(
                processed: 0,
                created: 0,
                skipped: 0,
                ownersUpdated: 0,
                warnings: ['Curator table "curator" does not exist — install the Curator media backend before migrating.'],
            );
        }

        $query = DB::table('media');

        if ($input->collections !== []) {
            $query->whereIn('collection_name', $input->collections);
        }

        if ($input->ownerType !== null) {
            // Stored under the short name of the model, such as "page", or under its class where it has none.
            $query->whereIn('model_type', is_a($input->ownerType, Model::class, true)
                ? array_unique([$input->ownerType, Relation::getMorphAlias($input->ownerType)])
                : [$input->ownerType]);
        }

        $query->orderBy('id')->chunkById($input->chunkSize, function (iterable $rows) use (
            $input,
            &$processed,
            &$created,
            &$skipped,
            &$ownersUpdated,
            &$warnings,
        ): void {
            foreach ($rows as $spatieRow) {
                $processed++;
                $spatieMediaRow = $this->spatieMediaRow($spatieRow);

                if ($spatieMediaRow === null) {
                    $skipped++;
                    $warnings[] = 'Encountered malformed media row during migration.';

                    continue;
                }

                try {
                    $this->processRow(
                        $spatieMediaRow,
                        $input,
                        $created,
                        $skipped,
                        $ownersUpdated,
                        $warnings,
                    );
                } catch (Throwable $throwable) {
                    $warnings[] = sprintf(
                        'Row id=%d: unexpected error — %s',
                        $spatieMediaRow['id'],
                        $throwable->getMessage(),
                    );
                }
            }
        });

        return new MigrateSpatieMediaResult(
            processed: $processed,
            created: $created,
            skipped: $skipped,
            ownersUpdated: $ownersUpdated,
            warnings: $warnings,
        );
    }

    /**
     * @return array{
     *     id: int,
     *     collection_name: string,
     *     disk: string,
     *     file_name: string,
     *     model_id: int,
     *     model_type: string,
     *     name: string,
     *     size: int,
     *     mime_type?: string|null,
     *     uuid?: string|null,
     *     conversions_disk?: string|null,
     *     order_column?: int|null,
     *     custom_properties?: string|null,
     *     manipulations?: string|null,
     *     generated_conversions?: string|null,
     *     responsive_images?: string|null
     * }|null
     */
    private function spatieMediaRow(mixed $row): ?array
    {
        if (
            ! $row instanceof stdClass
            || ! is_int($row->id ?? null)
            || ! is_string($row->collection_name ?? null)
            || ! is_string($row->disk ?? null)
            || ! is_string($row->file_name ?? null)
            || ! is_int($row->model_id ?? null)
            || ! is_string($row->model_type ?? null)
            || ! is_string($row->name ?? null)
            || ! is_int($row->size ?? null)
        ) {
            return null;
        }

        return [
            'id' => $row->id,
            'collection_name' => $row->collection_name,
            'disk' => $row->disk,
            'file_name' => $row->file_name,
            'model_id' => $row->model_id,
            'model_type' => $row->model_type,
            'name' => $row->name,
            'size' => $row->size,
            'mime_type' => is_string($row->mime_type ?? null) ? $row->mime_type : null,
            'uuid' => is_string($row->uuid ?? null) ? $row->uuid : null,
            'conversions_disk' => is_string($row->conversions_disk ?? null) ? $row->conversions_disk : null,
            'order_column' => is_int($row->order_column ?? null) ? $row->order_column : null,
            'custom_properties' => is_string($row->custom_properties ?? null) ? $row->custom_properties : null,
            'manipulations' => is_string($row->manipulations ?? null) ? $row->manipulations : null,
            'generated_conversions' => is_string($row->generated_conversions ?? null) ? $row->generated_conversions : null,
            'responsive_images' => is_string($row->responsive_images ?? null) ? $row->responsive_images : null,
        ];
    }

    /**
     * @param  array{
     *     id: int,
     *     collection_name: string,
     *     disk: string,
     *     file_name: string,
     *     model_id: int,
     *     model_type: string,
     *     name: string,
     *     size: int,
     *     mime_type?: string|null,
     *     uuid?: string|null,
     *     conversions_disk?: string|null,
     *     order_column?: int|null,
     *     custom_properties?: string|null,
     *     manipulations?: string|null,
     *     generated_conversions?: string|null,
     *     responsive_images?: string|null
     * }  $spatieRow
     * @param  array<int, string>  $warnings
     */
    private function processRow(
        array $spatieRow,
        MigrateSpatieMediaInput $input,
        int &$created,
        int &$skipped,
        int &$ownersUpdated,
        array &$warnings,
    ): void {
        $column = Str::snake($spatieRow['collection_name']) . '_id';

        // Resolve owner table; skip with warning if class is missing.
        $ownerTable = $this->resolveOwnerTable($spatieRow['model_type'], $spatieRow['id'], $warnings);
        if ($ownerTable === null) {
            return;
        }

        // Skip if the FK column does not exist on the owner table.
        if (! Schema::hasColumn($ownerTable, $column)) {
            $warnings[] = sprintf(
                'Row id=%d: column "%s" does not exist on table "%s" (collection "%s") — skipped.',
                $spatieRow['id'],
                $column,
                $ownerTable,
                $spatieRow['collection_name'],
            );

            return;
        }

        $spatieMedia = $this->hydrateSpatieMedia($spatieRow);
        $path = ltrim($spatieMedia->getPathRelativeToRoot(), '/');
        $directory = pathinfo($path, PATHINFO_DIRNAME);
        $directory = ($directory === '.' || $directory === '') ? '' : $directory;

        // Idempotency: find existing curator row by disk + path.
        $existingCuratorId = DB::table('curator')
            ->where('disk', $spatieRow['disk'])
            ->where('path', $path)
            ->value('id');

        if (is_int($existingCuratorId)) {
            $curatorId = $existingCuratorId;
            $skipped++;
        } else {
            $extension = pathinfo($spatieRow['file_name'], PATHINFO_EXTENSION);
            $metadata = $this->mapMetadata($spatieMedia);

            $created++;

            if ($input->dryRun) {
                $this->incrementProjectedOwnerUpdate($ownerTable, $spatieRow, $column, $ownersUpdated);

                return;
            }

            $curatorId = DB::transaction(fn (): int => DB::table('curator')->insertGetId([
                'disk' => $spatieRow['disk'],
                'directory' => $directory,
                'visibility' => $this->resolveSourceDiskVisibility($spatieRow['disk']),
                'name' => $spatieRow['name'],
                'path' => $path,
                'width' => $metadata['width'],
                'height' => $metadata['height'],
                'size' => $spatieRow['size'],
                'type' => $spatieRow['mime_type'] ?? '',
                'ext' => $extension,
                'alt' => $metadata['alt'],
                'title' => $metadata['title'],
                'description' => $metadata['description'],
                'caption' => $metadata['caption'],
                'exif' => $this->encodeJson($metadata['exif']),
                'curations' => $this->encodeJson($metadata['curations']),
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        }

        if ($input->dryRun) {
            $this->incrementProjectedOwnerUpdate($ownerTable, $spatieRow, $column, $ownersUpdated);

            return;
        }

        // Only update the FK when it is currently null.
        $updatedRows = DB::table($ownerTable)
            ->where('id', $spatieRow['model_id'])
            ->whereNull($column)
            ->update([$column => $curatorId]);

        if ($updatedRows > 0) {
            $ownersUpdated++;
        }
    }

    /**
     * @param  array<int, string>  $warnings
     */
    private function resolveOwnerTable(string $modelType, int $rowId, array &$warnings): ?string
    {
        $modelType = Relation::getMorphedModel($modelType) ?? $modelType;

        if (! is_a($modelType, Model::class, true)) {
            $warnings[] = sprintf(
                'Row id=%d: model class "%s" is not an Eloquent model — skipped.',
                $rowId,
                $modelType,
            );

            return null;
        }

        try {
            $owner = new $modelType;

            return $owner->getTable();
        } catch (Throwable $throwable) {
            $warnings[] = sprintf(
                'Row id=%d: model class "%s" could not be instantiated — %s',
                $rowId,
                $modelType,
                $throwable->getMessage(),
            );

            return null;
        }
    }

    /**
     * @param  array{
     *     id: int,
     *     collection_name: string,
     *     disk: string,
     *     file_name: string,
     *     model_id: int,
     *     model_type: string,
     *     name: string,
     *     size: int,
     *     mime_type?: string|null,
     *     uuid?: string|null,
     *     conversions_disk?: string|null,
     *     order_column?: int|null,
     *     custom_properties?: string|null,
     *     manipulations?: string|null,
     *     generated_conversions?: string|null,
     *     responsive_images?: string|null
     * }  $spatieRow
     */
    private function hydrateSpatieMedia(array $spatieRow): SpatieMedia
    {
        $configuredMediaModelClass = config('media-library.media_model', SpatieMedia::class);
        $mediaModelClass = is_string($configuredMediaModelClass) && is_subclass_of($configuredMediaModelClass, SpatieMedia::class)
            ? $configuredMediaModelClass
            : SpatieMedia::class;

        /** @var SpatieMedia $spatieMedia */
        $spatieMedia = (new $mediaModelClass)->newFromBuilder($spatieRow);

        return $spatieMedia;
    }

    /**
     * @param  array{
     *     id: int,
     *     collection_name: string,
     *     disk: string,
     *     file_name: string,
     *     model_id: int,
     *     model_type: string,
     *     name: string,
     *     size: int,
     *     mime_type?: string|null,
     *     uuid?: string|null,
     *     conversions_disk?: string|null,
     *     order_column?: int|null,
     *     custom_properties?: string|null,
     *     manipulations?: string|null,
     *     generated_conversions?: string|null,
     *     responsive_images?: string|null
     * }  $spatieRow
     */
    private function incrementProjectedOwnerUpdate(
        string $ownerTable,
        array $spatieRow,
        string $column,
        int &$ownersUpdated,
    ): void {
        $wouldUpdateOwner = DB::table($ownerTable)
            ->where('id', $spatieRow['model_id'])
            ->whereNull($column)
            ->exists();

        if ($wouldUpdateOwner) {
            $ownersUpdated++;
        }
    }

    /**
     * @return array{
     *     alt: string|null,
     *     title: string|null,
     *     description: string|null,
     *     caption: string|null,
     *     width: int|null,
     *     height: int|null,
     *     exif: array<array-key, mixed>|null,
     *     curations: array<int, array<array-key, mixed>>|null
     * }
     */
    private function mapMetadata(SpatieMedia $spatieMedia): array
    {
        $customProperties = $this->decodeArray($spatieMedia->getAttribute('custom_properties'));
        $manipulations = $this->decodeArray($spatieMedia->getAttribute('manipulations'));
        $generatedConversions = $this->decodeArray($spatieMedia->getAttribute('generated_conversions'));
        $responsiveImages = $this->decodeArray($spatieMedia->getAttribute('responsive_images'));
        $exif = $this->decodeArray(Arr::get($customProperties, 'exif'));

        $unmappedCustomProperties = Arr::except($customProperties, [
            'alt',
            'alt_text',
            'alternative_text',
            'title',
            'description',
            'caption',
            'width',
            'height',
            'dimensions',
            'image',
            'original',
            'exif',
            'curations',
        ]);

        $spatieMetadata = array_filter([
            'uuid' => $spatieMedia->getAttribute('uuid'),
            'collection_name' => $spatieMedia->getAttribute('collection_name'),
            'conversions_disk' => $spatieMedia->getAttribute('conversions_disk'),
            'order_column' => $spatieMedia->getAttribute('order_column'),
            'custom_properties' => $unmappedCustomProperties,
            'manipulations' => $manipulations,
            'generated_conversions' => $generatedConversions,
            'responsive_images' => $responsiveImages,
        ], static fn (mixed $value): bool => ! in_array($value, [null, [], ''], true));

        if ($spatieMetadata !== []) {
            $exif['spatie_media_library'] = $spatieMetadata;
        }

        return [
            'alt' => $this->firstString($customProperties, ['alt', 'alt_text', 'alternative_text']),
            'title' => $this->firstString($customProperties, ['title']),
            'description' => $this->firstString($customProperties, ['description']),
            'caption' => $this->firstString($customProperties, ['caption']),
            'width' => $this->firstInt($customProperties, ['width', 'dimensions.width', 'image.width', 'original.width']),
            'height' => $this->firstInt($customProperties, ['height', 'dimensions.height', 'image.height', 'original.height']),
            'exif' => $exif === [] ? null : $exif,
            'curations' => $this->normalizeCurations($customProperties),
        ];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decodeArray(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<int, string>  $keys
     * @param  array<array-key, mixed>  $source
     */
    private function firstString(array $source, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = Arr::get($source, $key);

            if (is_scalar($value) && trim((string) $value) !== '') {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $keys
     * @param  array<array-key, mixed>  $source
     */
    private function firstInt(array $source, array $keys): ?int
    {
        foreach ($keys as $key) {
            $value = Arr::get($source, $key);

            if (is_numeric($value)) {
                return (int) $value;
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $customProperties
     * @return array<int, array<array-key, mixed>>|null
     */
    private function normalizeCurations(array $customProperties): ?array
    {
        $curations = $this->decodeArray(Arr::get($customProperties, 'curations'));

        if ($curations === []) {
            return null;
        }

        $normalizedCurations = [];

        foreach ($curations as $curation) {
            if (! is_array($curation)) {
                return null;
            }

            if (isset($curation['curation']) && is_array($curation['curation'])) {
                $normalizedCurations[] = $curation;

                continue;
            }

            if (isset($curation['key'])) {
                $normalizedCurations[] = ['curation' => $curation];

                continue;
            }

            return null;
        }

        return $normalizedCurations;
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private function encodeJson(?array $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    /**
     * Preserves the source disk's configured visibility instead of forcing
     * every migrated asset to public. A private source disk must not become
     * world-readable after migration.
     *
     * @return 'public'|'private'
     */
    private function resolveSourceDiskVisibility(string $disk): string
    {
        $configuredVisibility = config(sprintf('filesystems.disks.%s.visibility', $disk));

        if (in_array($configuredVisibility, ['public', 'private'], true)) {
            return $configuredVisibility;
        }

        $root = config(sprintf('filesystems.disks.%s.root', $disk));

        if (is_string($root) && rtrim($root, DIRECTORY_SEPARATOR) === rtrim(storage_path('app/private'), DIRECTORY_SEPARATOR)) {
            return 'private';
        }

        return 'public';
    }
}
