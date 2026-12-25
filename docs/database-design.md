# Live database design

Status: approved and used by the app.

- `database/migrations/001_initial_schema.sql` creates the tables.
- `database/migrations/002_protect_logs.sql` stops history and the security log being changed.
- `database/migrations/003_people_who_left.sql` adds the last day and reason for people who left, and when a name was removed.
- `database/migrations/004_protect_logs_except_names.sql` lets a name in history be replaced with "Removed person", and nothing else.

Needs MariaDB 10.4+ or MySQL 8.0.16+. Tested on MariaDB 10.4.32 only.

## What the app needs

- **Users:** one company. Super administrators, admins and support staff sign in. Employees who hold assets are a separate list.
- **Registers:** assets are single items. Supplies are counted per site. Licenses have a number of seats.
- **Life of a record:** created, edited, deleted (can be restored), never removed, because its history must stay.
- **Main lookups:** each list, a record's history, assets due for audit, warranties and renewals due, the activity report by date.
- **Expected size (assumed):** up to a few thousand items and some hundred thousand history rows.
- **Personal data:** employee names, account names and IP addresses.

## Tables

| Table | Holds |
|---|---|
| `accounts` | People who can sign in |
| `login_failures` | Failed sign-ins, kept 15 minutes |
| `audit_log` | Sign-ins, account changes and exports, kept one year |
| `sites`, `departments`, `categories`, `suppliers` | Shared lists. License providers are in `suppliers` |
| `employees` | People who hold assets |
| `assets` | One row per asset |
| `supply_items` | One row per SKU: what it is |
| `supply_stocks` | How many of an item are at one site |
| `licenses` | One row per license or subscription |
| `events` | History of every asset, supply and license |
| `schema_migrations` | Which numbered files have been run |

## Decisions

1. **Names are chosen from lists.** Renaming a site changes it everywhere. Values in use cannot be removed, only hidden. Merging moves the records and hides the old name, because history still refers to it.
2. **A SKU is described once.** Name and category belong to the SKU; quantity, cost, supplier and reorder level belong to each site.
3. **Employees can share a name.** An optional employee number tells them apart, and is required once two people share a name.
4. **An asset event records the holder, site and status afterwards,** so past holders can be listed.
5. **Stock events record the quantity before and after,** so usage can be totalled.
6. **Active asset IDs, and SKU plus site, are unique.** A deleted record frees its ID (`is_live`).
7. **One history table** with a link to exactly one asset, stock or license, so the activity report stays one query.
8. **Amounts are pesos only.** Add a currency column if that changes.
9. **License seats stay a number with notes,** as in the app now. Seats per named employee would need one more table.

The Eskima check reports no critical findings. Its remaining warnings are intended: `role` does not need quoting in MySQL or MariaDB, and `is_live` already handles deleted rows. Do not apply its suggestion to make `login_failures.username` unique; it would break the sign-in limit.

## What the app must do

- On every connection: `SET time_zone = '+00:00'` and a strict `sql_mode`, including `STRICT_TRANS_TABLES`. Without strict mode, bad values can be silently changed instead of refused.
- Save a record and its event in one transaction.
- Delete security log entries older than one year. Newer ones are protected by 002.

## Before going live

- Confirm the host's database version, and that it allows triggers. If it does not, skip 002 and 004, and the app must protect the logs itself.
- On the live server, the app's database user gets only SELECT, INSERT, UPDATE, DELETE and TRIGGER (so backups include the triggers). A second user, `update_username` in `config.php`, runs migrations and restores. See [deploy.md](deploy.md).
- MySQL cannot undo a half-finished migration, so take a backup before each one.

Every table and column, and the diagram, are in [database.md](database.md).
