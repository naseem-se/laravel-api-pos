<?php

namespace Tests\Feature;

use App\Services\HealthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class HealthTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    private string $storage;

    // A healthy server: everything set up, a fresh backup in both places, the clock running.
    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/health-'.uniqid();
        foreach (['app/backups/second', 'logs', 'framework/views'] as $folder) {
            File::makeDirectory("$this->storage/$folder", recursive: true);
        }
        $this->app->useStoragePath($this->storage);
        config(['app.business_timezone' => 'Asia/Karachi', 'backup' => ['password' => str_repeat('x', 30), 'folder' => "$this->storage/app/backups", 'copy_to' => "$this->storage/app/backups/second", 'test_database' => 'check']]);
        foreach (['', 'second/'] as $place) {
            touch("$this->storage/app/backups/{$place}backup-".now('Asia/Karachi')->format('Y-m-d-His').'.zip');
        }
        File::put("$this->storage/app/backups/last-restore-test.json", json_encode(['at' => now()->toIso8601String(), 'ok' => true, 'backup' => 'a']));
        app(HealthService::class)->beat();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function problems(): array
    {
        return array_column(app(HealthService::class)->problems(), 'key');
    }

    private function log(string $line, int $hoursAgo = 1): void
    {
        $file = "$this->storage/logs/laravel-".now()->format('Y-m-d').'.log';
        File::append($file, '['.now()->subHours($hoursAgo)->format('Y-m-d H:i:s')."] $line\n");
        touch($file, now()->timestamp);
    }

    public function test_a_healthy_server_has_no_problems(): void
    {
        $this->getJson('/api/health')->assertOk();
        $this->assertSame([], $this->problems());
        $this->get('/up')->assertOk();
    }

    public function test_each_failure_is_found(): void
    {
        touch("$this->storage/app/schedule-ran", now()->subMinutes(16)->timestamp);
        $this->assertSame(['schedule'], $this->problems());
        $this->get('/up')->assertStatus(500)->assertDontSee('Automatic tasks');
        app(HealthService::class)->beat();

        File::delete(File::glob("$this->storage/app/backups/second/*.zip"));
        $this->assertSame(['secondCopy'], $this->problems());
        $this->travel(49)->hours();
        app(HealthService::class)->beat();
        touch("$this->storage/app/schedule-ran", now()->timestamp);
        $this->assertSame(['backup', 'secondCopy'], $this->problems());
        $this->travelBack();
        config(['backup.copy_to' => null]);
        touch("$this->storage/app/schedule-ran");

        File::put("$this->storage/app/backups/last-restore-test.json", json_encode(['at' => now()->toIso8601String(), 'ok' => false, 'backup' => 'a']));
        $this->assertSame(['restoreTest'], $this->problems());
        config(['backup.password' => '', 'backup.test_database' => null]);
        $this->assertSame(['backup'], $this->problems());
        config(['backup.password' => str_repeat('x', 30)]);

        DB::table('migrations')->orderByDesc('id')->limit(1)->delete();
        $this->assertSame(['database'], $this->problems());
    }

    public function test_errors_of_the_last_day_count_but_refusals_do_not(): void
    {
        $this->log('testing.ERROR: too old', 25);
        $this->log('testing.INFO: fine');
        $this->log('local.ERROR: another environment');
        $this->assertSame([], $this->problems());

        $this->log('testing.ERROR: Division by zero {"userId":1,"exception":"[object]..."}');
        $error = app(HealthService::class)->problems()[0];
        $this->assertSame(['1 error in the last 24 hours', 'The last one: Division by zero'], [$error['title'], $error['detail']]);
        $this->get('/up')->assertOk(); // the app still works
    }

    public function test_a_problem_is_mailed_once_a_day_and_again_after_it_was_solved(): void
    {
        $this->makeRestaurant();
        $health = app(HealthService::class);
        $sent = fn () => count(Mail::getSymfonyTransport()->messages());

        $this->assertSame([], $health->alert());
        $this->log('testing.ERROR: broken');
        $this->assertSame(['1 error in the last 24 hours'], $health->alert());
        $mail = Mail::getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $this->assertSame('owner@cafe.test', $mail->getTo()[0]->getAddress());
        $this->assertStringContainsString('broken', $mail->getTextBody());
        $this->assertSame([], $health->alert());
        $this->assertSame(1, $sent());

        File::delete(File::glob("$this->storage/logs/*.log"));
        $health->alert();
        $this->log('testing.ERROR: again');
        $health->alert();
        $this->assertSame(2, $sent());
        $this->travel(25)->hours();
        touch("$this->storage/app/schedule-ran", now()->timestamp);
        $this->log('testing.ERROR: still');
        $this->assertSame(['1 error in the last 24 hours'], $health->alert());
        $this->assertSame(3, $sent());
    }

    public function test_only_the_owner_sees_the_checks(): void
    {
        $users = $this->makeRestaurant()['users'];
        $this->as($users['owner'], 'GET', 'system/health')->assertOk()->assertJsonCount(8, 'data')->assertJsonPath('data.0.level', 'ok');
        $this->as($users['manager'], 'GET', 'system/health')->assertForbidden();
    }
}
