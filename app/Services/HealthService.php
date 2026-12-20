<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

// Looks for what stops the app, or will lose data later. "problem" raises an alert, "warning" is only shown in Settings.
class HealthService
{
    private const GB = 1024 ** 3;

    private const LOG_TAIL = 2 * 1024 ** 2;

    public function __construct(private BackupService $backups) {}

    /** @return list<array{key: string, level: string, title: string, detail: string}> */
    public function checks(): array
    {
        return array_map(function (string $key) {
            try {
                [$level, $title, $detail] = $this->$key();
            } catch (Throwable $e) {
                [$level, $title, $detail] = ['problem', 'The check "'.Str::headline($key).'" failed', $e->getMessage()];
            }

            return compact('key', 'level', 'title', 'detail');
        }, ['database', 'disk', 'schedule', 'backup', 'secondCopy', 'restoreTest', 'errors', 'email']);
    }

    /** @return list<array{key: string, level: string, title: string, detail: string}> */
    public function problems(): array
    {
        return array_values(array_filter($this->checks(), fn ($check) => $check['level'] === 'problem'));
    }

    // Once a minute by the scheduler, which proves that the scheduler runs.
    public function beat(): void
    {
        touch(storage_path('app/schedule-ran'));
    }

    // Mails each problem once, and again every day while it lasts. Returns the titles that were mailed.
    /** @return list<string> */
    public function alert(): array
    {
        $file = storage_path('app/alerts.json');
        $state = is_file($file) ? json_decode(file_get_contents($file), true) : [];
        // Remembered, because a broken database cannot say who the owner is.
        $state['to'] = $this->recipients() ?: ($state['to'] ?? []);

        $problems = $this->problems();
        $sent = array_intersect_key($state['sent'] ?? [], array_flip(array_column($problems, 'key'))); // solved ones may alert again
        $new = array_values(array_filter($problems, fn ($problem) => ($sent[$problem['key']] ?? 0) < now()->subDay()->timestamp));
        if ($new && $state['to'] && $this->canMail()) {
            $lines = array_map(fn ($problem) => "- {$problem['title']}\n  {$problem['detail']}", $problems);
            $this->mail($state['to'], config('app.name').': '.$new[0]['title'], implode("\n\n", $lines)."\n\nAll checks: ".rtrim(config('app.frontend_public_url'), '/').'/dashboard/settings');
            $sent = array_fill_keys(array_column($new, 'key'), now()->timestamp) + $sent;
        } else {
            $new = [];
        }
        File::put($file, json_encode(['sent' => $sent] + $state), true);

        return array_column($new, 'title');
    }

    /** @return list<string> */
    public function testMail(): array
    {
        $to = $this->recipients();
        if (! $this->canMail() || ! $to) {
            throw new RuntimeException('No mail can be sent. Fill in the MAIL_ lines in .env.');
        }
        $this->mail($to, config('app.name').': test', 'Alerts from the restaurant app arrive at this address.');

        return $to;
    }

    private function database(): array
    {
        try {
            DB::select('select 1');
        } catch (Throwable $e) {
            return ['problem', 'The database does not answer', Str::limit($e->getMessage(), 200)];
        }
        $waiting = array_diff(array_map(fn ($file) => basename($file, '.php'), File::glob(database_path('migrations/*.php'))), DB::table('migrations')->pluck('migration')->all());

        return $waiting
            ? ['problem', 'The database is older than the app', count($waiting).' updates are waiting. Run: php artisan migrate --force']
            : ['ok', 'Database', 'Answers, and is up to date.'];
    }

    private function disk(): array
    {
        $free = disk_free_space(storage_path());
        $detail = round($free / self::GB, 1).' GB free.';

        return match (true) {
            $free < self::GB => ['problem', 'The disk is almost full', "$detail Orders stop when it is full."],
            $free < 5 * self::GB => ['warning', 'The disk is getting full', $detail],
            default => ['ok', 'Disk', $detail],
        };
    }

