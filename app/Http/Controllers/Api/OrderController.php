<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Order\StoreOrderRequest;
use App\Http\Requests\Order\PayOrderRequest;
use App\Http\Requests\Order\RefundOrderRequest;
use App\Http\Requests\Order\UpdateOrderItemsRequest;
use App\Http\Requests\Order\UpdateOrderStatusRequest;
use App\Http\Resources\OrderResource;
use App\Models\Customer;
use App\Models\Order;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected OrderService $orderService,
        protected PaymentService $paymentService,
    ) {}

    public function index(Request $request)
    {
        $filters = [
            'status' => $request->query('status'),
            'order_type' => $request->query('order_type', $request->query('orderType')),
            'table_id' => $request->query('table_id', $request->query('tableId')),
            'branch_id' => $request->query('branch_id', $request->query('branchId')),
            'per_page' => $request->query('per_page', $request->query('perPage')),
            'search' => $request->query('search'),
            'customer_id' => $request->query('customer_id'),
            'sort' => $request->query('sort'),
        ];

        if ($location = $request->user()->locationLimit()) {
            $filters['branch_id'] = $location;
        }
        $orders = $this->orderService->list($filters);

        // Past a thousand or so more orders the count stops, so the total is "at least".
        $extra = [
            'count' => $orders->total(),
            'count_is_minimum' => $orders->total() > ($orders->currentPage() - 1) * $orders->perPage() + OrderService::COUNT_AHEAD,
        ];
        if (isset($filters['per_page'])) {
            $extra['status_counts'] = $this->orderService->statusCounts($filters['branch_id'] ? (int) $filters['branch_id'] : null);
        }

        return $this->success(OrderResource::collection($orders), extra: $extra);
    }

    public function store(StoreOrderRequest $request)
    {
        $order = $this->orderService->create($request->validated(), $request->user());

        return $this->success(new OrderResource($order), $order->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Order $order)
    {
        return $this->success(new OrderResource($this->orderService->find($order->id)));
    }

    public function updateStatus(UpdateOrderStatusRequest $request, Order $order)
    {
        $order = $this->orderService->transitionStatus($order, $request->validated()['status'], $request->user());

        return $this->success(new OrderResource($order));
    }

    public function cancel(Request $request, Order $order)
    {
        $order = $this->orderService->cancel($order, $request->user());

        return $this->success(new OrderResource($order));
    }

    public function updateItems(UpdateOrderItemsRequest $request, Order $order)
    {
        $order = $this->orderService->updateItems($order, $request->validated()['items']);

        return $this->success(new OrderResource($order));
    }

    public function progressItems(Request $request, Order $order)
    {
        $data = $request->validate([
            'item_ids' => ['required', 'array'],
            'item_ids.*' => ['integer'],
            'status' => ['required', 'in:preparing,ready'],
        ]);

        return $this->success(new OrderResource($this->orderService->progressItems($order, $data['item_ids'], $data['status'])));
    }

    public function recall(Request $request, Order $order)
    {
        $data = $request->validate(['item_ids' => ['nullable', 'array'], 'item_ids.*' => ['integer']]);

        return $this->success(new OrderResource($this->orderService->recall($order, $data['item_ids'] ?? [])));
    }

    public function setCustomer(Request $request, Order $order)
    {
        $data = $request->validate([
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', ...Customer::PHONE_RULES],
        ], ['customer_phone.regex' => Customer::PHONE_MESSAGE]);

        return $this->success(new OrderResource($this->orderService->setCustomer($order, $data)));
    }

    public function setDelivery(Request $request, Order $order)
    {
        $data = $request->validate([
            'delivery_address' => ['required', ...StoreOrderRequest::ADDRESS_RULES],
            'delivery_fee' => ['required', ...StoreOrderRequest::FEE_RULES],
            'rider_name' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->success(new OrderResource($this->orderService->setDelivery($order, $data)));
    }

    public function setPriority(Request $request, Order $order)
    {
        $data = $request->validate(['is_priority' => ['required', 'boolean']]);

        return $this->success(new OrderResource($this->orderService->setPriority($order, $data['is_priority'])));
    }

    public function pay(PayOrderRequest $request, Order $order)
    {
        $order = $this->paymentService->pay($order, $request->validated(), $request->user());

        return $this->success(new OrderResource($order));
    }

    public function refund(RefundOrderRequest $request, Order $order)
    {
        $order = $this->paymentService->refund($order, $request->validated(), $request->user());

        return $this->success(new OrderResource($order));
    }

    public function split(Request $request, Order $order)
    {
        $data = $request->validate([
            'items' => ['required', 'array'],
            'items.*.id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'string', 'max:64'],
        ]);

        return $this->success(new OrderResource($this->orderService->split($order, $data['items'], $data['idempotency_key'])), 201);
    }

    public function merge(Request $request, Order $order)
    {
        $data = $request->validate([
            'order_ids' => ['required', 'array'],
            'order_ids.*' => ['integer', 'distinct', Rule::notIn([$order->id])],
        ]);

        return $this->success(new OrderResource($this->orderService->merge($order, $data['order_ids'])));
    }

    public function reallocateTable(Request $request, Order $order)
    {
        $data = $request->validate([
            'table_id' => ['required', 'integer', 'exists:tables,id'],
        ]);

        $order = $this->orderService->reallocateTable($order, $data['table_id']);

        return $this->success(new OrderResource($order));
    }
}