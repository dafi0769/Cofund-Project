<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\Backing;
use App\Services\CampaignNotificationService;
use App\Services\EscrowService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RefundBackersJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $campaignId) {}

    public function handle(EscrowService $escrow, CampaignNotificationService $notifications): void
    {
        $campaign = Campaign::query()->findOrFail($this->campaignId);

        if ($campaign->status === 'failed') {
            $escrow->refundCampaign($campaign);

            Backing::query()
                ->where('campaign_id', $campaign->id)
                ->where('status', 'refunded')
                ->with('user')
                ->get()
                ->groupBy('user_id')
                ->each(function ($backings) use ($campaign, $notifications): void {
                    $user = $backings->first()->user;
                    if (! $user) {
                        return;
                    }

                    $amount = (float) $backings->sum('amount');
                    $formattedAmount = number_format($amount, 2, ',', '.');
                    $notifications->sendOnce(
                        $user,
                        'campaign_refunded',
                        'campaign-refund-'.$campaign->id.'-'.$user->id,
                        'Refund campaign berhasil',
                        'Campaign '.$campaign->title.' gagal mencapai target. Refund Rp'.$formattedAmount.' telah dikembalikan ke saldo kamu.',
                        ['campaign_id' => $campaign->id, 'refund_amount' => $amount],
                    );
                });
        }
    }
}
