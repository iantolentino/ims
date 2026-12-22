# Inventory Management System

A local PHP and SQLite prototype for tracking company assets, supplies, and licenses. It is intended for evaluation and workflow testing before a production system is built.

> **Local testing only:** This application is not ready for cPanel or company-sensitive data. It has roles, a security log, sign-in limits and daily local backups, but it does not yet support MySQL/MariaDB, two-step sign-in or off-site backups, and it has not been tested on a hosting server.

## What is available

- **Assets:** equipment details, assignment and location fields, status, cost, warranty, notes, and activity history.
- **Supplies:** quantities and stock movements by location, reorder levels, suppliers, and unit costs.
- **Licenses and subscriptions:** provider, seats, assignments, cost, billing, renewal, expiry, and document references.
- **Dashboard:** site summaries, asset status, warranty and audit alerts, low stock, renewals, and recent activity.
- **Registers:** search, location filters, date sorting, pagination, CSV exports, and an image export for individual record details.
- **Accounts:** local sign-in, registration requests, administrator account creation and activation, password-reset requests, and three roles:
  - **Super administrator:** everything, including accounts, activity history, reports and the security log.
  - **Admin (managers):** view, add, edit, export, delete and restore records.
  - **Support:** view, add, edit and export records.

Asset and license activities are currently history notes: they do not automatically change the record's assignment, status, or location. Edit the record to update those fields. Supply movements update the selected location's quantity, and are the only way to change it after the item is added. If a record changed after you opened its edit form, saving is refused so nobody's work is overwritten. License assignments and document references are text fields, not linked records or uploaded files.

## Requirements

- PHP 8.4 with the `pdo_sqlite` and `mbstring` extensions enabled. PHP 8.2 also works, but its security updates end on 31 December 2026.
- A writable `database/` directory for the SQLite file.
- A modern web browser with JavaScript enabled.

Verify your PHP installation in PowerShell:

```powershell
C:\php84\php.exe -v
C:\php84\php.exe -m | Select-String pdo_sqlite
```

No MySQL server or phpMyAdmin configuration is needed for the local prototype.

## Run locally

From PowerShell, run:

```powershell
cd C:\Projects\Claude-Projects\ims
C:\php84\php.exe -S 127.0.0.1:8088 -t C:\Projects\Claude-Projects\ims\public
```

Open [http://127.0.0.1:8088/](http://127.0.0.1:8088/). Keep the terminal open while testing; press **Ctrl+C** to stop the server. If port 8088 is already in use, choose another port in both the command and browser address.

On the first visit, create the initial **super administrator** using the setup form, then sign in. The setup form only works from the server computer itself. Five failed sign-ins for one username block further attempts from that address for 15 minutes. New passwords need at least 15 characters, and people are signed out after 30 minutes without activity. Super administrators can deactivate accounts under **Settings → Accounts**. Registration requests remain inactive until a super administrator activates them in **Settings → Accounts**.

The forgot-password form records a reset request for a super administrator; it does not send email. The administrator sets a temporary password under **Settings → Accounts**, and everyone can choose their own under **Settings → My account**. Each address can send 10 account or reset requests an hour.

## Demo data

To add fictional sample records to a fresh local database, run:

```powershell
C:\php84\php.exe backend\seed-demo.php
```

The seed adds 30 assets, 24 supply-location records, and 15 licenses. It does not replace existing records and will not add the same demo set twice. Seed dates are illustrative and are not intended to represent real transactions.

## Exporting data

Select **Export Data** in a register to export all active records or records created within an inclusive date range. CSV files open in Excel; timestamps and date ranges use Philippine time. Date-range exports contain the records' current details, not a historical snapshot. Deleted records are excluded. The separate activity report uses activity dates rather than record creation dates.

## Tests

```powershell
C:\php84\php.exe tests\run.php
```

This checks sign-in, roles, accounts, passwords, saving, stock, exports, and delete and restore on a temporary copy with an empty database. Your own records are not touched. Run it after every change.

## Project layout

```text
public/            The only folder the web server serves: pages, exports, CSS and JavaScript
frontend/          Shared sidebar and login background
backend/           Demo seed and database backup
authentication/    Session and permission checks
database/          SQLite connection and local database
tests/             Automated tests
backups/           Daily database copies (not in Git)
```

The SQLite database is created at `database/prototype.sqlite` and is excluded from Git. It contains local records and account information; back it up before replacing or deleting it. The app saves a checked copy to `backups/` on the first signed-in page of each day and keeps the newest 14. Run `php backend/backup.php` to save one now. To restore, stop the server, replace `database/prototype.sqlite` with a backup, and start it again. Copy backups to another device too: these are on the same disk.

## Current limitations and deployment

This is an experimental prototype. It does not yet provide email-based password reset, two-step sign-in, import, file uploads, normalized employee/location records, or off-site backups. Record history shows who made each change, and **Settings → Security log** lists sign-ins, account changes and exports. Error details are written to `logs/app.log`. Costs are visible to all signed-in users.

Always point the web server at `public/`, never at the project folder, or the database and Git history can be downloaded. PHP's built-in server ignores the supplied `.htaccess` files. Bind the local server to `127.0.0.1`, do not expose it to a network, and do not enter sensitive information.

For cPanel, the application needs a deliberate migration to MySQL or MariaDB, secure configuration and file storage, appropriate authentication and authorization, backups, and deployment testing. It is not currently a plug-and-play cPanel release.
