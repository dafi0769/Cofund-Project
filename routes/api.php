
<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\EmailVerificationController;
use App\Http\Controllers\Api\CampaignController;
use App\Http\Controllers\Api\CampaignTierController;
use App\Http\Controllers\Api\BackingController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\CampaignUpdateController;
use App\Http\Controllers\Api\BalanceController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\AdminController;
use App\Models\Category;

Route::prefix('v1')->group(function () {

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::post('/forgot-password', [PasswordResetController::class, 'email']);
Route::post('/reset-password', [PasswordResetController::class, 'reset']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/creator/upgrade-request', [AuthController::class, 'requestCreatorUpgrade']);
    Route::get('/balance', [BalanceController::class, 'show']);
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markAsRead']);
});
Route::middleware(['auth:sanctum', 'verified', 'role:creator'])->get(
    '/creator/dashboard',
    [DashboardController::class, 'creator']
);

Route::middleware(['auth:sanctum', 'verified', 'role:backer'])->get(
    '/backer/dashboard',
    [DashboardController::class, 'backer']
);

Route::get('/categories', function () {
    return response()->json([
        'success' => true,
        'message' => 'Daftar kategori berhasil diambil.',
        'data' => Category::query()->orderBy('name')->get(['id', 'name', 'slug']),
    ]);
});

Route::get('/campaigns', [CampaignController::class, 'index']);
Route::get('/campaigns/{campaign}', [CampaignController::class, 'show']);
Route::get('/campaigns/{campaign}/tiers', [CampaignTierController::class, 'index']);
Route::get('/campaign-tiers/{campaignTier}', [CampaignTierController::class, 'show']);
Route::post('/campaigns/{campaign}/backings', [BackingController::class, 'store'])
    ->middleware(['auth:sanctum', 'verified', 'role:backer']);
Route::post('/backings/{backing}/confirm', [BackingController::class, 'confirm'])
    ->middleware(['auth:sanctum', 'verified', 'role:backer']);
Route::middleware(['auth:sanctum', 'verified', 'role:creator'])->group(function () {
    Route::post('/campaigns', [CampaignController::class, 'store']);
    Route::put('/campaigns/{campaign}', [CampaignController::class, 'update']);
    Route::patch('/campaigns/{campaign}', [CampaignController::class, 'update']);
    Route::delete('/campaigns/{campaign}', [CampaignController::class, 'destroy']);
    Route::post('/campaigns/{campaign}/tiers', [CampaignTierController::class, 'store']);
    Route::put('/campaign-tiers/{campaignTier}', [CampaignTierController::class, 'update']);
    Route::patch('/campaign-tiers/{campaignTier}', [CampaignTierController::class, 'update']);
    Route::delete('/campaign-tiers/{campaignTier}', [CampaignTierController::class, 'destroy']);
});

Route::post('/campaigns/{campaign}/updates', [CampaignUpdateController::class, 'store'])
    ->middleware(['auth:sanctum', 'verified', 'role:creator']);

Route::post('/campaigns/{campaign}/submit', [CampaignController::class, 'submit'])
    ->middleware(['auth:sanctum', 'verified', 'role:creator']);
Route::middleware(['auth:sanctum', 'role:admin'])->prefix('admin')->group(function () {
    Route::get('/creator-upgrade-requests', [AdminController::class, 'creatorUpgradeRequests']);
    Route::post('/creator-upgrade-requests/{upgradeRequestId}/approve', [AdminController::class, 'approveCreatorUpgradeRequest']);
    Route::get('/campaigns/review', [AdminController::class, 'reviewQueue']);
    Route::get('/campaigns', [AdminController::class, 'campaigns']);
    Route::get('/campaigns/{campaign}', [AdminController::class, 'campaignDetail']);
    Route::post('/campaigns/{campaign}/approve', [CampaignController::class, 'approve']);
    Route::post('/campaigns/{campaign}/reject', [CampaignController::class, 'reject']);
    Route::post('/campaigns/{campaign}/force-fail', [AdminController::class, 'forceFail']);
    Route::get('/users', [AdminController::class, 'users']);
    Route::patch('/users/{user}/status', [AdminController::class, 'updateUserStatus']);
    Route::get('/users/{user}/transactions', [AdminController::class, 'userTransactions']);
    Route::get('/overview', [AdminController::class, 'overview']);
});

// EMAIL VERIFICATION
Route::get('/email/verify/{id}/{hash}', [
    EmailVerificationController::class,
    'verify'
])->middleware(['signed', 'throttle:6,1'])
  ->name('verification.verify');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/email/verification-notification', [
        EmailVerificationController::class,
        'resend'
    ])->middleware('throttle:6,1');
});

});
