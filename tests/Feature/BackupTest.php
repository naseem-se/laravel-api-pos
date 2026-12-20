<?php

namespace Tests\Feature;

use App\Services\BackupService;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

// Making and restoring need MySQL and are tested outside this suite.
class BackupTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/backups-'.uniqid();
        File::makeDirectory("$this->folder/second", recursive: true);
        config(['backup.folder' => $this->folder, 'backup.copy_to' => "$this->folder/second", 'app.business_timezone' => 'Asia/Karachi']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);
        parent::tearDown();
    }

    public function test_it_keeps_all_of_two_days_then_fourteen_days_and_twelve_months(): void
    {
        $names = [];
        for ($day = now()->setDate(2026, 12, 20), $i = 0; $i < 800; $i++, $day->subDay()) {
            array_push($names, "backup-{$day->format('Y-m-d')}-040000.zip", "backup-{$day->format('Y-m-d')}-090000.zip");
        }
        $kept = app(BackupService::class)->kept($names);

        $this->assertCount(14 + 2 + 11, $kept);
        $this->assertContains('backup-2026-12-07-090000.zip', $kept);
        $this->assertContains('backup-2026-12-19-040000.zip', $kept);
        $this->assertNotContains('backup-2026-12-18-040000.zip', $kept);
        $this->assertContains('backup-2026-01-31-090000.zip', $kept);
        $this->assertNotContains('backup-2025-12-31-090000.zip', $kept);
    }

    public function test_it_is_due_from_four_in_the_morning_restaurant_time(): void
    {
        $backups = app(BackupService::class);
        $this->assertTrue($backups->isDue());
        touch("$this->folder/backup-2026-12-19-040010.zip");

        $this->travelTo('2026-12-19 22:59:00'); // 03:59 on the 20th in Karachi
        $this->assertFalse($backups->isDue());
        $this->travelTo('2026-12-19 23:00:00');
        $this->assertTrue($backups->isDue());
    }

    public function test_the_second_place_catches_up_and_must_exist(): void
    {
        File::put("$this->folder/backup-2026-12-18-040000.zip", 'a');
        File::put("$this->folder/backup-2026-12-19-040000.zip", 'b');
        $this->assertSame(2, app(BackupService::class)->copyElsewhere());
        $this->assertSame(0, app(BackupService::class)->copyElsewhere());
        $this->assertSame('b', File::get("$this->folder/second/backup-2026-12-19-040000.zip"));

        $this->travelTo('2026-12-19 12:00:00');
        config(['backup.copy_to' => "$this->folder/unplugged"]);
        $this->artisan('backup:run --due')->assertFailed()->expectsOutputToContain('Is the disk connected?');
        $this->assertDirectoryDoesNotExist("$this->folder/unplugged");
    }

    public function test_without_a_good_password_no_backup_is_made(): void
    {
        config(['backup.password' => 'short']);
        $this->artisan('backup:run')->assertFailed();
        $this->assertSame([], app(BackupService::class)->all($this->folder));
    }
}
