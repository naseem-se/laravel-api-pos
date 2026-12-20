<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Restaurant;
use Illuminate\Support\Facades\DB;

class TableService
{
    public function list(?string $status = null, ?int $branchId = null)
    {
        return DiningTable::with(['branch:id,name', 'joinedTo:id,table_number'])
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('table_number')
            ->get();
    }

    public function create(array $data): DiningTable
    {
        $branchId = $this->branchId($data['branch_id'] ?? null);

        $this->assertNoDuplicateNumber(
            number: $data['table_number'],
            branchId: $branchId
        );

        return DiningTable::create([
            'branch_id' => $branchId,
            'table_number' => $data['table_number'],
            'capacity' => $data['capacity'] ?? 4,
            'area' => $data['area'] ?? null,
        ]);
    }

    public function update(DiningTable $table, array $data): DiningTable
    {
        $data['branch_id'] = $this->branchId($data['branch_id'] ?? $table->branch_id);
        $this->assertNoDuplicateNumber($data['table_number'] ?? $table->table_number, $data['branch_id'], $table->id);

        if ($data['branch_id'] !== $table->branch_id) {
            $this->assertNotJoined($table);
        }
        $area = array_key_exists('area', $data) ? $data['area'] : $table->area;
        if (isset($data['pos_x'])) {
            $this->assertPlaceIsFree($table, $data['branch_id'], $area, $data['pos_x'], $data['pos_y']);
        } elseif ($area !== $table->area || $data['branch_id'] !== $table->branch_id) {
            $data['pos_x'] = $data['pos_y'] = null; // another room has its own plan
        }

        $table->update($data);

        return $table;
    }

    public function updateStatus(DiningTable $table, string $status, ?string $reservedFor = null): DiningTable
    {
        return DB::transaction(function () use ($table, $status, $reservedFor) {
            $table = DiningTable::query()->lockForUpdate()->findOrFail($table->id);
            if ($table->joined_to_id) {
                throw ApiException::conflict('This table is joined to another one. Separate them first.');
            }
            if ($status !== 'occupied' && $this->hasOpenOrder($table->id)) {
                throw ApiException::conflict('This table has an open order. Finish, move or cancel it first.');
            }

            $table->update(['status' => $status, 'reserved_for' => $status === 'reserved' ? $reservedFor : null]);

            return $table;
        }, attempts: 3);
    }

    /** Both tables share one set of orders, kept on $main, until its last order closes. */
    public function join(DiningTable $table, int $mainId): DiningTable
    {
        return DB::transaction(function () use ($table, $mainId) {
            $tables = DiningTable::query()->whereKey([$table->id, $mainId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $main = $tables->get($mainId) ?? throw ApiException::badRequest('That table no longer exists.');
            $table = $tables->get($table->id);

            if ($table->is($main)) {
                throw ApiException::badRequest('Choose another table to join.');
            }
            if ($table->branch_id !== $main->branch_id) {
                throw ApiException::badRequest('Both tables must be in the same location.');
            }
            $this->assertNotJoined($table);
            if ($main->joined_to_id) {
                throw ApiException::conflict("Table {$main->table_number} is already joined to another table.");
            }
            if ($table->status === 'reserved') {
                throw ApiException::conflict("Table {$table->table_number} is reserved. Cancel the reservation first.");
            }

            if (Order::where('table_id', $table->id)->whereIn('status', Order::OPEN_STATUSES)->update(['table_id' => $main->id])) {
                $main->update(['status' => 'occupied', 'reserved_for' => null]);
            }
            $table->update(['status' => 'occupied', 'joined_to_id' => $main->id]);

            return $table->load('joinedTo:id,table_number');
        }, attempts: 3);
    }

    /** The orders stay on the main table. */
    public function separate(DiningTable $table): DiningTable
    {
        if ($table->joined_to_id) {
            $table->update(['joined_to_id' => null, 'status' => 'available']);
        }

        return $table;
    }

    /** Frees the table, and those joined to it, if its last order is gone. Call inside a transaction. */
    public function release(int $tableId, bool $wasUsed = false): void
    {
        // Locked before looking, or two orders closing at once each see the other still open.
        if (! DiningTable::query()->lockForUpdate()->find($tableId) || $this->hasOpenOrder($tableId)) {
            return;
        }
        $needsCleaning = $wasUsed && (Restaurant::current()->settings['tablesNeedCleaning'] ?? false);

        DiningTable::query()
            ->where(fn ($query) => $query->whereKey($tableId)->orWhere('joined_to_id', $tableId))
            ->update(['status' => $needsCleaning ? 'cleaning' : 'available', 'reserved_for' => null, 'joined_to_id' => null]);
    }

    // A locking read: it sees what others have just saved, where a normal one shows the start of this transaction.
    protected function hasOpenOrder(int $tableId): bool
    {
        return Order::where('table_id', $tableId)->whereIn('status', Order::OPEN_STATUSES)->sharedLock()->value('id') !== null;
    }

    protected function assertNotJoined(DiningTable $table): void
    {
        if ($table->joined_to_id || DiningTable::where('joined_to_id', $table->id)->exists()) {
            throw ApiException::conflict("Table {$table->table_number} is already joined to another table. Separate them first.");
        }
    }

    protected function assertPlaceIsFree(DiningTable $table, int $branchId, ?string $area, int $x, int $y): void
    {
        $other = DiningTable::where(['branch_id' => $branchId, 'area' => $area, 'pos_x' => $x, 'pos_y' => $y])->whereKeyNot($table->id)->first();
        if ($other) {
            throw ApiException::conflict("Table {$other->table_number} is already in that place.");
        }
    }

    /** The printed code stops working at once. */
    public function newCode(DiningTable $table): DiningTable
    {
        $table->qr_token = DiningTable::generateUniqueToken();
        $table->save();
        AuditLog::record('table_code_renewed', $table); // the codes themselves are secrets

        return $table;
    }

    public function delete(DiningTable $table): void
    {
        if (Order::where('table_id', $table->id)->whereIn('status', Order::OPEN_STATUSES)->exists()) {
            throw ApiException::conflict('This table has an open order. Finish, move or cancel it before deleting the table.');
        }

        $this->assertNotJoined($table);

        $table->delete();
    }

    protected function branchId(?int $requestedId): int
    {
        return $requestedId ? Branch::findOrFail($requestedId)->id : Branch::main()->id;
    }

    protected function assertNoDuplicateNumber(
    string $number,
    ?int $branchId,
    ?int $excludeId = null
    ): void {
        $query = DiningTable::query()
            ->where('branch_id', $branchId)
            ->where('table_number', $number);

        if ($excludeId !== null) {
            $query->where('id', '!=', $excludeId);
        }

        if ($query->exists()) {
            throw ApiException::conflict(
                "Table '{$number}' already exists in this branch."
            );
        }
    }
}