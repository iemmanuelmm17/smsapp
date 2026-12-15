# XAMPP / Apache hardening

## Public mapping (required)

Apache must serve **only** the application's `public` directory. For a dedicated site, make `public/` the vhost `DocumentRoot` as shown in `apache/xampp-vhost.conf`. To add SMSApp under an existing site without changing its `DocumentRoot`, use `apache/xampp-subdirectory.conf`: it maps `/smsapp/` to `D:/www/smsapp/public/` and sets `SMSAPP_BASE_PATH=/smsapp`. Do not map the repository root or expose `app`, `database`, `config`, `data`, `logs`, or `storage` as aliases or second document roots. The private folders also contain deny-all `.htaccess` files as defense in depth.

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

The tracked `.htaccess` files disable directory listing, route application URLs through `public/index.php`, set security headers, and deny `.sqlite`, `.ini`, `.log`, `.bat`, `.enc`, `.key`, and `.sql` access. Application and configured Apache 403/404/500 responses use generic pages with server-side reference IDs. The subdirectory snippet uses `/smsapp/error.php`; if you choose another mount path, update its three `ErrorDocument` URLs to match that prefix. The public `.htaccess` deliberately avoids a host-root error URL.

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

The first-run installer creates `config/master.key`, `config/settings.enc`, `data/app.sqlite`, and `config/install.lock`. `master.key` is a random 32-byte key used by libsodium secretbox. Keep the key, encrypted settings, and database together in an encrypted, access-controlled backup. Do not place the master key inside a web document root, source repository, or public backup. Restrict access to `logs` because reference IDs map to internal events.

## XAMPP developer-only HTTP mode

HTTP is acceptable only on a local machine for development. Use HTTPS for real users and public webhook URLs. Keep TLS verification enabled for NetSapiens; only disable it temporarily when diagnosing a trusted development certificate problem, and restore it immediately afterward. Do not expose XAMPP's control panel or Adminer/phpMyAdmin to the public internet.
