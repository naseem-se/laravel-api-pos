<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Order\HoldOrderRequest;
use Illuminate\Http\Request;
use App\Models\HeldOrder;
use App\Services\HeldOrderService;
use App\Traits\ApiResponse;

class HeldOrderController extends Controller
{
    use ApiResponse;

    public function __construct(protected HeldOrderService $heldOrderService) {}

    public function index(Request $request)
    {
        return $this->success($this->heldOrderService->list($request->user()));
    }

    public function store(HoldOrderRequest $request)
    {
        $held = $this->heldOrderService->hold($request->validated(), $request->user());

        return $this->success($held, $held->wasRecentlyCreated ? 201 : 200);
    }

    public function update(HoldOrderRequest $request, int $id)
    {
        return $this->success($this->heldOrderService->update($id, $request->validated()));
    }

    public function destroy(int $id)
    {
        HeldOrder::whereKey($id)->delete();

        return $this->message('Held order removed');
    }
}
