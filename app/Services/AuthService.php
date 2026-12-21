<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

class AuthService
{
    public function needsSetup(): bool
    {
        return ! User::exists();
    }

    /** First run only: creates the restaurant, its location and the owner. */
    public function setUp(array $data): array
    {
        // Locked, or two people submitting at once would both become owner.
        return Cache::lock('first-setup', 30)->block(10, fn () => DB::transaction(function () use ($data) {
            if (! $this->needsSetup()) {
                throw ApiException::conflict('This restaurant is already set up. Sign in instead.');
            }

            $restaurant = Restaurant::current() ?? new Restaurant;
            $restaurant->fill(['name' => $data['restaurant_name']])->save();
            Branch::main();
            Permissions::createRoles();

            $owner = User::create([
                'name' => $data['owner_name'],
                'email' => $data['email'],
                'password' => $data['password'],
                'is_active' => true,
            ]);
            $owner->assignRole('owner');

            return ['token' => $owner->createToken('auth_token')->plainTextToken, 'user' => $owner->load('branch')];
        }));
    }

    public function login(string $email, string $password): array
    {
        $user = User::where('email', $email)->first();

        if (! $user || ! $user->is_active || ! Hash::check($password, $user->password)) {
            if ($user) {
                AuditLog::record('sign_in_failed', $user);
            }
            throw ApiException::unauthorized('Invalid credentials');
        }
        AuditLog::record('signed_in', $user);

        $user->update(['last_login_at' => now()]);
        $user->load('branch');

        $token = $user->createToken('auth_token')->plainTextToken;

        return ['token' => $token, 'user' => $user];
    }

    public function changePassword(User $user, string $currentPassword, string $newPassword): void
    {
        if (! Hash::check($currentPassword, $user->password)) {
            throw ApiException::badRequest('Current password is incorrect');
        }

        $user->update(['password' => $newPassword]); // 'hashed' cast rehashes automatically
        $user->tokens()->whereKeyNot($user->currentAccessToken()->getKey())->delete();
        AuditLog::record('password_changed', $user);
    }

    public function sendPasswordResetLink(string $email): void
    {
        // After the answer is sent: same reply and time for known and unknown emails; a mail failure is logged, not shown.
        dispatch(function () use ($email) {
            try {
                Password::sendResetLink(['email' => $email]);
            } catch (\Throwable $e) {
                report($e);
            }
        })->afterResponse();
    }

    public function resetPassword(string $email, string $token, string $newPassword): void
    {
        $status = Password::reset(
            ['email' => $email, 'token' => $token, 'password' => $newPassword],
            function (User $user, string $password) {
                $user->update(['password' => $password]);
                $user->tokens()->delete();
                AuditLog::record('password_reset', $user);
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ApiException::badRequest('This reset link is invalid or has expired');
        }
    }
}