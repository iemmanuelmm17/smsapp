# XAMPP / Apache hardening

## Public mapping (required)

Apache must serve **only** the application's `public` directory. For a dedicated site, make `public/` the vhost `DocumentRoot` as shown in `apache/xampp-vhost.conf`. To add SMSApp under an existing site without changing its `DocumentRoot`, use `apache/xampp-subdirectory.conf`: it maps `/smsapp/` to `D:/www/smsapp/public/` and sets `SMSAPP_BASE_PATH=/smsapp`. Do not map the repository root or expose `app`, `database`, `config`, `data`, `logs`, or `storage` as aliases or second document roots. The `config`, `data`, `database`, `cli`, `logs`, and `storage` folders contain deny-all `.htaccess` files as defense in depth; root rules also deny sensitive file extensions. There is intentionally no deny-all `.htaccess` in `app/`: on the supported root-mapped fallback, `/smsapp/app/...` is also the browser route prefix, and a nested deny can block the parent rewrite before it reaches `public/index.php`. Keep the repository root private and rely on the root rewrite or, preferably, the public-only Alias. These controls do not replace the public-only `DocumentRoot`.

## Exact Apache snippets

Merge the following global directives into `C:/xampp/apache/conf/httpd.conf` (the full comment-ready snippet is in `apache/httpd-security.conf`):

```apache
ServerTokens Prod
ServerSignature Off
TraceEnable Off

# Enable once if not already loaded:
# LoadModule rewrite_module modules/mod_rewrite.so
# LoadModule headers_module modules/mod_headers.so
# LoadModule ssl_module modules/mod_ssl.so

# Include once:
# Include conf/extra/httpd-vhosts.conf
```

Use the vhost in `apache/xampp-vhost.conf` for a dedicated host. For the existing IP/subdirectory deployment, add the `Alias` and `<Directory>` block from `apache/xampp-subdirectory.conf` inside the vhost that currently serves the other sites; keep its existing `DocumentRoot` unchanged. Enable `mod_alias`, `mod_env`, `mod_rewrite`, and `mod_headers`, and allow the tracked `.htaccess` rules in `public/`.

For production, terminate TLS with a valid certificate and redirect HTTP at Apache or a trusted reverse proxy. Apache and PHP error logs should remain in a private location. Set the Apache service account's NTFS permissions explicitly; allow modify access only to the private runtime directories and log directory.

The tracked `.htaccess` files disable directory listing, route application URLs through `public/index.php`, set response security headers, and deny `.sqlite`, `.ini`, `.log`, `.bat`, `.enc`, `.key`, and `.sql` access. Application and configured Apache 403/404/500 responses use generic pages with server-side reference IDs. The subdirectory snippet uses `/smsapp/error.php`; if you choose another mount path, update its three `ErrorDocument` URLs to match that prefix. The public `.htaccess` deliberately avoids a host-root error URL.

## PHP configuration

Merge `php.ini.example` into `C:/xampp/php/php.ini`, then restart Apache. In particular:

```ini
expose_php = Off
display_errors = Off
display_startup_errors = Off
log_errors = On
error_log = "C:/smsapp-private/logs/php-error.log"
zend.exception_ignore_args = On
session.use_strict_mode = 1
session.use_only_cookies = 1
session.use_trans_sid = 0
session.cookie_httponly = 1
session.cookie_samesite = "Strict"
session.gc_maxlifetime = 1800
```

Enable the `pdo_sqlite`, `sodium`, and `curl` extensions. The SQLite library must support FTS5. Install an Argon2id-enabled PHP build. Do not set `display_errors=On` on production.

## Private files and encrypted backups

The first-run installer creates `config/master.key`, `config/settings.enc`, `data/app.sqlite`, and `config/install.lock`. `master.key` is a random 32-byte libsodium key; it encrypts app settings and cached tokens. Phase 8 backup files use a separate random 32-byte key, so neither a copied `.sbak` nor the application master key alone can decrypt the backup package.

1. Create a private directory outside the application and web roots, for example `D:\smsapp-private`, and restrict it to the administrator and the dedicated Task Scheduler identity. Create an external backup key once:

   ```bat
   C:\xampp\php\php.exe D:\www\smsapp\cli\backup-keygen.php --output=D:\smsapp-private\backup.key
   ```

   The parent directory must already exist. Key generation refuses to overwrite an existing file. Keep a separately protected/offline recovery copy of the external key: without it the encrypted `.sbak` files cannot be restored. Losing this backup key does not affect an otherwise intact running installation, whose settings/token encryption uses `config/master.key`.

2. Configure the XAMPP CLI/Task Scheduler identity with `SMSAPP_BACKUP_KEY_FILE=D:\smsapp-private\backup.key`. Do not put the key bytes in a batch file, repository, task arguments, logs, or web root. Grant the task read access to that key and only the necessary read/write access to private app storage.

3. Create and verify a backup:

   ```bat
   C:\xampp\php\php.exe D:\www\smsapp\cli\backup.php
   C:\xampp\php\php.exe D:\www\smsapp\cli\backup.php --verify=smsapp-backup-<timestamp>-<id>.sbak
   ```

   The CLI uses `VACUUM INTO` for a consistent SQLite snapshot, bundles it with `config/settings.enc` and `config/master.key`, encrypts/authenticates chunks using libsodium secretbox and the external key, verifies the result, and publishes only an encrypted `.sbak` under private `storage/backups/`. Temporary plaintext snapshot/package/verification files are created only in private directories, receive restrictive permissions, and are removed in normal completion/error paths. Keep verified backups off-host in encrypted, access-controlled storage as well as the private local directory. The `.sbak` is an SMSApp-specific authenticated format, not a ZIP/SQLite file to open directly.

4. Practice restore into a **new directory outside the application root**; the command never overwrites an existing destination:

   ```bat
   C:\xampp\php\php.exe D:\www\smsapp\cli\backup.php --restore=smsapp-backup-<timestamp>-<id>.sbak --output-dir=D:\smsapp-restore\recovery-test
   ```

   The output directory contains `app.sqlite`, `settings.enc`, `master.key`, and `manifest.json`; it is not a web root. Verify the reported SQLite integrity/foreign-key/migration checks. For a real recovery, stop Apache and background tasks, preserve the current private files, manually copy the three restored files to `data/app.sqlite`, `config/settings.enc`, and `config/master.key`, restore NTFS ACLs, then restart and verify sign-in/provider configuration before resuming tasks. Do not restore over a running installation or mix files from different backup sets.

The Task Scheduler launchers are `scripts/run-backup.bat` and `scripts/run-maintenance-apply.bat`; both expect XAMPP PHP at `C:\xampp\php\php.exe` unless `SMSAPP_PHP_EXE` is set. Run maintenance dry-run (`cli/maintenance.php`) and review retention counts before scheduling the explicit `--apply` launcher. Use a least-privilege task identity, no overlapping instances, private logs, and a documented backup/retention/offsite schedule. Confirm Task Scheduler has the intended environment variable and key ACLs; environment settings from an interactive shell do not necessarily reach a service task. Backup failures use generic CLI errors, so check the task exit code, key ACL, and private storage permissions without recording key material or exception details.

## XAMPP developer-only HTTP mode

HTTP is acceptable only on a local machine for development. Use HTTPS for real users and public webhook URLs. Keep TLS verification enabled for NetSapiens; only disable it temporarily when diagnosing a trusted development certificate problem, and restore it immediately afterward. Do not expose XAMPP's control panel or Adminer/phpMyAdmin to the public internet.
