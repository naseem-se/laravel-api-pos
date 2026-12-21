<?php

namespace Tests\Unit;

use App\Support\ServingTimes;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ServingTimesTest extends TestCase
{
    private function at(string $time): Carbon
    {
        return Carbon::parse($time); // 2026-12-21 is a Monday
    }

    #[Test]
    public function times_in_one_day_include_the_start_and_exclude_the_end(): void
    {
        $lunch = new ServingTimes([1], '12:00', '15:00');

        $this->assertFalse($lunch->includes($this->at('2026-12-21 11:59')));
        $this->assertTrue($lunch->includes($this->at('2026-12-21 12:00')));
        $this->assertFalse($lunch->includes($this->at('2026-12-21 15:00')));
        $this->assertFalse($lunch->includes($this->at('2026-12-22 13:00')), 'Tuesday is not a serving day');
    }

    #[Test]
    public function times_past_midnight_belong_to_the_day_they_started(): void
    {
        $late = new ServingTimes([5], '20:00', '02:00'); // Friday night

        $this->assertTrue($late->includes($this->at('2026-12-25 23:00')), 'Friday 23:00');
        $this->assertTrue($late->includes($this->at('2026-12-26 01:59')), 'Saturday 01:59 is still Friday night');
        $this->assertFalse($late->includes($this->at('2026-12-26 02:00')));
        $this->assertFalse($late->includes($this->at('2026-12-25 01:00')), 'Friday 01:00 belongs to Thursday night');
    }

    #[Test]
    public function days_without_times_cover_the_whole_day(): void
    {
        $weekend = new ServingTimes([6, 7], null, null);

        $this->assertTrue($weekend->includes($this->at('2026-12-26 00:00')));
        $this->assertFalse($weekend->includes($this->at('2026-12-25 12:00')));
    }

    #[Test]
    public function the_text_names_days_only_when_not_every_day(): void
    {
        $this->assertSame('Mon, Fri 08:00 to 11:00', (new ServingTimes([1, 5], '08:00', '11:00'))->text());
        $this->assertSame('08:00 to 11:00', (new ServingTimes(range(1, 7), '08:00', '11:00'))->text());
        $this->assertSame('Always', (new ServingTimes(range(1, 7), null, null))->text());
    }

    #[Test]
    public function a_model_with_nothing_set_has_no_limits(): void
    {
        $this->assertNull(ServingTimes::of((object) ['serve_days' => null, 'serve_from' => null, 'serve_to' => null]));
        $this->assertNotNull(ServingTimes::of((object) ['serve_days' => null, 'serve_from' => '08:00', 'serve_to' => '11:00']));
    }
}
