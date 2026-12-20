# Backups

Every night the app makes one encrypted file with everything: the database, receipt photos and menu photos. It copies the file to a second place, and once a week it restores the newest one into a test database and compares every row.

Not in the backup: the file `.env` and the program itself. Keep a copy of `.env` in a safe place.

## Set up

1. **Make a password** and put it in `backend/.env` as `BACKUP_PASSWORD`.

   ```bash
   php -r "echo bin2hex(random_bytes(24));"
   ```

   **Without this password nobody can open a backup, ever.** Write it down somewhere that is not this server: on paper in a safe, or in a password manager.

2. **Choose a second place** that is not on this disk, and set `BACKUP_COPY_TO` to its folder. The folder must exist already.

   | Where the app runs | Good choice |
   |---|---|
   | A PC in the restaurant | A folder that OneDrive, Google Drive or Dropbox keeps in step. Or a USB disk, but then a fire or theft takes both |
   | A hosted server | See "Hosted server" below |

   The files are encrypted, so a cloud service cannot read them.

3. **Make an empty database for the weekly test** and set `BACKUP_TEST_DATABASE` to its name. The app refuses a database that has anything in it.

   ```sql
   CREATE DATABASE restaurant_pos_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   GRANT ALL ON restaurant_pos_test.* TO 'restaurant_pos'@'localhost';
   ```

4. **With XAMPP,** also set `BACKUP_MYSQL_FOLDER=C:/xampp/mysql/bin`.

5. **Load the new settings:** `php artisan config:cache`

6. **Start the clock.** It must run every minute.

   Linux, with `crontab -e`:

   ```
   * * * * * cd /srv/restaurantos/backend && php artisan schedule:run >> /dev/null 2>&1
   ```

   Windows, once, in a Command Prompt opened as administrator (use your own folders):

   ```
   schtasks /create /tn "RestaurantOS" /sc minute /mo 1 /ru SYSTEM /tr "cmd /c cd /d C:\restaurantos\backend && C:\xampp\php\php.exe artisan schedule:run"
   ```

   With `SYSTEM`, a network folder or a personal OneDrive folder may not be reachable. Then use your own Windows account instead of `SYSTEM`.

7. **Try it:** both must end without an error.

   ```bash
   php artisan backup:run
   php artisan backup:test
   ```

A backup is due from 4 in the morning. If the computer is off then, it is made within an hour after it is switched on. Kept are: everything from the last two days, one a day for 14 days, and one a month for 12 months.

### Hosted server

Let a computer in the restaurant fetch the files every day, for example with the Windows Task Scheduler:

```
scp -r user@server:restaurantos/backend/storage/app/backups C:\restaurant-backups
```

The server then cannot delete the copies, not even when it is broken into. The weekly test uses the files on the server itself.

## Put a backup back

```bash
php artisan backup:restore "C:/restaurant-backups/backup-2026-12-20-040000.zip"
```

It asks first, saves the present data as a new backup, closes the site, puts everything back and opens the site. **Everything entered since that backup is gone from the app.** Everybody has to sign in again.

If the present database is broken, the first step fails. Add `--without-backup` to skip it.

## The server is lost

1. Install the app on a new computer with [the installation guide](installation.md), up to and including `bash deploy/release.sh`. Use the same version of the app or a newer one.
2. Put the old `BACKUP_PASSWORD` in `.env`, then `php artisan config:cache`.
3. `php artisan backup:restore <the newest file from the second place>`
4. If the address of the app changed, print the table codes again.

## If something goes wrong

Failures are in the newest file in `backend/storage/logs`, and the app tries again every hour. The owner sees it on the home page and gets an email, if mail is set up: see [Monitoring](monitoring.md).

To look inside a backup without the app, use `tar --passphrase "the password" -xf backup-....zip`, which Windows 10 and 11 have built in.
