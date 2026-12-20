<?php

namespace App\Services;

use App\Support\BusinessTime;
use ErrorException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use ZipArchive;

// One backup is one zip file, encrypted with AES-256 and the BACKUP_PASSWORD. The tar of Windows opens it without this app.
// It holds database.sql and every uploaded file.
class BackupService
{
    private const HOUR = 4; // a backup is due from 4 in the morning, restaurant time

    private const FILES = ['private', 'public']; // in storage/app

    private const MARKER = 'restore_test_marker';

    public function isDue(): bool
    {
        $now = BusinessTime::now();
        $since = $now->copy()->setTime(self::HOUR, 0);
        if ($since->isAfter($now)) {
            $since->subDay();
        }
        $newest = $this->all($this->folder())[0] ?? null;

        return ! $newest || $this->madeAt($newest)->isBefore($since);
    }

    public function make(): string
    {
        $name = 'backup-'.BusinessTime::now()->format('Y-m-d-His').'.zip';
        $target = $this->folder().'/'.$name;

        return $this->withWorkFolder(function (string $work) use ($name, $target) {
            $this->dump(config('database.default'), "$work/database.sql");

            $zip = new ZipArchive;
            $opened = $zip->open("$work/$name", ZipArchive::CREATE | ZipArchive::EXCL);
            $this->check($opened === true, 'The backup file cannot be created.');
            $zip->setPassword($this->password());
            $this->add($zip, "$work/database.sql", 'database.sql');
            foreach (self::FILES as $folder) {
                $root = storage_path("app/$folder");
                foreach (is_dir($root) ? File::allFiles($root) : [] as $file) {
                    $this->add($zip, $file->getPathname(), "files/$folder/".str_replace('\\', '/', $file->getRelativePathname()));
                }
            }
            $this->check($zip->close(), 'The backup could not be written. Check that the disk is not full.');

            // Read it all back before trusting it.
            $this->read("$work/$name", function ($stream, string $entry) use ($work) {
                $this->check($entry !== 'database.sql' || $this->hash($stream) === hash_file('sha256', "$work/database.sql"), 'The backup cannot be read back correctly.');
            });
            $this->check(rename("$work/$name", $target), "The backup cannot be saved in {$this->folder()}.");
            $this->prune($this->folder());

            return $target;
        });
    }

    // Brings the second place up to date, also with backups made while it was not connected. Returns how many were copied.
    public function copyElsewhere(): int
    {
        $to = config('backup.copy_to');
        if (! $to) {
            return 0;
        }
        // Never made here: a disk that is not connected must not turn into a folder on this one.
        $this->check(is_dir($to), "The second backup place $to is not there. Is the disk connected?");

        $missing = array_diff(array_map('basename', $this->all($this->folder())), array_map('basename', $this->all($to)));
        $kept = $this->kept(array_map('basename', [...$this->all($to), ...$missing]));
        $missing = array_intersect($missing, $kept);
        foreach ($missing as $name) {
            $from = $this->folder()."/$name";
            $copied = @copy($from, "$to/$name.part") && hash_file('sha256', "$to/$name.part") === hash_file('sha256', $from) && rename("$to/$name.part", "$to/$name");
            if (! $copied) {
                @unlink("$to/$name.part");
            }
            $this->check($copied, "The backup could not be copied to $to. Check that it is not full.");
        }
        $this->prune($to);

        return count($missing);
    }

    public function isTestDue(): bool
    {
        $last = $this->lastTest();

        return config('backup.test_database') && (! $last || ! $last['ok'] || Carbon::parse($last['at'])->isBefore(now()->subWeek()));
    }

    public function lastTest(): ?array
    {
        $file = config('backup.folder').'/last-restore-test.json';

        return is_file($file) ? json_decode(file_get_contents($file), true) : null;
    }

    // Restores the newest backup into a database of its own and compares every row with the backup.
    public function test(): string
    {
        $backup = $this->all(config('backup.copy_to') ?: $this->folder())[0] ?? null;
        $result = ['at' => now()->toIso8601String(), 'ok' => false, 'backup' => $backup ? basename($backup) : null];
        try {
            $this->check($backup !== null, 'There is no backup to test.');
            $this->restoreIntoTestDatabase($backup);
            $result['ok'] = true;

            return $backup;
        } finally {
            File::put($this->folder().'/last-restore-test.json', json_encode($result));
        }
    }

