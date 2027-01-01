<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Support\UsageResolvers;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\TableName;
use Capell\MediaLibrary\Contracts\MediaUsageReferenceResolver;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\Database\StructuredColumnTextCast;
use Generator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Media referenced from JSON, widget settings or rich text. A media counts as
 * referenced when a configured column contains its stored path, holds its id
 * under a media-like key (at any depth), or carries a rich-text media id
 * attribute. Matching is deliberately generous, so that nothing in use is deleted.
 *
 * Which sites use a media is asked more strictly: only a media that somebody chose counts, as a picture in the text or
 * in a media field. A number that merely stands in the words does not.
 */
final class StructuredColumnUsageResolver implements MediaUsageReferenceResolver
{
    private const array MEDIA_KEYS = [
        'media', 'image', 'file', 'attachment', 'document', 'logo',
        'icon', 'avatar', 'thumbnail', 'background', 'photo', 'picture', 'poster', 'cover', 'banner',
    ];

    /** Read as well when a site has a config file of its own that does not list them: visitors see these pictures, or will once a draft is live. */
    private const array PICTURE_COLUMNS = [
        ['table' => 'sites', 'column' => 'meta'],
        ['table' => 'widgets', 'column' => 'meta'],
        ['table' => 'sections', 'column' => 'meta'],
        ['table' => 'page_drafts', 'column' => 'parts'],
    ];

    /** The elements of stored text that show or open a file. */
    private const string FILE_ELEMENTS = '/<(?:img|picture|source|video|audio|figure|a)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i';

    private const int PATH_PATTERNS_PER_QUERY = 100;

    public function referencedMediaIds(Collection $media, ?array $ownerForeignKeys = null): array
    {
        /** @var array<int, string> $candidates id => stored path */
        $candidates = [];

        foreach ($media as $item) {
            $key = $item->getKey();
            $path = $item->getAttribute('path');

            if (is_numeric($key) && (int) $key > 0) {
                $candidates[(int) $key] = is_string($path) ? $path : '';
            }
        }

        if ($candidates === []) {
            return [];
        }

        $referenced = [];

        foreach ($this->referenceColumns() as [$table, $column]) {
            foreach ($this->scan($table, $column, $candidates) as $mediaId) {
                $referenced[$mediaId] = $mediaId;
            }

            if (count($referenced) === count($candidates)) {
                break;
            }
        }

        return array_values($referenced);
    }

    /**
     * The sites that content referencing the media belongs to, derived row by row from the same structured columns the
     * usage check reads. A row with no resolvable site counts as unscoped.
     *
     * @return array{siteIds: list<int>, unscoped: bool}
     */
    public function siteUsage(CuratorMedia $media): array
    {
        $key = $media->getKey();
        $path = $media->getAttribute('path');

        if (! is_numeric($key) || (int) $key < 1) {
            return ['siteIds' => [], 'unscoped' => false];
        }

        $id = (int) $key;
        $candidates = [$id => is_string($path) ? $path : ''];
        $siteIds = [];
        $unscoped = false;
        $schema = resolve(RuntimeSchemaState::class);

        foreach ($this->referenceColumns() as [$table, $column]) {
            $extra = array_values(array_filter(
                ['id', 'site_id', 'translatable_type', 'translatable_id'],
                static fn (string $name): bool => $schema->hasColumn($table, $name),
            ));

            foreach ($this->scanRows($table, $column, $candidates, $extra, chosenOnly: true) as [$row, $ids]) {
                if (! in_array($id, $ids, true)) {
                    continue;
                }

                $siteId = $this->siteOfRow($table, $row);

                $siteId === null ? $unscoped = true : $siteIds[$siteId] = $siteId;
            }
        }

        return ['siteIds' => array_values($siteIds), 'unscoped' => $unscoped];
    }

    /**
     * The stored rows that reference the media, by table.
     *
     * @return array<string, list<int>>
     */
    public function rowsUsing(CuratorMedia $media): array
    {
        $key = $media->getKey();
        $path = $media->getAttribute('path');

        if (! is_numeric($key) || (int) $key < 1) {
            return [];
        }

        $rows = [];
        $schema = resolve(RuntimeSchemaState::class);

        foreach ($this->referenceColumns() as [$table, $column]) {
            if (! $schema->hasColumn($table, 'id')) {
                continue;
            }

            foreach ($this->scanRows($table, $column, [(int) $key => is_string($path) ? $path : ''], ['id']) as [$row]) {
                $id = $row->id ?? null;

                if (is_numeric($id)) {
                    $rows[$table][(int) $id] = (int) $id;
                }
            }
        }

        return array_map(array_values(...), $rows);
    }

