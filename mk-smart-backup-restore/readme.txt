=== MK Smart Backup & Restore ===
Contributors: malaykarmakar
Tags: backup, restore, google drive, database backup, automatic backup
Requires at least: 5.8
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automatic daily full-site backups (files + database) to Local Storage and Google Drive, with rolling 3-day retention and one-click restore.

== Description ==

MK Smart Backup & Restore by Malay Karmakar (MK Technology) keeps your WordPress site safe:

* **Automatic daily backups** at a time you choose, in your site timezone, powered by WP-Cron with proper locking so backups never run twice at once.
* **Complete backups** — every website file (WordPress core, themes, child themes, plugins, uploads, configuration) plus the complete database including custom plugin tables.
* **Local Storage and Google Drive** — use either or both. Drive uploads use the official Google Drive API v3 with OAuth 2.0 and resumable chunked uploads.
* **Rolling retention** — keeps the latest 3 successful backups (configurable) and automatically removes older sets from every storage location. Existing backups are never touched while a backup is running or when one fails.
* **One-click restore** with integrity verification, an emergency snapshot of the current site first, and clear recovery instructions if anything goes wrong.
* **Clean admin dashboard** with backup cards, live progress, history, storage status and activity log.
* **Secure by design** — capability checks (manage_options), nonces everywhere, protected storage directory, no public backup URLs, sanitized inputs and escaped output.

== Installation ==

1. Upload the `mk-smart-backup-restore` folder to `/wp-content/plugins/`, or install the plugin ZIP through Plugins → Add New → Upload Plugin.
2. Activate the plugin through the 'Plugins' menu.
3. Open **MK Backup → Dashboard** and press **Backup Now**, or configure **MK Backup → Settings** for automatic daily backups.
4. Optional: create Google Cloud OAuth credentials and connect Google Drive from **MK Backup → Settings**.

== Frequently Asked Questions ==

= Where are local backups stored? =

In `wp-content/uploads/mksbr-backups/`, protected with .htaccess / web.config rules and an index.php. Downloads go through an authenticated admin endpoint only — there are no public URLs.

= What does a backup archive contain? =

A single `mk-backup-YYYY-MM-DD-HH-MM.zip` with all website files, `database.sql`, and `backup-manifest.json` (backup ID, creation date, WordPress and PHP versions, sizes, integrity data).

= How long are backups kept? =

The latest 3 successful backups by default (configurable 1–10). Older sets are removed automatically from local storage and Google Drive.

= Is my Google Drive data safe? =

The plugin only ever reads and writes inside the backup folder it creates, and only deletes files named `mk-backup-*.zip`. It never lists or deletes anything else in your Drive.

= My server says the PHP ZipArchive extension is missing =

Enable the PHP "zip" extension in your hosting PHP settings. If you cannot, the plugin automatically falls back to the zip/unzip command-line tools or to PclZip (bundled with WordPress). The dashboard shows which ZIP engine is active.

== Changelog ==

= 1.0.0 =
* Initial release: automatic daily backups, local + Google Drive storage, rolling 3-day retention, full restore engine with emergency snapshots, admin dashboard.
* ZIP engine fallbacks: works with ZipArchive, zip/unzip command-line tools, or PclZip.
