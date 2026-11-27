<?php

namespace App\Console\Commands;

use App\Jobs\DisburseCampaignJob;
use App\Jobs\RefundBackersJob;
use App\Models\Campaign;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CheckExpiredCampaigns extends Command
{
    protected $signature = 'campaign:check-expired';

    protected $description = 'Tandai campaign kedaluwarsa sebagai success atau failed.';

    public function handle(): int
    {
        $processed = 0;

        Campaign::query()
            ->where('status', 'active')
            ->whereDate('deadline', '<', today())
            ->orderBy('id')
            ->chunkById(100, function ($campaigns) use (&$processed): void {
                foreach ($campaigns as $candidate) {
                    $result = DB::transaction(function () use ($candidate): ?array {
                        $campaign = Campaign::query()
                            ->whereKey($candidate->id)
                            ->lockForUpdate()
                            ->first();

                        if (
                            ! $campaign ||
                            $campaign->status !== 'active' ||
                            ! $campaign->deadline ||
                            ! $campaign->deadline->lt(today())
                        ) {
                            return null;
                        }

                        $status = (float) $campaign->collected_amount >= (float) $campaign->target_amount
                            ? 'success'
                            : 'failed';

                        $campaign->update(['status' => $status]);

                        return [
                            'id' => $campaign->id,
                            'status' => $status,
                        ];
                    });

                    if (! $result) {
                        continue;
                    }

                    if ($result['status'] === 'success') {
                        DisburseCampaignJob::dispatch($result['id']);
                    } else {
                        RefundBackersJob::dispatch($result['id']);
                    }

                    $processed++;
                    $this->info(
                        "Campaign #{$result['id']} menjadi {$result['status']}; job sudah dikirim ke queue."
                    );
                }
            });

        $this->info("Selesai. Campaign diproses: {$processed}.");

        return self::SUCCESS;
    }
}