    /**
     * The Curator media somebody chose in one stored column value.
     *
     * @return list<int>
     */
    public function mediaIdsIn(string $value): array
    {
        if ($value === '') {
            return [];
        }

        $ids = $this->chosenIn($value)['ids'];
        $names = [];

        if (preg_match_all('~[^/\\\\"\'\s<>()=]+\.[a-z0-9]{2,5}\b~i', str_replace('\\/', '/', $value), $files) > 0) {
            foreach (array_slice(array_unique($files[0]), 0, self::PATH_PATTERNS_PER_QUERY) as $file) {
                $names[] = rawurldecode($file);
            }
        }

        if ($ids === [] && $names === []) {
            return [];
        }

        $model = new CuratorMedia;
        $candidates = [];
        $query = DB::table($model->getTable())->select(['id', 'path'])->where(function ($where) use ($ids, $names): void {
            if ($ids !== []) {
                $where->orWhereIn('id', array_keys($ids));
            }

            foreach ($names as $name) {
                $where->orWhere('path', $name)->orWhereRaw("path like ? escape '!'", ['%/' . $this->escapeLike($name)]);
            }
        });

        foreach ($query->cursor() as $row) {
            if (is_numeric($row->id ?? null)) {
                $candidates[(int) $row->id] = is_string($row->path ?? null) ? $row->path : '';
            }
        }

        return $candidates === [] ? [] : $this->chosenAmong($value, $candidates);
    }

    /**
     * The configured structured columns that exist, and where a site, a widget, a section and every kind of page, such
     * as an article, name their pictures. As resolved table and column names.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function referenceColumns(): array
    {
        $configured = config('capell.media_library.structured_reference_columns', []);
        $schema = resolve(RuntimeSchemaState::class);
        $columns = [];

        foreach ([...(is_array($configured) ? $configured : []), ...self::PICTURE_COLUMNS, ...$this->pageColumns()] as $entry) {
            $table = is_array($entry) ? ($entry['table'] ?? null) : null;
            $column = is_array($entry) ? ($entry['column'] ?? null) : null;

            if (! is_string($table) || ! is_string($column) || preg_match('/^\w+$/', $table . $column) !== 1) {
                continue;
            }

            foreach ($this->tableNames($table) as $resolved) {
                if ($schema->hasTable($resolved) && $schema->hasColumn($resolved, $column)) {
                    $columns[$resolved . '.' . $column] = [$resolved, $column];

                    break;
                }
            }
        }

        return array_values($columns);
    }

    /**
     * The site a stored row belongs to: its own site_id, the site itself, or its translatable owner's site.
     */
    public function siteOfRow(string $table, object $row): ?int
    {
        if (is_numeric($row->site_id ?? null)) {
            return (int) $row->site_id;
        }

        if ($table === TableName::resolve('sites') && is_numeric($row->id ?? null)) {
            return (int) $row->id;
        }

        $type = $row->translatable_type ?? null;
        $ownerId = $row->translatable_id ?? null;

        if (! is_string($type) || ! is_numeric($ownerId)) {
            return null;
        }

        $class = Relation::getMorphedModel($type) ?? $type;

        if (! is_string($class) || ! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return null;
        }

        $owner = new $class;
        $ownerTable = $owner->getTable();

        if ($ownerTable === TableName::resolve('sites')) {
            return (int) $ownerId;
        }

        if (! resolve(RuntimeSchemaState::class)->hasColumn($ownerTable, 'site_id')) {
            return null;
        }

        $siteId = DB::table($ownerTable)->where($owner->getKeyName(), $ownerId)->value('site_id');

        return is_numeric($siteId) ? (int) $siteId : null;
    }

    /** @return list<array{table: string, column: string}> */
    private function pageColumns(): array
    {
        $columns = [];

        foreach (CapellCore::getModels() as $model) {
            if (is_a($model, Pageable::class, true)) {
                $columns[] = ['table' => (new $model)->getTable(), 'column' => 'meta'];
            }
        }

        return $columns;
    }

    /**
     * @return list<string>
     */
    private function tableNames(string $table): array
    {
        try {
            return array_values(array_unique([TableName::resolve($table), $table]));
        } catch (Throwable) {
            return [$table];
        }
    }

    /**
     * @param  array<int, string>  $candidates
     * @return list<int>
     */
    private function scan(string $table, string $column, array $candidates): array
    {
        $referenced = [];

        foreach ($this->scanRows($table, $column, $candidates, []) as [, $ids]) {
            foreach ($ids as $mediaId) {
                $referenced[$mediaId] = $mediaId;
            }
        }

        return array_values($referenced);
    }

