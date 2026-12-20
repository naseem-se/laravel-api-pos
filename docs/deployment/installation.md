# Installation and updates

One server runs everything: the API, the screens and the database. It can be a PC in the restaurant or a hosted server. People open one address, for example `https://pos.example.com`.

## What the server needs

| Program | Version | Check with |
|---|---|---|
| PHP with `pdo_mysql`, `mbstring`, `openssl`, `curl`, `fileinfo`, `zip` | 8.2 or newer (tested with 8.3) | `php -v`, `php -m` |
| MariaDB or MySQL, with `mysql` and `mysqldump` | MariaDB 10.4 or newer, MySQL 8 | `mysql --version` |
| Apache with `mod_rewrite`, and `.htaccess` allowed | 2.4 | |
| Composer | 2 | `composer --version` |
| Node.js | 20.19 or newer, or 22.12 or newer (22 or 24 recommended) | `node -v` |
| Git, bash, curl, gzip | | On Windows, "Git Bash" has all four |

All commands below are for bash. On Windows, open Git Bash. With XAMPP, first run `export PATH="/c/xampp/php:/c/xampp/mysql/bin:$PATH"`.

## Install

1. **Get both parts, next to each other, outside any folder that is already public.**

   ```bash
   mkdir restaurantos && cd restaurantos
   git clone <address of the backend repository> backend
   git clone <address of the frontend repository> frontend
   ```

2. **Make a database and an account that can use only that database.** Choose your own password.

   ```sql
   CREATE DATABASE restaurant_pos CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'restaurant_pos'@'localhost' IDENTIFIED BY 'your own password';
   GRANT ALL ON restaurant_pos.* TO 'restaurant_pos'@'localhost';
   ```

   If PHP then says "Access denied ... @'127.0.0.1'", make the account for `'127.0.0.1'` as well.

3. **Install the packages and make the settings file.**

   ```bash
   cd backend
   composer install --no-dev --optimize-autoloader
   cp .env.example .env
   php artisan key:generate --force
   ```

   Open `.env` and fill in `APP_URL`, `APP_TIMEZONE` and the `DB_` lines. Put a password with special characters between single quotes. Keep a copy of `.env` in a safe place that is not this server.

4. **Point the web address at the folder `backend/public`,** never at `backend` itself.

   ```apache
   <VirtualHost *:80>
       ServerName pos.example.com
       DocumentRoot "/srv/restaurantos/backend/public"
       <Directory "/srv/restaurantos/backend/public">
           AllowOverride All
           Options FollowSymLinks
           Require all granted
       </Directory>
   </VirtualHost>
   ```

   On Linux, the web server's user must be able to write in `storage` and `bootstrap/cache`.
   Use https when anyone reaches the address over the internet. Without it, passwords travel in plain text.

5. **Publish.** This makes the tables, builds the screens, checks the site and opens it.

   ```bash
   bash deploy/release.sh
   ```

6. **Open the address straight away and make the owner's account.** Until you do, anyone who opens the address can become the owner.

7. **Set up the nightly backup** before you enter real data: see [Backups](backups.md). Then set up [alerts by email](monitoring.md).

## Screens on Vercel

The screens can also run on Vercel, with only the API on your own server. People then open the address at Vercel.

1. On the server, do not put the `frontend` folder next to `backend`. The release script then leaves the screens out.
2. In `.env` on the server, set `APP_URL` to the address of the API and `FRONTEND_URL` to the address of the screens, with `https://` and without a slash at the end. No other site may call the API.
3. At Vercel, in the settings of the project, set `VITE_API_BASE_URL` to the address of the API with `/api/v1` at the end.
4. **Publish the API first, then the screens.** Vercel publishes `main` of the frontend as soon as it changes, and new screens do not work with an older API.

The front page of the API address then answers 404. That is correct.

## Update to a new version

Do this outside opening hours. Guests and staff see "RestaurantOS is being updated" for a few minutes.

```bash
cd restaurantos/backend
bash deploy/release.sh
```

What it does, in this order:

1. Checks `.env`, the database and that no files were changed on the server. Nothing has changed yet.
2. Builds the new screens while the old site still works.
3. Closes the site and makes a database backup, and checks that the backup is complete.
4. Installs the new version and updates the database.
5. Checks the site through its real address while it is still closed for everyone else, including that `.env` and logs cannot be downloaded.
6. Opens the site.

If a step fails, the old version and its data come back by themselves. If the power fails halfway, run the same command again: it first puts the old version back.

Backups are kept in `~/restaurantos-backups`, the newest ten. Set `BACKUP_DIR` to use another folder. **These backups are on the same server and are not encrypted.** They protect against a bad update, not against a broken disk. The nightly [backups](backups.md) do that.

### From GitHub

Every push runs the tests and puts nothing live. To release: GitHub, the backend repository, Actions, "Test and release", "Run workflow" on `main`. The release starts only when the tests pass. It uses the secrets `HOST`, `USERNAME`, `SSH_PRIVATE_KEY` and `PORT`. The old secrets `DB_USER`, `DB_PASS` and `DB_NAME` are not used any more.

## Go back to the version before

```bash
bash deploy/release.sh --back
```

If the release also changed the database, the script stops and explains it. Going back then also puts back the data from before that release, so **every order and payment since then is lost** (a copy is kept with the backups):

```bash
bash deploy/release.sh --back --restore-database
```

## If something goes wrong

| What you see | What to do |
|---|---|
| "correct these settings in .env first" | The lines above it say which settings |
| "files were changed on this server" | Someone edited the program here. Keep a copy of the change, then `git checkout -- <file>` |
| "Anyone can download ..." | The web address points at the wrong folder. See step 4 |
| "THE SITE IS STILL CLOSED" | Solve the problem named above it and run the script again. Your data is in the backup it names |
| "another release is running", but none is | Remove the folder `backend/storage/app/release.lock` |
| Every page says "Server error" | Look at the newest file in `backend/storage/logs` |

## For developers

Set `APP_ENV=local`, `APP_DEBUG=true`, `APP_URL=http://localhost:8000` and `FRONTEND_URL=http://localhost:5173` in `backend/.env`. Run `composer install`, `php artisan migrate` and `php artisan serve` in `backend`. In `frontend`, copy `.env.example` to `.env`, then `npm install` and `npm run dev`.
