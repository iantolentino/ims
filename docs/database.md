# Database guide

What every table and column means. The reasons behind the design are in [database-design.md](database-design.md).

## Rules that apply everywhere

- **Times are UTC.** The app shows Philippine time. Columns ending in `_on` are plain dates.
- **Amounts are Philippine pesos.** There is no currency column.
- **Deleting hides.** Assets, supplies and licenses get a `deleted_at` date and can be restored. Nothing in the app removes them for good.
- **Rows in use cannot be removed.** Every link refuses it (`ON DELETE RESTRICT`), so history always points at something.
- **One company.** Every signed-in person sees every record. What they may do depends on their role.
- **Names are not case-sensitive.** Except for employees, accents do not count either: `Pena` and `Peña` are the same site.

## Tables

### People who sign in

#### `accounts`

One person who can sign in, or a request for an account.

**Written by:** `public/authentication/login.php`, `public/settings.php`. Pending requests can be rejected, which deletes the row. Other accounts are deactivated, never deleted.

| Column | Type | Required | Meaning | Personal data |
|---|---|---|---|---|
| `id` | bigint unsigned | Yes | Row number |  |
| `username` | varchar(50) | Yes | Sign-in name, 3 to 50 characters, not case-sensitive | Yes |
| `display_name` | varchar(100) | Yes | Name shown in the app | Yes |
| `password_hash` | varchar(255) | Yes | bcrypt hash, never the password |  |
| `role` | varchar(20) | Yes | `superadmin`, `admin` or `support`. What each may do is in `authentication/common.php` |  |
| `is_active` | boolean | Yes | 1 when the person may sign in |  |
| `session_version` | int unsigned | Yes | Goes up to sign the person out everywhere |  |
| `reset_requested_at` | datetime | No | Set while a password reset is waiting |  |
| `disabled_at` | datetime | No | When it was deactivated. Empty and not active means a pending request |  |
| `removed_at` | datetime | No | When the name and username were replaced, a year or more after it was deactivated |  |
| `created_at` | datetime | Yes | When it was added (UTC) |  |
| `updated_at` | datetime | Yes | When it last changed (UTC), set by the database |  |

#### `login_failures`

One failed sign-in. Rows older than 15 minutes are removed at the next attempt.

**Written by:** `public/authentication/login.php`, `public/settings.php`.

| Column | Type | Required | Meaning | Personal data |
|---|---|---|---|---|
| `id` | bigint unsigned | Yes | Row number |  |
| `username` | varchar(255) | Yes | As typed, so it may not be a real account | Yes |
| `ip_address` | varchar(45) | Yes | Address it came from | Yes |
| `failed_at` | datetime | Yes | When (UTC) |  |

#### `audit_log`

One security event: a sign-in, an account or list change, or an export.

**Written by:** `audit()` in `authentication/common.php`. Cannot be changed. Entries older than one year are removed by the daily backup.

| Column | Type | Required | Meaning | Personal data |
|---|---|---|---|---|
| `id` | bigint unsigned | Yes | Row number |  |
| `account_id` | bigint unsigned | No | Who did it. Empty when nobody was signed in → `accounts` |  |
| `actor_name` | varchar(160) | Yes | Their name at the time | Yes |
| `action` | varchar(100) | Yes | What happened, for example `Signed in` |  |
| `detail` | varchar(500) | Yes | More about it | Yes |
| `ip_address` | varchar(45) | Yes | Address it came from | Yes |
| `created_at` | datetime | Yes | When it was added (UTC) |  |

### Shared lists

#### `employees`

One person who can hold assets. Separate from `accounts`.

**Written by:** `listId()` in `backend/records.php` when a new name is typed, `backend/lists.php` (Settings, Lists) and `backend/people.php` (Settings, People who left).

