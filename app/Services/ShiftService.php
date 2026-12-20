<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\AuditLog;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ShiftService
{
    public function list(array $filters, User $user)
    {
        return Shift::with(['user:id,name', 'closedBy:id,name'])
            ->when(! $user->can('oversee_drawers'), fn ($q) => $q->where('user_id', $user->id))
            ->when($filters['open'] ?? false, fn ($q) => $q->whereNull('closed_at'), fn ($q) => $q->whereNotNull('closed_at'))
            ->orderByDesc('id')
            ->paginate(min(100, max(1, (int) ($filters['per_page'] ?? 20))));
    }

    public function find(Shift $shift, User $user): Shift
    {
        $this->assertAllowed($shift, $user);

        return $shift->load(['user:id,name', 'closedBy:id,name', 'movements.user:id,name', 'payments']);
    }

    /**
     * The open drawer this person's cash goes into: their own, or for the owner
     * and managers the only open one, so a restaurant with a single till needs a single shift.
     */
    public function drawerFor(User $user, bool $lock = false): ?Shift
    {
        $open = fn () => Shift::whereNull('closed_at')->when($lock, fn ($q) => $q->lockForUpdate());
        if ($own = $open()->where('user_id', $user->id)->first()) {
            return $own;
        }
        if (! $user->can('oversee_drawers')) {
            return null;
        }
        $shifts = $open()->limit(2)->get();

        return $shifts->count() === 1 ? $shifts->first() : null;
    }

    // Call inside a transaction: the drawer stays locked, so it cannot be closed
    // between this check and the money being recorded.
    public function drawerForPayment(User $user, string $method, float $cashOut = 0): ?Shift
    {
        $shift = $this->drawerFor($user, lock: true);

        if ($method === 'cash') {
            if (! $shift) {
                throw ApiException::badRequest('Open your cash drawer before taking or returning cash.');
            }
            $this->assertEnoughCash($shift, $cashOut);
        }

        return $shift;
    }

    public function open(float $openingCash, User $user): Shift
    {
        $shift = DB::transaction(function () use ($openingCash, $user) {
            User::query()->lockForUpdate()->find($user->id); // two taps must not open two drawers
            if (Shift::where('user_id', $user->id)->whereNull('closed_at')->exists()) {
                throw ApiException::conflict('Your cash drawer is already open.');
            }

            return Shift::create(['user_id' => $user->id, 'opened_at' => now(), 'opening_cash' => $openingCash]);
        }, attempts: 3);

        return $this->find($shift->fresh(), $user);
    }

    public function move(Shift $shift, array $data, User $user): Shift
    {
        $this->assertAllowed($shift, $user);

        DB::transaction(function () use ($shift, $data, $user) {
            $shift = $this->lockOpen($shift, fn ($shift) => $shift->movements()->where('idempotency_key', $data['idempotency_key'])->exists());
            if (! $shift) {
                return;
            }

            $amount = round((float) $data['amount'], 2);
            if ($data['type'] !== 'in') {
                $this->assertEnoughCash($shift, $amount);
                $amount = -$amount;
            }

            $shift->movements()->create([
                'user_id' => $user->id,
                'type' => $data['type'],
                'amount' => $amount,
                'reason' => $data['reason'],
                'idempotency_key' => $data['idempotency_key'],
            ]);
        }, attempts: 3);

        return $this->find($shift->fresh(), $user);
    }

    public function close(Shift $shift, float $countedCash, ?string $notes, User $user): Shift
    {
        $this->assertAllowed($shift, $user);

        DB::transaction(function () use ($shift, $countedCash, $notes, $user) {
            $shift = $this->lockOpen($shift);
            $expected = $shift->cashInDrawer(lock: true);
            $difference = round($countedCash - $expected, 2);

            if ($difference != 0 && blank($notes)) {
                $size = number_format(abs($difference), 2);
                throw ApiException::badRequest('The cash is '.($difference < 0 ? "short by $size" : "over by $size").'. Add a note to explain it.');
            }

            $shift->update([
                'closed_at' => now(),
                'closed_by_user_id' => $user->id,
                'expected_cash' => $expected,
                'counted_cash' => $countedCash,
                'difference' => $difference,
                'notes' => $notes,
            ]);
            AuditLog::record('shift_closed', $shift, null, $shift->only(['user_id', 'expected_cash', 'counted_cash', 'difference', 'notes']));
        }, attempts: 3);

        return $this->find($shift->fresh(), $user);
    }

    /** Null when $alreadyDone says this request was handled before. */
    protected function lockOpen(Shift $shift, ?callable $alreadyDone = null): ?Shift
    {
        $shift = Shift::query()->lockForUpdate()->findOrFail($shift->id);
        if ($alreadyDone && $alreadyDone($shift)) {
            return null;
        }
        if ($shift->closed_at) {
            throw ApiException::badRequest('This cash drawer is already closed.');
        }

        return $shift;
    }

    protected function assertEnoughCash(Shift $shift, float $amount): void
    {
        if ($amount > 0 && $amount > ($inDrawer = $shift->cashInDrawer(lock: true))) {
            throw ApiException::badRequest('There is only '.number_format($inDrawer, 2).' in the drawer.');
        }
    }

    protected function assertAllowed(Shift $shift, User $user): void
    {
        if ($shift->user_id !== $user->id && ! $user->can('oversee_drawers')) {
            throw ApiException::forbidden('This is not your cash drawer.');
        }
    }
}
