<?php

use App\Http\Controllers\Api\Admin\EqubDrawController;
use App\Http\Controllers\Api\Admin\EqubGroupController;
use App\Http\Controllers\Api\Admin\EqubMembershipController;
use App\Http\Controllers\Api\Admin\EqubPackageController;
use App\Http\Controllers\Api\Admin\EqubPaymentController;
use App\Http\Controllers\Api\Admin\MemberEqubGroupController as AdminMemberEqubGroupController;
use App\Http\Controllers\Api\Admin\MemberManagementController;
use App\Http\Controllers\Api\Admin\UserManagementController;
use App\Http\Controllers\Api\Agent\AgentCommissionsController;
use App\Http\Controllers\Api\Agent\AgentDashboardController;
use App\Http\Controllers\Api\Agent\AgentMembersController;
use App\Http\Controllers\Api\Agent\AgentPaymentsController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DiagnosticsController;
use App\Http\Controllers\Api\Member\AgentInfoController;
use App\Http\Controllers\Api\Member\EqubDrawController as MemberEqubDrawController;
use App\Http\Controllers\Api\Member\EqubGroupInvitationController;
use App\Http\Controllers\Api\Member\MemberDirectoryController;
use App\Http\Controllers\Api\Member\MyEqubGroupController;
use App\Http\Controllers\Api\Member\EqubGroupController as MemberEqubGroupController;
use App\Http\Controllers\Api\Member\EqubMembershipController as MemberEqubMembershipController;
use App\Http\Controllers\Api\Member\EqubPackageController as MemberEqubPackageController;
use App\Http\Controllers\Api\Member\EqubPaymentController as MemberEqubPaymentController;
use App\Http\Controllers\Api\Member\PaymentController;
use App\Http\Controllers\Api\ServiceController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;


/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group.
|
*/

// Service index and health check. Registered first so that the base URL and
// the monitoring probe resolve before any prefixed group is considered.
// Without the index, GET /api returns a 404 page and reads as an outage.
Route::get('/', [ServiceController::class, 'index']);
Route::get('health', [ServiceController::class, 'health']);

// TEMPORARY — delete this route and DiagnosticsController once sign-in is fixed.
//
// Times each step of the login path in isolation, because a 504 on POST
// /auth/login carries no body, no stack trace and no log line: nothing failed,
// something was merely slow, and only measurement can say which statement.
//
// A GET on purpose, so it can be opened in a browser on a phone.
//
// Throttled because the bcrypt step is deliberately expensive work reachable
// without credentials, which is a denial-of-service lever if left open.
Route::get('diagnostics/auth', [DiagnosticsController::class, 'auth'])
    ->middleware('throttle:10,1');

// Public authentication routes
//
// Throttled per network address. Generous on purpose: many members share one
// mobile-carrier address. The real limits are per phone number, inside
// OtpService (one code every 30 s, 5 per 15 min, 5 wrong guesses per code,
// verification locked for 15 min after 10 wrong guesses).
Route::prefix('auth')->group(function () {
    Route::post('send-otp', [AuthController::class, 'sendOtp'])->middleware('throttle:30,1');
    Route::post('check-user', [AuthController::class, 'checkUser'])->middleware('throttle:60,1');
    Route::post('verify-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:60,1');
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:30,1');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:60,1');
    Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:20,1');
    Route::post('delete-account-by-phone', [AuthController::class, 'deleteAccountByPhone'])->middleware('throttle:10,1');
    Route::post('refresh', [AuthController::class, 'refresh']);

});

