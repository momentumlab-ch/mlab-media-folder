# Changelog

## [3.7.0] - 2027-01-01

### Added
- Merge duplicates (Pro, administrators). In the view "Duplicates", choose the file that stays. A preview lists every place that will change; then all references to the copy point to the original and the copy goes to the trash. Covers blocks, classic content, shortcodes, Elementor, Divi content, featured images, WooCommerce galleries and downloads, ACF fields, terms, profiles, logo, icon and theme settings.
- Undo for 30 days, or until WordPress empties the trash if that is earlier. Places that were changed since then stay as they are and are named.
- Action `mlab_media_folder_references_changed` after a merge or undo, for example to clear a page cache.

### Safety
- Every new value is checked before it is written: the copy must be gone and all other references unchanged. Otherwise nothing is changed and the place is listed for changing by hand. This applies to widgets, settings of other plugins, stored PHP objects, links to the attachment page, upload addresses on other hosts (filter `mlab_media_folder_merge_hosts` for a CDN) and fields whose meaning is not certain.
- The old values are saved first. If something changes in between, everything is taken back. An interrupted merge can be undone.
- No merge for files with different image rights or languages, and for pages that are open in the editor.

## [3.6.0] - 2027-01-01

### Added
- "Upload folder" in the media library. A folder from the computer is uploaded with its subfolders, by button or by dropping it onto the grid. Existing folders with the same name are used. A preview lists files WordPress does not allow. Files go through the normal upload, so naming rules, GPS removal and image sizes apply. Not offered on phones, which cannot choose folders.
- "Edit details" for several files: caption, description and tags. Empty fields stay unchanged, tags are added.
- Personal favourites per user and website: button in the Inspector, view in the library and filter in the media window.
- "Undo" after moving files in the list view.

### Changed
- An upload or a deleted file no longer restarts the checks for missing files and duplicates. Only the changed file is read; the complete check repeats once a week in the background and keeps its results meanwhile.
- The background check reads as many files as fit into 10 seconds instead of 10 files per run.
- Much faster search for duplicates and faster file search in large libraries. Slow counters are kept for up to five minutes on websites without an object cache and refreshed after every change.

### Fixed
- A file whose only copy is in the trash no longer counts as a duplicate.
- Files can no longer be dropped onto saved views.
- A background check that the server ended in the middle continues by itself.

## [3.5.0] - 2027-01-01

### Added
- Delete preview. All delete buttons of the media library, the list view and the media window first show where a file is used, with links. For a selection, only the files without a known usage can be deleted. WordPress still deletes the files with its own rights and checks.
- Usage index for blocks, classic content, Elementor, Divi, shortcodes, featured images, WooCommerce galleries and downloads, ACF fields, terms, user profiles, menus, widgets, logo, icon and theme settings. It recognises IDs and addresses, including generated sizes, scaled and edited images. Known places are checked again right before a delete; on websites with up to 2000 posts all content is searched once more.
- Media trash, on by default. Files deleted by hand go to the trash in the grid, the list view, the media window and the REST API. Deletes by other plugins stay as they are. Setting under "Deleting files"; with `MEDIA_TRASH` in `wp-config.php` WordPress does the same itself.
- Final deletes of files in use need the confirmation of the dialog, also in the REST API (409). The automatic emptying of the trash keeps them. Filter `mlab_media_folder_protect_used_files`.
- Filters `mlab_media_folder_usage_ids` and `mlab_media_folder_usage_ignored_post_types`.

### Changed
- The usage check reads only what changed instead of the whole website after each upload or saved page. It repeats the full check every 30 days.
- The Inspector and the "Origin" field list all known places.
- The plugin has one own table, `mlab_mf_usage`. It is removed together with the plugin.

### Removed
- The code of the withdrawn view "Potentially unused".

## [3.4.0] - 2027-01-01

