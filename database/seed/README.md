# Seed behavior

The first-run installer creates the first `super_admin` account from the setup form, then `SmsApp\\Database\\Seeder` creates that account's protected system folders (`Inbox`, `Spam`, and `Deleted`). Passwords are never seeded or stored in this directory. Every subsequent user gets the same system-folder seed in the user-management service. SQLite migrations are applied in filename order and recorded in `schema_migrations`.
