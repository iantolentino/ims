# Going live, updating and undoing

`/home/you/ims` stands for the folder on the server. Replace it, and `example.com`, with yours.

## 1. Make the upload file

Never upload the project folder itself. It also holds your password file, backups, Git history and old test data. This makes a zip of only the files the app needs, as they were in the last commit:

```powershell
git archive --format=zip --prefix=ims/ -o ..\ims-upload.zip HEAD authentication backend backups database frontend public uploads .htaccess config.example.php
```

Keep the zip of every version you upload. It is how you go back.

## 2. First time on the server

1. Unpack the zip **outside** `public_html`, so you get `/home/you/ims`.
2. Point the domain at `/home/you/ims/public`, and nothing above it. Turn on HTTPS and the redirect from HTTP.
3. Choose PHP 8.4.
4. Create an **empty** database and two database users. Do not copy your local database or its test accounts.

| User | Rights on this database | Used for |
|------|--------|----------|
| Everyday | SELECT, INSERT, UPDATE, DELETE, TRIGGER | The app. It cannot delete or change tables |
| Update | All | Setup, updates and restores |

TRIGGER is needed so that backups include the rules that lock history. Do not delete the update user later: those rules run in its name, and saving would stop.

5. Copy `config.example.php` to `config.php`. Fill in the everyday user, the update user and `privacy_contact`.
6. In the server's terminal:

```text
cd /home/you/ims
php database/migrate.php
php backend/create-admin.php
```

## 3. Check the server before real data goes in

- [ ] These all fail to open: `/config.php`, `/.git/HEAD`, `/backups/`, `/logs/app.log`.
- [ ] `http://` changes to `https://`.
- [ ] **Settings → Security log** shows different addresses for two people on different networks. If everyone has the same address, one person's wrong passwords can block everybody.
- [ ] `php database/migrate.php` says the database is up to date. If it said triggers are not allowed, the app works, but the database does not lock history.
- [ ] Add, edit, export and delete a test record. Then restore a backup into another empty database, and open it.
- [ ] The database is a version that still gets security updates. See the README.

Then empty the database, run the setup again and start with real data, because history cannot be deleted.

## 4. Backups on another device, and alerts

The app keeps 14 daily backups, but on the same server. Add these two daily cron jobs, with your email address as the cron email. They only send an email when something is wrong:

```text
php /home/you/ims/backend/backup.php > /dev/null || echo "The IMS backup failed."
find /home/you/ims/logs/app.log -mtime -1 -size +0 -exec echo "IMS logged an error in the last day. Check logs/app.log." \;
```

Copy the backups to another device every day, for example with this command in Windows Task Scheduler. It needs SSH access. Without it, download them in the File Manager:

```powershell
scp "you@example.com:ims/backups/daily-*.sql" D:\ims-backups\
```

- The copies hold names and the reasons people left. Keep them on an encrypted disk that only super administrators can open.
- Keep only the newest 14 there too. The privacy notice promises this.
- If you changed the logo, copy `uploads/` as well.
- Use a free uptime checker on `https://example.com/authentication/login.php`. That page also fails when the database is down.

## 5. Update

1. Run the tests and make a new zip (step 1).
2. Save a backup: `php backend/backup.php`, and copy it to your computer.
3. Unpack the zip over `/home/you/ims`. `config.php`, `backups/` and `uploads/` are kept, because the zip has no such files.
4. Run `php database/migrate.php`. It saves its own backup first, named `before-update-` with the date and time.
5. Sign in, open each list and save one change.

Do this when nobody is working. Between steps 3 and 4 some pages can fail.

## 6. Undo an update

1. Unpack the zip of the version before over `/home/you/ims`. Check whether the app works now. Usually this is enough, because updates add to the database and do not take away.
2. Only if it does not: create a new empty database, give both users the same rights on it, and put its name in `config.php`. Then run `php backend/backup.php --restore backups/` with the name of the backup from before the update. If the update was tried more than once, use the oldest `before-update-` file of that day.

Everything entered after that backup is missing from the new database. Keep the old one until you have copied it over. Names removed since that backup come back, so remove them again.

## If personal data leaks

Change the database passwords, reset every account and keep the logs. In the Philippines, the National Privacy Commission and the people affected must usually be told within 72 hours. Ask your Data Protection Officer or a lawyer right away.
