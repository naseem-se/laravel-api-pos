<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\GuestOrder;
use App\Services\GuestOrderService;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;

class GuestOrderController extends Controller
{
    use ApiResponse;

    public function __construct(protected GuestOrderService $guestOrders) {}

    public function index(Request $request)
    {
        $location = $request->user()->locationLimit();

        return $this->success($this->guestOrders->waiting()->filter(fn ($waiting) => ! $location || in_array($waiting->table->branch_id, [$location, null]))->values()->map(fn ($waiting) => [
            ...$waiting->only(['id', 'customer_name', 'notes', 'lines', 'total_amount', 'created_at']),
            'table_number' => $waiting->table->table_number,
            'branch_id' => $waiting->table->branch_id,
        ]));
    }

    public function accept(Request $request, GuestOrder $guestOrder)
    {
        return $this->success(new OrderResource($this->guestOrders->accept($guestOrder, $request->user())), 201);
    }

    public function decline(Request $request, GuestOrder $guestOrder)
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);
        $this->guestOrders->decline($guestOrder, $data['reason'] ?? null, $request->user());

        return $this->message('Guest order declined');
    }
}