    public function restore(string $backup): void
    {
        $this->withWorkFolder(function (string $work) use ($backup) {
            $this->unpack($backup, $work);
            $main = config('database.default');
            Artisan::call('down', ['--render' => 'errors::503', '--retry' => 15, '--refresh' => 15]);
            Schema::connection($main)->dropAllTables();
            $this->load($main, "$work/database.sql");
            // A backup from before an update gets that update now.
            $this->check(Artisan::call('migrate', ['--force' => true]) === 0, 'The database updates failed: '.Artisan::output());
            // Sign-ins that were ended since the backup must not come back to life.
            DB::table('personal_access_tokens')->delete();
            foreach (self::FILES as $folder) {
                if (is_dir("$work/files/$folder")) {
                    $this->check(File::copyDirectory("$work/files/$folder", storage_path("app/$folder")), 'The uploaded files could not be put back.');
                }
            }
            Artisan::call('cache:clear');
            Artisan::call('up');
        });
    }

    /** @return string[] full paths, newest first */
    public function all(string $folder): array
    {
        $files = array_filter(is_dir($folder) ? scandir($folder) : [], fn ($name) => preg_match('/^backup-\d{4}-\d\d-\d\d-\d{6}\.zip$/', $name));
        rsort($files);

        return array_map(fn ($name) => "$folder/$name", $files);
    }

    // The newest of each of the last 14 days with a backup, and of each of the last 12 months. Of the last two days all:
    // the data saved before a restore must not push out the backup that is being restored.
    /** @param string[] $names newest first or not */
    public function kept(array $names): array
    {
        rsort($names);
        $newestOfEach = fn (int $length, int $count) => array_slice(array_values(array_reduce($names, fn ($seen, $name) => $seen + [substr($name, 0, $length) => $name], [])), 0, $count);

        $lastTwoDays = array_map(fn ($name) => substr($name, 0, strlen('backup-2026-12-20')), $newestOfEach(strlen('backup-2026-12-20'), 2));
        $recent = array_filter($names, fn ($name) => in_array(substr($name, 0, strlen('backup-2026-12-20')), $lastTwoDays, true));

        return array_values(array_unique([...$recent, ...$newestOfEach(strlen('backup-2026-12-20'), 14), ...$newestOfEach(strlen('backup-2026-12'), 12)]));
    }

    private function prune(string $folder): void
    {
        $names = array_map('basename', $this->all($folder));
        foreach (array_diff($names, $this->kept($names)) as $old) {
            unlink("$folder/$old");
        }
    }

    private function folder(): string
    {
        File::ensureDirectoryExists($folder = config('backup.folder'), 0700);

        return $folder;
    }

    public function madeAt(string $backup): Carbon
    {
        return Carbon::createFromFormat('Y-m-d-His', substr(basename($backup, '.zip'), strlen('backup-')), config('app.business_timezone'));
    }

    private function password(): string
    {
        $password = (string) config('backup.password');
        $this->check(strlen($password) >= 20, 'BACKUP_PASSWORD in .env is missing or shorter than 20 characters. No backup was made.');

        return $password;
    }

    private function add(ZipArchive $zip, string $file, string $name): void
    {
        $this->check($zip->addFile($file, $name) && $zip->setEncryptionName($name, ZipArchive::EM_AES_256), "$name could not be added to the backup.");
    }

