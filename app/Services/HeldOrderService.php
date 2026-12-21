<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\HeldOrder;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class HeldOrderService
{
    protected const RELATIONS = ['user:id,name', 'table:id,table_number'];

    public function list(?User $user = null)
    {
        // shortcut: the newest 100, add pages if a restaurant ever holds more at once.
        return HeldOrder::with(self::RELATIONS)->visibleTo($user)->latest('id')->limit(100)->get();
    }

    // Sending the same key again returns the first one, so a double tap holds one order.
    public function hold(array $data, User $user): HeldOrder
    {
        return HeldOrder::firstOrCreate(
            ['idempotency_key' => $data['idempotency_key']],
            ['user_id' => $user->id, ...$this->contents($data)],
        )->load(self::RELATIONS);
    }

    public function update(int $id, array $data): HeldOrder
    {
        return DB::transaction(function () use ($id, $data) {
            $held = HeldOrder::query()->lockForUpdate()->find($id) ?? throw $this->gone();
            $held->update($this->contents($data));

            return $held->load(self::RELATIONS);
        });
    }

    // Call inside the transaction that places the order. Only one till can take it.
    public function take(int $id): void
    {
        if (! HeldOrder::whereKey($id)->delete()) {
            throw $this->gone();
        }
    }

    protected function gone(): ApiException
    {
        return ApiException::conflict('This held order was already placed or removed. Check the orders list before ordering it again.');
    }

    protected function contents(array $data): array
    {
        // Both lookups are limited to this restaurant.
        if (isset($data['table_id'])) {
            DiningTable::findOrFail($data['table_id']);
        }
        if (isset($data['branch_id'])) {
            Branch::findOrFail($data['branch_id']);
        }

        return [
            'table_id' => $data['table_id'] ?? null,
            'branch_id' => $data['branch_id'] ?? null,
            'customer_name' => $data['customer_name'] ?? null,
            'customer_phone' => $data['customer_phone'] ?? null,
            'delivery_address' => $data['delivery_address'] ?? null,
            'delivery_fee' => $data['delivery_fee'] ?? null,
            'notes' => $data['notes'] ?? null,
            'items' => array_map(fn ($item) => Arr::only($item, ['menu_item_id', 'quantity', 'notes', 'selected_modifiers']), $data['items']),
        ];
    }
}