    /**
     * @param  array<int, string>  $candidates
     * @param  list<string>  $extraColumns
     * @return Generator<int, array{0: object, 1: list<int>}>
     */
    private function scanRows(string $table, string $column, array $candidates, array $extraColumns, bool $chosenOnly = false): Generator
    {
        $connection = DB::connection();
        $grammar = $connection->getQueryGrammar();
        $wrapped = resolve(StructuredColumnTextCast::class)->expression($connection, $grammar->wrap($column));
        $pathChunks = array_chunk($this->searchableNames($candidates), self::PATH_PATTERNS_PER_QUERY);

        foreach ($pathChunks === [] ? [[]] : $pathChunks as $index => $names) {
            $patterns = $names;

            if ($index === 0) {
                $patterns = [...$patterns, ...self::MEDIA_KEYS, 'data-media-id', 'data-curator', 'data-id'];
            }

            $query = DB::table($table)->select([$column, ...$extraColumns])->whereNotNull($column);
            $query->where(function ($where) use ($patterns, $wrapped): void {
                foreach ($patterns as $pattern) {
                    $where->orWhereRaw('lower(' . $wrapped . ") like ? escape '!'", ['%' . $this->escapeLike(strtolower($pattern)) . '%']);
                }
            });

            foreach ($query->cursor() as $row) {
                $value = $row->{$column} ?? null;

                if (! is_string($value) || $value === '') {
                    continue;
                }

                $ids = $chosenOnly ? $this->chosenAmong($value, $candidates) : $this->referencedIn($value, $candidates);

                if ($ids !== []) {
                    yield [$row, $ids];
                }
            }
        }
    }

    /**
     * File names are used to narrow the SQL, because JSON storage may escape
     * the slashes in a path. The exact path is confirmed in PHP afterwards.
     *
     * @param  array<int, string>  $candidates
     * @return list<string>
     */
    private function searchableNames(array $candidates): array
    {
        $names = [];

        foreach ($candidates as $path) {
            $name = basename($path);

            if ($name !== '' && $name !== '.') {
                $names[$name] = $name;
                $names[rawurlencode($name)] = rawurlencode($name);
            }
        }

        return array_values($names);
    }

    /**
     * @param  array<int, string>  $candidates
     * @return list<int>
     */
    private function referencedIn(string $value, array $candidates): array
    {
        $normalised = str_replace('\\/', '/', $value);
        $found = [];

        foreach ($candidates as $id => $path) {
            if ($path !== '' && (str_contains($normalised, $path) || str_contains($normalised, $this->encodePath($path)))) {
                $found[$id] = $id;
            }
        }

        $ids = [];

        if (preg_match_all('/data-(?:curator-id|curator-media-id|media-id|id)\s*=\s*\\\\*["\']?(\d+)/i', $value, $matches) > 0) {
            foreach ($matches[1] as $match) {
                $ids[(int) $match] = true;
            }
        }

        $decoded = $this->decode($value);

        if ($decoded !== null) {
            $this->collectIds($decoded, false, $ids);
        }

        foreach (array_keys($ids) as $id) {
            if (isset($candidates[$id])) {
                $found[$id] = $id;
            }
        }

        return array_values($found);
    }

    /**
     * @param  array<int, string>  $candidates
     * @return list<int>
     */
    private function chosenAmong(string $value, array $candidates): array
    {
        ['ids' => $ids, 'addresses' => $addresses] = $this->chosenIn($value);
        $chosen = [];

        foreach ($candidates as $id => $path) {
            $named = $path !== '' && array_any(
                $addresses,
                fn (string $address): bool => str_contains($address, $path) || str_contains($address, $this->encodePath($path)),
            );

            if ($named || isset($ids[$id])) {
                $chosen[] = $id;
            }
        }

        return $chosen;
    }

