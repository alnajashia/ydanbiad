<?php

namespace App\Features\Users\Presentation\Http\Controllers;

use App\Features\Users\Application\DTOs\LoginDTO;
use App\Features\Users\Application\DTOs\RegisterUserDTO;
use App\Features\Users\Application\Services\AuthRateLimiter;
use App\Features\Users\Application\Services\AuthService;
use App\Features\Users\Application\Services\RegistrationRateLimiter;
use App\Features\Users\Domain\ValueObjects\PhoneNumber;
use App\Features\Users\Infrastructure\Persistence\Mappers\UserMapper;
use App\Features\Users\Presentation\Http\Requests\LoginRequest;
use App\Features\Users\Presentation\Http\Requests\RefreshTokenRequest;
use App\Features\Users\Presentation\Http\Requests\RegisterRequest;
use App\Features\Users\Presentation\Http\Resources\UserResource;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly RegistrationRateLimiter $registrationRateLimiter,
        private readonly AuthRateLimiter $authRateLimiter,
    ) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        $validated = $request->validated();

        // Checked only after validation passes, keyed by phone only,
        // so typos never burn attempts and people sharing one network
        // (carrier NAT / Wi-Fi) never block each other.
        $limited = $this->registrationRateLimiter->checkRegister(
            PhoneNumber::normalize((string) $validated['phone']),
            $request->ip(),
        );
        if ($limited !== null) {
            return $limited;
        }

        $user = $this->authService->register(RegisterUserDTO::toDto($validated));

        return response()->json([
            'user' => new UserResource($user),
            'message' => 'Registration successful. Your account is pending activation.',
        ], 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $validated = $request->validated();
        // One login for every role (customer, courier, driver, staff):
        // failed attempts are limited per phone number inside
        // LoginUserUseCase, never per shared IP.
        $result = $this->authService->login(LoginDTO::toDto($validated), $request->ip());

        return response()->json([
            'user' => new UserResource($result['user']),
            'access_token' => $result['access_token'],
            'refresh_token' => $result['refresh_token'],
            'token_type' => $result['token_type'],
            'expires_in' => $result['expires_in'],
        ]);
    }

    public function refresh(RefreshTokenRequest $request): JsonResponse
    {
        $validated = $request->validated('refresh_token');

        // Keyed by the token itself (hashed), so many apps refreshing
        // from one shared network never block each other; only
        // repeated failures with the same token are limited.
        $blocked = $this->authRateLimiter->blocked(
            'refresh', $validated, AuthRateLimiter::REFRESH_MAX_FAILURES, 'تجديد الجلسة', $request->ip(),
        );
        if ($blocked !== null) {
            return $blocked;
        }

        try {
            $result = $this->authService->refresh($validated);
        } catch (ValidationException $e) {
            $this->authRateLimiter->recordFailure(
                'refresh', $validated, AuthRateLimiter::REFRESH_WINDOW_SECONDS, $request->ip(),
            );
            throw $e;
        }
        $this->authRateLimiter->clear('refresh', $validated);

        return response()->json([
            'user' => new UserResource($result['user']),
            'access_token' => $result['access_token'],
            'refresh_token' => $result['refresh_token'],
            'token_type' => $result['token_type'],
            'expires_in' => $result['expires_in'],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = UserMapper::toEntity($request->user()->load('customer'));

        return response()->json(['user' => new UserResource($user)]);
    }

    public function logout(Request $request): JsonResponse
    {
        $id = $request->user()->currentAccessToken()?->id;
        $this->authService->logout($id, $request->user());

        return response()->json(['message' => 'Logged out.']);
    }

    public function logoutEverywhere(Request $request): JsonResponse
    {
        $id = $request->user()->id;
        $this->authService->logoutEverywhere($id);

        return response()->json(['message' => 'Logged out from all devices.']);
    }
}
