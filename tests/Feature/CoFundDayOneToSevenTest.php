<?php

namespace Tests\Feature;

use App\Models\Backing;
use App\Models\Campaign;
use App\Models\CampaignTier;
use App\Models\Category;
use App\Models\NotificationRecord;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class CoFundDayOneToSevenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    public function test_auth_register_verify_login_logout_and_password_reset(): void
    {
        $register = $this->postJson('/api/v1/register', [
            'name' => 'Dafi Test',
            'email' => 'dafi-test@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])->assertCreated()->assertJsonPath('success', true);

        $user = User::where('email', 'dafi-test@example.com')->firstOrFail();
        $this->assertDatabaseHas('users', ['id' => $user->id, 'role' => 'backer']);
        $verificationToken = $user->createToken('verification-test')->plainTextToken;
        $this->withToken($verificationToken)->postJson('/api/v1/email/verification-notification')
            ->assertOk()->assertJsonPath('success', true);
        Notification::assertSentTo($user, VerifyEmail::class);

        $verifyUrl = URL::temporarySignedRoute(
            'verification.verify', now()->addMinutes(10),
            ['id' => $user->id, 'hash' => sha1($user->getEmailForVerification())],
        );
        $this->get($verifyUrl)->assertOk()->assertJsonPath('success', true);
        $this->app['auth']->forgetGuards();
        $this->withToken($verificationToken)->postJson('/api/v1/email/verification-notification')
            ->assertOk()->assertJsonPath('message', 'Email kamu sudah terverifikasi.');

        $this->postJson('/api/v1/forgot-password', ['email' => $user->email])->assertOk();
        Notification::assertSentTo($user, ResetPassword::class);

        $login = $this->postJson('/api/v1/login', [
            'email' => 'dafi-test@example.com',
            'password' => 'Password123!',
        ])->assertOk()->assertJsonPath('token_type', 'Bearer');

        $token = $login->json('token');
        $this->withToken($token)->postJson('/api/v1/logout')->assertOk()->assertJsonPath('success', true);

        $resetToken = \Illuminate\Support\Facades\Password::createToken($user);
        $this->postJson('/api/v1/reset-password', [
            'token' => $resetToken,
            'email' => $user->email,
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertOk();

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'NewPassword123!',
        ])->assertOk();
    }

    public function test_campaign_crud_tier_crud_and_admin_review_flow(): void
    {
        $creator = User::factory()->create(['role' => 'creator']);
        $admin = User::factory()->create(['role' => 'admin']);
        $category = Category::create(['name' => 'Sosial', 'slug' => 'sosial']);
        $payload = $this->campaignPayload($category);

        $created = $this->actingAs($creator, 'sanctum')
            ->postJson('/api/v1/campaigns', $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft');
        $campaignId = $created->json('data.id');

        $tier = $this->postJson("/api/v1/campaigns/{$campaignId}/tiers", [
            'name' => 'Early Bird', 'min_amount' => 50000, 'quota' => 2,
            'reward_description' => 'Hadiah digital',
        ])->assertCreated();
        $tierId = $tier->json('data.id');

        $this->patchJson("/api/v1/campaign-tiers/{$tierId}", ['name' => 'Early Bird Plus'])
            ->assertOk()->assertJsonPath('data.name', 'Early Bird Plus');
        $this->getJson("/api/v1/campaigns/{$campaignId}/tiers")->assertOk();
        $this->getJson("/api/v1/campaign-tiers/{$tierId}")->assertOk();
        $this->putJson("/api/v1/campaigns/{$campaignId}", ['title' => 'Campaign Diperbarui'])->assertOk();
        $this->postJson("/api/v1/campaigns/{$campaignId}/submit")->assertOk()
            ->assertJsonPath('data.status', 'review');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/campaigns/review')
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->postJson("/api/v1/admin/campaigns/{$campaignId}/approve")
            ->assertOk()->assertJsonPath('data.status', 'active');
        $this->getJson('/api/v1/campaigns')->assertOk();
        $this->getJson("/api/v1/campaigns/{$campaignId}")->assertOk();

        // A fresh draft tier can be deleted by its owner.
        $draft = $this->makeCampaign($creator);
        $draftTier = CampaignTier::create([
            'campaign_id' => $draft->id, 'name' => 'Unused', 'min_amount' => 10000,
            'quota' => 1, 'remaining_quota' => 1,
        ]);
        $this->actingAs($creator, 'sanctum')
            ->deleteJson("/api/v1/campaign-tiers/{$draftTier->id}")->assertOk();

        $deletableCampaign = $this->makeCampaign($creator);
        $this->deleteJson("/api/v1/campaigns/{$deletableCampaign->id}")->assertOk();
        $this->assertDatabaseMissing('campaigns', ['id' => $deletableCampaign->id]);

        $rejectedCampaign = $this->makeCampaign($creator);
        CampaignTier::create([
            'campaign_id' => $rejectedCampaign->id, 'name' => 'Review Tier',
            'min_amount' => 10000, 'quota' => 0, 'remaining_quota' => 0,
        ]);
        $this->postJson("/api/v1/campaigns/{$rejectedCampaign->id}/submit")->assertOk();
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/campaigns/{$rejectedCampaign->id}/reject", ['note' => 'Tambahkan detail tujuan dana.'])
            ->assertOk()->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.review_note', 'Tambahkan detail tujuan dana.');
    }

    public function test_backing_without_tier_and_tier_quota_confirmation_notifications(): void
    {
        $creator = User::factory()->create(['role' => 'creator']);
        $backer = User::factory()->create(['role' => 'backer']);
        $campaign = $this->makeCampaign($creator, ['status' => 'active']);

        $freeBacking = $this->actingAs($backer, 'sanctum')
            ->postJson("/api/v1/campaigns/{$campaign->id}/backings", ['amount' => 25000])
            ->assertCreated()->assertJsonPath('data.tier_id', null);
        $freeBackingId = $freeBacking->json('data.id');
        $this->postJson("/api/v1/backings/{$freeBackingId}/confirm")
            ->assertOk()->assertJsonPath('data.status', 'completed');

        $tier = CampaignTier::create([
            'campaign_id' => $campaign->id, 'name' => 'Limited', 'min_amount' => 10000,
            'quota' => 1, 'remaining_quota' => 1,
        ]);
        $tierBacking = $this->postJson("/api/v1/campaigns/{$campaign->id}/backings", [
            'tier_id' => $tier->id, 'amount' => 10000,
        ])->assertCreated();
        $this->assertDatabaseHas('campaign_tiers', ['id' => $tier->id, 'remaining_quota' => 0]);
        $this->postJson("/api/v1/campaigns/{$campaign->id}/backings", [
            'tier_id' => $tier->id, 'amount' => 10000,
        ])->assertStatus(409);

        $this->postJson('/api/v1/balance')->assertStatus(405);
        $this->getJson('/api/v1/balance')->assertOk()->assertJsonPath('success', true);
        $this->getJson('/api/v1/notifications')->assertOk();
        $notification = NotificationRecord::where('user_id', $backer->id)->firstOrFail();
        $this->patchJson("/api/v1/notifications/{$notification->id}/read")->assertOk();
    }

    public function test_expiry_command_disburses_success_and_refunds_failed_campaigns(): void
    {
        $creator = User::factory()->create(['role' => 'creator', 'balance' => 0]);
        $backer = User::factory()->create(['role' => 'backer', 'balance' => 0]);

        $successCampaign = $this->makeCampaign($creator, [
            'status' => 'active', 'target_amount' => 100000, 'collected_amount' => 100000,
            'deadline' => today()->subDay(),
        ]);
        $this->makeCompletedBacking($successCampaign, $backer, 100000);

        $failedCampaign = $this->makeCampaign($creator, [
            'status' => 'active', 'target_amount' => 200000, 'collected_amount' => 50000,
            'deadline' => today()->subDay(),
        ]);
        $failedBacking = $this->makeCompletedBacking($failedCampaign, $backer, 50000);

        $this->artisan('campaign:check-expired')->assertSuccessful();

        $this->assertDatabaseHas('campaigns', ['id' => $successCampaign->id, 'status' => 'success']);
        $this->assertDatabaseHas('campaigns', ['id' => $failedCampaign->id, 'status' => 'failed']);
        $this->assertDatabaseHas('transactions', ['backing_id' => $failedBacking->id, 'type' => 'refund', 'status' => 'success']);
        $this->assertDatabaseHas('backings', ['id' => $failedBacking->id, 'status' => 'refunded']);
        $this->assertSame('95000.00', $creator->fresh()->balance);
        $this->assertSame('50000.00', $backer->fresh()->balance);
        $this->assertDatabaseHas('transactions', ['type' => 'platform_fee', 'amount' => '5000.00']);
        $this->assertDatabaseHas('notifications', ['type' => 'campaign_success']);
        $this->assertDatabaseHas('notifications', ['type' => 'campaign_refunded']);
    }

    public function test_deadline_notifications_run_and_are_deduplicated(): void
    {
        $creator = User::factory()->create(['role' => 'creator']);
        $backer = User::factory()->create(['role' => 'backer']);
        $campaign = $this->makeCampaign($creator, ['status' => 'active', 'deadline' => today()->addDay()]);
        $this->makeCompletedBacking($campaign, $backer, 10000);

        $this->artisan('campaign:notify-deadline')->assertSuccessful();
        $this->assertDatabaseHas('notifications', [
            'user_id' => $backer->id,
            'type' => 'deadline_approaching',
        ]);
        $count = NotificationRecord::where('user_id', $backer->id)->where('type', 'deadline_approaching')->count();
        $this->artisan('campaign:notify-deadline')->assertSuccessful();
        $this->assertSame($count, NotificationRecord::where('user_id', $backer->id)
            ->where('type', 'deadline_approaching')->count());
        $this->assertTrue(app(\Illuminate\Console\Scheduling\Schedule::class)->events() !== []);
    }

    public function test_day_six_dashboards_and_admin_endpoints(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $creator = User::factory()->create(['role' => 'creator']);
        $backer = User::factory()->create(['role' => 'backer']);
        $campaign = $this->makeCampaign($creator, ['status' => 'active']);
        $this->makeCompletedBacking($campaign, $backer, 50000);

        $this->actingAs($creator, 'sanctum')->getJson('/api/v1/creator/dashboard')
            ->assertOk()->assertJsonPath('data.total_backers', 1)
            ->assertJsonStructure(['data' => ['daily_funding', 'campaigns' => [0 => ['progress_percentage']]]]);
        $this->actingAs($backer, 'sanctum')->getJson('/api/v1/backer/dashboard')
            ->assertOk()->assertJsonPath('data.total_backed', 50000)
            ->assertJsonStructure(['data' => [
                'backings' => ['data' => [0 => ['campaign']]],
                'recent_backings',
            ]]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/campaigns?status=active')->assertOk();
        $this->getJson("/api/v1/admin/campaigns/{$campaign->id}")->assertOk();
        $this->getJson('/api/v1/admin/users?role=backer')->assertOk();
        $this->getJson("/api/v1/admin/users/{$backer->id}/transactions")->assertOk();
        $this->getJson('/api/v1/admin/overview')->assertOk()
            ->assertJsonStructure(['data' => ['campaigns_by_status', 'total_collected', 'total_platform_fee', 'new_campaigns_by_month']]);
        $this->patchJson("/api/v1/admin/users/{$backer->id}/status", ['status' => 'suspended'])->assertOk();
        $this->assertDatabaseHas('users', ['id' => $backer->id]);
        $this->assertNotNull($backer->fresh()->suspended_at);
        $this->postJson('/api/v1/login', ['email' => $backer->email, 'password' => 'password'])
            ->assertForbidden();
        $this->patchJson("/api/v1/admin/users/{$backer->id}/status", ['status' => 'active'])->assertOk();
        $this->assertNull($backer->fresh()->suspended_at);

        $forceFailCampaign = $this->makeCampaign($creator, [
            'status' => 'active', 'target_amount' => 200000, 'collected_amount' => 50000,
        ]);
        $forceBacking = $this->makeCompletedBacking($forceFailCampaign, $backer, 50000);
        $this->postJson("/api/v1/admin/campaigns/{$forceFailCampaign->id}/force-fail")
            ->assertOk()->assertJsonPath('data.status', 'failed');
        $this->assertDatabaseHas('backings', ['id' => $forceBacking->id, 'status' => 'refunded']);
    }

    private function campaignPayload(Category $category): array
    {
        return [
            'category_id' => $category->id,
            'title' => 'Campaign Uji Fitur',
            'description' => 'Deskripsi campaign uji.',
            'target_amount' => 100000,
            'deadline' => today()->addDays(8)->toDateString(),
            'video_url' => 'https://www.youtube.com/watch?v=test',
            'photos' => ['https://example.com/campaign.jpg'],
        ];
    }

    private function makeCampaign(User $creator, array $attributes = []): Campaign
    {
        $category = Category::first() ?? Category::create(['name' => 'Umum', 'slug' => 'umum']);
        $campaign = Campaign::create(array_merge([
            'user_id' => $creator->id,
            'category_id' => $category->id,
            'title' => 'Campaign Test '.uniqid(),
            'slug' => 'campaign-test-'.uniqid(),
            'description' => 'Deskripsi test',
            'target_amount' => 100000,
            'collected_amount' => 0,
            'deadline' => today()->addDays(10),
            'status' => 'draft',
        ], $attributes));
        $campaign->images()->create(['path' => 'https://example.com/photo.jpg']);

        return $campaign;
    }

    private function makeCompletedBacking(Campaign $campaign, User $backer, int $amount): Backing
    {
        $backing = Backing::create([
            'user_id' => $backer->id,
            'campaign_id' => $campaign->id,
            'tier_id' => null,
            'amount' => $amount,
            'status' => 'completed',
        ]);
        Transaction::create([
            'user_id' => $backer->id,
            'backing_id' => $backing->id,
            'type' => 'payment',
            'amount' => $amount,
            'status' => 'success',
            'reference' => 'TEST-PAYMENT-'.$backing->id,
        ]);

        return $backing;
    }
}
