<?php

namespace App\Observers;

use App\Models\Campaign;
use App\Services\EscrowService;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

class CampaignObserver implements ShouldHandleEventsAfterCommit
{
    public function updated(Campaign $campaign): void
    {
        if (! $campaign->wasChanged('status')) {
            return;
        }

        $escrow = app(EscrowService::class);

        if ($campaign->status === 'success') {
            $escrow->disburseCampaign($campaign);
        } elseif ($campaign->status === 'failed') {
            $escrow->refundCampaign($campaign);
        }
    }
}
