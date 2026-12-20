<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Order\GuestOrderRequest;
use App\Http\Resources\MenuItemResource;
use App\Models\GuestOrder;
use App\Models\Restaurant;
use App\Services\GuestOrderService;
use App\Services\MenuService;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;

/** Open to anyone holding the code of a table, so it shows only what a printed menu would. */
class GuestController extends Controller
{
    use ApiResponse;

    public function __construct(protected GuestOrderService $guestOrders) {}

    public function menu(string $token, MenuService $menu)
    {
        $table = $this->guestOrders->table($token);
        $restaurant = Restaurant::current();
        $items = $menu->listItems()
            ->filter(fn ($item) => $item->isInStock() && $item->isServedNow())->sortBy('name')->values();

        return $this->success([
            'restaurant' => [
                'name' => $restaurant->name,
                'currency' => $restaurant->settings['currency'] ?? 'PKR',
                'tax_rate_percent' => (float) ($restaurant->settings['taxRatePercent'] ?? 0),
            ],
            'table_number' => $table->table_number,
            'categories' => $menu->listCategories()->whereIn('id', $items->pluck('menu_category_id'))->map->only(['id', 'name'])->values(),
            'items' => MenuItemResource::collection($items),
        ]);
    }

    public function send(GuestOrderRequest $request, string $token)
    {
        $sent = $this->guestOrders->send($token, $request->validated());

        return $this->success($this->present($sent->load('order.mergedInto')), $sent->wasRecentlyCreated ? 201 : 200);
    }

    public function sent(Request $request, string $token)
    {
        $keys = $request->validate(['keys' => ['required', 'array', 'max:20'], 'keys.*' => ['string', 'max:64']])['keys'];

        return $this->success($this->guestOrders->sentFrom($token, $keys)->map(fn ($sent) => $this->present($sent)));
    }

    private function present(GuestOrder $sent): array
    {
        $order = $sent->order?->mergedInto ?? $sent->order; // on one bill with others of the table

        return [
            'key' => $sent->idempotency_key,
            'status' => $sent->status,
            'decline_reason' => $sent->decline_reason,
            'lines' => $sent->lines,
            'total_amount' => (float) ($sent->order->total_amount ?? $sent->total_amount),
            'order_number' => $order?->order_number,
            'order_status' => $order?->status,
            'created_at' => $sent->created_at,
        ];
    }
}
