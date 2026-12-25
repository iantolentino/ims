# Inventory Management System

A PHP and MySQL/MariaDB application for tracking company assets, supplies, and licenses.

> **Not live yet:** This application has not been tested on a hosting server. It has roles, a security log, sign-in limits and daily backups, but no two-step sign-in or off-site backups. Do not enter company-sensitive data until those are in place.

## What is available

- **Assets:** equipment details, assignment and location fields, status, cost, warranty, notes, and activity history.
- **Supplies:** quantities and stock movements by location, reorder levels, suppliers, and unit costs.
- **Licenses and subscriptions:** provider, seats, assignments, cost, billing, renewal, expiry, and document references.
- **Overview:** stock levels by site, assets by category and status, and what needs attention first. Its **To do** tab lists the work that is waiting, and its **Locations** tab shows every site and room, and can record an audit for a whole room.
- **To do (a tab in Overview):** low stock, renewals, open repairs, ending warranties and overdue audits in one list. Each job is finished on the same page.
- **Lists:** search, filters, sorting, pagination, CSV exports, and a picture of one record's details. The pencil on each row opens a menu with everything you can do to that record.
- **Several records at once:** tick the boxes to assign, return, transfer, audit, receive, issue, count, renew, export or delete. Changes are limited to 200 records at a time, except audits, and if one is refused none are saved. Records the activity does not fit, such as returning an asset that is already in storage, are skipped and counted.
- **Search or scan:** type or scan a tag at the top of any page to open that record. Tags are shown as Code 39 barcodes. 
- **Accounts:** local sign-in, registration requests, administrator account creation, activation and name changes, password-reset requests, and three roles:
  - **Super administrator:** everything, including accounts, the company logo, activity history, reports and the security log. These are all under Settings. To hand over, change an admin's role to super administrator; this asks for your own password. There is always at least one.
  - **Admin (managers):** view, add, edit, export, delete and restore records, and manage the shared lists.
  - **Support:** view, add, edit and export records.

Recording an activity also updates the record: **Assign** sets the employee and In use, **Return** clears the employee and sets In storage, **Transfer** sets the site and room, **Send for repair** sets Under repair, and for licenses **Change seats used** and **Renew** set the seats and dates. Supply movements update the quantity, and are the only way to change it after the item is added. An item's SKU, name and category are shared by every site that stocks it. If a record changed after you opened its edit form, saving is refused so nobody's work is overwritten. Employees, sites, departments, categories and suppliers are lists that grow as you type new names. Admins can rename, merge or hide them under **Settings → Lists**, and give employees a number when two people share a name. An asset in storage cannot have an employee, and an asset in use needs an employee, department or room.

## Requirements

- PHP 8.4 with the `pdo_mysql` and `mbstring` extensions enabled. PHP 8.2 also works, but its security updates end on 31 December 2026.
- MariaDB 10.11 or newer, or MySQL 8.4 or newer, for a live server. Older versions such as MariaDB 10.4 and MySQL 8.0 no longer get security updates.
- For local use only, the MariaDB 10.4 that comes with XAMPP is fine.
- Tested on MariaDB 10.11.20 and 10.4.32. MySQL has not been tested yet, so run the tests on it before using it live.
- Writable `backups/`, `logs/` and `uploads/` directories.
- A modern web browser with JavaScript enabled.

Verify your PHP installation in PowerShell:

```powershell
C:\php84\php.exe -v
C:\php84\php.exe -m | Select-String pdo_mysql
```

## Set up the database

1. Start MySQL in the XAMPP Control Panel and create an empty database, for example `ims`, in phpMyAdmin.
2. Copy `config.example.php` to `config.php` and fill in the database name, username and password. `config.php` is never put in Git.
3. Create the tables. Run the same command after every update; it only runs what is new, and saves a backup first:

```powershell
C:\php84\php.exe database\migrate.php
```

If you used the older SQLite version, copy its data into the new, still empty database. The old file is only read:

```powershell
C:\php84\php.exe backend\import-prototype.php database\prototype.sqlite
```

On cPanel, create the database and user under **MySQL Databases**, then run the same command in its Terminal. Without a terminal, import the files in `database/migrations/` in number order with phpMyAdmin. If the host does not allow triggers, skip the two files with `protect_logs` in their name. The setup command skips them by itself and says so.

## People who left

A super administrator records it under **Settings → People who left**: the last day, and whether the person resigned, went AWOL or was terminated. The page lists the assets to get back. Nobody else can see the reason, and it is never exported or written to history. If the person also signs in, deactivate their account under **Settings → Accounts**.

One year later the page offers **Remove person**. The name becomes "Removed person" in the list, in history and in notes. If the name is one word, or part of another person's name, the app first shows the notes that contain it, and you tick the ones to change. You can also type nicknames and misspellings to look for. Do this before removing, not after: editing a note by hand writes the old text to history, which is locked. Names that were merged into this one are listed and removed too. A merge is recognised from asset history, or from the security log for one year. A deactivated account gets the same button after a year. Neither can be undone. The app does not know which license seats a person used, so check those yourself.

