# MK Smart Backup & Restore

**Author:** Malay Karmakar · **Brand:** MK Technology · **Version:** 1.0.0
**Requires:** WordPress 5.8+, PHP 7.4+. ZIP handling uses the PHP `zip` extension when present, and falls back to the `zip`/`unzip` command-line tools or PclZip otherwise.

A lightweight, secure WordPress plugin that automatically backs up your **entire website — all files and the complete database — every day**, stores it on **Local Storage and/or Google Drive**, keeps the **latest 3 backups**, and lets you **restore** any of them in one click with full integrity verification and an emergency snapshot.

---

## Features

| Area | What you get |
| --- | --- |
| Automatic backups | Daily schedule with a time picker, WordPress timezone aware, WP-Cron with lock + heartbeat so backups never overlap, missed-schedule recovery |
| Backup content | WordPress core, themes & child themes, all plugins, uploads/media, config files, and the full database (all tables incl. custom plugin tables) |
| Storage | Local protected directory **and/or** Google Drive (official Drive API v3, OAuth 2.0, resumable 5 MB chunked uploads) |
| Retention | Rolling keep-latest-3 (configurable 1–10). Cleanup runs only after a verified successful backup; a failed backup never removes anything |
| Manual backup | Prominent **Backup Now** button with live progress and result notifications |
| Restore | Pick any successful backup (local or Drive), automatic integrity verification, emergency snapshot of the current database + wp-config before replacing anything, confirmation required, recovery instructions if interrupted |
| Dashboard | Backup cards, schedule form, history table (date/size/storage/status + Download/Delete), restore management, activity log |
| Notifications | Admin notices + optional email for success, failure, Drive upload, connection problems, cleanup, restore results |
| Security | `manage_options` capability checks, nonces on every action, prepared statements, sanitized/validated input, escaped output, protected storage (no public URLs), tokens encrypted at rest |

## Backup naming & contents

Each backup is a single archive named `mk-backup-YYYY-MM-DD-HH-MM.zip` containing:

- `…` — the complete website files (everything under the WordPress root, minus caches and the backup directory itself)
- `database.sql` — full database dump (structure + data, safe re-import format)
- `backup-manifest.json` — backup ID, creation date, WordPress & PHP versions, table/row/file counts, sizes, integrity information

## Installation

1. Copy the `mk-smart-backup-restore` folder into `/wp-content/plugins/` or upload the plugin ZIP via **Plugins → Add New → Upload Plugin**.
2. Activate the plugin.
3. Open **MK Backup** in the admin menu.

See [INSTALLATION.md](INSTALLATION.md) for detailed instructions, including Google Drive setup.

## Quick start

1. **MK Backup → Dashboard** → press **Backup Now** for an immediate full backup.
2. **MK Backup → Settings** → enable *Automatic backup*, pick a daily time, keep retention at 3.
3. Optional: enter your Google OAuth Client ID/Secret and press **Connect Google Drive**.

## Architecture

```
mk-smart-backup-restore/
├── mk-smart-backup-restore.php      # Plugin header, bootstrap, activation/deactivation
├── uninstall.php                    # Clean uninstall (options + cron; backup files kept)
├── includes/
│   ├── class-mksbr-utils.php            # Locks, progress, history, events, formatting
│   ├── class-mksbr-settings.php         # Settings storage + secret encryption
│   ├── class-mksbr-local-storage.php    # Protected local dir, downloads, disk space
│   ├── class-mksbr-database-engine.php  # Streaming SQL export / chunked import
│   ├── class-mksbr-file-engine.php      # Recursive file scan with exclusions
│   ├── class-mksbr-zip-manager.php      # Archive build/verify/extract (streamed)
│   ├── class-mksbr-gdrive.php           # Drive API v3 + OAuth 2.0 + resumable upload
│   ├── class-mksbr-retention.php        # Rolling keep-N cleanup (local + Drive)
│   ├── class-mksbr-backup-manager.php   # Orchestrates a full backup run
│   ├── class-mksbr-restore-engine.php   # Verify → snapshot → files → database
│   ├── class-mksbr-scheduler.php        # Daily WP-Cron scheduling + maintenance
│   ├── class-mksbr-ajax.php             # AJAX/admin-post endpoints
│   └── class-mksbr-admin.php            # Dashboard + settings UI
└── admin/
    ├── css/mksbr-admin.css
    └── js/mksbr-admin.js
```

## Safety rules implemented

- Never deletes a backup while a new backup or restore is running (lock is checked by retention).
- Never deletes the previous valid backup before the new one completed and verified.
- A failed backup preserves all existing backups.
- Never deletes unrelated Google Drive files — only `mk-backup-*.zip` inside the plugin's own folder.
- ZIP integrity verified (open check + manifest + `database.sql` presence) before any restore.
- Emergency snapshot (database dump + `wp-config.php` + recovery instructions) created before restoration.
- Temporary/backup files are excluded from archives — no recursive backup loops.
- Backup files are never exposed publicly; downloads stream through a capability- and nonce-checked endpoint.

## Frequently asked questions

**Where are backups stored locally?**
`wp-content/uploads/mksbr-backups/` — protected with `.htaccess` (Apache), `web.config` (IIS) and an `nginx.conf` snippet for manual inclusion.

**Does WP-Cron need anything special?**
WP-Cron is used as-is. For very low-traffic sites or exact-time execution, add a real cron job hitting `wp-cron.php?doing_wp_cron` every 5 minutes. The plugin also self-heals missed schedules via its hourly maintenance tick.

**How large a site can it handle?**
Files are archived with `ZipArchive` streaming (no in-memory packing), database rows are exported/imported in 500-row batches, and Drive uploads/downloads use 5 MB chunks — so memory use stays low. Very large sites still need adequate disk space for the archive plus a temp copy.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE) for details (GNU GPL v2 text as used by the WordPress plugin directory).
