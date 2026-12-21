<?php

namespace App\Support;

use App\Models\User;
use Spatie\Permission\Models\Role;

/**
 * Who may do what, in one place. Routes check it with can:<name>, services with
 * $user->can(), and the signed-in user's list is sent to the screens.
 */
final class Permissions
{
    // Roles the owner can give to staff.
    public const STAFF_ROLES = ['manager', 'cashier', 'waiter', 'kitchen'];

    public const ROLES = [
        'take_orders' => ['owner', 'manager', 'cashier', 'waiter'],
        'take_payments' => ['owner', 'manager', 'cashier'],
        'discount_any_amount' => ['owner'],
        'serve_orders' => ['owner', 'manager', 'cashier', 'waiter', 'kitchen'],
        'progress_orders' => ['owner', 'manager', 'cashier', 'kitchen'],
        'use_kitchen_display' => ['owner', 'manager', 'kitchen'],
        'cancel_new_orders' => ['owner', 'manager', 'cashier'],
        'cancel_started_orders' => ['owner', 'manager'],
        'refund_orders' => ['owner', 'manager'],
        'oversee_drawers' => ['owner', 'manager'],
        'mark_sold_out' => ['owner', 'manager'], // on the Menu page; cashiers have no such screen (BUG-026)
        'manage_customers' => ['owner', 'manager'],
        'manage_menu' => ['owner', 'manager'],
        'manage_tables' => ['owner', 'manager'],
        'manage_stock' => ['owner', 'manager'],
        'view_reports' => ['owner', 'manager'],
        'manage_staff' => ['owner'],
        'manage_settings' => ['owner'],
    ];

    public static function createRoles(): void
    {
        foreach (['owner', ...self::STAFF_ROLES] as $role) {
            Role::findOrCreate($role, 'sanctum');
        }
    }

    /** @return list<string> */
    public static function of(User $user): array
    {
        return array_keys(array_filter(self::ROLES, fn ($roles) => $user->hasAnyRole($roles)));
    }
}
