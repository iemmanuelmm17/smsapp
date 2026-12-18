# Phase 1–9 file index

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
    SettingsValidator.php          Strict validation for app, SMTP, and NetSapiens settings
  Database/
    AuditLog.php                   Field-only audit writes with hashed client metadata
    Connection.php                 PDO SQLite WAL, foreign keys, busy timeout, secure-delete setting
    Migrator.php                   Ordered transactional SQL migration runner
    Seeder.php                     Per-user Inbox/Spam/Deleted folder seed
    SqliteRateLimiter.php          Atomic SQLite outbound request pacing
    SqliteTokenCache.php           Secretbox-encrypted OAuth access/refresh token cache
  Http/
    Request.php                    Normalized request, bounded scalar/list forms/uploads, CSRF/header access
    Response.php                   HTML/JSON/redirect response helpers
    Router.php                     Small method/path router with named parameters, browser POST CSRF gate, and explicit webhook ingress
    SecurityHeaders.php            Central CSP, cache, cross-origin, framing, and HTTPS-only HSTS policy
    View.php                       Escaped server-rendered PHP view wrapper
    Controllers/
      AdminController.php          Super Admin config save and provider checks
      AuthController.php           Login/logout, generic auth failures, successful-login audit
      ContactsController.php       Contact list/CRUD/sync/import/export/merge/groups/share actions
      ConversationExportController.php Owner-scoped text/CSV/PDF and CSRF-protected bulk ZIP downloads
      HomeController.php           Role-protected account overview
      InboxController.php          Authenticated inbox, filters, folder/read actions, and cursor navigation
      InstallerController.php      One-time first-run setup page and failure handling
      MessagingController.php      Scoped subscription controls and bounded reconciliation
      NotificationController.php   Per-owner email preference, queue status, and safe retry actions
      OperationsController.php     Owner reports/CSV and Super Admin operations/reports with role checks
      OutboundController.php       Compose, consent, auto-reply rules, quiet hours, campaigns, private media download/preview
      UserAdminController.php      User create/disable/password reset/NetSapiens link and sender-number actions
      WebhookController.php        Secret-path and correlation-ID validation for provider events
    views/
      admin-config.php             General, SMTP, and NetSapiens configuration plus provider test actions
      admin-users.php              Account list, role/status, password reset and NS links
      contacts.php                 Owner-scoped contact search, CRUD, import/export, groups and shares
      error.php                    Generic reference-ID error screen
      home.php                     Signed-in account summary
      inbox.php                    Folder/filter controls, cached thread, reply link, and private media previews/downloads
      outbound.php                 Composition, campaigns, consent, auto-replies, quiet hours, queue, and delivery controls
      messages.php                 Subscription controls and synchronization status
      notifications.php            Opt-in preference, recent SMTP queue, and retry controls
      reports.php                  Owner-scoped delivery and usage reports/CSV
      admin-operations.php         Super Admin global counts, webhook health, and delivery aggregates
      partials/inbox-action.php    CSRF-protected local folder/read-state form
      installer.php                First Super Admin and initial app settings form
      layout.php                   Shared navigation, CSRF meta tag, flash messages, theme control
      login.php                    Sign-in form
  Operations/
    EncryptedBackupService.php     VACUUM snapshots, authenticated encrypted backup, verification, and safe extraction
    MaintenanceService.php         Dry-run/apply retention purge with transaction rollback
  Reporting/
    OperationsReportService.php    Tenant-scoped dashboard/report aggregates, webhook health, safe CSV
  Messaging/
    AutoReplyRulesService.php      Owner-scoped auto-reply CRUD, keyword, date, and weekly-window validation
    ConversationExportService.php  Owner-scoped chronological text/CSV/PDF snapshots and bounded ZIP creation
    InboxService.php               Tenant-scoped inbox, FTS search, cursors, local actions, and cached private media links
    InboundAutomationService.php   Idempotent STOP/START/HELP and scheduled, scoped auto-reply processing
    MediaStorage.php               Image verification/compression, private storage, owner-scoped message links, previews, and downloads
    OutboundMediaLinker.php         Provider ID and unique recent-send correlation for outbound MMS media
    ProviderMediaImporter.php      Bounded, owner-scoped provider-image imports for private Inbox previews
    MessageSyncService.php         Bounded per-user provider reconciliation
    NativeSmtpTransport.php        STARTTLS/implicit-TLS SMTP, certificate validation, MIME and bounded timeouts
    NotificationService.php        Owner opt-in, deduplicated queue, delivery status, and manual retry limits
    NotificationWorker.php         Atomic claims, bounded pre-DATA retry, and uncertain delivery handling
    OutboundService.php            Sender/consent gates, schedules, campaigns, quiet hours, and controls
    OutboundWorker.php             Atomic claims, throttled sends, safe retries, and uncertain-delivery handling
    PhoneNumber.php                Recipient normalization and bounded group parsing
    QuietHours.php                 IANA-timezone deferral including overnight windows
    SmtpTransport.php              Injectable SMTP delivery boundary for tests
    SubscriptionManager.php        User-scoped subscription CRUD and encrypted callback credentials
    WebhookEventProcessor.php      Encrypted event queue, tenant-scoped cache updates, private provider-media import, outbound media correlation, and notification queueing
  NetSapiens/
    MessagingProviderInterface.php Provider contract for auth, subscriptions, reads, and documented sends
    ProviderMediaFetcherInterface.php Optional safe provider-origin media-fetch capability
    NetSapiensClient.php           v44.4 auth, subscription, session/message, bounded media fetch, send, and retry implementation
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
  .htaccess                         Denies direct web access to SQL migrations/seeds
  migrations/001_core.sql           Accounts, roles, config/audit, token cache, throttle, metadata
  migrations/002_messaging.sql      Full planned messaging, contact, schedule, job and compliance schema
  migrations/003_search.sql         FTS5 message/contact virtual tables and maintenance triggers
  migrations/004_phase2_webhooks.sql Subscription ownership/secrets, event queue state, delete and reconcile metadata
  migrations/005_phase3_inbox.sql    Owner-local read-state override fields
  migrations/006_phase4_outbound.sql Outbound claim/idempotency fields and quiet-hours preferences
  migrations/007_phase5_compliance_autoreplies.sql Inbound automation deduplication and scheduled-reply linkage
  migrations/008_phase6_contacts.sql Contact cache, private groups, app-level grants, and tenant triggers
  migrations/009_phase7_notifications.sql Opt-in SMTP notification preferences, queue, indexes, and owner triggers
  migrations/010_phase8_operations.sql Webhook payload-purge timestamp and retention index
  migrations/011_message_media_links.sql Provider-message correlation and owner-scoped outbound media links
  migrations/012_outbound_message_dependencies.sql MMS-before-SMS dependency for image-plus-text sends
  migrations/013_private_provider_media_import.sql Bounded provider-image import attempts for private Inbox previews
  migrations/014_shared_identity_foundation.sql Dormant provider identity and membership foundation
  migrations/015_queued_sender_attribution.sql Queued-message initiator snapshots
  migrations/016_many_identity_membership_foundation.sql Prepares many-to-many identity membership (disabled)
  seed/README.md                    Documents first-user/system-folder seed behavior
