<?php

declare(strict_types=1);
use Capell\MediaLibrary\Support\UsageResolvers\ContentGraphUsageResolver;
use Capell\MediaLibrary\Support\UsageResolvers\OwnerForeignKeyUsageResolver;
use Capell\MediaLibrary\Support\UsageResolvers\StructuredColumnUsageResolver;

// Preserve host configuration provenance before Laravel merges Curator's
// vendor defaults. This marker is stored in the compiled config as well.
$curatorConfigPath = config_path('curator.php');
$curatorConfig = is_file($curatorConfigPath) ? require $curatorConfigPath : [];
$hasExplicitCuratorDisk = is_array($curatorConfig) && array_key_exists('default_disk', $curatorConfig);

return [
    /*
    |--------------------------------------------------------------------------
    | Owner foreign keys
    |--------------------------------------------------------------------------
    |
    | Curator stores one media row per collection via a single foreign key
    | column on each owner table (see InteractsWithCuratorMedia). The usage and
    | orphan reports need to know which (table, column) pairs reference Curator
    | media so they can count references and identify unused assets.
    |
    | Explicit entries must be an array with a "table" and "column" key, for example:
    |
    |   ['table' => 'pages', 'column' => 'hero_image_id'],
    |
    | Identifiers are validated against the live schema before use; unknown
    | tables or columns are ignored.
    |
    | @var array<int, array{table: string, column: string}>
    */
    'owner_foreign_keys' => [],

    /*
    |--------------------------------------------------------------------------
    | Auto-discover owner foreign keys
    |--------------------------------------------------------------------------
    |
    | When owner_foreign_keys is empty, the media health and orphan reports can
    | scan the schema for conventional Curator media columns. This keeps the
    | reports useful in fresh installs while still allowing host apps to publish
    | this config and provide an exact owner_foreign_keys list.
    |
    | @var bool
    */
    'auto_discover_owner_foreign_keys' => true,

    /*
    |--------------------------------------------------------------------------
    | Auto-discovery column names
    |--------------------------------------------------------------------------
    |
    | Column names considered Curator media owner foreign keys during schema
    | discovery. These follow InteractsWithCuratorMedia's collection-to-column
    | convention, where "heroImage" maps to "hero_image_id".
    |
    | @var list<string>
    */
    'owner_foreign_key_columns' => [
        'default_id',
        'media_id',
        'image_id',
        'thumbnail_id',
        'featured_image_id',
        'hero_image_id',
        'social_image_id',
        'og_image_id',
        'background_image_id',
        'logo_id',
        'icon_id',
        'favicon_id',
        'avatar_id',
        'file_id',
        'attachment_id',
        'document_id',
    ],

    /*
    |--------------------------------------------------------------------------
    | Usage reference resolvers
    |--------------------------------------------------------------------------
    |
    | Classes implementing Capell\MediaLibrary\Contracts\MediaUsageReferenceResolver.
    | Media is only quarantined or purged when none of them reports it as
    | referenced. Add a resolver for any storage of media references that the
    | built-in owner foreign key, content graph and structured column
    | resolvers cannot see.
    |
    | @var list<class-string>
    */
    'usage_reference_resolvers' => [
        OwnerForeignKeyUsageResolver::class,
        ContentGraphUsageResolver::class,
        StructuredColumnUsageResolver::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Structured reference columns
    |--------------------------------------------------------------------------
    |
    | JSON, rich text and settings columns that may reference media by stored
    | path, by id under a media-like key, or through a data-media-id attribute.
    | Table names are base names and honour Capell's table prefix and aliases.
    | Missing tables and columns are skipped.
    |
    | @var list<array{table: string, column: string}>
    */
    'structured_reference_columns' => [
        ['table' => 'translations', 'column' => 'content'],
        ['table' => 'translations', 'column' => 'meta'],
        ['table' => 'pages', 'column' => 'meta'],
        ['table' => 'sites', 'column' => 'meta'],
        ['table' => 'layouts', 'column' => 'meta'],
        ['table' => 'layouts', 'column' => 'containers'],
        ['table' => 'layouts', 'column' => 'elements'],
        ['table' => 'widgets', 'column' => 'meta'],
        ['table' => 'sections', 'column' => 'meta'],
        ['table' => 'block_templates', 'column' => 'blocks'],
        // A page's waiting draft: a picture chosen there is in use before the draft is live.
        ['table' => 'page_drafts', 'column' => 'parts'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Quarantine retention
    |--------------------------------------------------------------------------
    |
    | Unused media deleted from Media health is quarantined, not destroyed. The
    | purge command removes it, and its files, once it has been quarantined for
    | this many days and is still unreferenced.
    */
    'quarantine_retention_days' => 30,

    /*
    |--------------------------------------------------------------------------
    | Interactive upload disk
    |--------------------------------------------------------------------------
    |
    | Use a disk here (e.g. S3), or leave null to honour an explicit Curator
    | disk. Curator's inherited FILESYSTEM_DISK is not an interactive choice;
    | without an override, interactive uploads use the public disk.
    | Explicit Curator facade,
    | picker and panel settings still override these package defaults.
    |
    | @var string|null
    */
    'default_disk' => env('CURATOR_DEFAULT_DISK'),

    // Capture Curator's implicit fallback at config-build time, including when
    // config is cached. Null means the host explicitly configured a Curator disk.
    'inherited_filesystem_disk' => ! $hasExplicitCuratorDisk && env('CURATOR_DEFAULT_DISK') === null
        ? env('FILESYSTEM_DISK', 'public')
        : null,

    /*
    |--------------------------------------------------------------------------
    | Default upload visibility
    |--------------------------------------------------------------------------
    |
    | Visibility applied to interactive library uploads and files stored via
    | addMediaFromUploadedFile() when no explicit visibility is passed. For
    | interactive uploads, null honours curator.default_visibility with a public
    | fallback. Programmatic attachments retain their historic public default.
    | Set to "private" for disks that must not be world-readable.
    |
    | @var 'public'|'private'|null
    */
    'default_visibility' => null,

    /*
    |--------------------------------------------------------------------------
    | Stale media threshold
    |--------------------------------------------------------------------------
    |
    | Number of days after which media counts as "stale" in the media health
    | report.
    */
    'stale_after_days' => 90,

    /*
    |--------------------------------------------------------------------------
    | Report cache TTL
    |--------------------------------------------------------------------------
    |
    | Media health and orphan reports can be expensive on large media tables
    | because they project usage across owner foreign keys. Cache report result
    | rows briefly, then rebuild normal Curator query builders from the cached
    | ids and computed columns so Filament filters/actions can still compose.
    |
    | Set to 0 to disable report caching.
    */
    'report_cache_ttl_seconds' => 60,

    /*
    |--------------------------------------------------------------------------
    | Upload validation
    |--------------------------------------------------------------------------
    |
    | Files attached through InteractsWithCuratorMedia are validated before
    | storage. Keep this list broad enough for normal CMS assets, but explicit
    | enough that executable/script uploads are rejected by default.
    |
    | @var list<string>
    */
    'allowed_mime_types' => [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/svg+xml',
        'application/pdf',
    ],

    /*
    | @var list<string>
    */
    'allowed_extensions' => [
        'jpg',
        'jpeg',
        'png',
        'gif',
        'webp',
        'svg',
        'pdf',
    ],

    'max_upload_kb' => 10240,
];