    /**
     * What somebody chose in a stored value: the numbers of the files, and the addresses of files.
     *
     * @return array{ids: array<int, true>, addresses: list<string>}
     */
    private function chosenIn(string $value): array
    {
        $decoded = $this->decode($value);
        $chosen = ['ids' => [], 'addresses' => []];

        foreach ($decoded === null ? [[null, null, $value]] : $this->leaves($decoded) as [$key, $list, $leaf]) {
            if (is_int($leaf) || (is_string($leaf) && ctype_digit($leaf))) {
                if ($this->namesAFile($key, $list)) {
                    $chosen['ids'][(int) $leaf] = true;
                }

                continue;
            }

            if (! is_string($leaf)) {
                continue;
            }

            // A setting that holds nothing but the address of a file.
            if ($decoded !== null && preg_match('~^[^<>]+\.[a-z0-9]{2,5}(?:[?#]\S*)?$~i', $leaf) === 1) {
                $chosen['addresses'][] = $leaf;

                continue;
            }

            preg_match_all(self::FILE_ELEMENTS, $leaf, $elements);

            foreach ($elements[0] as $element) {
                $chosen['addresses'][] = html_entity_decode($element, ENT_QUOTES | ENT_HTML5);

                if (preg_match('/\sdata-(?:curator-id|curator-media-id|media-id|id)\s*=\s*["\']?(\d+)(?=["\'\s\/>])/i', $element, $match) === 1) {
                    $chosen['ids'][(int) $match[1]] = true;
                }
            }
        }

        return $chosen;
    }

    /**
     * Every single value of a stored setting, with its own key and the nearest named key around it.
     *
     * @param  array<array-key, mixed>  $data
     * @return Generator<int, array{0: int|string, 1: string|null, 2: mixed}>
     */
    private function leaves(array $data, ?string $around = null): Generator
    {
        foreach ($data as $key => $value) {
            // A draft of the visual editor keeps each row as the database holds it: settings are JSON text inside the JSON.
            $value = $this->unpacked($value);

            if (is_array($value)) {
                yield from $this->leaves($value, is_string($key) ? $key : $around);

                continue;
            }

            yield [$key, $around, $value];
        }
    }

    private function unpacked(mixed $value): mixed
    {
        return is_string($value) && in_array(ltrim($value)[0] ?? '', ['{', '['], true) ? $this->decode($value) ?? $value : $value;
    }

    /** Whether a number under this key is a file: `image_id`, or the `id` or a list item under `images`. */
    private function namesAFile(int|string|null $key, ?string $around): bool
    {
        $name = is_int($key) || (is_string($key) && strtolower($key) === 'id') ? $around : $key;

        if ($name === null) {
            return false;
        }

        $words = strtolower(preg_replace(['/([a-z0-9])([A-Z])/', '/[-.\s]+/'], ['$1_$2', '_'], $name) ?? $name);

        return preg_match('/(?:^|_)(?:' . implode('|', self::MEDIA_KEYS) . ')s?(?:_(?:dark|light|mobile|tablet|desktop|small|large))?(?:_ids?)?$/', $words) === 1;
    }

    private function encodePath(string $path): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $path)));
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function decode(string $value): ?array
    {
        $trimmed = ltrim($value);

        if ($trimmed === '' || ! in_array($trimmed[0], ['{', '[', '"'], true)) {
            return null;
        }

        $decoded = json_decode($value, true);

        // JSON stored as a JSON string (double encoding) is unwrapped once.
        if (is_string($decoded)) {
            $decoded = json_decode($decoded, true);
        }

        // Core keeps a draft as one JSON text under this key, so that its blocks stay in the order they were given.
        if (is_array($decoded) && array_keys($decoded) === ['ordered_json'] && is_string($decoded['ordered_json'])) {
            $decoded = json_decode($decoded['ordered_json'], true);
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<int, bool>  $ids
     */
    private function collectIds(array $data, bool $insideMediaKey, array &$ids): void
    {
        foreach ($data as $key => $value) {
            $isMediaKey = $insideMediaKey || $this->isMediaKey($key);
            $value = $this->unpacked($value);

            if (is_array($value)) {
                $this->collectIds($value, $isMediaKey, $ids);

                continue;
            }

            if (is_string($value) && ! is_numeric($value)) {
                if (preg_match_all('/data-(?:curator-id|curator-media-id|media-id|id)\s*=\s*["\']?(\d+)/i', $value, $matches) > 0) {
                    foreach ($matches[1] as $match) {
                        $ids[(int) $match] = true;
                    }
                }

                continue;
            }

            $isIdKey = is_string($key) && strtolower($key) === 'id';

            if (($isMediaKey || ($insideMediaKey && $isIdKey)) && (is_int($value) || (is_string($value) && ctype_digit($value)))) {
                $ids[(int) $value] = true;
            }
        }
    }

    private function isMediaKey(int|string $key): bool
    {
        if (is_int($key)) {
            return false;
        }

        $lower = strtolower($key);

        return array_any(self::MEDIA_KEYS, fn (string $mediaKey): bool => str_contains($lower, $mediaKey));
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
