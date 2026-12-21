<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\User;

class BranchService
{
    public function list()
    {
        return Branch::orderByDesc('is_main_branch')->orderBy('created_at')->get();
    }

    public function create(array $data): Branch
    {
        return Branch::create([
            'name' => $data['name'],
            'address' => $data['address'] ?? '',
            'phone' => $data['phone'] ?? '',
            'is_main_branch' => ! Branch::exists(),
        ]);
    }

    public function update(Branch $branch, array $data): Branch
    {
        $branch->update($data);

        return $branch;
    }

    public function delete(Branch $branch): void
    {
        if ($branch->is(Branch::main())) {
            throw ApiException::conflict('The main location cannot be deleted.');
        }
        // Orders keep their location for the reports and the receipts.
        if (Order::where('branch_id', $branch->id)->exists()) {
            throw ApiException::conflict('This location has orders, so it cannot be deleted. Keep it, or rename it.');
        }

        $tableCount = DiningTable::where('branch_id', $branch->id)->count();
        $staffCount = User::where('branch_id', $branch->id)->count();

        if ($tableCount > 0 || $staffCount > 0) {
            throw ApiException::conflict(
                "This branch has {$tableCount} table(s) and {$staffCount} staff member(s) assigned. Reassign them before deleting."
            );
        }

        $branch->delete();
    }
}