<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Services\CampaignNotificationService;
use App\Services\EscrowService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DisburseCampaignJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $campaignId) {}

    public function handle(EscrowService $escrow, CampaignNotificationService $notifications): void
    {
        $campaign = Campaign::query()->findOrFail($this->campaignId);

        if ($campaign->status === 'success') {
            $escrow->disburseCampaign($campaign);
            $notifications->sendOnce(
                $campaign->user,
                'campaign_success',
                'campaign-success-'.$campaign->id,
                'Campaign berhasil - dana dicairkan',
                'Campaign '.$campaign->title.' berhasil. Dana telah dicairkan ke saldo creator setelah potongan fee platform 5%.',
                ['campaign_id' => $campaign->id],
            );
        }
    }
}
