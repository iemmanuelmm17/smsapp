# Phase 1–5 file index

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
      Request.php                    Normalized request, bounded JSON body/forms/uploads, CSRF/header access
    Response.php                   HTML/JSON/redirect response helpers
    Router.php                     Small method/path router with named parameters, browser POST CSRF gate, and explicit webhook ingress
    View.php                       Escaped server-rendered PHP view wrapper
    Controllers/
      AdminController.php          Super Admin config save and provider checks
      AuthController.php           Login/logout, generic auth failures, successful-login audit
      HomeController.php           Role-protected account overview
      InboxController.php          Authenticated inbox, filters, folder/read actions, and cursor navigation
      InstallerController.php      One-time first-run setup page and failure handling
      MessagingController.php      Scoped subscription controls and bounded reconciliation
      OutboundController.php       Compose, consent, auto-reply rules, quiet hours, campaigns, private media preview
      UserAdminController.php      User create/disable/password reset/NetSapiens link and sender-number actions
      WebhookController.php        Secret-path and correlation-ID validation for provider events
    views/
      admin-config.php             General and NetSapiens config form plus test actions
      admin-users.php              Account list, role/status, password reset and NS links
      error.php                    Generic reference-ID error screen
      home.php                     Signed-in account summary
      inbox.php                    Folder/filter controls, keyset-paged session list, cached thread, reply link
      outbound.php                 Composer, consent records, auto-reply editor, quiet hours, queue and campaigns
      messages.php                 Subscription controls and synchronization status
      partials/inbox-action.php    CSRF-protected local folder/read-state form
      installer.php                First Super Admin and initial app settings form
      layout.php                   Shared navigation, CSRF meta tag, flash messages, theme control
      login.php                    Sign-in form
  Messaging/
    AutoReplyRulesService.php      Owner-scoped auto-reply CRUD, keyword, date, and weekly-window validation
    InboxService.php               Tenant-scoped inbox, FTS search, cursors, folder/read-state actions
    InboundAutomationService.php   Idempotent STOP/START/HELP and scheduled, scoped auto-reply processing
    MediaStorage.php               Image verification, server compression, private storage, and owner previews
    MessageSyncService.php         Bounded per-user provider reconciliation
    OutboundService.php            Sender/consent gates, schedules, campaigns, quiet hours, and controls
    OutboundWorker.php             Atomic claims, throttled sends, safe retries, and uncertain-delivery handling
    PhoneNumber.php                Recipient normalization and bounded group parsing
    QuietHours.php                 IANA-timezone deferral including overnight windows
    SubscriptionManager.php        User-scoped subscription CRUD and encrypted callback credentials
    WebhookEventProcessor.php      Encrypted event queue, deduplication, and tenant-scoped cache updates
  NetSapiens/
    MessagingProviderInterface.php Provider contract for auth, subscriptions, reads, and documented sends
    NetSapiensClient.php           v44.4 auth, subscription, session/message, send, and retry implementation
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
  migrations/004_phase2_webhooks.sql Subscription ownership/secrets, event queue state, delete and reconcile metadata
  migrations/005_phase3_inbox.sql    Owner-local read-state override fields
  migrations/006_phase4_outbound.sql Outbound claim/idempotency fields and quiet-hours preferences
  migrations/007_phase5_compliance_autoreplies.sql Inbound automation deduplication and scheduled-reply linkage
  seed/README.md                    Documents first-user/system-folder seed behavior
public/
  .htaccess                         Front-controller rewrite, file-extension denies, and security headers
  index.php                         Public front controller and bootstrap failure handler
  error.php                         Generic Apache 403/404/500 page plus private reference log
  assets/css/app.css                Responsive accessible light/dark design system
  assets/js/app.js                  Theme persistence, inbox shortcuts, provider checks, and image preview/compression
cli/worker.php                    CLI-only bounded outbound and auto-reply worker entry point
cli/.htaccess                      Denies direct web access if the project root is exposed
scripts/run-outbound-worker.bat    Windows Task Scheduler launcher using XAMPP PHP
logs/.htaccess                     Denies HTTP access to private logs
logs/.gitkeep                      Keeps the private log directory tracked without runtime log data
storage/.htaccess                  Denies HTTP access to storage
storage/.gitkeep                   Keeps the storage root tracked without runtime files
storage/backups/.htaccess          Denies HTTP access to backups
storage/media/.htaccess            Denies HTTP access to media

tests/
  run.php                           Dependency-free Phase 1–5 regression suite (CLI only)
  Fakes/FakeHttpTransport.php       In-memory HTTP response driver for API contract tests
  Fakes/FakeMessagingProvider.php   In-memory provider fake for subscription, sync, and send tests
  Fakes/MemoryTokenCache.php        Non-persistent cache fake for adapter tests
  Fakes/NoopRateLimiter.php         No-wait limiter fake for adapter tests
docs/
  FILE-INDEX.md                     This file
  PHASE-1.md                        Phase 1 architecture baseline and constraints
  PHASE-2.md                        Webhook, subscription, cache, and reconciliation behavior
  PHASE-3.md                        Inbox, local folders, FTS search, threads, and read-state limits
  PHASE-4.md                        Outbound provider contract, consent, queue semantics, and Windows worker
  PHASE-5.md                        Inbound compliance keywords, auto-reply priorities, schedules, and cooldowns
  TESTING.md                        Automated/manual checks for implemented and later phases
  XAMPP-HARDENING.md                Apache, php.ini, NTFS, and key backup setup
```

Runtime-created and intentionally untracked after installation:

```text
config/master.key                    32-byte libsodium key; never expose or commit
config/settings.enc                  Encrypted Super Admin settings
config/install.lock                  One-time installer lock marker
data/app.sqlite                      SQLite database plus -wal/-shm during use
logs/app.log                         Private redacted structured application log
storage/media/{owner-id}/            Private original, compressed, and thumbnail images for Phase 4
storage/backups/                     Private scheduled backups for later phases
```

`public/errors/` is not required: both application and Apache error responses are generated by `public/error.php` or the front controller so each can include a reference ID.
