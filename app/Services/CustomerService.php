<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\GuestOrder;
use App\Models\HeldOrder;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class CustomerService
{
    // The customer with this number, added if new. Without a number there is no customer record.
    // Call outside a transaction: when two tills add the same number, the second has to see the first one's row.
    public function forPhone(?string $phone, ?string $name): ?Customer
    {
        return $phone === null ? null : Customer::where('phone_key', Customer::phoneKey($phone))->first()
            ?? Customer::createOrFirst(['phone_key' => Customer::phoneKey($phone)], ['name' => $name ?? $phone, 'phone' => $phone]);
    }

    /** A few matches for the order page, never the whole list. */
    public function lookup(string $search): array
    {
        $key = Customer::phoneKey($search);
        // A whole number finds its customer at once. Only parts need a look through everybody.
        $known = strlen($key) === 10 ? Customer::where('phone_key', $key)->get() : new Collection;

        return $this->withFigures($known->isNotEmpty() ? $known : $this->search(Customer::query(), $search)->orderBy('name')->limit(5)->get())
            ->map(fn (Customer $customer) => [
                ...$customer->only(['id', 'name', 'phone', 'notes', 'visits', 'last_visit']),
                'is_this_number' => $customer->phone_key === $key,
            ])->all();
    }

    public function list(?string $search, string $sort)
    {
        $customers = $this->search(Customer::query(), $search);
        $total = $customers->count();
        $page = $customers
            // One sum for everybody, then sorted. Asking customer by customer took a minute and a half after five years.
            // shortcut: by money spent still takes 1 to 2 s at 300,000 customer orders. Keep totals on the customer if that becomes daily use.
            ->when($sort !== 'name', fn ($q) => $q->leftJoinSub(
                $this->figures()[$sort]->addSelect('orders.customer_id')->whereNotNull('orders.customer_id')->groupBy('orders.customer_id'),
                'figures', 'figures.customer_id', '=', 'customers.id',
            )->orderByRaw('COALESCE(figures.figure, 0) DESC'))
            ->orderBy('name')->orderBy('customers.id')
            ->paginate(25, ['customers.*'], total: $total);

        return $page->setCollection($this->withFigures($page->getCollection()));
    }

    public function profile(Customer $customer): array
    {
        $favourites = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.customer_id', $customer->id)->whereNotNull('orders.closed_at')
            ->selectRaw('order_items.name, SUM(order_items.quantity) as quantity')
            ->groupBy('order_items.name')->orderByDesc('quantity')->orderBy('order_items.name')->limit(5)
            ->toBase()->get()->map(fn ($row) => ['name' => $row->name, 'quantity' => (int) $row->quantity]);

        return [...$this->withFigures(new Collection([$customer]))->first()->toArray(), 'favourites' => $favourites];
    }

    public function save(Customer $customer, array $data): Customer
    {
        $other = Customer::where('phone_key', Customer::phoneKey($data['phone']))->whereKeyNot($customer->id)->first();
        if ($other) {
            throw ApiException::conflict("This number belongs to {$other->name}.");
        }
        try {
            $customer->fill($data)->save();
        } catch (UniqueConstraintViolationException) { // added at the same moment
            throw ApiException::conflict('This number was just added to another customer.');
        }

        return $customer;
    }

    // For someone who asks for their details to be removed. The orders and their money stay, without a name.
    public function delete(Customer $customer): void
    {
        DB::transaction(function () use ($customer) {
            Customer::query()->lockForUpdate()->findOrFail($customer->id); // an order being placed with it finishes first
            GuestOrder::whereIn('order_id', Order::where('customer_id', $customer->id)->select('id'))->update(['customer_name' => null]);
            Order::where('customer_id', $customer->id)->update(['customer_name' => null, 'delivery_address' => null, 'customer_id' => null]);
            HeldOrder::whereNotNull('customer_phone')->get()
                ->filter(fn ($held) => Customer::phoneKey($held->customer_phone) === $customer->phone_key)
                ->each->update(['customer_name' => null, 'customer_phone' => null, 'delivery_address' => null]);
            $customer->delete();
            AuditLog::record('customer_deleted', $customer);
        });
    }

    protected function search(Builder $query, ?string $search): Builder
    {
        return $query->when($search, fn ($q) => $q->where(function ($q) use ($search) {
            $q->where('customers.name', 'like', '%'.addcslashes($search, '%_\\').'%');
            if (preg_match('/^[\s\d()+.\/-]+$/', $search)) {
                // shortcut: part of a number is found behind a two-digit country code (+92), other codes need the whole number.
                $digits = preg_replace('/^(\+|00)\d\d/', '', preg_replace('/[^\d+]/', '', $search));
                if (trim($digits, '0+') !== '') {
                    $q->orWhere('customers.phone_key', 'like', '%'.Customer::phoneKey($digits).'%');
                }
            }
        }));
    }

    // Visits, last visit and money kept, from closed orders, like the reports. Two bills of one visit count once.
    protected function figures(): array
    {
        $orders = fn () => Order::whereNotNull('orders.closed_at');

        return [
            'visits' => $orders()->whereNull('split_from_order_id')->selectRaw('COUNT(*) as figure'),
            'last_visit' => $orders()->selectRaw('MAX(orders.closed_at) as figure'),
            'spent' => $orders()->join('payments', 'payments.order_id', '=', 'orders.id')->selectRaw('COALESCE(SUM(payments.amount), 0) as figure'),
        ];
    }

    // Only for the customers shown: working it out for all of them takes seconds after some years.
    protected function withFigures(Collection $customers): Collection
    {
        $rows = Customer::query()->select('customers.*')->addSelect(array_map(fn ($figure) => $figure->whereColumn('orders.customer_id', 'customers.id'), $this->figures()))
            ->withCasts(['visits' => 'integer', 'spent' => 'float', 'last_visit' => 'datetime'])
            ->findMany($customers->modelKeys())->keyBy('id');

        return $customers->map(fn (Customer $customer) => $rows[$customer->id]);
    }
}