The privacy notice is at `/privacy.php`, linked from the sign-in page and **Settings → My account**. Set `privacy_contact` in `config.php` to show who people should ask. Have someone who knows the Data Privacy Act check the notice before you use real names.

## Run locally

From PowerShell, run:

```powershell
cd C:\Projects\Claude-Projects\ims
C:\php84\php.exe -S 127.0.0.1:8088 -t C:\Projects\Claude-Projects\ims\public
```

Open [http://127.0.0.1:8088/](http://127.0.0.1:8088/). Keep the terminal open while testing; press **Ctrl+C** to stop the server. If port 8088 is already in use, choose another port in both the command and browser address.

On the first visit, create the initial **super administrator** using the setup form, then sign in. The setup form only works from the server computer itself. On a hosted server, run `php backend/create-admin.php` in its terminal instead. Without a terminal, set up the system on your own computer and import one of its backup files with phpMyAdmin. Five failed sign-ins for one username block further attempts from that address for 15 minutes. After 20 failures from any addresses, only addresses where that person has signed in before may try. New passwords need at least 15 characters and cannot be mostly common words, repeats or runs such as 1234, and people are signed out after 30 minutes without activity. Super administrators can deactivate accounts under **Settings → Accounts**. Registration requests remain inactive until a super administrator activates or rejects them there.

If a super administrator cannot sign in, run `php backend/create-admin.php --reset username` in the server's terminal to set a new password.

The forgot-password form records a reset request for a super administrator; it does not send email. The administrator sets a temporary password under **Settings → Accounts**, and everyone can choose their own under **Settings → My account**. Each address can send 10 account or reset requests an hour.

## Demo data

To add fictional sample records to a fresh local database, run:

```powershell
C:\php84\php.exe backend\seed-demo.php
```

The seed adds 30 assets, 24 supply-location records, and 15 licenses. It does not replace existing records and will not add the same demo set twice. Seed dates are illustrative and are not intended to represent real transactions.

For testing, `php backend\seed-cases.php` adds the unusual cases: two people with one name, accented and very long names, every status, a full history, and deleted records. Use both only while developing, because history cannot be removed again.

Every table and column is explained in the [database guide](docs/database.md).

## Exporting data

Select **Export** in a list to export all active records or records created within an inclusive date range, or tick records first to export only those. CSV files open in Excel; timestamps and date ranges use Philippine time. Date-range exports contain the records' current details, not a historical snapshot. Deleted records are excluded. The separate export under **Activity** uses activity dates rather than record creation dates.

## Tests

```powershell
C:\php84\php.exe tests\run.php
```

This checks sign-in, roles, accounts, passwords, saving, stock, exports, and delete and restore on a temporary copy with its own temporary database server, using the MariaDB programs in XAMPP. Your own records are not touched, and XAMPP does not need to be running. Run it after every change.

## Project layout

```text
public/            The only folder the web server serves: pages, exports, CSS and JavaScript
frontend/          Page templates (pages/), shared parts, the menu and top bar, and the login background
backend/           Reading records (records.php), checking and saving changes (changes.php), To do rules (todo.php), people who left (people.php), backup, demo data and import
docs/              Going live, database guide and design
authentication/    Session and permission checks
database/          Database connection, setup command and numbered migrations
tests/             Automated tests
backups/           Daily database copies (not in Git)
uploads/           The company logo, if you changed it (not in Git, and not in the backups)
```

The app saves the whole database to `backups/` on the first signed-in page of each day and keeps the newest 14. An update saves its own copy first, `before-update-…`, which is kept for 14 days. Run `php backend/backup.php` to save one now. To restore, create an empty database, name it in `config.php`, and run `php backend/backup.php --restore backups/daily-2026-01-31.sql`. If a backup cannot be saved, super administrators see a warning on every page. Copy backups to another device too: these are on the same disk. Security log entries are kept for one year.

## Current limitations and deployment

This is an experimental prototype. It does not yet provide email-based password reset, two-step sign-in, import, file attachments, or off-site backups. Record history shows who made each change, and **Settings → Security log** lists sign-ins, account changes and exports. Error details are written to `logs/app.log`. Costs are visible to all signed-in users.

Always point the web server at `public/`, never at the project folder, or the database password, backups and Git history can be downloaded. PHP's built-in server ignores the supplied `.htaccess` files. Bind the local server to `127.0.0.1`, do not expose it to a network, and do not enter sensitive information.

Before going live, follow [Going live, updating and undoing](docs/deploy.md). It covers the upload, the database users, the checks on the server, backups on another device, alerts, and how to go back.
