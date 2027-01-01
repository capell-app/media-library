# Changelog

All notable changes to `capell-app/media-library` will be documented in this file.

## Unreleased

- A picture from the library no longer ends a page in an error on an application that refuses reading missing database columns.
- The window that opens from "Add image" shows the pictures in Media too, in one list with the newest first. It said "No Files in the library" while Media was full. Search and "Show more" go through all of them, and a picture is found by its description as well. Run the new migration; until then the window shows only what it showed before.
    - Choosing a picture makes a copy for the page, with its description, caption, credit and focal point. Choosing the same picture again uses the first copy.
    - Media says on which pages, layouts and widgets a picture chosen this way is used, and does not delete it while it is in use. Pages of sites that you may not see are only counted. This needs a Core that shows where a picture is used. Pages that were saved before this update are counted after the next daily run, or at once with `php artisan capell:media-rebuild-structured-usage`.
    - Replacing a picture in Media renews it on those pages too, at the same address. When that fails, the pages keep the old picture and you are told so. A copy that got a file of its own is left as it is.
    - You see only the pictures of your own sites, as in Media, and so it is with the copies. Private pictures are not offered.
    - When a page moves to another site and its picture is deleted later, the copy stays with the site the page moved to.
    - A site can duplicate its own page when a colleague put a picture from another site in its text.
    - Descriptions are copied in the main language of the site. Those in further languages are not copied.
    - One limit stays for now. A picture that you upload in the window does not appear in Media yet.
- A file uploaded in the window keeps its name, made fit for an address: `Harbour view (2).jpg` becomes `harbour-view-2.jpg`. It got a random name before. Two files with the same name stay two, also when two people add them at the same moment.
- The window has larger pictures with their names, a button to upload when there are no pictures yet, and says what it could not find or add.
- **Media health** has a list **In quarantine**: the files that were removed from the library, the day each is deleted for good, and **Restore**. It opens for whoever may delete media. Run the new migration.
- On an ordinary installation the filter **Unused asset** lists the files that the button counted, and **Review usage** names the pages, layouts and widgets that use a file. Both said that this could not be checked.
- Media health opens in a library with thousands of files that need attention. It stopped with a database error.
- A PDF or another document is no longer listed as a picture without alt text.
- `capell:media-migrate-to-curator` also takes the files of Capell's own records, which it skipped. It does not move the pictures of pages: a page keeps its picture in its settings.
- A draft of the visual editor on a shared layout is kept when it only repeats pictures that are live already.
- Somebody may copy a layout of all sites with the files it names. A file that only a waiting draft of the visual editor names counts as used.
- Media health remembers for a day that no other table names a file, instead of reading every table's columns each time. Deleting files always looks again.
- A page picture chosen from the library shows on the page, in lists and cards, and when the page is shared. Needs the Core release that reads it. The small square sizes are cut around the focal point of the picture, and a share card gets the whole address of it.
- A picture with a focal point can be renamed and removed again. Both stopped with an error after the file was moved or deleted, and pages that showed the picture were left with a broken one.
- A picture that only an article or another kind of page uses counts as used. Media health listed it as unused, and deleting it there took it off the article.
- Lists, clean-ups and links between tables find their rows through an index. Run the new migration.
- A file is chosen from the library of the sites you work on, in a picture field, in the window to choose a file, and in text and blocks. A picture that a page already shows stays.
- A site counts as a user of a file when somebody chose the file there. A number in the text no longer counts.
- A picture chosen in a page's draft counts as in use before the draft is live. Media health no longer lists it as unused, and the clean-up of deleted files keeps it. The number of uses in Media health also counts files that stand in blocks, layouts and settings.
- People who write pages can add photos. Adding a photo now always asks for the permission to create media, also in the window to choose a photo, and Curator 5.6.13 or newer is required for that. Author, Editor and Administrator come with the permission, and the update changes no role. If one of them has lost it, "Reset permissions" on that role gives back everything the role comes with. A role you made yourself needs "Create" under Media to add photos.
- Long names and several issues in the table of Media health wrap, so the actions of a file stay on the screen.
- The window to choose a photo opens on a site that has no picture token (`CURATOR_GLIDE_TOKEN`). It answered with an error as soon as the library held a photo. Installing the package now writes a token of the site's own, and never replaces one that is there. A site without one uses a token made from its application key.
- The window to choose a photo gives the photos the room, with the upload box beside them, or below them on a phone. On a site without an admin theme of its own the photos stood in a strip as wide as a finger.
- A library file on a live page follows the same review as the page: only somebody who may publish there can change, delete or restore it. Files that only drafts use, and new uploads, stay open to everybody who may edit media.
- Media health now shows "No media to review" when its table is empty instead of "No curator medias".
- A picture that is removed from the library keeps its file as long as it can be restored. The file was deleted at once, so a restored picture was an empty frame. It goes when the picture goes for good, after 30 days (`quarantine_retention_days`). Until then the file can still be opened by whoever knows its address.
- A picture that you remove although something uses it stays removed. After 30 days it came back by itself on the page that named it. A picture that nothing used when it was removed still comes back if something names it again before then. Run `php artisan capell:upgrade` with this update; until then such a picture still comes back.
- A picture from the library that you take away from a widget, or a background that you set to none, is gone for visitors after the save. The save said that it worked, and the picture stayed.
- A picture that is restored, or made public again, shows on the pages that visitors opened in the meantime. Those stored pages stayed without it.
- The menu on a photo in the window that chooses one can be clicked, and the question before a removal shows its words there. The photo took the click, and the question had only its buttons.
- **Delete** says beforehand that a file is in use, and that the file can be opened at its address until it is deleted for good.
- Pictures of widgets and sections count as in use, so Media health no longer offers them as unused. A `config/capell/media-library.php` that you published needs no change for it.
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
