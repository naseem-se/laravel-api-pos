# Monitoring

The app checks itself every ten minutes. Problems show on the owner's home page and are sent by email. All checks are listed under Settings, System.

| Check | Problem when | What to do |
|---|---|---|
| Database | It does not answer, or updates are waiting | Start MySQL. For waiting updates: `php artisan migrate --force` |
| Disk | Less than 1 GB free (advice below 5 GB) | Remove large files, not the app's own |
| Automatic tasks | Not run for 15 minutes | Start the clock, see step 6 in [Backups](backups.md) |
| Backup, second copy | Missing, not set up, or older than two days | See [Backups](backups.md) |
| Restore test | The last one failed | Look in the newest file in `backend/storage/logs` |
| Errors | Anything in the app went wrong in the last 24 hours | Send the newest file in `backend/storage/logs` to whoever maintains the app |

A refusal such as "already paid" or "not enough stock" is not an error.

## Get alerts by email

1. Fill in the `MAIL_` lines in `backend/.env` and, if the owner signs in with an address that does not exist, `ALERT_EMAIL`. Gmail needs an "app password", not your normal one.
2. `php artisan config:cache`
3. `php artisan health:check --test-mail`, and look whether the mail arrives.

A problem is mailed once, again every day while it lasts, and again if it comes back after it was solved.

## When the whole server is down

Then it cannot send anything. For a hosted server, let an outside service open `https://pos.example.com/up` every few minutes and warn you when the answer is not 200. Free services exist for this. The page says only that something is wrong, never what. It also answers "closed" for about half a minute during a release.

A PC in the restaurant cannot be watched this way, but there you notice it at once.
