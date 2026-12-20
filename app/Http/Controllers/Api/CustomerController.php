<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\CustomerService;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class CustomerController extends Controller
{
    use ApiResponse;

    public function __construct(protected CustomerService $customerService) {}

    public function index(Request $request)
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'sort' => ['nullable', 'in:last_visit,visits,spent,name']]);
        $page = $this->customerService->list($data['search'] ?? null, $data['sort'] ?? 'last_visit');

        return $this->success($page->items(), extra: ['meta' => Arr::only($page->toArray(), ['current_page', 'last_page', 'total'])]);
    }

    public function lookup(Request $request)
    {
        $data = $request->validate(['search' => ['required', 'string', 'min:3', 'max:100']]);

        return $this->success($this->customerService->lookup($data['search']));
    }

    public function show(Customer $customer)
    {
        return $this->success($this->customerService->profile($customer));
    }

    public function store(Request $request)
    {
        return $this->success($this->customerService->save(new Customer, $this->details($request)), 201);
    }

    public function update(Request $request, Customer $customer)
    {
        return $this->success($this->customerService->save($customer, $this->details($request)));
    }

    public function destroy(Customer $customer)
    {
        $this->customerService->delete($customer);

        return $this->message('Customer deleted');
    }

    private function details(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', ...Customer::PHONE_RULES],
            'notes' => ['nullable', 'string', 'max:500'],
        ], ['phone.regex' => Customer::PHONE_MESSAGE]);
    }
}
