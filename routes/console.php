<?php

use App\Services\BackupService;
use App\Services\HealthService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('backup:run {--due : Only if last night\'s backup is missing}', function (BackupService $backups) {
    try {
        if (! $this->option('due') || $backups->isDue()) {
            $file = $backups->make();
            $this->info('Backup made: '.$file.' ('.round(filesize($file) / 1048576, 1).' MB)');
        }
        $copied = $backups->copyElsewhere();
        config('backup.copy_to')
            ? $this->info("Copied to the second place: $copied")
            : $this->warn('BACKUP_COPY_TO is not set: if this disk breaks, the backups are lost with it.');
    } catch (Throwable $e) {
        Log::error('Backup failed: '.$e->getMessage());
        $this->error($e->getMessage());

        return 1;
    }
})->purpose('Back up the database and the uploaded files, encrypted');

Artisan::command('backup:test', function (BackupService $backups) {
    try {
        $this->info('Restored and compared, every row is the same: '.$backups->test());
    } catch (Throwable $e) {
        Log::error('Restore test failed: '.$e->getMessage());
        $this->error($e->getMessage());

        return 1;
    }
})->purpose('Restore the newest backup into BACKUP_TEST_DATABASE and compare it');

Artisan::command('backup:restore {file} {--without-backup : Do not save the present data first}', function (BackupService $backups, string $file) {
    $this->warn('This replaces ALL present data with the data in '.basename($file).'. Orders and payments since then are lost.');
    if (! $this->confirm('Continue?')) {
        return 1;
    }
    try {
        if (! $this->option('without-backup')) {
            $this->info('The present data is saved in '.$backups->make());
        }
        $backups->restore($file);
        $this->info('Done. Everybody has to sign in again.');
    } catch (Throwable $e) {
        Log::error('Restore failed: '.$e->getMessage());
        $this->error($e->getMessage());
        app()->isDownForMaintenance() && $this->error('The site stays closed. Solve this and run the same command again with --without-backup.');

        return 1;
    }
})->purpose('Put the data of a backup back');

Artisan::command('health:check {--test-mail : Only send a test mail}', function (HealthService $health) {
    try {
        if ($this->option('test-mail')) {
            $this->info('Sent to '.implode(', ', $health->testMail()));

            return 0;
        }
        foreach ($health->checks() as $check) {
            $this->line(sprintf('%-8s %s: %s', $check['level'], $check['title'], $check['detail']));
        }
        $mailed = $health->alert();
        $mailed && $this->info('Mailed: '.implode(', ', $mailed));
    } catch (Throwable $e) {
        Log::error('Alert could not be mailed: '.$e->getMessage());
        $this->error($e->getMessage());

        return 1;
    }
})->purpose('Check the app and mail new problems to the owner');

// Locks in files, not in the database: the check has to run when the database is down.
Schedule::useCache('file');
Schedule::call(fn () => app(HealthService::class)->beat())->everyMinute()->name('heartbeat');

// Every hour, because a computer in a restaurant may be switched off at night: it then happens in the morning.
Schedule::command('backup:run --due')->hourly()->withoutOverlapping(180);
Schedule::command('backup:test')->hourlyAt(30)->when(fn () => app(BackupService::class)->isTestDue())->withoutOverlapping(180);

// After the backup, so the first run on a new server does not report a missing one.
Schedule::command('health:check')->everyTenMinutes();
