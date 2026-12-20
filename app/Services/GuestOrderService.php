<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Ordering from the code on a table. Guests are strangers: they can only ask, staff decide. */
class GuestOrderService
{
    // Without a limit one leaked code could fill the staff's screen.
    public const MAX_WAITING_PER_TABLE = 5;

    public function __construct(protected OrderService $orderService) {}

    public function table(string $token, bool $toOrder = true): DiningTable
    {
        $table = DiningTable::where('qr_token', $token)->first()
            ?? throw ApiException::notFound('This code no longer works. Ask our staff for the new one.');
        if ($toOrder && ! (Restaurant::current()->settings['guestOrdering'] ?? false)) {
            throw ApiException::forbidden('Ordering from the table is switched off. Please order with our staff.');
        }

        return $table;
    }

    // Sending the same key again returns the first one, so a double tap asks once.
    public function send(string $token, array $data): GuestOrder
    {
        $table = $this->table($token);

        return DB::transaction(function () use ($token, $table, $data) {
            if (DiningTable::query()->lockForUpdate()->findOrFail($table->id)->qr_token !== $token) {
                $this->table($token); // renewed this very moment: refuses
            }
            if ($sent = GuestOrder::where('idempotency_key', $data['idempotency_key'])->first()) {
                return $sent;
            }
            if (GuestOrder::where(['table_id' => $table->id, 'status' => 'waiting'])->count() >= self::MAX_WAITING_PER_TABLE) {
                throw ApiException::conflict('Our staff still have to look at the earlier orders of this table. Please wait a moment.');
            }

            return GuestOrder::create([...$data, ...$this->orderService->quote($data['items']), 'table_id' => $table->id]);
        }, attempts: 3);
    }

    /** Only those whose keys this phone kept: guests do not see each other's orders. */
    public function sentFrom(string $token, array $keys)
    {
        return GuestOrder::with('order.mergedInto')
            ->where('table_id', $this->table($token, toOrder: false)->id)
            ->whereIn('idempotency_key', $keys)
            ->orderByDesc('id')->get();
    }

    public function waiting()
    {
        return GuestOrder::with('table:id,table_number,branch_id')->where('status', 'waiting')->orderBy('id')->limit(100)->get();
    }

    public function accept(GuestOrder $guestOrder, User $user): Order
    {
        return DB::transaction(function () use ($guestOrder, $user) {
            $guestOrder = $this->lockWaiting($guestOrder);
            $order = $this->orderService->create([
                'order_type' => 'dine-in',
                'table_id' => $guestOrder->table_id,
                'customer_name' => $guestOrder->customer_name,
                'notes' => $guestOrder->notes,
                'items' => $guestOrder->items,
            ], $user);
            $guestOrder->update(['status' => 'accepted', 'order_id' => $order->id, 'handled_by_user_id' => $user->id, 'handled_at' => now()]);

            return $order;
        }, attempts: 3);
    }

    public function decline(GuestOrder $guestOrder, ?string $reason, User $user): void
    {
        DB::transaction(fn () => $this->lockWaiting($guestOrder)->update([
            'status' => 'declined', 'decline_reason' => $reason, 'handled_by_user_id' => $user->id, 'handled_at' => now(),
        ]));
    }

    protected function lockWaiting(GuestOrder $guestOrder): GuestOrder
    {
        $guestOrder = GuestOrder::query()->lockForUpdate()->findOrFail($guestOrder->id);
        if ($guestOrder->status !== 'waiting') {
            $name = $guestOrder->handledBy()->value('name') ?? 'someone else';
            throw ApiException::conflict("This guest order was already {$guestOrder->status} by {$name}.");
        }

        return $guestOrder;
    }
}