Route::get('settings', [\App\Http\Controllers\Api\SettingsController::class, 'index']);
// Public on purpose: the app asks on launch, before anyone signs in. Someone
// stuck on a build where login itself broke is exactly who needs to be told
// to update.
Route::get('app-version', [\App\Http\Controllers\Api\AppVersionController::class, 'check']);
Route::get('faqs', [\App\Http\Controllers\Api\FaqController::class, 'index']);
Route::get('exchange-rates', [\App\Http\Controllers\Api\ExchangeRateController::class, 'index']);
Route::get('promotions', [\App\Http\Controllers\Api\PromoController::class, 'index']);
// Adhan voices for the Islamic Center (Prayer settings -> Adhan voice).
// Public, like the rest of that section.
Route::get('azan-voices', [\App\Http\Controllers\Api\AzanVoiceController::class, 'index']);

/*
|--------------------------------------------------------------------------
| Payments
|--------------------------------------------------------------------------
|
| Which banks a member can pay through, and signing in through a bank's host
| app. Both are public, and both are provider-parameterised so that adding
| CBE or Awash changes config rather than routes.
|
| `providers` is public because the app draws its payment options before a
| member has necessarily signed in, and nothing it returns is privileged.
|
| `identify` is public by necessity: it is what the member presents INSTEAD
| of a session, so requiring one would be circular. The customer identifier
| it accepts is verified with the bank before any token is issued.
|
| Settlement notifications are registered in routes/web.php — the banks post
| them outside the /api prefix.
|
*/
/*
| CBE Mobile Banking → Niya ("Unified Outgoing"). Called by CBE's hosts through
| the IPSec tunnel; each action checks the caller's address and, after
| /token, its bearer token. Query is registered in both spellings because
| CBE's specification writes it with a capital Q.
*/
Route::prefix('cbe')->middleware('throttle:600,1')->group(function () {
    Route::post('token', [\App\Http\Controllers\Api\CbeController::class, 'token']);
    Route::post('Query', [\App\Http\Controllers\Api\CbeController::class, 'query']);
    Route::post('query', [\App\Http\Controllers\Api\CbeController::class, 'query']);
    Route::post('payment', [\App\Http\Controllers\Api\CbeController::class, 'payment']);
});

Route::prefix('payments')->group(function () {
    Route::get('providers', [\App\Http\Controllers\Api\PaymentProviderController::class, 'index']);
    Route::post('{provider}/identify', [\App\Http\Controllers\Api\MiniAppController::class, 'identify'])
        ->where('provider', '[a-z0-9_]+');
});