    private function schedule(): array
    {
        $file = storage_path('app/schedule-ran');
        $last = is_file($file) ? Carbon::createFromTimestamp(filemtime($file)) : null;

        return $last?->isAfter(now()->subMinutes(15))
            ? ['ok', 'Automatic tasks', 'Running.']
            : ['problem', 'Automatic tasks are not running', ($last ? 'Last seen '.$last->diffForHumans() : 'They have never run').'. Without them there are no backups and no alerts. See "Start the clock" in the backup guide.'];
    }

    private function backup(): array
    {
        if (strlen((string) config('backup.password')) < 20) {
            return ['problem', 'Backups are not set up', 'If this computer breaks, all data is lost. See the backup guide.'];
        }

        return $this->age($this->backups->all(config('backup.folder')), 'Backup');
    }

    private function secondCopy(): array
    {
        $to = config('backup.copy_to');

        return $to
            ? (is_dir($to) ? $this->age($this->backups->all($to), 'Second copy of the backup') : ['problem', 'The second backup place cannot be reached', "$to is not there. Is the disk connected?"])
            : ['warning', 'Backups are only on this computer', 'If its disk breaks, they are lost too, unless another computer fetches them.'];
    }

    private function restoreTest(): array
    {
        $last = $this->backups->lastTest();
        if (! config('backup.test_database')) {
            return ['warning', 'Backups are not tested', 'Set BACKUP_TEST_DATABASE to have them restored and compared every week.'];
        }
        if ($last && ! $last['ok']) {
            return ['problem', 'The last backup could not be restored', "{$last['backup']} failed the test. Look in the log."];
        }

        return $last && Carbon::parse($last['at'])->isAfter(now()->subDays(15))
            ? ['ok', 'Restore test', 'Passed '.Carbon::parse($last['at'])->diffForHumans().'.']
            : ['warning', 'The restore test has not run lately', 'It should run every week.'];
    }

    // From the log, so it also catches what went wrong in the automatic tasks.
    private function errors(): array
    {
        $since = now()->subDay();
        $found = [];
        foreach (File::glob(storage_path('logs/laravel*.log')) as $file) {
            if (filemtime($file) < $since->timestamp) {
                continue;
            }
            $tail = (string) file_get_contents($file, offset: max(0, filesize($file) - self::LOG_TAIL));
            preg_match_all('/^\[(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\] '.preg_quote(app()->environment(), '/').'\.(?:ERROR|CRITICAL|ALERT|EMERGENCY): (.*)$/m', $tail, $lines, PREG_SET_ORDER);
            array_push($found, ...array_filter($lines, fn ($line) => Carbon::parse($line[1])->isAfter($since)));
        }
        if (! $found) {
            return ['ok', 'Errors', 'None in the last 24 hours.'];
        }
        usort($found, fn ($a, $b) => $a[1] <=> $b[1]);

        return ['problem', count($found) === 1 ? '1 error in the last 24 hours' : count($found).' errors in the last 24 hours', 'The last one: '.Str::limit(preg_replace('/ \{".*$/', '', end($found)[2]), 200)];
    }

    private function email(): array
    {
        return $this->canMail()
            ? ['ok', 'Alerts by email', 'Sent to '.(implode(', ', $this->recipients()) ?: 'nobody yet').'.']
            : ['warning', 'Alerts are not sent by email', 'They only show in this app. Fill in the MAIL_ lines in .env.'];
    }

    // Two days, because the computer may be off for a closing day.
    private function age(array $backups, string $name): array
    {
        $made = $backups ? $this->backups->madeAt($backups[0]) : null;

        return $made?->isAfter(now()->subDays(2))
            ? ['ok', $name, 'Made '.$made->diffForHumans().'.']
            : ['problem', "$name is missing", $made ? 'The newest is from '.$made->format('j F Y').'.' : 'None has been made yet.'];
    }

    private function canMail(): bool
    {
        return ! in_array(config('mail.default'), ['log', 'array', null], true) || app()->runningUnitTests();
    }

    /** @return list<string> */
    private function recipients(): array
    {
        if ($address = config('app.alert_email')) {
            return [$address];
        }
        try {
            return User::role('owner')->where('is_active', true)->pluck('email')->values()->all();
        } catch (Throwable) {
            return [];
        }
    }

    private function mail(array $to, string $subject, string $text): void
    {
        Mail::raw($text, fn ($message) => $message->to($to)->subject($subject));
    }
}
