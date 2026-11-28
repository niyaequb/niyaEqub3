<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\CheckUserRequest;
use App\Http\Requests\Auth\DeleteAccountByPhone;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Requests\Auth\SendOtpRequest;
use App\Http\Requests\Auth\VerifyOtpRequest;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phone-verified onboarding, session issue and session teardown.
 *
 * The onboarding sequence is mandatory and ordered: send-otp, verify-otp, register, login.
 *
 * Registration returns a usable `token`, so a client that gets one can go straight into the
 * authenticated app instead of immediately calling login with credentials it just supplied.
 * It can still come back null: the account is created inside a transaction that commits
 * before the token is signed, so if signing fails the account exists and the token does not.
 * Treat a null token as "send the user to the sign-in screen", never as a failed signup.
 *
 * This previously documented `token: null` as unconditional, which it no longer is. The
 * token was in fact being minted and discarded, and every client worked around it with a
 * second round trip.
 *
 * @group Authentication
 */
class AuthController extends Controller
{
    protected AuthService $authService;

    public function __construct(AuthService $authService)
    {
        $this->authService = $authService;
    }

    /**
     * Send OTP for phone verification.
     */
    public function sendOtp(SendOtpRequest $request): JsonResponse
    {
        $result = $this->authService->sendOtp($request->phone, $request->ip());

        if ($result['status'] === 'success') {
            return response()->json([
                'status' => $result['status'],
                'message' => $result['message'] ?? 'OTP sent successfully',
                'verificationId' => $result['verificationId'] ?? null,
                // Seconds before "resend" may be tapped again, and whether the
                // SMS went out ('sent') or is still being retried ('retrying').
                'retry_after' => $result['retry_after'] ?? null,
                'delivery' => $result['delivery'] ?? null,
            ], 200);
        }

        $status = $result['http'] ?? 400;
        unset($result['http']);

        return response()->json($result, $status);
    }

    public function checkUser(CheckUserRequest $request): JsonResponse
    {
        $phone = $request->input('phone');
        $result = $this->authService->checkUserExists($phone);

        return response()->json($result, 200);
    }

    /**
     * Verify OTP code.
     */
    public function verifyOtp(VerifyOtpRequest $request): JsonResponse
    {
        $result = $this->authService->verifyOtp($request->phone, $request->verificationId, $request->code, $request->ip());

        $status = $result['status'] === 'success' ? 200 : ($result['http'] ?? 400);
        unset($result['http']);

        return response()->json($result, $status);
    }

    /**
     * Register a new user.
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $result = $this->authService->register(array_merge(
            $request->validated(),
            ['verification_token' => $request->input('verification_token')]
        ));

        return response()->json($result, $result['status'] === 'success' ? 201 : 400);
    }

    /**
     * Authenticate user and return JWT token.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $result = $this->authService->login($request->only(['phone', 'password']));

        return response()->json($result, $result['status'] === 'success' ? 200 : 401);
    }

    /**
     * Send forgot password OTP.
     */
    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $result = $this->authService->forgotPassword($request->phone);

        return response()->json($result, $result['status'] === 'success' ? 200 : 400);
    }

    /**
     * Reset password using OTP.
     */
    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $result = $this->authService->resetPassword(
            $request->phone,
            $request->password,
            $request->input('verification_token')
        );

        return response()->json($result, $result['status'] === 'success' ? 200 : 400);
    }

    /**
     * Get authenticated user information.
     */
    public function me(Request $request): JsonResponse
    {
        $user = $this->authService->getUser();

        if (! $user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized.',
            ], 401);
        }

        return response()->json([
            'status' => 'success',
            'user' => $user->load('member','agentProfile')->makeHidden(['password']),
            'profile_picture_url' => $user->profile_picture_url,
        ]);
    }

    /**
     * Logout user by invalidating token.
     */
    public function logout(): JsonResponse
    {
        $result = $this->authService->logout();

        return response()->json($result, $result['status'] === 'success' ? 200 : 400);
    }

    // delete account
    public function deleteAccount(): JsonResponse
    {
        $result = $this->authService->deleteAccount();

        return response()->json($result, $result['status'] === 'success' ? 200 : 400);
    }

    // delete account by phone
    public function deleteAccountByPhone(DeleteAccountByPhone $request): JsonResponse
    {
        $phone = $request->input('phone');
        $result = $this->authService->deleteAccountByPhone($phone, $request->input('verification_token'));

        return response()->json($result, $result['status'] === 'success' ? 200 : 400);
    }

    /**
     * Refresh JWT token.
     */
    public function refresh(): JsonResponse
    {
        $result = $this->authService->refreshToken();

        return response()->json($result, $result['status'] === 'success' ? 200 : 400);
    }
}