| Column | Type | Required | Meaning | Personal data |
|---|---|---|---|---|
| `id` | bigint unsigned | Yes | Row number |  |
| `employee_code` | varchar(50) | No | Employee number. Required once two people share a name | Yes |
| `full_name` | varchar(200) | Yes | Name. Capital letters do not matter, accents do | Yes |
| `is_active` | boolean | Yes | 0 hides the name from forms. People with a `left_on` are hidden too |  |
| `left_on` | date | No | Last day at the company. Set under Settings, People who left | Yes |
| `left_reason` | varchar(20) | No | `Resigned`, `AWOL` or `Terminated`. Super administrators only | Yes, sensitive |
| `removed_at` | datetime | No | When the name was replaced with "Removed person" |  |
| `created_at` | datetime | Yes | When it was added (UTC) |  |
| `updated_at` | datetime | Yes | When it last changed (UTC), set by the database |  |

#### `sites`

One location. Used by assets, supplies and licenses.

**Written by:** Same as `employees`.

| Column | Type | Required | Meaning | Personal data |
|---|---|---|---|---|
| `id` | bigint unsigned | Yes | Row number |  |
| `name` | varchar(200) | Yes | Unique name |  |
| `is_active` | boolean | Yes | 0 hides the name from forms |  |
| `created_at` | datetime | Yes | When it was added (UTC) |  |
| `updated_at` | datetime | Yes | When it last changed (UTC), set by the database |  |

#### `departments`

One department. Used by assets.

**Written by:** Same as `employees`.

| Column | Type | Required | Meaning | Personal data |
|---|---|---|---|---|
| `id` | bigint unsigned | Yes | Row number |  |
| `name` | varchar(200) | Yes | Unique name |  |
| `is_active` | boolean | Yes | 0 hides the name from forms |  |
| `created_at` | datetime | Yes | When it was added (UTC) |  |
| `updated_at` | datetime | Yes | When it last changed (UTC), set by the database |  |

#### `categories`

One category. Shared by assets and supply items.

**Written by:** Same as `employees`.

| Column | Type | Required | Meaning | Personal data |
|---|---|---|---|---|
| `id` | bigint unsigned | Yes | Row number |  |
| `name` | varchar(200) | Yes | Unique name |  |
| `is_active` | boolean | Yes | 0 hides the name from forms |  |
| `created_at` | datetime | Yes | When it was added (UTC) |  |
| `updated_at` | datetime | Yes | When it last changed (UTC), set by the database |  |

#### `suppliers`

One company: a supplier of assets or supplies, or a license provider.

**Written by:** Same as `employees`.

| Column | Type | Required | Meaning | Personal data |
|---|---|---|---|---|
| `id` | bigint unsigned | Yes | Row number |  |
| `name` | varchar(200) | Yes | Unique name |  |
| `is_active` | boolean | Yes | 0 hides the name from forms |  |
| `created_at` | datetime | Yes | When it was added (UTC) |  |
| `updated_at` | datetime | Yes | When it last changed (UTC), set by the database |  |

### Records

#### `assets`

One physical item.

**Written by:** `public/index.php` through `backend/changes.php`.

| Column | Type | Required | Meaning | Personal data |
|---|---|---|---|---|
| `id` | bigint unsigned | Yes | Row number |  |
| `asset_code` | varchar(200) | Yes | Shown as Asset ID. Unique among active assets |  |
| `serial_number` | varchar(200) | No | Maker's serial number |  |
| `name` | varchar(200) | Yes | Item name |  |
| `category_id` | bigint unsigned | No | Category → `categories` |  |
| `brand` | varchar(200) | No | Brand |  |
| `model` | varchar(200) | No | Model |  |
| `specifications` | varchar(2000) | No | Free text |  |
| `employee_id` | bigint unsigned | No | Who has it now. Must be empty when in storage → `employees` | Yes |
| `department_id` | bigint unsigned | No | Department → `departments` |  |
| `site_id` | bigint unsigned | No | Where it is → `sites` |  |
| `room` | varchar(200) | No | Room at that site |  |
| `status` | varchar(20) | Yes | `In storage`, `In use`, `Under repair`, `Retired` or `Lost`. In use needs an employee, department or room; the app checks this, the database does not |  |
| `item_condition` | varchar(200) | No | Shown as Condition, free text |  |
| `purchase_cost` | decimal(19,4) | No | Pesos |  |
| `supplier_id` | bigint unsigned | No | Bought from → `suppliers` |  |
| `invoice_number` | varchar(200) | No | Invoice or purchase order |  |
| `warranty_expires_on` | date | No | Last day of the warranty. Reminds 90 days before |  |
| `notes` | varchar(2000) | No | Free text |  |
| `row_version` | int unsigned | Yes | Goes up on every save, so an older edit form is refused. Stock movements do not raise it |  |
| `created_at` | datetime | Yes | When it was added (UTC) |  |
| `updated_at` | datetime | Yes | When it last changed (UTC), set by the database |  |
| `deleted_at` | datetime | No | When it was deleted (UTC). Empty means active |  |
| `is_live` | tinyint | Calculated | Calculated: 1 when active, empty when deleted. Lets an ID be used again after deletion |  |