### Added
- Pro: "Download as ZIP" in the folder menu. Contains the uploaded originals of the folder and its subfolders, as far as the user may see them. The archive is streamed without a temporary file. Filter `mlab_media_folder_zip_max_bytes` changes the limit of 2 GB (at most about 4 GB).
- Pro: folder gallery. Shows the current images of a folder as a block, an Elementor widget, a Divi 4 module or with the shortcode `[mlab_folder_gallery folder="12"]`. Uses the gallery and the lightbox of WordPress, so the theme design applies. Existing galleries keep working without Pro.
- A gallery of a restricted folder only appears when somebody with access chose the folder. Restricted subfolders and files that are also in another restricted folder stay out. Divi offers only folders without a restriction.
- Images in a folder gallery count as used in the usage audit. Action `mlab_media_folder_gallery_changed` for page caches.

## [3.3.0] - 2027-01-01

### Added
- Pro: image rights. Source, licence and "usable until" per file, for one file in the Inspector or for a selection. Smart View "Rights expire" lists files from 30 days before the date, earliest first. Nothing is hidden or deleted. Filter `mlab_media_folder_rights_notice_days` changes the lead time.
- Notice when an uploaded file is already in the library, with "Show existing", "Delete new upload" and "Keep both". Uploads are never blocked, and files the user may not see are not mentioned. Filter `mlab_media_folder_duplicate_upload_max_bytes` limits the file size (default 200 MB, 0 turns it off).
- Create a folder structure from an indented list or from an export file (up to 500 folders). Existing folders are reused, so an import can be repeated. Restrictions that cannot be taken over are listed.

### Changed
- The folder export notes whether a folder was restricted.
- The background audit also compares large pictures by their unscaled original.

## [3.2.0] - 2027-01-01

### Added
- Describe images one by one: a dialog shows one image and one field, saves with Enter and continues. Images can be skipped or marked as decoration, which removes them from "No alt text". With Pro and an API key it offers a suggestion.
- Smart View "Large files": files from 1 MB, largest first. Filter `mlab_media_folder_large_file_bytes` changes the limit.
- Pro: "Replace file" in the Inspector. The new file must have the same type and takes over the address of the old one. Image sizes are created again, and sizes that no longer exist keep working with the new content. If a step fails or the server stops, the old files are put back. Files used by several entries are refused.
- Action `mlab_media_folder_file_replaced` for cache and CDN plugins.

## [3.1.0] - 2027-01-01

### Security
- Folder restrictions are enforced centrally: capabilities for reading, editing and deleting a file, every attachment query in the admin, the core media REST API (also for visitors), media dialogs and XML-RPC.
- Core term screens, XML-RPC term calls and raw media fields can no longer change folders or assign files past the folder rules.
- Authors can only rename, move and delete folders they created. Folders from before 3.1.0 have no stored creator and can be changed by editors and administrators.
- Only administrators can delete a restricted folder or move a folder out of a restricted one; a warning explains who sees the files afterwards.
- A file in several folders is accessible only if all of them are. Folder restrictions are no longer optional in queries with an OR condition.
- Search and the entry counter no longer include restricted files.

### Added
- The rebuild of existing image sizes returns. It creates only the smaller sizes from the uploaded original, keeps the main file, its URL and the original, keeps a size when the new file is not smaller, and removes replaced files together with the image.
- Filter `mlab_media_folder_manage_others_capability`.

### Fixed
- "Remove GPS metadata" had no effect. The location is now removed from all generated sizes including the scaled main file. Uploaded originals stay unchanged and still contain it.
- "Remove all metadata" keeps the colour profile, so colours do not change.
- "Recent uploads" and saved views by age or uploader did not filter in the list view.
- Folder counters were outdated after moving files.
- Visitors were treated as locked out of unrestricted folders once any restriction existed.

### Changed
- The website itself is not restricted: pages keep showing images from restricted folders, and uploaded files stay public by URL.

## [3.0.2] - 2027-01-01

