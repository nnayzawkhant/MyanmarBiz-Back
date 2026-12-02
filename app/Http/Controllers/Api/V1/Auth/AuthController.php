<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\ChangePasswordRequest;
use App\Http\Requests\Api\V1\Auth\LoginRequest;
use App\Http\Requests\Api\V1\Auth\RegisterRequest;
use App\Http\Requests\Api\V1\Auth\UpdateProfileRequest;
use App\Http\Resources\Api\V1\Auth\UserResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\Auth\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function __construct(private readonly AuthService $authService) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        $result = $this->authService->registerCustomer($request->validated());

        return $this->authResponse('Registration successful.', $result, $request, 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $result = $this->authService->login(
            $request->validated('login'),
            $request->validated('password'),
            $request->validated('device_name', 'web'),
        );

        return $this->authResponse('Login successful', $result, $request);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->authService->revokeCurrentToken($request->user());

        return ApiResponse::success('Logout successful.');
    }

    public function refresh(Request $request): JsonResponse
    {
        $result = $this->authService->refreshToken($request->user());

        return $this->authResponse('Token refreshed successfully.', $result, $request);
    }

    public function me(Request $request): JsonResponse
    {
        return ApiResponse::success('Authenticated user.', [
            'user' => UserResource::make($request->user())->resolve($request),
        ]);
    }

    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        $user = $this->authService->updateProfile($request->user(), $request->validated());

        return ApiResponse::success('Profile updated successfully.', [
            'user' => UserResource::make($user)->resolve($request),
        ]);
    }

    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $this->authService->changePassword($request->user(), $request->validated('password'));

        return ApiResponse::success('Password changed successfully.');
    }

    /**
     * @param  array{user: User, token: string}  $result
     */
    private function authResponse(
        string $message,
        array $result,
        Request $request,
        int $status = 200,
    ): JsonResponse {
        return ApiResponse::success($message, [
            'user' => UserResource::make($result['user'])->resolve($request),
            'token' => $result['token'],
        ], status: $status);
    }
}