#### `supply_items`

One kind of supply. All sites that stock it share this row.

**Written by:** `createRecord()` and `changeRecord()` in `backend/records.php`.

| Column | Type | Required | Meaning | Personal data |
|---|---|---|---|---|
| `id` | bigint unsigned | Yes | Row number |  |
| `sku` | varchar(200) | Yes | Shown as Item ID / SKU. Unique |  |
| `name` | varchar(200) | Yes | Item name |  |
| `category_id` | bigint unsigned | No | Category → `categories` |  |
| `created_at` | datetime | Yes | When it was added (UTC) |  |
| `updated_at` | datetime | Yes | When it last changed (UTC), set by the database |  |

#### `supply_stocks`

How many of one item are at one site. One row in the Supplies list.

**Written by:** `public/index.php` through `backend/changes.php`.

| Column | Type | Required | Meaning | Personal data |
|---|---|---|---|---|
| `id` | bigint unsigned | Yes | Row number |  |
| `supply_item_id` | bigint unsigned | Yes | The item → `supply_items` |  |
| `site_id` | bigint unsigned | Yes | The site. One active row per item and site → `sites` |  |
| `quantity` | int unsigned | Yes | Whole units on hand. Changed only by Receive, Issue and Adjustment |  |
| `reorder_level` | int unsigned | No | Low-stock alert at or below this. Empty means no alert |  |
| `supplier_id` | bigint unsigned | No | Bought from → `suppliers` |  |
| `unit_cost` | decimal(19,4) | No | Pesos per unit |  |
| `notes` | varchar(2000) | No | Free text |  |
| `row_version` | int unsigned | Yes | Goes up on every save, so an older edit form is refused. Stock movements do not raise it |  |
| `created_at` | datetime | Yes | When it was added (UTC) |  |
| `updated_at` | datetime | Yes | When it last changed (UTC), set by the database |  |
| `deleted_at` | datetime | No | When it was deleted (UTC). Empty means active |  |
| `is_live` | tinyint | Calculated | Calculated: 1 when active, empty when deleted. Lets an ID be used again after deletion |  |

#### `licenses`

One software license or subscription.

**Written by:** `public/index.php` through `backend/changes.php`.

| Column | Type | Required | Meaning | Personal data |
|---|---|---|---|---|
| `id` | bigint unsigned | Yes | Row number |  |
| `name` | varchar(200) | Yes | License name. Does not have to be unique |  |
| `provider_id` | bigint unsigned | Yes | The company, in `suppliers` → `suppliers` |  |
| `site_id` | bigint unsigned | No | Site that uses it → `sites` |  |
| `seats_total` | int unsigned | No | Seats bought. Empty when not known |  |
| `seats_assigned` | int unsigned | Yes | Seats in use. Never more than the total |  |
| `assignment_notes` | varchar(2000) | No | Who uses it, as free text | Yes |
| `cost` | decimal(19,4) | No | Pesos per billing period |  |
| `billing_frequency` | varchar(200) | No | Free text, for example Annual or Monthly |  |
| `renews_on` | date | No | Next renewal. Reminds 90 days before |  |
| `expires_on` | date | No | Last day it works |  |
| `document_reference` | varchar(200) | No | Where the contract is kept |  |
| `notes` | varchar(2000) | No | Free text |  |
| `row_version` | int unsigned | Yes | Goes up on every save, so an older edit form is refused. Stock movements do not raise it |  |
| `created_at` | datetime | Yes | When it was added (UTC) |  |
| `updated_at` | datetime | Yes | When it last changed (UTC), set by the database |  |
| `deleted_at` | datetime | No | When it was deleted (UTC). Empty means active |  |