    // Hands every file in the backup to $use, and fails if one is damaged, or the password is wrong.
    private function read(string $backup, callable $use): void
    {
        $zip = new ZipArchive;
        $this->check($zip->open($backup) === true, basename($backup).' is damaged or is not a backup.');
        $zip->setPassword($this->password());
        $this->check($zip->locateName('database.sql') !== false, basename($backup).' has no database in it.');
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $stream = $zip->getStreamIndex($i);
            $this->check($stream !== false, "$name cannot be opened. Is BACKUP_PASSWORD the one this backup was made with?");
            $size = $zip->statIndex($i)['size'];
            try {
                $use($stream, $name, $size);
                while (! feof($stream) && fread($stream, 1 << 20) !== false);
                $this->check(ftell($stream) === $size, "$name in the backup is damaged.");
            } catch (ErrorException $e) { // how PHP reports a wrong checksum
                throw new RuntimeException("$name in ".basename($backup).' is damaged: '.$e->getMessage());
            } finally {
                fclose($stream);
            }
        }
    }

    private function unpack(string $backup, string $work): void
    {
        $this->read($backup, function ($stream, string $name, int $size) use ($work) {
            $this->check($name === 'database.sql' || (str_starts_with($name, 'files/') && ! str_contains($name, '..')), "$name does not belong in a backup.");
            File::ensureDirectoryExists(dirname("$work/$name"));
            $file = fopen("$work/$name", 'wb');
            try {
                $this->check(stream_copy_to_stream($stream, $file) === $size, "$name could not be unpacked. Check that the disk is not full.");
            } finally {
                fclose($file); // an open file cannot be removed on Windows, and this one is not encrypted
            }
        });
    }

    private function restoreIntoTestDatabase(string $backup): void
    {
        $main = config('database.default');
        $name = config('backup.test_database');
        $this->check($name && $name !== config("database.connections.$main.database"), 'BACKUP_TEST_DATABASE must name a database of its own.');
        config(['database.connections.restore_test' => ['database' => $name] + config("database.connections.$main")]);
        DB::purge('restore_test');
        $schema = Schema::connection('restore_test');

        // A wrong name here must never empty a database that is in use.
        $this->check($schema->hasTable(self::MARKER) || $schema->getTables($name) === [], "The database $name is not empty. The restore test needs one of its own.");
        $empty = function () use ($schema) {
            $schema->dropAllTables();
            $schema->create(self::MARKER, fn ($table) => $table->id());
        };
        $empty();
        try {
            $this->withWorkFolder(function (string $work) use ($backup, $schema) {
                $this->unpack($backup, $work);
                $this->load('restore_test', "$work/database.sql");
                $schema->drop(self::MARKER);
                $this->dump('restore_test', "$work/again.sql");
                $this->check($this->contentHash("$work/database.sql") === $this->contentHash("$work/again.sql"), 'The restored data differs from the backup.');
            });
        } finally {
            $empty();
        }
    }

    private function dump(string $connection, string $file): void
    {
        $this->mysql(['mariadb-dump', 'mysqldump'], $connection, ['--single-transaction', '--quick', '--no-tablespaces', '--default-character-set=utf8mb4', "--result-file=$file"], []);
        $handle = fopen($file, 'rb');
        fseek($handle, -min(200, filesize($file)), SEEK_END);
        $end = stream_get_contents($handle);
        fclose($handle);
        $this->check(str_contains($end, 'Dump completed'), 'The copy of the database is not complete.');
    }

    private function load(string $connection, string $file): void
    {
        $this->mysql(['mariadb', 'mysql'], $connection, ['--default-character-set=utf8mb4'], ['-e', 'source '.str_replace('\\', '/', $file)]);
    }

    private function mysql(array $programs, string $connection, array $options, array $after): void
    {
        $db = config("database.connections.$connection");
        $this->check(in_array($db['driver'], ['mysql', 'mariadb'], true), 'Backups need MySQL or MariaDB.');
        $finder = new ExecutableFinder;
        $folder = array_filter([config('backup.mysql_folder')]);
        $program = $finder->find($programs[0], null, $folder) ?? $finder->find($programs[1], null, $folder);
        $this->check($program !== null, "{$programs[1]} was not found. Set BACKUP_MYSQL_FOLDER in .env.");

        $this->withWorkFolder(function (string $work) use ($db, $program, $options, $after) {
            // In a file, because a password on the command line can be seen by other users of the server.
            $quote = fn ($value) => '"'.addcslashes((string) $value, '"\\').'"';
            $place = empty($db['unix_socket']) ? "host={$quote($db['host'])}\nport=".(int) $db['port'] : "socket={$quote($db['unix_socket'])}";
            touch("$work/my.cnf");
            chmod("$work/my.cnf", 0600);
            file_put_contents("$work/my.cnf", "[client]\nuser={$quote($db['username'])}\npassword={$quote($db['password'])}\n$place\n");
            $done = Process::forever()->run([$program, "--defaults-extra-file=$work/my.cnf", ...$options, $db['database'], ...$after]);
            $this->check($done->successful(), basename($program).' failed: '.trim($done->errorOutput()));
        });
    }

    // The same data gives the same answer: comment lines name the database and the date.
    private function contentHash(string $file): string
    {
        $hash = hash_init('sha256');
        $handle = fopen($file, 'rb');
        $lineStart = true;
        while (($part = fgets($handle, 1 << 20)) !== false) {
            if (! $lineStart || ! str_starts_with($part, '--')) {
                hash_update($hash, $part);
            }
            $lineStart = str_ends_with($part, "\n");
        }
        fclose($handle);

        return hash_final($hash);
    }

    private function hash($stream): string
    {
        $hash = hash_init('sha256');
        hash_update_stream($hash, $stream);

        return hash_final($hash);
    }

    // Holds unencrypted data for a moment, so it is always removed, also what a power cut left behind.
    private function withWorkFolder(callable $use): mixed
    {
        $parent = $this->folder();
        foreach (File::directories($parent) as $left) {
            if (str_starts_with(basename($left), 'work-') && filemtime($left) < time() - 86400) {
                File::deleteDirectory($left);
            }
        }
        File::makeDirectory($work = "$parent/work-".bin2hex(random_bytes(6)), 0700);
        try {
            return $use($work);
        } finally {
            File::deleteDirectory($work);
        }
    }

    private function check(bool $fine, string $message): void
    {
        $fine || throw new RuntimeException($message);
    }
}
