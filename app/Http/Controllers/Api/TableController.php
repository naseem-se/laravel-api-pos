<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Table\StoreTableRequest;
use App\Http\Requests\Table\UpdateTableRequest;
use App\Http\Resources\TableResource;
use App\Models\DiningTable;
use App\Services\TableService;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;

class TableController extends Controller
{
    use ApiResponse;

    public function __construct(protected TableService $tableService) {}

    public function index(Request $request)
    {
        $tables = $this->tableService->list(
            status: $request->query('status'),
            branchId: $request->user()->locationLimit() ?? $request->query('branch_id'),
        );

        return $this->success(TableResource::collection($tables), extra: ['count' => $tables->count()]);
    }

    public function store(StoreTableRequest $request)
    {
        $table = $this->tableService->create($request->validated());

        return $this->success(new TableResource($table), 201);
    }

    public function update(UpdateTableRequest $request, DiningTable $table)
    {
        return $this->success(new TableResource($this->tableService->update($table, $request->validated())));
    }

    public function updateStatus(Request $request, DiningTable $table)
    {
        $data = $request->validate([
            'status' => ['required', 'in:available,occupied,reserved,cleaning'],
            'reserved_for' => ['nullable', 'string', 'max:120'],
        ]);

        return $this->success(new TableResource($this->tableService->updateStatus($table, $data['status'], $data['reserved_for'] ?? null)));
    }

    // Without a table it is separated again.
    public function join(Request $request, DiningTable $table)
    {
        $mainId = $request->validate(['table_id' => ['present', 'nullable', 'integer']])['table_id'];

        return $this->success(new TableResource($mainId ? $this->tableService->join($table, $mainId) : $this->tableService->separate($table)));
    }

    public function newCode(DiningTable $table)
    {
        return $this->success(new TableResource($this->tableService->newCode($table)));
    }

    public function destroy(DiningTable $table)
    {
        $this->tableService->delete($table);

        return $this->message('Table deleted');
    }
}