### Fixed
- The settings page stopped halfway with a fatal error and could not be saved.
- Clicking a file in the grid did nothing. It now shows the details in the Inspector; "Edit details" opens the native WordPress view for alt text, title and deletion.
- "Bulk select" selects files by click again; the Inspector no longer intercepts clicks there.
- Inspector and AI suggestion routes failed on every request. They now require edit rights for the file and access to its folder.
- Load errors in the Inspector and errors when applying AI metadata are shown instead of being ignored.
- Folders, bulk select and uploads into the open folder keep working after the details of a file were opened.
- The workspace header shows the folder mark and name; the logo image shipped with 3.0.1 is damaged and did not load.
- Saving the settings no longer gives every folder without a colour the default colour.

### Removed
- "Potentially unused" is withdrawn until page builders, plain links and theme settings are checked: it listed files that are in use.
- "Rebuild optimized derivatives" is withdrawn: it lost the link to the uploaded original and changed the main file URL. A rebuild still in progress stops.

### Development
- Regression tests cover every REST callback, the naming preview, the folder colour and clicks in the grid.

## [3.0.1] - 2026-11-16

### Fixed
- Reworked the Media Library into the approved integrated three-column workspace instead of placing a separate toolbar above the native page.
- Desktop Inspector is now the right workspace column rather than a fixed browser-edge overlay; tablet/mobile keeps the bottom-sheet behaviour.
- Third-party WordPress/plugin notices remain above and outside the MomentumLab workspace.

### Changed
- The workspace header now uses the approved full MomentumLab Media Folder logo asset.
- Header, sidebar, central Media Library, selection Inspector and floating bulk bar now follow the approved MomentumLab mock more closely.


## [3.0.0] - 2026-11-16

### Added
- Unified Media Library workspace with MomentumLab branding, Montserrat-first typography, global folder/media search and an optional right-side Inspector.
- Responsive mobile folder drawer and Inspector bottom sheet while preserving native WordPress behaviour when Inspector mode is off.
- Free Smart Views for recent uploads and conservatively detected potentially-unused media, backed by a resumable usage audit.
- Pro entitlement gates through MomentumLab Core / License Server using `mlab-media-folder-pro`; all existing 2.x functionality remains Free.
- Customer-owned OpenAI metadata workflow with encrypted BYOK credentials, suggestion-first approval, glossary/replacement rules, blocked terms and bounded bulk/background automation.
- Pro upload Naming Rules using token patterns such as `%companyname%`, `%folder%`, `%imagename%`, `%date%` and `%counter%`.
- Private media tags, Pro role/user folder permissions with inherited rules, folder colours and folder duplication.
- Pro saved Dynamic Views for media type, uploader, age and audited minimum file size.
- Non-destructive migration from HappyFiles, current FileBird tables and the legacy FileBird taxonomy, with resumable background assignment batches and progress state for large libraries.
- Portable JSON export of the Media Folder hierarchy, colors and role rules for backup/documentation.
- Opt-in image optimization for generated WordPress derivatives: Free WebP; Pro AVIF, derivative metadata privacy and explicit background rebuild of existing derivatives.
- Additional regression tests for naming, feature gates, encrypted secrets and usage-reference parsing.

### Changed
- Sidebar information architecture now presents Smart Views separately from real folders.
- MomentumLab visual language uses the gold ring/folder mark, gold selection accents and Montserrat-first typography.
- Folder and Smart View counts use a permission-aware generation cache instead of recomputing every aggregate on each request.
- Bulk AI and image rebuild work is processed in bounded background batches rather than blocking the Media Library.

### Security
- Pro folder permissions are enforced server-side in direct folder filters, media queries, counts, global search, Inspector, AI endpoints and upload assignment.
- Stored folder restrictions remain enforced if the Pro entitlement expires or the license service is temporarily unavailable; licensing can disable editing, never security.
- AI credentials are encrypted at rest and can be supplied from `wp-config.php` instead of the database.
- Manual AI never changes metadata until the user explicitly applies a suggestion; bulk AI preserves existing alt text.
- Image optimization never automatically replaces or deletes uploaded originals in 3.0.
- Uninstall always removes credentials, AI state and automation data even when folder data retention is enabled.
- Third-party WordPress notices are kept outside the MomentumLab workspace.

