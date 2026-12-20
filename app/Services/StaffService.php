<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Order;
use App\Models\Shift;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;

class StaffService
{
    public function list()
    {
        return User::query()
            ->with('branch:id,name')
            ->whereHas('roles', function ($query) {
                $query->whereIn('name', Permissions::STAFF_ROLES);
            })
            ->latest()
            ->get();
    }

    public function create(array $data): User
    {
        if (! empty($data['branch_id'])) {
            $this->assertBranchExists($data['branch_id']);
        }

        return DB::transaction(function () use ($data) {
            $staff = User::create([
                'branch_id' => $data['branch_id'] ?? null,
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
            ]);

            $staff->assignRole($data['role']);
            AuditLog::record('created', $staff, after: ['name' => $staff->name, 'email' => $staff->email, 'role' => $data['role']]);

            return $staff->load('branch:id,name');
        });
    }

    public function update(User $staff, array $data, \Illuminate\Http\Request $request): User
    {
        $this->assertIsManageableStaff($staff);

        if (! empty($data['branch_id'])) {
            $this->assertBranchExists($data['branch_id']);
        }

        $updates = array_filter([
            'name' => $data['name'] ?? null,
            'email' => $data['email'] ?? null,
        ], fn ($v) => $v !== null);

        if ($request->exists('branch_id')) {
            $updates['branch_id'] = $data['branch_id'] ?? null;
        }

        $staff->update($updates);

        if (! empty($data['password'])) {
            $staff->update(['password' => $data['password']]);
            $staff->tokens()->delete();
            AuditLog::record('password_changed', $staff);
        }

        if (! empty($data['role'])) {
            $oldRole = $staff->getRoleNames()->first();
            $staff->syncRoles([$data['role']]);
            if ($oldRole !== $data['role']) {
                AuditLog::record('role_changed', $staff, ['role' => $oldRole], ['role' => $data['role']]);
            }
        }

        return $staff->fresh('branch:id,name');
    }

    public function toggleStatus(User $staff, bool $isActive): User
    {
        $this->assertIsManageableStaff($staff);

        $staff->update(['is_active' => $isActive]);
        if (! $isActive) {
            $staff->tokens()->delete();
        }

        return $staff->fresh('branch:id,name');
    }

    public function delete(User $staff): void
    {
        $this->assertIsManageableStaff($staff);

        $hasHistory = Order::where('placed_by_user_id', $staff->id)->exists()
            || Shift::where('user_id', $staff->id)->exists();

        if ($hasHistory) {
            throw ApiException::conflict(
                'This staff member has order or cash history and cannot be deleted. Deactivate the account instead.'
            );
        }

        $staff->tokens()->delete();
        $staff->delete();
    }

    protected function assertBranchExists(int $branchId): void
    {
        if (! Branch::find($branchId)) {
            throw ApiException::badRequest('branchId does not belong to this restaurant');
        }
    }

    protected function assertIsManageableStaff(User $staff): void
    {
        if (! $staff->hasAnyRole(Permissions::STAFF_ROLES)) {
            throw ApiException::notFound('Staff member not found');
        }
    }
}