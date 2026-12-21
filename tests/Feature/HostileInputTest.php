<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\UsesRestaurant;
use Tests\TestCase;

// Input an attacker would send. Each test is behaviour that already holds and must keep holding.
class HostileInputTest extends TestCase
{
    use RefreshDatabase, UsesRestaurant;

    protected $seed = true;

    public function test_search_text_is_data_and_never_sql(): void
    {
        $shop = $this->makeRestaurant();
        $this->placeOrder($shop)->assertCreated();

        foreach (["' OR 1=1 --", "x' UNION SELECT password FROM users --"] as $search) {
            $this->as($shop['users']['cashier'], 'GET', 'orders?search='.urlencode($search))->assertOk()->assertJsonCount(0, 'data');
        }
        $this->as($shop['users']['manager'], 'GET', 'customers?sort='.urlencode('name;drop table x'))->assertUnprocessable();
        $this->assertSame(1, Order::count());
    }

    public function test_script_in_text_is_stored_and_returned_as_plain_json(): void
    {
        $shop = $this->makeRestaurant();
        $id = $this->placeOrder($shop, ['customer_name' => '<img src=x onerror=alert(1)>'])->json('data.id');

        $response = $this->as($shop['users']['cashier'], 'GET', "orders/$id");
        $response->assertJsonPath('data.customer_name', '<img src=x onerror=alert(1)>');
        $this->assertStringContainsString('application/json', $response->headers->get('content-type'));
    }

    public function test_prices_and_status_sent_by_the_client_are_ignored(): void
    {
        $shop = $this->makeRestaurant();

        $this->as($shop['users']['cashier'], 'POST', 'orders', [
            'order_type' => 'takeaway', 'total_amount' => 1, 'subtotal_amount' => 1, 'status' => 'completed', 'paid_amount' => 1,
            'items' => [['menu_item_id' => $shop['burger']->id, 'quantity' => 1, 'price' => 1, 'unit_price' => 1, 'subtotal' => 1]],
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.subtotal_amount', fn ($v) => (float) $v === 100.0)
            ->assertJsonPath('data.total_amount', fn ($v) => (float) $v === 100.0)
            ->assertJsonPath('data.items.0.price', fn ($v) => (float) $v === 100.0)
            ->assertJsonPath('data.payment_status', 'unpaid');
    }

    public function test_only_real_images_up_to_5_mb_are_uploaded_by_menu_managers(): void
    {
        Storage::fake('public');
        $shop = $this->makeRestaurant();
        $upload = fn ($user, $file) => $this->as($user, 'POST', 'uploads/image', ['image' => $file]);

        foreach ([['shell.php', '<?php echo 1;'], ['x.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>'], ['x.html', '<script>1</script>']] as [$name, $content]) {
            $upload($shop['users']['owner'], UploadedFile::fake()->createWithContent($name, $content))->assertUnprocessable();
        }
        $upload($shop['users']['owner'], UploadedFile::fake()->image('big.jpg')->size(6000))->assertUnprocessable();
        $upload($shop['users']['cashier'], UploadedFile::fake()->image('ok.png'))->assertForbidden();
        $upload($shop['users']['owner'], UploadedFile::fake()->image('ok.png', 50, 50))->assertOk();
    }

    public function test_old_and_forged_tokens_are_refused_and_no_secret_is_returned(): void
    {
        $shop = $this->makeRestaurant();
        $owner = $shop['users']['owner'];
        $old = $owner->createToken('old');
        $old->accessToken->forceFill(['created_at' => now()->subDays(8)])->save();

        $this->as($owner, 'GET', 'auth/me', [], $old->plainTextToken)->assertUnauthorized();
        $this->as($owner, 'GET', 'auth/me', [], '1|forged')->assertUnauthorized();
        $me = json_encode($this->as($owner, 'GET', 'auth/me')->assertOk()->json());
        $this->assertStringNotContainsString('password', $me);
        $this->assertStringNotContainsString('remember_token', $me);
    }

    public function test_another_website_is_not_allowed_to_call_the_api(): void
    {
        $response = $this->withHeaders(['Origin' => 'https://evil.test'])->getJson('/api/v1/auth/setup');

        $this->assertNotSame('https://evil.test', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotSame('*', $response->headers->get('Access-Control-Allow-Origin'));
    }
}
