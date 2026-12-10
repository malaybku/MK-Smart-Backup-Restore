# Installation & Configuration Guide

MK Smart Backup & Restore — Malay Karmakar / MK Technology

## 1. Requirements

- WordPress 5.8 or newer
- PHP 7.4 or newer with the **ZipArchive** extension (bundled in most PHP builds)
- Write access to `wp-content/uploads/`
- For Google Drive: a Google account and a Google Cloud project (free)

## 2. Install the plugin

### From the WordPress admin
1. Download the plugin ZIP (`mk-smart-backup-restore.zip`).
2. Go to **Plugins → Add New → Upload Plugin**.
3. Choose the ZIP and click **Install Now**, then **Activate**.

### Manually (FTP/SFTP)
1. Unzip the plugin.
2. Upload the `mk-smart-backup-restore` folder to `/wp-content/plugins/`.
3. Activate it in **Plugins**.

On activation the plugin creates the protected storage folder `wp-content/uploads/mksbr-backups/` with `.htaccess`, `web.config` and `index.php` protection files.

## 3. Run your first backup

1. Open **MK Backup → Dashboard** in the admin menu.
2. Click **Backup Now**.
3. Watch the progress bar. When it finishes you will see a success notice, the backup in **Backup History**, and the local storage card updated.

Each backup is stored as `mk-backup-YYYY-MM-DD-HH-MM.zip` (site files + `database.sql` + `backup-manifest.json`).

## 4. Configure automatic daily backups

1. Open **MK Backup → Settings** (or use the form on the Dashboard).
2. Tick **Enable automatic daily backup**.
3. Choose the **daily backup time** — shown and interpreted in your site timezone (Settings → General).
4. Keep **Retention count** at 3 (or set 1–10). The oldest backups are removed automatically once a new backup completes successfully.
5. Click **Save Settings**.

The dashboard card **Next Scheduled Backup** shows the next run time.

> **Tip for low-traffic sites:** WP-Cron only runs when the site receives visits. For exact scheduling add a server cron job:
> `*/5 * * * * curl -s https://example.com/wp-cron.php?doing_wp_cron > /dev/null`
> (or use `WP_CRON_LOCK_TIMEOUT` / a disabled WP-Cron with `DISABLE_WP_CRON`).

## 5. Storage destinations

### Local storage (enabled by default)
Backups are written to `wp-content/uploads/mksbr-backups/`, which is blocked from direct web access. Administrators download backups through the **Download** button in Backup History — there are no public URLs. The dashboard shows free disk space for the volume.

### Google Drive

1. Go to the [Google Cloud Console](https://console.cloud.google.com/) and create (or select) a project.
2. Enable the **Google Drive API** (APIs & Services → Library).
3. Under **APIs & Services → OAuth consent screen**, create a consent screen (External is fine, add yourself as a test user while in testing mode).
4. Under **Credentials → Create credentials → OAuth client ID**, choose **Web application** and add this **Authorized redirect URI** (copy it exactly from the plugin's Settings page):
   `https://your-site.com/wp-admin/admin-ajax.php?action=mksbr_gdrive_callback`
5. Copy the **Client ID** and **Client Secret** into **MK Backup → Settings → Google Drive Authentication** and click **Save Credentials**.
6. Click **Connect Google Drive**, sign in with your Google account, and grant access (offline access is requested so tokens refresh automatically).
7. The plugin creates (or finds) the folder **MK Smart Backups** in your Drive and uploads completed backups there. Change the folder name in Settings if you prefer.

Notes:
- The app requests only the `drive.file` scope: it can see and manage **only files it created**. Nothing else in your Drive is readable or deletable.
- Retention deletes only `mk-backup-*.zip` files inside the plugin's folder, and only when more than the retention count exist.
- Disconnect any time from Settings → **Disconnect Google Drive**. Drive files are kept; the plugin simply stops syncing. Credentials and tokens are removed from the database.

## 6. Restoring a backup

1. Open **MK Backup → Dashboard → Restore Management**.
2. Pick a successful backup (any storage location; Drive backups are downloaded automatically first) and click **Restore**.
3. Read the warning and confirm. The plugin then:
   - verifies archive integrity (manifest + database dump present);
   - creates an **emergency snapshot** of the current database and `wp-config.php`;
   - restores all website files;
   - restores the complete database;
   - reports success or failure with clear messages.
4. Log in again if your session ended, and review the site.

### If a restoration is interrupted or fails

- An emergency snapshot folder is kept in `wp-content/uploads/mksbr-backups/tmp/emergency-*` containing `emergency-database.sql`, `wp-config.php` and `RECOVERY-INSTRUCTIONS.txt`.
- A warning notice with the snapshot path appears in wp-admin.
- Recovery: import `emergency-database.sql` with phpMyAdmin or WP-CLI (`wp db import <file>`), compare `wp-config.php`, then delete the snapshot folder once the site is stable.

## 7. Notifications

Enable email alerts in Settings: backup success, backup failure. Admin notices additionally report Google Drive upload results, connection failures, retention cleanups, and restore results (success/failure), both in wp-admin and in the dashboard activity log.

## 8. Uninstall

Deactivating the plugin clears its cron events and releases locks. Deleting it (which runs `uninstall.php`) removes all plugin settings, history, and tokens. **Backup archive files are intentionally kept** in `wp-content/uploads/mksbr-backups/` so you never lose data — delete the folder manually if you want them gone.

## 9. Troubleshooting

| Symptom | Fix |
| --- | --- |
| "A backup is already running" | Wait; locks auto-expire after 90 minutes. Deactivate/reactivate the plugin to release immediately. |
| "PHP ZipArchive extension is required" / no ZIP engine | Best fix: enable the PHP `zip` extension in your hosting PHP settings (cPanel: Select PHP Version → Extensions → tick `zip`; Ubuntu/Debian: `sudo apt install php-zip && sudo systemctl reload apache2` or `php8.x-fpm`). The plugin also works without it if the `zip`/`unzip` command-line tools exist, or via the bundled PclZip fallback (slower). The dashboard shows which ZIP engine is active. |
| Backup fails creating the archive | Ensure a ZIP engine is available (see above) and the uploads volume has free space (need roughly 2× the archive size). |
| Backups never run | Check **Tools → Site Health → Scheduled events**; verify WP-Cron works (see the cron tip above). |
| Google Drive connect fails | Re-check the redirect URI in Google Cloud (must match exactly), and that the OAuth consent screen includes your account. |
| Drive upload fails on huge files | Chunked resumable uploads handle large files; a persistent failure usually means the PHP `WP_HTTP` timeout is very low or a security plugin blocks outbound PUT requests. |
| Restore replaced wp-config and credentials changed | Use the emergency snapshot's `wp-config.php` to recover the current `DB_*` constants. |
