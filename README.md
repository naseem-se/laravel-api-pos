# RestaurantOS, server part

The API, the database and the scripts for one restaurant or café. Laravel 12, PHP 8.2 or newer, MariaDB or MySQL. It also serves the screens, which are in the other repository, `frontend`.

```bash
composer install
cp .env.example .env        # fill in APP_URL, APP_TIMEZONE and DB_
php artisan key:generate
php artisan migrate
php artisan serve           # http://localhost:8000
```

Then start the screens and open them. The first page asks you to make the owner's account.

- Tests: `php vendor/bin/phpunit`. They use a database in memory, never yours.
- Publish or update a server: `bash deploy/release.sh`. Never by hand.
- Backups: `php artisan backup:run`. Health: `php artisan health:check`, which can send email.

Who may do what is in `app/Support/Permissions.php`. Controllers check the input, services in `app/Services` change the data.

Guides for installing, backups, the API and the database are in [docs](docs/README.md).
