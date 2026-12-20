<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\ExpenseScheduleRequest;
use App\Http\Requests\Purchasing\StoreExpenseRequest;
use App\Http\Requests\Purchasing\UpdateExpenseRequest;
use App\Models\Expense;
use App\Models\ExpenseSchedule;
use App\Services\ExpenseService;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ExpenseController extends Controller
{
    use ApiResponse;

    public function __construct(protected ExpenseService $expenseService) {}

    public function index(Request $request)
    {
        $expenses = $this->expenseService->list([
            'search' => $request->query('search'),
            'category' => $request->query('category'),
            'branch_id' => $request->query('branch_id'),
            'from' => $request->query('from'),
            'to' => $request->query('to'),
            'include_voided' => $request->boolean('include_voided'),
            'per_page' => $request->query('per_page', $request->query('perPage')),
        ]);

        return $this->success($expenses->items(), extra: ['pagination' => [
            'current_page' => $expenses->currentPage(),
            'last_page' => $expenses->lastPage(),
            'total' => $expenses->total(),
        ]]);
    }

    public function summary(Request $request)
    {
        return $this->success($this->expenseService->summary($request->only(['from', 'to', 'branch_id'])));
    }

    public function store(StoreExpenseRequest $request)
    {
        return $this->success($this->expenseService->create($request->validated(), $request->user()), 201);
    }

    public function update(UpdateExpenseRequest $request, Expense $expense)
    {
        return $this->success($this->expenseService->update($expense, $request->validated()));
    }

    public function destroy(Expense $expense, Request $request)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return $this->success($this->expenseService->void($expense, $request->user(), $data['reason']));
    }

    public function history(Expense $expense)
    {
        return $this->success($this->expenseService->history($expense));
    }

    public function receipt(Expense $expense)
    {
        abort_unless($expense->receipt_path && Storage::disk('local')->exists($expense->receipt_path), 404, 'This expense has no receipt.');

        return Storage::disk('local')->response($expense->receipt_path, headers: ['X-Content-Type-Options' => 'nosniff']);
    }

    public function storeReceipt(Expense $expense, Request $request)
    {
        $request->validate(['receipt' => ['required', 'file', 'mimes:jpeg,jpg,png,webp,pdf', 'max:5120']]); // 5 MB

        return $this->success($this->expenseService->attachReceipt($expense, $request->file('receipt')));
    }

    public function schedules()
    {
        return $this->success($this->expenseService->schedules());
    }

    public function storeSchedule(ExpenseScheduleRequest $request)
    {
        return $this->success($this->expenseService->createSchedule($request->validated(), $request->user()), 201);
    }

    public function updateSchedule(ExpenseScheduleRequest $request, ExpenseSchedule $expenseSchedule)
    {
        return $this->success($this->expenseService->updateSchedule($expenseSchedule, $request->validated()));
    }

    public function toggleSchedule(Request $request, ExpenseSchedule $expenseSchedule)
    {
        $data = $request->validate(['is_active' => ['required', 'boolean']]);

        return $this->success($this->expenseService->toggleSchedule($expenseSchedule, (bool) $data['is_active']));
    }
}