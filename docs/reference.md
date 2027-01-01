# Media Library reference

<!-- prettier-ignore-start -->

Developer reference for `capell-app/media-library`. Start with the [README](../README.md) for what the extension does and how to install it.

## Package Details

Media Library is an **Available** Capell package in the **Capell Essentials** product group. It ships as `capell-app/media-library` and extends these surfaces: admin.

- Status: Available
- Tier: free
- Bundle: foundation
- Composer package: `capell-app/media-library`
- Namespace: `Capell\MediaLibrary`
- Theme key: not applicable

## Technical Shape

### Service providers

- `Capell\MediaLibrary\Providers\MigrationMetadataServiceProvider`
- `Capell\MediaLibrary\MediaLibraryServiceProvider`

### Config files

- `packages/media-library/config/media-library.php`

### Migrations

- `packages/media-library/database/migrations/2026_10_15_000001_create_curator_table.php`
- `packages/media-library/database/migrations/2026_11_01_000001_add_deleted_at_to_curator_table.php`
- `packages/media-library/database/migrations/2026_11_14_000001_add_checksum_to_curator_table.php`
- `packages/media-library/database/migrations/2026_11_14_000002_create_curator_structured_usages_table.php`
- `packages/media-library/database/migrations/2026_11_19_000001_rename_unprefixed_curator_structured_usages_table.php`
- `packages/media-library/database/migrations/2026_12_06_000001_shorten_prefixed_media_library_index_names.php`
- `packages/media-library/database/migrations/2026_12_29_000001_add_removed_in_use_to_curator_table.php`
- `packages/media-library/database/migrations/2026_12_30_000010_index_the_columns_media_library_looks_up.php`
- `packages/media-library/database/migrations/2026_12_30_000020_index_the_day_a_file_went_to_quarantine.php`
- `packages/media-library/database/migrations/2026_12_31_000001_add_the_media_picture_a_copy_came_from_to_curator_table.php`

### Models

- `CuratorMedia`

### Filament classes

- `CuratorMultiUploadAction`
- `CuratorMediaFieldFactory`
- `CuratorUploader`
- `SiteAwareCuratorPicker`
- `MediaHealthPage`
- `QuarantinedMediaPage`
- `MediaHealthTable`
- `CuratorMediaResource`
- `CuratorMediaForm`
- `WarnBeforeRemovingUsedMedia`

### Livewire components

- `CuratorPanel`

### Policies

- `CuratorMediaPolicy`

### Extension contracts

- `MediaUsageReferenceResolver`

### Events

- `MediaMissingAltDetected`

### Listeners

- `AskWhoMayUseAChosenFile`
- `FollowRemovalAndReturn`
- `RememberTheSiteOfAPicture`
- `RenewCopiesOfAReplacedPicture`
- `SyncStructuredMediaUsageOnModelWrite`

### Actions

- `BuildMediaRepairPreviewAction`
- `CopyMediaPictureAction`
- `BuildDuplicateMediaQueryAction`
- `BuildMediaHealthQueryAction`
- `BuildMediaHealthTotalsAction`
- `BuildMediaUsageDrilldownAction`
- `BuildMissingAltMediaQueryAction`
- `BuildMissingRightsMetadataQueryAction`
- `BuildOrphanMediaQueryAction`
- `DeleteOrphanMediaRecordsAction`
- `DiscoverOwnerForeignKeysAction`
- `ResolveOwnerForeignKeysAction`
- `DispatchMissingAltMediaSignalsAction`
- `EnsureMediaLibraryPermissionsAction`
- `InstallMediaLibraryPackageAction`
- `MigrateSpatieMediaToCuratorAction`
- `PurgeQuarantinedMediaAction`
- `RenewPictureCopiesAction`
- `RestoreQuarantinedMediaAction`
- `RestrictMediaWriteAction`
- `SanitizeSvgUploadAction`
- `ShowReturnedPicturesAction`
- `UpdateMediaAltTextAction`
- `RebuildStructuredMediaUsageAction`
- `SyncPictureOriginUsesAction`
- `SyncStructuredMediaUsageAction`

### Data objects

