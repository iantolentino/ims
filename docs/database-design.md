# Live database design

Status: approved and used by the app.

- `database/migrations/001_initial_schema.sql` creates the tables.
- `database/migrations/002_protect_logs.sql` stops history and the security log being changed.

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

1. **Names are chosen from lists.** Renaming a site changes it everywhere. Values in use cannot be removed, only hidden.
2. **A SKU is described once.** Name and category belong to the SKU; quantity, cost, supplier and reorder level belong to each site.
3. **Employees can share a name.** An optional employee number tells them apart.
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

- Confirm the host's database version, and that it allows triggers. If it does not, skip 002 and the app must protect the logs itself.
- MySQL cannot undo a half-finished migration, so take a backup before each one.

## Diagram

```mermaid
erDiagram
  schema_migrations {
    varchar version PK
    datetime applied_at
  }
  accounts {
    bigint id PK
    varchar username UK
    varchar display_name
    varchar password_hash
    varchar role
    boolean is_active
    int session_version
    datetime reset_requested_at "optional"
    datetime disabled_at "optional"
    datetime created_at
    datetime updated_at
  }
  login_failures {
    bigint id PK
    varchar username
    varchar ip_address
    datetime failed_at
  }
  audit_log {
    bigint id PK
    bigint account_id FK "optional"
    varchar actor_name
    varchar action
    varchar detail
    varchar ip_address
    datetime created_at
  }
  sites {
    bigint id PK
    varchar name UK
    boolean is_active
    datetime created_at
    datetime updated_at
  }
  departments {
    bigint id PK
    varchar name UK
    boolean is_active
    datetime created_at
    datetime updated_at
  }
  categories {
    bigint id PK
    varchar name UK
    boolean is_active
    datetime created_at
    datetime updated_at
  }
  suppliers {
    bigint id PK
    varchar name UK
    boolean is_active
    datetime created_at
    datetime updated_at
  }
  employees {
    bigint id PK
    varchar employee_code UK "optional"
    varchar full_name
    boolean is_active
    datetime created_at
    datetime updated_at
  }
  assets {
    bigint id PK
    varchar asset_code
    varchar serial_number "optional"
    varchar name
    bigint category_id FK "optional"
    varchar brand "optional"
    varchar model "optional"
    varchar specifications "optional"
    bigint employee_id FK "optional"
    bigint department_id FK "optional"
    bigint site_id FK "optional"
    varchar room "optional"
    varchar status
    varchar item_condition "optional"
    decimal purchase_cost "optional"
    bigint supplier_id FK "optional"
    varchar invoice_number "optional"
    date warranty_expires_on "optional"
    varchar notes "optional"
    int row_version
    datetime created_at
    datetime updated_at
    datetime deleted_at "optional"
    tinyint is_live "optional"
  }
  supply_items {
    bigint id PK
    varchar sku UK
    varchar name
    bigint category_id FK "optional"
    datetime created_at
    datetime updated_at
  }
  supply_stocks {
    bigint id PK
    bigint supply_item_id FK
    bigint site_id FK
    int quantity
    int reorder_level
    bigint supplier_id FK "optional"
    decimal unit_cost "optional"
    varchar notes "optional"
    int row_version
    datetime created_at
    datetime updated_at
    datetime deleted_at "optional"
    tinyint is_live "optional"
  }
  licenses {
    bigint id PK
    varchar name
    bigint provider_id FK
    bigint site_id FK "optional"
    int seats_total "optional"
    int seats_assigned
    varchar assignment_notes "optional"
    decimal cost "optional"
    varchar billing_frequency "optional"
    date renews_on "optional"
    date expires_on "optional"
    varchar document_reference "optional"
    varchar notes "optional"
    int row_version
    datetime created_at
    datetime updated_at
    datetime deleted_at "optional"
  }
  events {
    bigint id PK
    bigint asset_id FK "optional"
    bigint supply_stock_id FK "optional"
    bigint license_id FK "optional"
    varchar event_type
    text detail
    bigint employee_id FK "optional"
    bigint site_id FK "optional"
    varchar asset_status "optional"
    int quantity_before "optional"
    int quantity_after "optional"
    bigint account_id FK "optional"
    varchar actor_name
    datetime created_at
  }
  accounts |o--o{ audit_log : "account_id"
  categories |o--o{ assets : "category_id"
  employees |o--o{ assets : "employee_id"
  departments |o--o{ assets : "department_id"
  sites |o--o{ assets : "site_id"
  suppliers |o--o{ assets : "supplier_id"
  categories |o--o{ supply_items : "category_id"
  supply_items ||--o{ supply_stocks : "supply_item_id"
  sites ||--o{ supply_stocks : "site_id"
  suppliers |o--o{ supply_stocks : "supplier_id"
  suppliers ||--o{ licenses : "provider_id"
  sites |o--o{ licenses : "site_id"
  assets |o--o{ events : "asset_id"
  supply_stocks |o--o{ events : "supply_stock_id"
  licenses |o--o{ events : "license_id"
  employees |o--o{ events : "employee_id"
  sites |o--o{ events : "site_id"
  accounts |o--o{ events : "account_id"
```