### History

#### `events`

One thing that happened to one asset, supply or license.

**Written by:** `addEvent()` in `backend/records.php`, in the same transaction as the change. Cannot be changed or deleted.

| Column | Type | Required | Meaning | Personal data |
|---|---|---|---|---|
| `id` | bigint unsigned | Yes | Row number |  |
| `asset_id` | bigint unsigned | No | The asset. Exactly one of these three is filled → `assets` |  |
| `supply_stock_id` | bigint unsigned | No | The supply record → `supply_stocks` |  |
| `license_id` | bigint unsigned | No | The license → `licenses` |  |
| `event_type` | varchar(20) | Yes | Any record: `Record`, `Deleted`, `Restored`. Assets: `Assignment`, `Return`, `Transfer`, `Repair`, `Audit`. Supplies: `Receive`, `Issue`, `Adjustment`. Licenses: `Assignment`, `Renewal`, `Note` |  |
| `detail` | text | Yes | What was typed, followed by the fields that changed | Yes |
| `employee_id` | bigint unsigned | No | Assets only: who had it afterwards → `employees` | Yes |
| `site_id` | bigint unsigned | No | Assets only: where it was afterwards → `sites` |  |
| `asset_status` | varchar(20) | No | Assets only: status afterwards |  |
| `quantity_before` | int unsigned | No | Stock before the movement |  |
| `quantity_after` | int unsigned | No | Stock after the movement |  |
| `account_id` | bigint unsigned | No | Who did it. Empty for old or test entries → `accounts` |  |
| `actor_name` | varchar(160) | Yes | Their name at the time | Yes |
| `created_at` | datetime | Yes | When it was added (UTC) |  |

### Setup

#### `schema_migrations`

One numbered file that has been run.

**Written by:** The last line of each file in `database/migrations/`.

| Column | Type | Required | Meaning | Personal data |
|---|---|---|---|---|
| `version` | varchar(100) | Yes | File name without `.sql` |  |
| `applied_at` | datetime | Yes | When (UTC) |  |

## Common questions

**In what order must rows be added?** `schema_migrations`, `accounts`, `login_failures`, `audit_log`, `sites`, `departments`, `categories`, `suppliers`, `employees`, `assets`, `supply_items`, `supply_stocks`, `licenses`, `events`. There are no circular links.

**How do I find past holders of an asset?** Read its `events` in order of `id`; `employee_id` is the holder after each one. Entries copied from the old SQLite version only have the text.

**How do I total what was used?** Add `quantity_before - quantity_after` over the `Issue` events.

**How long is data kept?** Failed sign-ins for 15 minutes, the security log for one year, backups for 14 days with one. Records and their history are kept for good.

**Can a person's data be removed?** Yes, one year after they left (`left_on`) or after their account was deactivated. `backend/people.php` replaces the name with "Removed person" in the list, history and notes. Notes that may mean somebody else are shown first, to choose from. The row stays, because assets and history point at it. History is locked except for this (migration 004). The name stays in the security log for up to a year, and in the newest 14 backups until newer ones replace them. Restoring an older backup brings the name back, so remove it again.

**How do I change a table?** Add the next numbered file in `database/migrations/`; never edit one that has run. Then run `php database/migrate.php` and update this guide. The tests fail if a column is missing here.

**How do I get test data?** `php backend/seed-demo.php` adds ordinary records and `php backend/seed-cases.php` adds unusual ones. Never on the live system: history cannot be removed.

## Known warnings from the Eskima check

No critical findings. Three warnings, all intended:

- `reserved-word` on `accounts.role`: MySQL and MariaDB do not need it quoted.
- `soft-delete-unique` on `assets` and `supply_stocks`: `is_live` already leaves deleted rows out.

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
    int reorder_level "optional"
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
