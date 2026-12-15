# Phase 1 file index

```text
.gitignore                         Excludes keys, encrypted config, SQLite state, logs, and generated storage
.htaccess                          Routes a project subdirectory through public/ and blocks private files
README.md                          Phase scope, XAMPP setup, API references, test command, roadmap
php.ini.example                    PHP/session/log hardening directives
apache/
  httpd-security.conf              Global Apache version/signature/trace hardening and module notes
  xampp-vhost.conf                 Dedicated XAMPP virtual host with public-only DocumentRoot
  xampp-subdirectory.conf          Public-only /smsapp Alias for the existing IP/site
app/
  Application.php                  Front controller routes, dependency wiring, safe errors/headers
  bootstrap.php                    Small class autoloader, runtime check, private directory/session initialization
  Config/
    SettingsRepository.php         Encrypted JSON configuration and masked secret helper
    SettingsValidator.php          Strict validation for app and NetSapiens settings
  Database/
    AuditLog.php                   Field-only audit writes with hashed client metadata
    Connection.php                 PDO SQLite WAL, foreign keys, busy timeout
    Migrator.php                   Ordered transactional SQL migration runner
    Seeder.php                     Per-user Inbox/Spam/Deleted folder seed
    SqliteRateLimiter.php          Atomic SQLite outbound request pacing
    SqliteTokenCache.php           Secretbox-encrypted OAuth access/refresh token cache
  Http/
    Request.php                    Normalized request, scalar POST values, CSRF/header access
    Response.php                   HTML/JSON/redirect response helpers
    Router.php                     Small method/path router with named route parameters and POST CSRF gate
    View.php                       Escaped server-rendered PHP view wrapper
    Controllers/
      AdminController.php          Super Admin config save and provider checks
      AuthController.php           Login/logout, generic auth failures, successful-login audit
      HomeController.php           Role-protected account overview
      InstallerController.php      One-time first-run setup page and failure handling
      UserAdminController.php      User create/disable/password reset/NetSapiens link actions
    views/
      admin-config.php             General and NetSapiens config form plus test actions
      admin-users.php              Account list, role/status, password reset and NS links
      error.php                    Generic reference-ID error screen
      home.php                     Signed-in account summary
      installer.php                First Super Admin and initial app settings form
      layout.php                   Shared navigation, CSRF meta tag, flash messages, theme control
      login.php                    Sign-in form
  NetSapiens/
    MessagingProviderInterface.php Provider contract for the adapter boundary
    NetSapiensClient.php           v44.4 API version/API-key/OAuth/refresh/retry implementation
    NetSapiensException.php        Sanitized adapter exception type
    RateLimiterInterface.php       Provider request pacing abstraction
    TokenCacheInterface.php        Encrypted token cache abstraction
    DTO/
      ApiVersion.php               Typed API version response
      ConnectionTestResult.php     Safe connection-test result
      HttpResponse.php             Transport response with case-normalized header access
      TokenData.php                Internal access/refresh/expiry data
      TokenTestResult.php          Safe auth-test result
    Transport/
      CurlHttpTransport.php        cURL HTTPS transport with TLS and redirect controls
      HttpTransportInterface.php  Injectable transport boundary for tests
      TransportException.php      Sanitized low-level transport failure
  Security/
    Auth.php                       Current-user/session/role checks and logout
    Csrf.php                       Session-backed synchronizer tokens
    InstallerService.php           First-run validation and atomic account seeding
    LoginThrottle.php              Hashed-key login lockout counter
    PasswordHasher.php             Argon2id hash/verify/rehash operations
    SessionManager.php             Strict, HttpOnly, SameSite session startup
  Support/
    Crypto.php                     libsodium secretbox key and authenticated encryption
    Flash.php                      One-use session flash messages
    Html.php                       HTML escaping helper
    HttpException.php              Safe public HTTP error metadata
    Logger.php                     Private structured log with sensitive-key filtering
    Paths.php                      Application root, private runtime paths, and subdirectory URL mount
    RequestContext.php             Random error reference ID per request
    functions.php                  Global HTML escaping and app URL helpers
config/.htaccess                   Denies HTTP access to keys/settings/install lock
data/.htaccess                     Denies HTTP access to SQLite state
database/
  migrations/001_core.sql           Accounts, roles, config/audit, token cache, throttle, metadata
  migrations/002_messaging.sql      Full planned messaging, contact, schedule, job and compliance schema
  migrations/003_search.sql         FTS5 message/contact virtual tables and maintenance triggers
  seed/README.md                    Documents first-user/system-folder seed behavior
public/
  .htaccess                         Front-controller rewrite, file-extension denies, and security headers
  index.php                         Public front controller and bootstrap failure handler
  error.php                         Generic Apache 403/404/500 page plus private reference log
  assets/css/app.css                Responsive accessible light/dark design system
  assets/js/app.js                  Theme persistence, async provider tests, wait cursor behavior
logs/.htaccess                     Denies HTTP access to private logs
logs/.gitkeep                      Keeps the private log directory tracked without runtime log data
storage/.htaccess                  Denies HTTP access to storage
storage/.gitkeep                   Keeps the storage root tracked without runtime files
storage/backups/.htaccess          Denies HTTP access to backups
storage/media/.htaccess            Denies HTTP access to media

tests/
  run.php                           Dependency-free Phase 1 regression suite (CLI only)
  Fakes/FakeHttpTransport.php       In-memory HTTP response driver for API contract tests
  Fakes/MemoryTokenCache.php        Non-persistent cache fake for adapter tests
  Fakes/NoopRateLimiter.php         No-wait limiter fake for adapter tests
docs/
  FILE-INDEX.md                     This file
  PHASE-1.md                        Implemented architecture and constraints
  TESTING.md                        Automated/manual and later-phase acceptance checklist
  XAMPP-HARDENING.md                Apache, php.ini, NTFS, and key backup setup
```

Runtime-created and intentionally untracked after installation:

```text
config/master.key                    32-byte libsodium key; never expose or commit
config/settings.enc                  Encrypted Super Admin settings
config/install.lock                  One-time installer lock marker
data/app.sqlite                      SQLite database plus -wal/-shm during use
logs/app.log                         Private redacted structured application log
storage/media/                       Private media for later phases
storage/backups/                     Private scheduled backups for later phases
```

`public/errors/` is not required: both application and Apache error responses are generated by `public/error.php` or the front controller so each can include a reference ID.
