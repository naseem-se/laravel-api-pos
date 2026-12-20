<?php

namespace Tests\Feature;

use App\Models\Expense;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

class ExpenseTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    private array $shop;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.business_timezone' => 'Asia/Karachi']);
        Carbon::setTestNow('2027-03-31 10:00');
        $this->shop = $this->makeRestaurant();
    }

    public function test_a_repeating_expense_is_entered_once_for_each_date(): void
    {
        $this->schedule(['starts_on' => '2027-01-31'])->assertCreated()->assertJsonPath('data.next_on', '2027-04-30');
        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31'], $this->dates());
        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31'], $this->dates());

        // Entered by mistake: it must not come back.
        $this->boss('DELETE', 'expenses/'.Expense::first()->id, ['reason' => 'Not open yet'])->assertOk();
        $this->assertSame(['2027-02-28', '2027-03-31'], $this->dates());

        // 1 am on 30 April in Pakistan, still the 29th in UTC. The report is opened first, not the list.
        Carbon::setTestNow('2027-04-29 18:30');
        $this->assertEquals(0, $this->boss('GET', 'reports/summary?days=1')->json('summary.expenses.total'));
        Carbon::setTestNow('2027-04-29 20:00');
        $this->assertEquals(50000, $this->boss('GET', 'reports/summary?days=1')->json('summary.expenses.total'));
        $this->assertSame(['2027-02-28', '2027-03-31', '2027-04-30'], $this->dates());

        // Nobody opened the app for two months.
        Carbon::setTestNow('2027-06-30 10:00');
        $this->assertSame(['2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31', '2027-06-30'], $this->dates());
    }

    public function test_weekly_and_yearly_dates(): void
    {
        $this->schedule(['frequency' => 'weekly', 'starts_on' => '2027-03-20']);
        $this->assertSame(['2027-03-20', '2027-03-27'], $this->dates());
        $this->schedule(['frequency' => 'yearly', 'starts_on' => '2026-04-01'])->assertJsonPath('data.next_on', '2027-04-01');
        $this->schedule(['starts_on' => '2026-03-30'])->assertUnprocessable();
        $this->schedule(['starts_on' => '2027-05-01'])->assertJsonPath('data.next_on', '2027-05-01');
        $this->assertCount(3, $this->dates());
    }

    public function test_changing_pausing_and_resuming_touch_only_the_future(): void
    {
        $rent = $this->schedule(['starts_on' => '2027-03-31'])->json('data');
        $change = fn ($data) => $this->boss('PUT', "expenses/schedules/{$rent['id']}", [...$this->rent(), 'starts_on' => '2027-04-30', ...$data]);

        $change(['amount' => 60000])->assertOk()->assertJsonPath('data.next_on', '2027-04-30');
        $this->assertEquals(50000, Expense::first()->amount);
        $change(['starts_on' => '2027-03-31'])->assertStatus(400); // that date is entered already
        $change(['starts_on' => '2027-03-30'])->assertStatus(400);

        // Still counted from the 31st.
        Carbon::setTestNow('2027-05-31 10:00');
        $this->assertSame(['2027-03-31', '2027-04-30', '2027-05-31'], $this->dates());

        $this->boss('PATCH', "expenses/schedules/{$rent['id']}", ['is_active' => false])->assertOk();
        Carbon::setTestNow('2027-08-10 10:00');
        $this->assertCount(3, $this->dates());
        $this->boss('PATCH', "expenses/schedules/{$rent['id']}", ['is_active' => true])->assertOk()->assertJsonPath('data.next_on', '2027-08-31');
        $this->assertCount(3, $this->dates());

        $change(['starts_on' => '2027-08-15', 'frequency' => 'weekly'])->assertOk();
        Carbon::setTestNow('2027-08-22 10:00');
        $this->assertSame(['2027-08-15', '2027-08-22'], array_slice($this->dates(), -2));
        // Paused and resumed on a day that is entered already.
        foreach ([false, true] as $active) {
            $this->boss('PATCH', "expenses/schedules/{$rent['id']}", ['is_active' => $active])->assertOk();
        }
        $this->assertCount(5, $this->dates());
    }

    public function test_corrections_need_a_reason_and_stay_visible(): void
    {
        $id = $this->expense(['amount' => 100]);
        $edit = fn ($data) => $this->boss('PUT', "expenses/$id", $data);
        $edit(['amount' => 120])->assertStatus(400);
        $edit(['expense_date' => '2027-03-30'])->assertStatus(400);
        $edit(['amount' => '100.00', 'notes' => 'Paid by Ali'])->assertOk(); // no money changed
        $edit(['amount' => 120, 'reason' => 'Read the bill wrong'])->assertOk();
        $this->boss('DELETE', "expenses/$id")->assertUnprocessable();
        $this->boss('DELETE', "expenses/$id", ['reason' => 'Entered twice'])->assertOk()->assertJsonPath('data.void_reason', 'Entered twice');
        $edit(['amount' => 1, 'reason' => 'x'])->assertStatus(400);

        $history = $this->boss('GET', "expenses/$id/history")->assertOk()->json('data');
        $this->assertCount(3, $history);
        $this->assertEquals(['100.00', '120.00', 'Read the bill wrong', 'manager'], [$history[1]['before']['amount'], $history[1]['after']['amount'], $history[1]['after']['reason'], $history[1]['user']['name']]);
        $this->assertTrue($history[0]['after']['is_void']);
    }

    public function test_a_receipt_is_private_and_never_lost(): void
    {
        Storage::fake('local');
        $id = $this->expense();
        $attach = fn ($file) => $this->boss('POST', "expenses/$id/receipt", ['receipt' => $file]);
        $this->boss('GET', "expenses/$id/receipt")->assertNotFound();
        // Real files: Laravel's fake ones report the type of their name, not of their content.
        $real = function (string $name, string $content) {
            file_put_contents($path = tempnam(sys_get_temp_dir(), 'receipt'), $content);

            return new UploadedFile($path, $name, test: true);
        };
        $attach($real('bill.png', '<?php echo 1;'))->assertUnprocessable();
        $attach($real('bill.pdf', '<html><script>alert(1)</script></html>'))->assertUnprocessable();
        $attach($real('bill.pdf', "%PDF-1.4\n%%EOF"))->assertOk();
        $attach(UploadedFile::fake()->image('big.jpg')->size(6000))->assertUnprocessable();

        $attach(UploadedFile::fake()->image('bill.jpg'))->assertOk()->assertJsonPath('data.has_receipt', true)->assertJsonMissingPath('data.receipt_path');
        $this->boss('GET', "expenses/$id/receipt")->assertOk()->assertHeader('content-type', 'image/jpeg')->assertHeader('x-content-type-options', 'nosniff');
        $this->as($this->shop['users']['cashier'], 'GET', "expenses/$id/receipt")->assertForbidden();

        $attach(UploadedFile::fake()->image('better.png'))->assertOk();
        $this->assertCount(3, Storage::disk('local')->allFiles('receipts'));
        $this->boss('DELETE', "expenses/$id", ['reason' => 'x'])->assertOk();
        $attach(UploadedFile::fake()->image('late.png'))->assertStatus(400);
        $this->boss('GET', "expenses/$id/receipt")->assertOk();
    }

    public function test_expenses_lower_the_profit_and_every_screen_agrees(): void
    {
        $this->completeOrder($this->shop, $this->placeOrder($this->shop)->json('data.id')); // sold at 100, bun costs 5
        $this->expense(['amount' => 30, 'category' => 'Utilities']);
        $this->expense(['amount' => 12.5, 'category' => 'Rent', 'expense_date' => '2027-03-01']);
        $this->expense(['amount' => 7, 'expense_date' => '2027-02-28']);
        $this->expense(['amount' => 8, 'expense_date' => '2027-04-01']);
        $this->boss('DELETE', 'expenses/'.$this->expense(['amount' => 900]), ['reason' => 'x'])->assertOk();

        $report = $this->boss('GET', 'reports/summary?from=2027-03-01&to=2027-03-31')->assertOk()->json('summary');
        $this->assertEquals([95, 42.5, 52.5], [$report['food_cost']['gross_profit'], $report['expenses']['total'], $report['net_profit']]);
        $this->assertEquals([['Utilities', 30], ['Rent', 12.5]], array_map(fn ($row) => [$row['category'], $row['total']], $report['expenses']['by_category']));
        $this->assertEquals(42.5, $this->boss('GET', 'expenses/summary?from=2027-03-01&to=2027-03-31')->json('data.total_amount'));
        $this->assertEquals(42.5, $this->boss('GET', 'purchases/summary')->json('data.expenses_this_month'));
    }

    private function boss(string $method, string $uri, array $data = [])
    {
        return $this->as($this->shop['users']['manager'], $method, $uri, $data);
    }

    private function rent(): array
    {
        return ['category' => 'Rent', 'description' => 'Shop rent', 'amount' => 50000, 'payment_method' => 'bank_transfer', 'frequency' => 'monthly'];
    }

    private function schedule(array $data)
    {
        return $this->boss('POST', 'expenses/schedules', [...$this->rent(), ...$data]);
    }

    private function expense(array $data = []): int
    {
        return $this->boss('POST', 'expenses', [
            'category' => 'Other', 'description' => 'Bill', 'amount' => 10, 'payment_method' => 'cash', 'expense_date' => '2027-03-31', ...$data,
        ])->assertCreated()->json('data.id');
    }

    /** @return string[] the dates on the list, oldest first */
    private function dates(): array
    {
        return array_reverse(array_map(fn ($row) => substr($row['expense_date'], 0, 10), $this->boss('GET', 'expenses')->assertOk()->json('data')));
    }
}