### Compatibility
- Existing 2.4 folder assignments, media URLs, upload URLs, Media Health data model and standalone/Core update paths remain compatible.
- Existing attachments are never renamed automatically; Naming Rules apply only before storing new uploads.

All notable changes to MomentumLab Media Folder (called MomentumLab Media Folders up to 1.1.6) are documented here.
The project follows [Semantic Versioning](https://semver.org/): MAJOR for breaking changes, MINOR for new features, PATCH for fixes.

## [2.4.0] - 2026-11-16

### Added
- Resumable full-library missing-file audit using bounded WP-Cron batches with persisted progress.
- Incremental SHA-256 content fingerprint audit, so duplicate copies with different file names can be found after the background scan completes.
- Media Health status in the Media Library with separate file/content progress and a capability- and nonce-protected “Scan again” action.
- Executable path-safety regression tests plus PHP 8.0–8.4 and JavaScript syntax checks in CI.
- WordPress Coding Standards and PHP compatibility checks through Composer tooling.

### Changed
- Completed full-library audit results drive the “File missing” task; the bounded synchronous scan remains the safe fallback while the initial audit is incomplete.
- “Duplicates” now includes both attachments pointing to the same physical file and different files with identical SHA-256 content. Only true shared-file entries are hidden from the normal library.
- Attachment details show related entries for both same-path and same-content duplicates.
- MomentumLab visual refinement uses the brand accent, Montserrat fallback, larger tap targets, improved focus states and reduced-motion support.
- When MomentumLab Core reports that it manages `mlab-media-folder`, the built-in GitHub updater stands down so the License Server/Core update path is the single source of updates.

### Security and reliability
- Attachment paths are normalized and rejected when absolute, traversal-based, URL-based or otherwise outside the uploads directory.
- Missing-file checks fail safely when the uploads directory is unavailable.
- Disabled/offloaded filesystem checks settle into a disabled audit state instead of rescheduling forever.
- Shared physical files remain protected during attachment deletion.
- Audit jobs are scheduled on activation/upgrade, cleared on deactivation and fully removed with audit fingerprints on uninstall.
- Release creation is blocked unless plugin header, version constant and `Stable tag` match.

## [2.3.1] - 2026-11-14

### Changed
- The media library screen (grid and list) shows each file once. Entries whose file is missing on the server are hidden, and when several entries point to the same file only the entry with the lowest ID is listed. The folder counters, "All files" and the "To do" views "Unfiled", "No alt text" and "Not in a page" count exactly these images, so a counter always equals the images shown. The views "Duplicates" and "File missing" still list the hidden entries so they can be cleaned up. The tooltip of "All files" shows both numbers.
- The media dialogs of the editor are not affected: they keep listing every entry, so a post can still open any entry it uses. Only requests with the new query key `mlab_clean` (sent by the library screen) hide entries.
- `Folders::totals()` also returns `entries` (the number of library entries).

### Fixed
- Moving the kept entry of a duplicate group to the trash (or restoring it) updated the hidden entries only after up to an hour. The scan is now cleared on trash and restore.

## [2.3.0] - 2026-11-14

### Added
- "Duplicates" view under "To do": entries (attachments) that point to the same file in the uploads folder. The media library lists database entries, not files, so the same image appears once per entry. The "Origin" field names the other entries that share the file.
- "File missing" view under "To do": entries whose file is no longer in the uploads folder. Only the newest 5000 entries are checked (filter `mlab_media_folder_missing_scan_limit`); files stored outside the server are skipped (filter `mlab_media_folder_check_missing_files` turns the check off). The scan is cached for one hour and cleared when a file is added or deleted.
- Query values `duplicate` and `missing`; the media dialogs offer both in the folder filter.

### Fixed
- Deleting an entry also deleted the file on disk, even when another entry still used it, which left the other entry with a broken image. The file is now kept while another entry points to it.

## [2.2.0] - 2026-11-14

### Added
- A workflow in the folder panel. "Next step" points to the first task that still has files. The "To do" list has three views with counts: "Unfiled", "No alt text" (images with an empty alt text) and "Not in a page" (files that were not uploaded to a page or post). A note above the files says where the files were found and what to do, with a way back to all files.
- "Origin" field in the attachment details (grid, dialogs, edit screen): who uploaded the file and when, the page or post it was uploaded to, the posts it is the featured image of, its folder path and open tasks (no folder, no alternative text).
- "Move to…" in the selection bar. It moves the selected files without dragging, so it works on touch screens.
- "Undo" after moving files. The REST response of `POST /assign` now also contains `previous` (file ID => folder before the move).
- Search field above the folders (shown from 8 folders), arrow-key navigation in the folder list, an empty state with a hint when there are no folders.
- The folder filter of the media dialogs offers the views "No alt text" and "Not in a page". Query values `noalt` and `unattached` next to `none`.

### Changed
- New look following Apple's Human Interface Guidelines: sections like a Finder sidebar, filled selection in the accent colour, soft surfaces, tap targets of 44 points on touch screens, "reduce motion" respected.
- Deleting a folder is confirmed next to the folder instead of in a browser dialog.
- Error message now says what to do ("Check your connection and try again.").

### Fixed
- Moving more than 500 files at once moved only the first 500 without saying so. The move now runs in blocks and reports files that were skipped for lack of permission.
- The counts did not refresh after alternative text or other details were saved in the grid.
- "Not in a page" and "No alt text" cannot be used as drop targets; uploads made while such a view is open no longer send it as a folder.

## [2.1.1] - 2026-10-17

### Fixed
- The bar at the bottom of the grid could stay on screen after "Bulk select" was switched off. It now follows the select mode itself and no longer relies on one event of the media library.
- "Select all" switches on bulk select if it is off, so the selection is visible.
- Selecting by dragging no longer depends on the exact markup around the grid, and the browser's own image drag is switched off while a selection is dragged.
- Dragging files onto a folder no longer shows the "Drop files to upload" notice of the media library.

### Changed
- Documented which drags select and which move: with "Bulk select" on, a drag that starts on a file selects files; with it off, dragging a file moves it to a folder, and a drag that starts between files switches bulk select on.

## [2.1.0] - 2026-10-17

### Added
- Select several files in the grid by dragging across them with the mouse button held down. The drag can start on a file or in the space between files and switches on "Bulk select". The page scrolls along when the pointer reaches the top or bottom edge, and Esc cancels the selection made by that drag.
- A bar at the bottom of the grid while "Bulk select" is on: number of selected files, "Select all" (every file of the open folder, loading the rest first), "Delete permanently" or "Move to Trash" for the whole selection, and "Cancel". It runs core's own bulk action, so core's confirmation, the trash setting and user permissions apply.

### Changed
- Dragging a selected file onto a folder still moves the whole selection; outside "Bulk select" dragging a file works as before.

### Removed
- The move from the old plugin name (`mlab-media-folders`, up to 1.1.6): the code that removed the old plugin, the bridge archive that releases carried for it, and the old version option. All sites run 2.0.0 or newer. The old constant `MLAB_MF_KEEP_DATA` is still honoured on uninstall.

## [2.0.0] - 2026-10-17

### Changed
- The plugin is now called "MomentumLab Media Folder". Slug, folder, main file and text domain are `mlab-media-folder` (before: `mlab-media-folders`). The GitHub repository is `momentumlab-ch/mlab-media-folder`.
- The plugin files sit at the root of the repository, and the release archive `mlab-media-folder-<version>.zip` can be uploaded to WordPress as is.
- Breaking for developers: the filters `mlab_media_folders_use_capability`, `mlab_media_folders_manage_capability` and `mlab_media_folders_update_repository` are now `mlab_media_folder_*`. The REST namespace `mlab-media-folders/v1` is now `mlab-media-folder/v1`. The constant `MLAB_MF_KEEP_DATA` is now `MLAB_MEDIA_FOLDER_KEEP_DATA`; the old name is still honoured.

### Added
- Automatic move from the old plugin: sites on 1.1.6 get a small bridge release under the old name, which installs and activates the new plugin and removes the old one. If the new plugin is uploaded by hand instead, it deactivates and removes the old one itself. The old plugin's uninstall routine never runs, so folders and file assignments stay. The auto-update setting carries over.

## [1.1.6] - 2026-10-17

### Fixed
- Folder counts showed files that had been deleted or moved to the trash. Counts are now taken from the files that actually exist, not from the stored term count.
- Deleting files in the grid view now updates the folder counts without a page reload.

### Added
- "Media Folders by MomentumLab" below the folder panel links to momentumlab.ch.

## [1.1.5] - 2026-10-10

### Changed
- Tested with WordPress 7.1.3.

### Fixed
- The update list showed "Compatibility with WordPress: not tested". The update check now passes "Tested up to", "Requires at least" and "Requires PHP" from the release's readme.txt to WordPress.

## [1.1.4] - 2026-10-10

### Added
- Plugin icon (SVG, 128 and 256 px PNG in `assets/images/`), shown under Dashboard > Updates and in the details dialog.

## [1.1.3] - 2026-10-10

### Changed
- The update check keeps the GitHub answer for 1 hour instead of 12, so a new release shows up with WordPress' next update check instead of up to 12 hours later.
- Releases are now published automatically when a new version lands on `main` (no tag needed).

## [1.1.2] - 2026-10-10

### Fixed
- "View details" on the Plugins page no longer says "Plugin not found" when no newer GitHub release exists. The dialog is built from the installed plugin (description, requirements, full changelog) and adds the notes of a newer release when there is one.

## [1.1.1] - 2026-10-10

### Fixed
- The "Enable auto-updates" link now shows on the Plugins page even when no newer release exists or GitHub cannot be reached. Previously WordPress only offered it once a GitHub release had been found.

## [1.1.0] - 2026-10-10

### Added
- Automatic updates from the GitHub releases of `momentumlab-ch/wp-media-folder`: WordPress shows new versions under Dashboard > Updates and on the Plugins page, with release notes under "View details". One-click updates and auto-updates work as for any other plugin.
- Filter `mlab_media_folders_update_repository` to point the update check at another repository.

## [1.0.2] - 2026-10-10

### Added
- Collapse button that shrinks the folder panel to a narrow strip.
- Resizable folder panel: drag the right edge (180 to 480 px), use the arrow keys on the handle, double-click to reset. Width and collapsed state are stored per browser.

### Changed
- Default panel width reduced from 260 px to 220 px.
- The panel stays next to the files down to 782 px (previously it stacked above them below 960 px); stacked, it is limited to 240 px height.

## [1.0.1] - 2026-10-10

### Fixed
- New uploads now appear right away (with progress) while a folder is selected; previously the grid only showed them after a page reload.
- "All files" removes the folder argument instead of sending an empty one.
- Refreshing the grid after moving files no longer uses a cache-busting prop that stopped upload tracking.

## [1.0.0] - 2026-10-10

### Added
- Private hierarchical taxonomy `mlab_media_folder` for attachments.
- Folder sidebar on the media library (grid and list view): nested tree, counts, "All files" and "Unfiled".
- Create, rename, move (drag and drop) and delete folders. Deleting moves files and subfolders up one level.
- Drag and drop of single or multiple files onto folders.
- Uploads go into the open folder.
- Folder filter in all media dialogs and a folder field in the attachment details.
- REST API `mlab-media-folders/v1` with capability checks and input validation.
- German translations (de_DE, de_CH).
- Uninstall routine (opt out with `MLAB_MF_KEEP_DATA`).
