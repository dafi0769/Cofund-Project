<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Backing;
use App\Models\Campaign;
use App\Models\CampaignTier;
use App\Models\NotificationRecord;
use App\Notifications\CoFundEventEmail;
use App\Services\EscrowService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BackingController extends Controller
{
    public function store(Request $request, Campaign $campaign)
    {
        $validated = $request->validate([
            'tier_id' => ['nullable', 'integer'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:10000', 'max:9999999999999.99'],
        ]);

        $result = DB::transaction(function () use ($request, $campaign, $validated) {
            $lockedCampaign = Campaign::query()
                ->whereKey($campaign->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($lockedCampaign->status === 'active', 422, 'Backing hanya dapat diberikan ke campaign aktif.');

            if ($lockedCampaign->deadline && $lockedCampaign->deadline->isBefore(today())) {
                abort(422, 'Batas waktu campaign sudah lewat.');
            }

            abort_unless(
                $lockedCampaign->user_id !== $request->user()->id,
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

                if ($tier->quota > 0) {
                    $tier->decrement('remaining_quota');
                }
            }

            $backing = Backing::create([
                'user_id' => $request->user()->id,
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

            return [
                'backing' => $backing->load(['user:id,name', 'tier:id,name,min_amount']),
            ];
        });

        return response()->json([
            'success' => true,
            'message' => 'Backing dibuat dan menunggu konfirmasi mock payment.',
            'data' => $result['backing'],
        ], 201);
    }

    public function confirm(Request $request, Backing $backing, EscrowService $escrowService)
    {
        abort_unless($backing->user_id === $request->user()->id, 403, 'Anda tidak berhak mengonfirmasi backing ini.');

        $result = DB::transaction(function () use ($backing, $escrowService) {
            $lockedBacking = Backing::query()->whereKey($backing->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedBacking->status === 'pending', 409, 'Backing ini tidak lagi menunggu pembayaran.');

            $campaign = Campaign::query()->whereKey($lockedBacking->campaign_id)->lockForUpdate()->firstOrFail();
            abort_unless($campaign->status === 'active', 422, 'Campaign tidak lagi aktif.');
            abort_if($campaign->deadline && $campaign->deadline->lt(today()), 422, 'Batas waktu campaign sudah lewat.');

            $lockedBacking->update(['status' => 'completed']);
            $paymentTransaction = $escrowService->confirmPayment($lockedBacking);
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

        return response()->json([
            'success' => true,
            'message' => 'Mock payment berhasil; dana backing tercatat di escrow.',
            'data' => $result['backing'],
            'transaction' => $result['transaction'],
        ]);
    }

    private function toMinorUnits(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $fraction = str_pad(substr($fraction, 0, 2), 2, '0');

        return ((int) $whole * 100) + (int) $fraction;
    }
}
