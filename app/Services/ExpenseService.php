<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\ExpenseSchedule;
use App\Models\User;
use App\Support\BusinessTime;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class ExpenseService
{
    /**
     * Enters repeating expenses whose date has come. Called before anything reads expenses, so it
     * needs no background job and catches up by itself when nobody opened the app for a while.
     */
    protected function addDue(): void
    {
        $today = BusinessTime::now()->toDateString();
        $due = fn () => ExpenseSchedule::query()->where('is_active', true)->whereDate('next_on', '<=', $today);
        if (! $due()->exists()) {
            return;
        }

        DB::transaction(function () use ($due, $today) {
            foreach ($due()->lockForUpdate()->get() as $schedule) {
                for ($date = $schedule->next_on; $date->toDateString() <= $today; $date = $this->dateAfter($schedule, $date)) {
                    $schedule->expenses()->create([
                        ...$schedule->only(['branch_id', 'created_by_user_id', 'category', 'description', 'vendor', 'amount', 'payment_method', 'notes']),
                        'scheduled_for' => $date,
                        'expense_date' => $date,
                        'is_recurring' => true,
                        'is_void' => false,
                    ]);
                }
                $schedule->update(['next_on' => $date]);
            }
        }, attempts: 3);
    }

    protected function dateAfter(ExpenseSchedule $schedule, CarbonInterface $after): CarbonInterface
    {
        for ($n = 0; ; $n++) {
            $date = match ($schedule->frequency) {
                'weekly' => $schedule->starts_on->copy()->addWeeks($n),
                'monthly' => $schedule->starts_on->copy()->addMonthsNoOverflow($n),
                'yearly' => $schedule->starts_on->copy()->addYearsNoOverflow($n),
            };
            if ($date->toDateString() > $after->toDateString()) {
                return $date;
            }
        }
    }

    public function schedules()
    {
        $this->addDue();

        return ExpenseSchedule::with('branch:id,name')->orderByDesc('is_active')->orderBy('next_on')->get();
    }

    public function createSchedule(array $data, User $user): ExpenseSchedule
    {
        $data['branch_id'] = $this->validBranchId($data['branch_id'] ?? null);
        $schedule = ExpenseSchedule::create([...$data, 'next_on' => $data['starts_on'], 'created_by_user_id' => $user->id, 'is_active' => true]);
        $this->addDue();

        return $schedule->fresh('branch:id,name');
    }

    /** Expenses already entered stay as they are. `starts_on` is the next date. */
    public function updateSchedule(ExpenseSchedule $schedule, array $data): ExpenseSchedule
    {
        $data['branch_id'] = $this->validBranchId($data['branch_id'] ?? null);

        return DB::transaction(function () use ($schedule, $data) {
            $schedule = ExpenseSchedule::query()->lockForUpdate()->findOrFail($schedule->id);
            if ($data['starts_on'] === $schedule->next_on->toDateString() && $data['frequency'] === $schedule->frequency) {
                unset($data['starts_on']); // keeps counting from the first date
            } elseif ($data['starts_on'] <= $this->lastEntered($schedule)->toDateString()) {
                throw ApiException::badRequest('The next date must be today or later, and after the last one entered.');
            } else {
                $data['next_on'] = $data['starts_on'];
            }
            $schedule->update($data);

            return $schedule->fresh('branch:id,name');
        });
    }

    /** Dates that pass while it is paused are not entered afterwards. */
    public function toggleSchedule(ExpenseSchedule $schedule, bool $isActive): ExpenseSchedule
    {
        return DB::transaction(function () use ($schedule, $isActive) {
            $schedule = ExpenseSchedule::query()->lockForUpdate()->findOrFail($schedule->id);
            if ($isActive && ! $schedule->is_active) {
                $schedule->next_on = $this->dateAfter($schedule, $this->lastEntered($schedule));
            }
            $schedule->update(['is_active' => $isActive]);

            return $schedule->fresh('branch:id,name');
        });
    }

    // Yesterday, or the last date already entered when that is later.
    protected function lastEntered(ExpenseSchedule $schedule): CarbonInterface
    {
        $yesterday = BusinessTime::now()->subDay();
        $last = $schedule->expenses()->orderByDesc('scheduled_for')->first()?->scheduled_for;

        return $last && $last->toDateString() > $yesterday->toDateString() ? $last : $yesterday;
    }

    public function list(array $filters = [])
    {
        $this->addDue();

        return Expense::query()
            ->with(['branch:id,name', 'createdBy:id,name', 'voidedBy:id,name'])
            ->when(! ($filters['include_voided'] ?? false), fn ($query) => $query->where('is_void', false))
            ->when($filters['category'] ?? null, fn ($query, $category) => $query->where('category', $category))
            ->when($filters['branch_id'] ?? null, fn ($query, $branchId) => $query->where('branch_id', $branchId))
            ->when($filters['from'] ?? null, fn ($query, $date) => $query->whereDate('expense_date', '>=', $date))
            ->when($filters['to'] ?? null, fn ($query, $date) => $query->whereDate('expense_date', '<=', $date))
            ->when($filters['search'] ?? null, fn ($query, $search) => $query->where(function ($query) use ($search) {
                $query->where('description', 'like', '%'.$search.'%')
                    ->orWhere('vendor', 'like', '%'.$search.'%')
                    ->orWhere('reference', 'like', '%'.$search.'%');
            }))
            ->orderByDesc('expense_date')
            ->orderByDesc('id')
            ->paginate(min(100, max(1, (int) ($filters['per_page'] ?? 50))));
    }

    public function create(array $data, User $user): Expense
    {
        $data['branch_id'] = $this->validBranchId($data['branch_id'] ?? null);
        // The same key again returns the first expense (BUG-011).
        $existing = fn () => isset($data['idempotency_key']) ? Expense::where('idempotency_key', $data['idempotency_key'])->first() : null;

        try {
            $expense = $existing() ?? Expense::create([...$data, 'created_by_user_id' => $user->id, 'is_void' => false]);
        } catch (UniqueConstraintViolationException $e) {
            $expense = $existing() ?? throw $e;
        }

        return $expense->load(['branch:id,name', 'createdBy:id,name']);
    }

    public function update(Expense $expense, array $data): Expense
    {
        if ($expense->is_void) {
            throw ApiException::badRequest('Voided expenses cannot be changed. Add a new expense instead.');
        }
        if (array_key_exists('branch_id', $data)) {
            $data['branch_id'] = $this->validBranchId($data['branch_id']);
        }

        $reason = trim($data['reason'] ?? '');
        unset($data['reason']);
        $expense->fill($data);
        if ($reason === '' && $expense->isDirty(['amount', 'expense_date', 'payment_method'])) {
            throw ApiException::badRequest('Give a reason for changing the amount, date or payment method.');
        }
        $expense->auditReason = $reason;
        $expense->save();

        return $expense->fresh(['branch:id,name', 'createdBy:id,name']);
    }

    /** The old file stays on disk: the audit log still points to it. */
    public function attachReceipt(Expense $expense, UploadedFile $file): Expense
    {
        if ($expense->is_void) {
            throw ApiException::badRequest('Voided expenses cannot be changed. Add a new expense instead.');
        }
        $path = $file->store('receipts', 'local') ?: throw ApiException::badRequest('The receipt could not be saved. Check that the disk is not full.');
        $expense->update(['receipt_path' => $path]);

        return $expense->fresh(['branch:id,name', 'createdBy:id,name']);
    }

    public function history(Expense $expense)
    {
        return AuditLog::with('user:id,name')
            ->where('subject_type', 'Expense')->where('subject_id', $expense->id)
            ->orderByDesc('id')
            ->get(['id', 'user_id', 'before', 'after', 'created_at']);
    }

    public function void(Expense $expense, User $user, string $reason): Expense
    {
        if ($expense->is_void) {
            throw ApiException::badRequest('This expense has already been voided.');
        }

        $expense->update([
            'is_void' => true,
            'voided_at' => now(),
            'voided_by_user_id' => $user->id,
            'void_reason' => $reason,
        ]);

        return $expense->fresh(['branch:id,name', 'createdBy:id,name', 'voidedBy:id,name']);
    }

    /** The only definition of what was spent on expenses: everything not voided, on its own date. */
    public function summary(array $filters = []): array
    {
        $this->addDue();
        $query = Expense::query()->where('is_void', false);
        if (! empty($filters['from'])) $query->whereDate('expense_date', '>=', $filters['from']);
        if (! empty($filters['to'])) $query->whereDate('expense_date', '<=', $filters['to']);
        if (! empty($filters['branch_id'])) $query->where('branch_id', $filters['branch_id']);

        $rows = (clone $query)->select('category', DB::raw('SUM(amount) as total'), DB::raw('COUNT(*) as entry_count'))
            ->groupBy('category')
            ->orderByDesc('total')
            ->get();

        return [
            'total_amount' => round((float) (clone $query)->sum('amount'), 2),
            'entry_count' => (int) (clone $query)->count(),
            'by_category' => $rows->map(fn ($row) => [
                'category' => $row->category,
                'total' => (float) $row->total,
                'entry_count' => (int) $row->entry_count,
            ])->all(),
        ];
    }

    protected function validBranchId(?int $branchId): ?int
    {
        if ($branchId) Branch::findOrFail($branchId);

        return $branchId;
    }
}
