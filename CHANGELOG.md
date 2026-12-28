# Changelog

All notable changes to `capell-app/media-library` will be documented in this file.

## Unreleased

- Long names and several issues in the table of Media health wrap, so the actions of a file stay on the screen.
- The window to choose a photo opens on a site that has no picture token (`CURATOR_GLIDE_TOKEN`). It answered with an error as soon as the library held a photo. Installing the package now writes a token of the site's own, and never replaces one that is there. A site without one uses a token made from its application key.
- The window to choose a photo gives the photos the room, with the upload box beside them, or below them on a phone. On a site without an admin theme of its own the photos stood in a strip as wide as a finger.
- A library file on a live page follows the same review as the page: only somebody who may publish there can change, delete or restore it. Files that only drafts use, and new uploads, stay open to everybody who may edit media.
- Media health now shows "No media to review" when its table is empty instead of "No curator medias".
- Changed the admin URL of the Media Library library resource from `/admin/curator-media` to `/admin/media-library/curator-media`, so every package route surface starts with the package segment. Bookmarks and Filament route names such as `filament.admin.resources.curator-media.index` become `filament.admin.resources.media-library.curator-media.index`. No redirects are provided from the old URLs.

- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.
- Documented the `owner_foreign_keys` config shape and covered configured owner FK columns in both media health and orphan query tests.
- Added configurable upload validation for `addMediaFromUploadedFile()` (`allowed_mime_types`, `allowed_extensions`, and `max_upload_kb`) so package callers cannot store unchecked executable or oversized uploads.
- Media health rows now expose a translated issue label (`missing_alt`, `stale`, or `unused`) and the stale threshold uses `capell.media_library.stale_after_days` instead of a hardcoded 90 days.

## 2026-06-03

- Orphan cleanup now deletes the underlying storage file in addition to the database row, while leaving files still referenced by another Curator record on the same disk and path untouched.
- Upload visibility is now configurable: `addMediaFromUploadedFile()` accepts an explicit `public`/`private` visibility and otherwise defaults to `capell.media_library.default_visibility` (public unless overridden). Private uploads store to the `local` disk.
- The Spatie-to-Curator migration now preserves the source disk's configured visibility instead of forcing every migrated asset to public.
- Replaced the empty `MediaLibraryHealthCheck` stub with real diagnostics: Curator backend registration, presence of the `curator` table, and owner-foreign-key configuration.
- Shipped a publishable `config/media-library.php` (`owner_foreign_keys`, `default_visibility`, `stale_after_days`) merged under `capell.media_library`.
- Updated marketplace summary, package description, and screenshot manifest.