public/
  .htaccess                         Front-controller rewrite, file-extension denies, and security headers
  index.php                         Public front controller and bootstrap failure handler
  error.php                         Generic Apache 403/404/500 page plus private reference log
  assets/css/app.css                Shared page-specific layouts and admin/report styling
  assets/css/inbox.css              Responsive mailbox, message thread, and media attachment UI
  assets/css/outbound.css           Compose/campaign workspace, consent, scheduling, and delivery controls
  assets/js/app.js                  Theme persistence, inbox shortcuts, provider checks, and image preview/compression
cli/worker.php                    CLI-only bounded outbound and auto-reply worker entry point
cli/notification-worker.php        CLI-only bounded SMTP notification worker with safe disabled-mode exit
cli/maintenance.php                Dry-run by default; explicit bounded retention cleanup and WAL checkpoint
cli/backup-keygen.php              Creates a separate random 32-byte external backup key without overwrite
cli/backup.php                     Creates, verifies, or safely extracts authenticated encrypted backups
cli/.htaccess                      Denies direct web access if the project root is exposed
scripts/run-outbound-worker.bat    Windows Task Scheduler launcher using XAMPP PHP
scripts/run-notification-worker.bat Windows Task Scheduler launcher for SMTP notification cycles
scripts/run-backup.bat             Encrypted backup launcher; requires external key-file environment setting
scripts/run-maintenance-apply.bat  Explicit maintenance apply launcher; review dry-run before scheduling
logs/.htaccess                     Denies HTTP access to private logs
logs/.gitkeep                      Keeps the private log directory tracked without runtime log data
storage/.htaccess                  Denies HTTP access to storage
storage/.gitkeep                   Keeps the storage root tracked without runtime files
storage/backups/.htaccess          Denies HTTP access to backups
storage/media/.htaccess            Denies HTTP access to media

tests/
  run.php                           Dependency-free Phase 1–9 regression suite (CLI only)
  Fakes/FakeHttpTransport.php       In-memory HTTP response driver for API contract tests
  Fakes/FakeMessagingProvider.php   In-memory provider fake for subscription, sync, and send tests
  Fakes/FakeSmtpTransport.php       In-memory SMTP fake with programmable retry/uncertain failures
  Fakes/MemoryTokenCache.php        Non-persistent cache fake for adapter tests
  Fakes/NoopRateLimiter.php         No-wait limiter fake for adapter tests
docs/
  FILE-INDEX.md                     This file
  PHASE-1.md                        Phase 1 architecture baseline and constraints
  PHASE-2.md                        Webhook, subscription, cache, and reconciliation behavior
  PHASE-3.md                        Inbox, local folders, FTS search, threads, and read-state limits
  PHASE-4.md                        Outbound provider contract, consent, queue semantics, and Windows worker
  PHASE-5.md                        Inbound compliance keywords, auto-reply priorities, schedules, and cooldowns
  PHASE-6.md                        Contacts, provider sync, CSV, groups, and app-level shares
  PHASE-7.md                        Opt-in SMTP queue/worker, secure media, exports, ZIP, and acceptance boundary
  PHASE-8.md                        Reporting, retention, encrypted backup/restore, and acceptance boundary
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
storage/media/{owner-id}/            Private original, compressed, and thumbnail images used by sends and owner downloads
storage/backups/                     Private encrypted `.sbak` outputs; runtime data remains untracked
```

`public/errors/` is not required: both application and Apache error responses are generated by `public/error.php` or the front controller so each can include a reference ID.
