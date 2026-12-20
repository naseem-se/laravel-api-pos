<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PaymentService
{
    public function __construct(
        protected OrderService $orderService,
        protected ShiftService $shiftService,
    ) {}

    // Takes all or part of what is due. Sending the same key again changes nothing.
    public function pay(Order $order, array $data, User $user): Order
    {
        return $this->withLockedOrder($order, $data['idempotency_key'], function (Order $order) use ($data, $user) {
            if ($order->status === 'cancelled') {
                throw ApiException::badRequest('This order was cancelled, so it cannot be paid.');
            }
            if ($order->closed_at) {
                throw ApiException::badRequest('This order has already been paid.');
            }

            $discountChanged = isset($data['discount_amount'])
                && $this->applyDiscount($order, (float) $data['discount_amount'], $data['discount_reason'] ?? null, $user);

            $due = $order->balanceDue();
            $amount = round((float) ($data['amount'] ?? $due), 2);

            if ($due <= 0 && ! $discountChanged) {
                throw ApiException::badRequest('This order has already been paid.');
            }
            if ($amount > $due) {
                throw ApiException::badRequest('The payment is more than the amount due ('.number_format($due, 2).').');
            }

            if ($amount > 0) {
                $tendered = $data['method'] === 'cash' ? ($data['tendered'] ?? null) : null;
                if ($tendered !== null && round((float) $tendered, 2) < $amount) {
                    throw ApiException::badRequest('The cash received is less than the payment.');
                }

                $order->payments()->create([
                    'shift_id' => $this->shiftService->drawerForPayment($user, $data['method'])?->id,
                    'user_id' => $user->id,
                    'method' => $data['method'],
                    'amount' => $amount,
                    'tendered' => $tendered,
                    'idempotency_key' => $data['idempotency_key'],
                ]);
            }
        });
    }

    public function refund(Order $order, array $data, User $user): Order
    {
        return $this->withLockedOrder($order, $data['idempotency_key'], function (Order $order) use ($data, $user) {
            $amount = round((float) $data['amount'], 2);
            $paid = $order->paidAmount();

            if ($amount > $paid) {
                throw ApiException::badRequest('You can refund up to '.number_format($paid, 2).' on this order.');
            }
            // An open order would otherwise be left half paid with nothing owed.
            if (! $order->closed_at && $amount < $paid) {
                throw ApiException::badRequest('This order is still open. Refund the full amount, then edit, cancel or pay it again.');
            }

            $tax = 0;
            if ($order->closed_at) {
                // The last refund takes what is left, so rounding never leaves a cent behind.
                $tax = $amount === $paid
                    ? round((float) $order->tax_amount - (float) $order->payments->sum('refunded_tax'), 2)
                    : round($amount * (float) $order->tax_amount / (float) $order->total_amount, 2);
            }

            $order->payments()->create([
                'shift_id' => $this->shiftService->drawerForPayment($user, $data['method'], cashOut: $amount)?->id,
                'user_id' => $user->id,
                'method' => $data['method'],
                'amount' => -$amount,
                'refunded_sales' => $order->closed_at ? $amount - $tax : 0,
                'refunded_tax' => $tax,
                'reason' => $data['reason'],
                'idempotency_key' => $data['idempotency_key'],
            ]);

            AuditLog::record('order_refunded', $order, ['paid' => $paid], [
                'paid' => round($paid - $amount, 2), 'refunded' => $amount, 'method' => $data['method'], 'reason' => $data['reason'],
            ]);
        });
    }

    // Locks the order first, so two tills cannot both take or return the same money.
    protected function withLockedOrder(Order $order, string $key, callable $change): Order
    {
        $order = DB::transaction(function () use ($order, $key, $change) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id)->load('payments');

            if (! $order->payments->contains('idempotency_key', $key)) {
                $change($order);
                $order->load('payments');
                $this->orderService->closeIfSettled($order);
            }

            return $order;
        }, attempts: 3);

        return $this->orderService->find($order->id);
    }

    protected function applyDiscount(Order $order, float $discount, ?string $reason, User $user): bool
    {
        $before = (float) $order->total_amount;
        if (round($discount - (float) $order->discount_amount, 2) == 0) {
            return false;
        }
        if ($order->paidAmount() > 0) {
            throw ApiException::badRequest('The discount cannot be changed after a payment.');
        }

        // The owner chooses whether a discount also lowers the tax. It never lowers the delivery fee.
        $subtotal = (float) $order->subtotal_amount;
        $taxAfterDiscount = Restaurant::current()->settings['taxAfterDiscount'] ?? false;
        $orderTotal = $taxAfterDiscount ? $subtotal : round($subtotal + $order->taxOn($subtotal), 2);
        if ($discount > $orderTotal) {
            throw ApiException::badRequest('The discount cannot be more than '.number_format($orderTotal, 2).'.');
        }
        $this->assertDiscountAllowed($discount, $orderTotal, $user);

        $tax = $order->taxOn($taxAfterDiscount ? $subtotal - $discount : $subtotal);

        $order->update([
            'tax_amount' => $tax,
            'discount_amount' => $discount,
            'discount_reason' => $discount > 0 ? $reason : null,
            'discounted_by_user_id' => $discount > 0 ? $user->id : null,
            'total_amount' => round($subtotal + $tax - $discount + (float) $order->delivery_fee, 2),
        ]);

        AuditLog::record('order_discounted', $order, ['total_amount' => $before], [
            'total_amount' => $order->total_amount,
            'discount_amount' => $order->discount_amount,
            'reason' => $order->discount_reason,
        ]);

        return true;
    }

    protected function assertDiscountAllowed(float $discount, float $orderTotal, User $user): void
    {
        if ($discount <= 0 || $user->can('discount_any_amount')) {
            return;
        }

        $limit = (float) (Restaurant::current()->settings['cashierDiscountLimitPercent']
            ?? Restaurant::DEFAULT_CASHIER_DISCOUNT_LIMIT);

        if ($discount > round($orderTotal * $limit / 100, 2)) {
            throw ApiException::forbidden("You can give up to {$limit}% discount. Ask the owner to apply a larger one.");
        }
    }
}