- `MediaHealthIssuesData`
- `MediaHealthTotalsData`
- `MediaOwnerForeignKeyData`
- `MediaRepairPreviewData`
- `MediaUsageReferenceData`
- `MigrateSpatieMediaInput`
- `MigrateSpatieMediaResult`
- `PurgeQuarantinedMediaResult`
- `RestoreQuarantinedMediaResult`

### Jobs

- `CalculateMediaChecksumJob`

### Manifest action API

- `buildDuplicateMediaQuery: Capell\MediaLibrary\Actions\DashboardReports\BuildDuplicateMediaQueryAction`
- `buildMediaHealthQuery: Capell\MediaLibrary\Actions\DashboardReports\BuildMediaHealthQueryAction`
- `buildMediaHealthTotals: Capell\MediaLibrary\Actions\DashboardReports\BuildMediaHealthTotalsAction`
- `buildMediaUsageDrilldown: Capell\MediaLibrary\Actions\DashboardReports\BuildMediaUsageDrilldownAction`
- `buildMissingAltMediaQuery: Capell\MediaLibrary\Actions\DashboardReports\BuildMissingAltMediaQueryAction`
- `buildMissingRightsMetadataQuery: Capell\MediaLibrary\Actions\DashboardReports\BuildMissingRightsMetadataQueryAction`
- `buildOrphanMediaQuery: Capell\MediaLibrary\Actions\DashboardReports\BuildOrphanMediaQueryAction`
- `deleteOrphanMediaRecords: Capell\MediaLibrary\Actions\DashboardReports\DeleteOrphanMediaRecordsAction`
- `dispatchMissingAltMediaSignals: Capell\MediaLibrary\Actions\DispatchMissingAltMediaSignalsAction`
- `install: Capell\MediaLibrary\Actions\InstallMediaLibraryPackageAction`
- `migrateSpatieMediaToCurator: Capell\MediaLibrary\Actions\MigrateSpatieMediaToCuratorAction`

### Scheduled commands

- `capell:media-purge-quarantined (daily; manifest declared)`
- `capell:media-rebuild-structured-usage (daily; manifest declared)`

### Console command classes

- `BackfillMediaChecksumsCommand`
- `MigrateSpatieToCuratorCommand`
- `PurgeQuarantinedMediaCommand`
- `RebuildStructuredMediaUsageCommand`

### Manifest contributions

- `admin-page: Capell\MediaLibrary\Manifest\MediaHealthPageContribution`
- `configurator: Capell\MediaLibrary\Manifest\MediaMigrationCommandContribution`
- `health-check: Capell\MediaLibrary\Manifest\MediaLibraryHealthContribution`
- `model: Capell\MediaLibrary\Manifest\CuratorMediaModelContribution`
- `scheduled-job: Capell\MediaLibrary\Manifest\MediaLibraryScheduleContribution`

### Health checks

- `Capell\MediaLibrary\Health\MediaLibraryHealthCheck`

### Blade views

- `packages/media-library/resources/views/admin/media-repair-preview.blade.php`
- `packages/media-library/resources/views/livewire/picture-window.blade.php`


## Data Model

- Required tables: `curator`, `curator_structured_usages`.
- Models: `CuratorMedia`.
- Core record references in migrations: `sites via site_id`, `media via media_id`.
- Migration files: `2026_10_15_000001_create_curator_table.php`, `2026_11_01_000001_add_deleted_at_to_curator_table.php`, `2026_11_14_000001_add_checksum_to_curator_table.php`, `2026_11_14_000002_create_curator_structured_usages_table.php`, `2026_11_19_000001_rename_unprefixed_curator_structured_usages_table.php`, `2026_12_06_000001_shorten_prefixed_media_library_index_names.php`, `2026_12_29_000001_add_removed_in_use_to_curator_table.php`, `2026_12_30_000010_index_the_columns_media_library_looks_up.php`, `2026_12_30_000020_index_the_day_a_file_went_to_quarantine.php`, `2026_12_31_000001_add_the_media_picture_a_copy_came_from_to_curator_table.php`.
- Migration impact: run host migrations through the package install flow before opening package surfaces.
- Deletion/retention behaviour: retention is scheduled through `capell:media-purge-quarantined` (daily; declared in the manifest).

<!-- prettier-ignore-end -->
