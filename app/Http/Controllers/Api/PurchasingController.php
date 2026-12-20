<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\ReceivePurchaseRequest;
use App\Http\Requests\Purchasing\ReturnPurchaseRequest;
use App\Http\Requests\Purchasing\StorePurchasePaymentRequest;
use App\Http\Requests\Purchasing\StorePurchaseRequest;
use App\Http\Requests\Purchasing\StoreSupplierRequest;
use App\Http\Requests\Purchasing\UpdatePurchaseRequest;
use App\Http\Requests\Purchasing\UpdateSupplierRequest;
use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Services\PurchasingService;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;

class PurchasingController extends Controller
{
    use ApiResponse;

    public function __construct(protected PurchasingService $purchasingService) {}

    public function suppliers()
    {
        return $this->success($this->purchasingService->suppliers());
    }

    public function storeSupplier(StoreSupplierRequest $request)
    {
        return $this->success($this->purchasingService->createSupplier($request->validated()), 201);
    }

    public function updateSupplier(UpdateSupplierRequest $request, Supplier $supplier)
    {
        return $this->success($this->purchasingService->updateSupplier($supplier, $request->validated()));
    }

    public function statement(Supplier $supplier, Request $request)
    {
        $period = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return $this->success($this->purchasingService->statement($supplier, $period['from'], $period['to']));
    }

    public function prices(InventoryItem $inventoryItem)
    {
        return $this->success($this->purchasingService->prices($inventoryItem));
    }

    public function summary()
    {
        return $this->success($this->purchasingService->summary());
    }

    public function index(Request $request)
    {
        $purchases = $this->purchasingService->purchases([
            'status' => $request->query('status'),
            'supplier_id' => $request->query('supplier_id'),
            'from' => $request->query('from'),
            'to' => $request->query('to'),
            'per_page' => $request->query('per_page', $request->query('perPage')),
        ]);

        return $this->success($purchases->items(), extra: ['pagination' => [
            'current_page' => $purchases->currentPage(),
            'last_page' => $purchases->lastPage(),
            'total' => $purchases->total(),
        ]]);
    }

    public function store(StorePurchaseRequest $request)
    {
        return $this->success($this->purchasingService->createPurchase($request->validated(), $request->user()), 201);
    }

    public function show(Purchase $purchase)
    {
        return $this->success($this->purchasingService->findPurchase($purchase));
    }

    public function update(UpdatePurchaseRequest $request, Purchase $purchase)
    {
        return $this->success($this->purchasingService->updateDraft($purchase, $request->validated()));
    }

    public function receive(ReceivePurchaseRequest $request, Purchase $purchase)
    {
        return $this->success($this->purchasingService->receive($purchase, $request->user(), $request->validated()));
    }

    public function storeReturn(ReturnPurchaseRequest $request, Purchase $purchase)
    {
        return $this->success($this->purchasingService->returnGoods($purchase, $request->user(), $request->validated()), 201);
    }

    public function close(Purchase $purchase)
    {
        return $this->success($this->purchasingService->close($purchase));
    }

    public function cancel(Purchase $purchase)
    {
        return $this->success($this->purchasingService->cancelDraft($purchase));
    }

    public function payment(StorePurchasePaymentRequest $request, Purchase $purchase)
    {
        return $this->success($this->purchasingService->addPayment($purchase, $request->validated(), $request->user()), 201);
    }

    public function destroy(Purchase $purchase)
    {
        $this->purchasingService->deleteDraft($purchase);

        return $this->message('Draft purchase deleted');
    }
}