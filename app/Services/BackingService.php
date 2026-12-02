<?php

namespace App\Services;

use App\Models\Backing;
use App\Models\Campaign;
use App\Models\CampaignTier;
use App\Models\NotificationRecord;
use App\Models\User;
use App\Notifications\CoFundEventEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BackingService
{
    public function create(User $backer, Campaign $campaign, array $validated): Backing
    {
        return DB::transaction(function () use ($backer, $campaign, $validated): Backing {
            $lockedCampaign = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedCampaign->status === 'active', 422, 'Backing hanya dapat diberikan ke campaign aktif.');
            abort_if($lockedCampaign->deadline && $lockedCampaign->deadline->isBefore(today()), 422, 'Batas waktu campaign sudah lewat.');
            abort_unless(
                $lockedCampaign->user_id !== $backer->id,
                403,
                'Pemilik campaign tidak dapat memberikan backing untuk campaign sendiri.',
            );

            $tier = null;
            if (! empty($validated['tier_id'])) {
                $tier = CampaignTier::query()
                    ->whereKey($validated['tier_id'])
                    ->where('campaign_id', $lockedCampaign->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($this->toMinorUnits((string) $validated['amount']) < $this->toMinorUnits((string) $tier->min_amount)) {
                    throw ValidationException::withMessages([
                        'amount' => ['Nominal backing harus minimal sebesar nilai minimum tier.'],
                    ]);
                }

                if ($tier->quota > 0 && $tier->remaining_quota < 1) {
                    abort(409, 'Kuota tier sudah habis.');
                }
            }

            $backing = Backing::create([
                'user_id' => $backer->id,
                'campaign_id' => $lockedCampaign->id,
                'tier_id' => $tier?->id,
                'amount' => $validated['amount'],
                'status' => 'pending',
            ]);

            $backing->transactions()->create([
                'user_id' => $backing->user_id,
                'type' => 'payment',
                'amount' => $backing->amount,
                'status' => 'pending',
                'reference' => 'PAYMENT-BACKING-'.$backing->id,
            ]);

            return $backing->load(['user:id,name', 'tier:id,name,min_amount']);
        });
    }

    public function confirm(User $backer, Backing $backing, EscrowService $escrowService): array
    {
        abort_unless($backing->user_id === $backer->id, 403, 'Anda tidak berhak mengonfirmasi backing ini.');

        return DB::transaction(function () use ($backing, $escrowService): array {
            $lockedBacking = Backing::query()->whereKey($backing->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedBacking->status === 'pending', 409, 'Backing ini tidak lagi menunggu pembayaran.');

            $campaign = Campaign::query()->whereKey($lockedBacking->campaign_id)->lockForUpdate()->firstOrFail();
            abort_unless($campaign->status === 'active', 422, 'Campaign tidak lagi aktif.');
            abort_if($campaign->deadline && $campaign->deadline->lt(today()), 422, 'Batas waktu campaign sudah lewat.');

            $tier = null;
            if ($lockedBacking->tier_id) {
                $tier = CampaignTier::query()->whereKey($lockedBacking->tier_id)->lockForUpdate()->firstOrFail();
                if ($tier->quota > 0 && $tier->remaining_quota < 1) {
                    abort(409, 'Kuota tier sudah habis.');
                }
            }

            $lockedBacking->update(['status' => 'completed']);
            $paymentTransaction = $escrowService->confirmPayment($lockedBacking);
            if ($tier && $tier->quota > 0) {
                $tier->decrement('remaining_quota');
            }
            $campaign->increment('collected_amount', $lockedBacking->amount);

            NotificationRecord::create([
                'user_id' => $lockedBacking->user_id,
                'type' => 'backing_confirmed',
                'title' => 'Backing berhasil dikonfirmasi',
                'body' => 'Pembayaran mock berhasil dan dana masuk escrow untuk campaign '.$campaign->title.'.',
                'data' => ['campaign_id' => $campaign->id, 'backing_id' => $lockedBacking->id],
            ]);
            $lockedBacking->user->notify(new CoFundEventEmail(
                'Backing berhasil dikonfirmasi',
                ['Pembayaran mock berhasil.', 'Dana backing tercatat di escrow untuk campaign '.$campaign->title.'.'],
            ));

            NotificationRecord::create([
                'user_id' => $campaign->user_id,
                'type' => 'new_backing',
                'title' => 'Backing baru masuk',
                'body' => 'Backing sebesar Rp'.$lockedBacking->amount.' telah dikonfirmasi untuk campaign '.$campaign->title.'.',
                'data' => ['campaign_id' => $campaign->id, 'backing_id' => $lockedBacking->id],
            ]);

            return [
                'backing' => $lockedBacking->fresh(['user:id,name', 'tier:id,name,min_amount', 'campaign:id,title,collected_amount']),
                'transaction' => $paymentTransaction,
            ];
        });
    }

    private function toMinorUnits(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $fraction = str_pad(substr($fraction, 0, 2), 2, '0');

        return ((int) $whole * 100) + (int) $fraction;
    }
}
