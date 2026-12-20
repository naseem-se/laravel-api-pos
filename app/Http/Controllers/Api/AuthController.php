<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Requests\Auth\SetupRequest;
use App\Http\Resources\UserResource;
use App\Models\Restaurant;
use App\Models\User;
use App\Services\AuthService;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    use ApiResponse;

    public function __construct(protected AuthService $authService) {}

    public function setupStatus()
    {
        return $this->success(['needed' => $this->authService->needsSetup()]);
    }

    public function setUp(SetupRequest $request)
    {
        $result = $this->authService->setUp($request->validated());

        return $this->success(['token' => $result['token'], ...$this->session($result['user'])], 201);
    }

    public function login(LoginRequest $request)
    {
        $result = $this->authService->login($request->email, $request->password);

        return $this->success([
            'token' => $result['token'],
            ...$this->session($result['user']),
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return $this->message('Logged out successfully');
    }

    public function me(Request $request)
    {
        return $this->success($this->session($request->user()->load('branch')));
    }

    /** The currency comes along so that the first price on screen is already right. */
    private function session(User $user): array
    {
        return ['user' => new UserResource($user), 'currency' => Restaurant::current()->settings['currency'] ?? 'PKR'];
    }

    public function changePassword(ChangePasswordRequest $request)
    {
        $this->authService->changePassword($request->user(), $request->current_password, $request->new_password);

        return $this->message('Password changed successfully');
    }

    public function forgotPassword(ForgotPasswordRequest $request)
    {
        $this->authService->sendPasswordResetLink($request->email);
        
        return $this->message('If an account exists with that email, a reset link has been sent.');
    }

    public function resetPassword(ResetPasswordRequest $request, string $token)
    {
        $this->authService->resetPassword($request->email, $token, $request->password);

        return $this->message('Password reset successfully. You can now sign in.');
    }
}