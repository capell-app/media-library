# Media Library

<!-- prettier-ignore-start -->

Before you tidy up the media library, you want to know what is in it. The Media Health page lists files missing alt text, the short description a screen reader reads aloud, files nothing uses, and files not updated for 90 days. Each row shows the file's name, size and how many places use it.

You find the page under **System > Site health**, and only the super admin role across all sites can open it. Media Library builds on Curator for uploads and the picker, and developers get a command that copies Spatie Media Library records into Curator and leaves the source files in place. The command does not move the pictures of pages.

From a row you can type alt text in Edit metadata, which needs permission to update media, or move the file to quarantine, which needs the delete permission. Quarantine hides a file from the library but keeps it stored, and after 30 days by default a daily clean-up deletes it for good if nothing uses it by then. Until then you can restore it from the list of files in quarantine. That clean-up needs scheduled tasks running on your server. One button quarantines all the unused files at once, so missing descriptions and unused files can both be dealt with from the same list.

## What it does for you

Media Library is where you keep your images and files in one place and reuse them anywhere on your site. You upload media, search instead of re-uploading, add alt text for accessibility, and pick media when filling in a page or widget.

## Your screens

- **Media Library**: the grid of all your uploaded images and files.
- **The media picker**: the chooser that opens when a page or widget asks for an image.

## What you can do

- Upload images and files.
- Search the library to find media quickly.
- Add alt text to an image.
- Replace a file while keeping it in the same place.
- Record the copyright holder and licence on an image, so it stops appearing in the missing rights report.
- See only the media used on the sites you can work on, in the library and in the picker.
- Choose a picture from Media in the picker as well. You see there the pictures that you see in Media, and private ones are left out.
- Pick existing media when editing a page.

## Where to find it

Go to **Media Library** in the admin, or open it from any image field while editing a page.

## Upload and visibility rules

- Capell media picker fields accept JPEG, PNG, GIF, WebP, SVG, and PDF files up to 10 MB by default. The host application can change both allow-lists and the size limit. A file can be rejected when its detected MIME type, extension, or size does not match those settings.
- SVG uploads are sanitised before use. Scriptable elements, event handlers, unsafe URLs, and external image references are removed. If an SVG stored through Curator cannot be sanitised, its blob is deleted; remove the resulting broken media record before trying a corrected file.
- Do not treat the library as private storage by default. Package-managed uploads default to public visibility, and neither the file nor its Curator metadata is encrypted by this package. Configure private visibility and a private disk before accepting sensitive assets.
- Private media is rendered through a five-minute temporary URL and does not expose a responsive `srcset`. If its disk cannot create temporary URLs, the package returns no public URL instead of falling back to the storage path. Verify the chosen disk before relying on private assets in a page.
- Creating a record through the Curator model queues SHA-256 checksum metadata outside the upload request and retries a failed attempt. Media Health reads the stored checksum to list duplicate files, so run `capell:media-backfill-checksums` once for files uploaded before that and keep a queue worker running. A missing record or unreadable blob is skipped without failing the upload.
- Media referenced only from layout, block or settings JSON counts as usage on the site that owns the record, so the media list and picker show it only to editors of that site. Saving or deleting the record updates the index; `capell:media-rebuild-structured-usage` runs daily, and once when the migration installs the index, to catch writes that skipped model events.
- Folders are the directory a file was uploaded to: the library shows the directory and the picker can browse it. There is no screen for creating or moving folders.
- Each file stores a focal point that renderers can read, but the library has no control for setting it yet, and the package does not generate responsive image variants.

## Media health and cleanup

- **System > Site health > Media health** shows assets with missing alt text, an old `updated_at` timestamp, or no discovered owner reference. Every issue a record carries is reported: a record that is missing alt text, stale, and unused shows all three badges, and the header actions carry the per-issue totals. The timestamp column is labelled **Updated** because that is exactly what it holds; no page-view or last-render signal is tracked.
- Report rows are cached for 60 seconds by default. A correction may therefore take up to the configured cache period to disappear from the report.
- Media health is global rather than site-scoped. `View:MediaHealthPage` opens it; `Delete:MediaHealthPage` additionally reveals and authorises **Move unused media to quarantine** and opens **In quarantine**, the list of files in quarantine with the day each is deleted for good and **Restore**. Give destructive access only to operators who can assess usage across every site.
- Cleanup rechecks current references inside the delete transaction. It retains a record that became attached after the report loaded and keeps a blob that another Curator row shares. If the configured disk is unavailable or file deletion fails, the database row is still removed and the blob can remain for a storage administrator to reconcile.
- Usage is calculated only from configured owner foreign keys or recognised conventional columns. If discovery is disabled and no valid keys are configured, the unused report is deliberately empty and cleanup deletes nothing.
- Every row carries exactly one next action for its most correctable issue: **Edit metadata** fixes missing alt text in place, **Review usage** shows the configured owner references a stale asset actually has (or says usage cannot be checked when no owner foreign keys are configured), and **Delete** guard-deletes a single unused record for an operator with destructive access. A healthy row, or an unused row the current operator cannot delete, gets a read-only **Inspect** action instead, which also reports whether the file is present on its configured disk.
- Filtering to **Unused** when no owner foreign keys are configured shows an explicit "detection unavailable" empty state rather than a bare empty table, so zero results is never read as proof that nothing is unused.

## Migrating from Spatie Media Library

The console command `capell:media-migrate-to-curator` is for an integrator moving existing Spatie records. Run it with `--dry-run` first and review every warning before running without that option. `--collection`, `--owner-type`, and `--chunk` can narrow a large migration.

The Curator table and each owner's `<collection>_id` column must already exist. The migration creates or reuses a Curator row by disk and path, preserves mapped metadata and source-disk visibility, and fills an owner foreign key only when it is currently empty. It does not move or delete the source file or Spatie row.

This backend represents one asset per owner collection, so it is not a gallery migration. Missing owner models or foreign-key columns are warned and skipped. A page keeps its picture in its own settings and has no such column, so the command does not move page pictures: choose those again in the page editor. Processing continues after row-level errors and the command still returns success with warnings, which means a run can be partial. Fix the reported cause and rerun: existing Curator rows are reused and already-filled owner fields are left unchanged.

## Good to know

- Upload images once and reuse them anywhere, instead of re-uploading.
- Add **alt text** so images are accessible and better for search.
- Search the library before uploading, so you don't create duplicates.
- By default, an otherwise healthy asset becomes stale after 90 days without an update.
- Diagnostics verifies that the Curator media backend and shared media field factory are registered; it also reports the health-report and Spatie migration capabilities.

---

For how to use Media Library, see the [admin guide](admin-guide.md).
For developers: see the [README](../README.md).

<!-- prettier-ignore-end -->