// Protected routes (require Sanctum authentication)
Route::middleware(['jwt.auth', 'active.user'])->group(function () {
    Route::prefix('auth')->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('delete-account', [AuthController::class, 'deleteAccount']);
        Route::post('update', [UserController::class, 'update']);
        Route::post('fcm-token', [UserController::class, 'updateFcmToken']);
    });

    Route::prefix('admin')->middleware('admin.staff')->group(function () {
        Route::get('users', [UserManagementController::class, 'index']);
        Route::get('users/{user}', [UserManagementController::class, 'show']);
        Route::patch('users/{user}/status', [UserManagementController::class, 'updateStatus']);
        Route::patch('users/{user}/role', [UserManagementController::class, 'updateRole']);
        Route::patch('users/{user}/password', [UserManagementController::class, 'resetPassword']);

        Route::get('members', [MemberManagementController::class, 'index']);
        Route::post('members', [MemberManagementController::class, 'store']);
        Route::get('members/{member}', [MemberManagementController::class, 'show']);
        Route::patch('members/{member}', [MemberManagementController::class, 'update']);
        Route::delete('members/{member}', [MemberManagementController::class, 'destroy']);

        Route::apiResource('equb-packages', EqubPackageController::class);
        Route::apiResource('equb-groups', EqubGroupController::class);
        Route::post('equb-groups/{equbGroup}/open-registration', [EqubGroupController::class, 'openRegistration']);
        Route::post('equb-groups/{equbGroup}/close-registration', [EqubGroupController::class, 'closeRegistration']);
        Route::post('equb-groups/{equbGroup}/start-equb', [EqubGroupController::class, 'startEqub']);
        Route::post('equb-groups/{equbGroup}/run-draw', [EqubGroupController::class, 'runDraw']);
        Route::apiResource('equb-memberships', EqubMembershipController::class);
        Route::apiResource('equb-payments', EqubPaymentController::class);
        Route::post('equb-payments/{equbPayment}/initiate-gateway', [EqubPaymentController::class, 'initiateGateway']);
        Route::get('equb-draws', [EqubDrawController::class, 'index']);
        Route::get('equb-draws/{equbDraw}', [EqubDrawController::class, 'show']);

        // Member-created group Equbs: oversight and moderation.
        Route::prefix('member-equb-groups')->group(function () {
            Route::get('/', [AdminMemberEqubGroupController::class, 'index']);
            Route::get('{equbGroup}', [AdminMemberEqubGroupController::class, 'show']);
            Route::get('{equbGroup}/ledger', [AdminMemberEqubGroupController::class, 'ledger']);
            Route::post('{equbGroup}/approve', [AdminMemberEqubGroupController::class, 'approve']);
            Route::post('{equbGroup}/reject', [AdminMemberEqubGroupController::class, 'reject']);
            Route::post('{equbGroup}/run-draw', [AdminMemberEqubGroupController::class, 'runDraw']);
        });
    });

    Route::prefix('agent')->middleware('agent.user')->group(function () {
        Route::get('dashboard', AgentDashboardController::class);
        Route::get('analytics', \App\Http\Controllers\Api\Agent\AgentAnalyticsController::class);
        Route::get('profile', [\App\Http\Controllers\Api\Agent\AgentProfileController::class, 'show']);
        Route::post('profile', [\App\Http\Controllers\Api\Agent\AgentProfileController::class, 'update']);
        Route::get('members', [AgentMembersController::class, 'index']);
        Route::post('members', [AgentMembersController::class, 'store']);
        Route::get('payouts', [AgentPaymentsController::class, 'payout']);
        Route::get('payments', [AgentPaymentsController::class, 'index']);
        Route::post('payments', [AgentPaymentsController::class, 'store']);
        Route::post('payments/{id}/cancel', [AgentPaymentsController::class, 'cancel'])->whereNumber('id');
        Route::get('commissions', [AgentCommissionsController::class, 'index']);
    });

    Route::prefix('member')->middleware('member.user')->group(function () {
        Route::get('agents/{referralCode}', [AgentInfoController::class, 'show']);
        Route::post('payments', [PaymentController::class, 'store']);

        // Equb APIs for mobile
        Route::get('equb-packages', [MemberEqubPackageController::class, 'index']);
        Route::get('equb-packages/{equbPackage}', [MemberEqubPackageController::class, 'show']);
        Route::get('equb-groups', [MemberEqubGroupController::class, 'index']);
        Route::get('equb-groups/{equbGroup}', [MemberEqubGroupController::class, 'show']);
        Route::get('equb-memberships', [MemberEqubMembershipController::class, 'index']);
        Route::post('equb-memberships', [MemberEqubMembershipController::class, 'store']);
        Route::get('equb-memberships/{equbMembership}', [MemberEqubMembershipController::class, 'show']);
        Route::post('equb-memberships/{equbMembership}/leave', [MemberEqubMembershipController::class, 'leave']);
        Route::get('equb-memberships/{equbMembership}/roster', [MemberEqubMembershipController::class, 'roster']);
        Route::get('equb-payments', [MemberEqubPaymentController::class, 'index']);
        Route::post('equb-payments', [MemberEqubPaymentController::class, 'store']);
        // Settles several contributions in one charge — a member's own place
        // plus the places they hold for "My Responsibility People". Declared
        // above the {equbPayment} route so "batch" is never read as an id.
        Route::post('equb-payments/batch', [MemberEqubPaymentController::class, 'storeBatch']);
        Route::get('equb-payments/{equbPayment}', [MemberEqubPaymentController::class, 'show']);

        // Live draw broadcast from the admin Live Draw page. Polled by the app.
        Route::get('live-draws/active', [\App\Http\Controllers\Api\Member\LiveDrawController::class, 'active']);
        Route::get('live-draws/{session}', [\App\Http\Controllers\Api\Member\LiveDrawController::class, 'show'])
            ->whereNumber('session')
            ->middleware('throttle:240,1');
        Route::get('equb-draws', [MemberEqubDrawController::class, 'index']);
        Route::get('equb-draws/{equbDraw}', [MemberEqubDrawController::class, 'show']);

        // ---------------------------------------------------------------
        // Group Equb: member-created private groups
        // ---------------------------------------------------------------
        Route::post('member-lookup', [MemberDirectoryController::class, 'lookup']);
        Route::get('member-search', [MemberDirectoryController::class, 'search']);
        Route::post('member-search', [MemberDirectoryController::class, 'search']);

        // Platform Equbs a member can build a Group Equb inside.
        Route::get('joinable-equb-groups', [MyEqubGroupController::class, 'joinableGroups']);

        Route::prefix('my-equb-groups')->group(function () {
            Route::get('/', [MyEqubGroupController::class, 'index']);
            Route::post('/', [MyEqubGroupController::class, 'store']);
            Route::post('join-by-code', [MyEqubGroupController::class, 'joinByCode']);
            Route::get('by-code/{code}', [MyEqubGroupController::class, 'findByInviteCode']);

            Route::get('{equbGroup}/requests', [MyEqubGroupController::class, 'joinRequests']);
            Route::post('{equbGroup}/requests/{invitation}', [MyEqubGroupController::class, 'respondToRequest']);

            // "My Responsibility People": places in the circle held for
            // someone with no Niya account. Registered above the {equbGroup}
            // catch-all show route for the same reason as the others here.
            Route::get('{equbGroup}/responsibility-people', [MyEqubGroupController::class, 'responsibilityPeople']);
            Route::post('{equbGroup}/responsibility-people', [MyEqubGroupController::class, 'addResponsibilityPerson']);
            Route::patch('{equbGroup}/responsibility-people/{equbMembership}', [MyEqubGroupController::class, 'updateResponsibilityPerson']);
            Route::delete('{equbGroup}/responsibility-people/{equbMembership}', [MyEqubGroupController::class, 'removeResponsibilityPerson']);

            Route::get('{equbGroup}', [MyEqubGroupController::class, 'show']);
            Route::get('{equbGroup}/ledger', [MyEqubGroupController::class, 'ledger']);
            Route::get('{equbGroup}/invitations', [MyEqubGroupController::class, 'invitations']);
            Route::post('{equbGroup}/invitations', [MyEqubGroupController::class, 'invite']);
            Route::delete('{equbGroup}/members/{equbMembership}', [MyEqubGroupController::class, 'removeMember']);
            Route::get('{equbGroup}/split-plan', [MyEqubGroupController::class, 'splitPlan']);
            Route::post('{equbGroup}/start', [MyEqubGroupController::class, 'start']);
            Route::post('{equbGroup}/cancel', [MyEqubGroupController::class, 'cancel']);
            Route::get('{equbGroup}/draws', [MyEqubGroupController::class, 'draws']);
            Route::post('{equbGroup}/draws', [MyEqubGroupController::class, 'runDraw']);
            Route::post('{equbGroup}/remind-unpaid', [MyEqubGroupController::class, 'remindUnpaid']);
        });

        Route::prefix('equb-invitations')->group(function () {
            Route::get('/', [EqubGroupInvitationController::class, 'index']);
            Route::post('{invitation}/accept', [EqubGroupInvitationController::class, 'accept']);
            Route::post('{invitation}/decline', [EqubGroupInvitationController::class, 'decline']);
            Route::delete('{invitation}', [EqubGroupInvitationController::class, 'cancel']);
        });
    });
});
