# Maintenance

For the person who looks after the server. Commands run in `backend`, in bash. With XAMPP, first run `export PATH="/c/xampp/php:/c/xampp/mysql/bin:$PATH"`.

## Regular work

| When | What |
|---|---|
| Every day | Nothing. The app checks itself and mails problems: [Monitoring](monitoring.md) |
| Every month | Look at Settings, System. Open the folder of the second backup place and see that last night's file is there |
| Every three months | Update the server's own software (system, PHP, MariaDB) after a backup. Then run `php artisan backup:test` |
| Twice a year | Put a backup back on another computer, as in "The server is lost" in [Backups](backups.md). Time it |
| Every year | Renew the web address and check that https renews by itself. Make a new [mail password](monitoring.md) if the old one was shared |

## Update the app

Outside opening hours, `bash deploy/release.sh`. See [Installation and updates](installation.md#update-to-a-new-version). It makes a backup first, and puts the old version back if something fails.

Version 000020 of the database and the app belong together. An older app does not work with it.

## Where to look

| What | Where |
|---|---|
| Errors | The newest file in `storage/logs`. Two weeks are kept |
| State of the database updates | `php artisan migrate:status` |
| Automatic tasks | `php artisan schedule:list` |
| Who changed a price, a role or a setting | Table `audit_logs`. There is no screen for it yet |
| Photos and receipts | `storage/app/public` and `storage/app/private` |

After any change in `.env`: `php artisan config:cache`.

## The owner cannot sign in

With email set up, "Forgot password?" on the sign-in page is enough. Without it, this prints a link that works once, for an hour:

```bash
php artisan tinker --execute='$u = App\Models\User::role("owner", "sanctum")->first(); echo rtrim(config("app.frontend_public_url"), "/")."/reset-password/".Illuminate\Support\Facades\Password::createToken($u)."?email=".urlencode($u->email);'
```

Open it in a browser and choose a new password. Whoever has the link can do the same, so do not send it around.

Staff get a new password from the owner, on the page Staff.

## The address changes

1. Change `APP_URL`, and `FRONTEND_URL` if it is filled, in `.env`.
2. Run `bash deploy/release.sh`, because the address is built into the screens.
3. Print all table codes again. The old ones point at the old address.

## The app is slow

1. Settings, System: is the disk almost full?
2. Is somebody making a report over a whole year? Those take seconds and slow others down.
3. Is OPcache on in PHP? `php -i | grep opcache.enable` for the command line; the web server has its own setting. Without it every page is several times slower.

Never delete orders, payments or log rows to make it faster. The app was tested with a million orders.

## Change the program

- Read [target architecture](../architecture/target-architecture.md), [database](../architecture/database-architecture.md) and [API](../architecture/api.md) first.
- A controller checks the input and calls a service. Only the service changes data.
- A new address needs a permission in `routes/api.php` and a line in `RoleGridTest`. That test fails without it.
- A change of the database is a new file in `database/migrations`. Never edit one that was already released. Try it on a restored copy of a real backup first.
- Tests: `php vendor/bin/phpunit` in `backend` (SQLite in memory, never your data), `npm run lint` and `npm run build` in `frontend`. Before a release also `npm run test:browser` in `frontend`: the whole app in a real browser, about 10 minutes.

## Demo data for trying things out

On a test computer with an empty restaurant, `php artisan db:seed --class=DemoSeeder --force` adds a month of pretend trade, a menu, stock and staff. It takes about three minutes. It refuses when `APP_URL` is not localhost, or when there is already a menu, stock or an order. The sign-ins are at the top of `database/seeders/DemoSeeder.php`.

To remove it, put back the backup from before it. Never copy a database with demo data to the real server: everybody who has the code knows those passwords.

## Stop using the app

Make a last backup with `php artisan backup:run`, and keep it with its password for as long as your tax office asks. Save the yearly reports as PDF and Excel as well: those can be read without the app.
