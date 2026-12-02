<?php

namespace App\Services;

use App\Models\Backing;
use App\Models\Campaign;
use App\Models\CampaignTier;
use App\Models\Transaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EscrowService
{
    /** Record the mock gateway's successful payment in the escrow ledger. */
    public function confirmPayment(Backing $backing): Transaction
    {
        $transaction = Transaction::query()
            ->where('backing_id', $backing->id)
            ->where('type', 'payment')
            ->lockForUpdate()
            ->first();

        if (! $transaction) {
            // Supports backings created before this ledger was installed.
            $transaction = Transaction::create([
                'user_id' => $backing->user_id,
                'backing_id' => $backing->id,
                'type' => 'payment',
                'amount' => $backing->amount,
                'status' => 'pending',
                'reference' => 'PAYMENT-BACKING-'.$backing->id,
            ]);
        }

        abort_unless($transaction->status === 'pending', 409, 'Transaksi payment ini sudah diproses.');
        $transaction->status = 'success';
        $transaction->created_at = now();
        $transaction->save();

        return $transaction->fresh();
    }

    /** Release escrow to the campaign owner after the campaign is marked success. */
    public function disburseCampaign(Campaign $campaign): array
    {
        return DB::transaction(function () use ($campaign): array {
            $lockedCampaign = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedCampaign->status === 'success', 422, 'Pencairan hanya dapat dilakukan untuk campaign berstatus success.');

            $backings = Backing::query()
                ->where('campaign_id', $lockedCampaign->id)
                ->where('status', 'completed')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($backings->isEmpty()) {
                return ['already_processed' => false, 'gross_amount' => '0.00', 'platform_fee' => '0.00', 'disbursed_amount' => '0.00'];
            }

            $existing = Transaction::query()
                ->whereIn('backing_id', $backings->pluck('id'))
                ->where('type', 'disbursement')
                ->where('status', 'success')
                ->exists();

            if ($existing) {
                return ['already_processed' => true];
            }

            $amounts = $backings->map(fn (Backing $backing): int => $this->toMinorUnits((string) $backing->amount));
            $grossMinor = $amounts->sum();
            $feeMinor = intdiv(($grossMinor * 5) + 50, 100); // 5%, rounded to the nearest cent.
            $fees = $this->allocateFee($amounts, $feeMinor);

            foreach ($backings as $index => $backing) {
                $fee = $fees[$index];
                $net = $amounts[$index] - $fee;

                if ($net > 0) {
                    $this->createSettlementTransaction($lockedCampaign, $backing, 'disbursement', $net);
                }
                if ($fee > 0) {
                    $this->createSettlementTransaction($lockedCampaign, $backing, 'platform_fee', $fee);
                }
            }

            $creator = $lockedCampaign->user()->lockForUpdate()->firstOrFail();
            $creator->increment('balance', $this->fromMinorUnits($grossMinor - $feeMinor));

            return [
                'already_processed' => false,
                'gross_amount' => $this->fromMinorUnits($grossMinor),
                'platform_fee' => $this->fromMinorUnits($feeMinor),
                'disbursed_amount' => $this->fromMinorUnits($grossMinor - $feeMinor),
            ];
        });
    }

    /** Return completed backing funds to their backers after campaign failure. */
    public function refundCampaign(Campaign $campaign): array
    {
        return DB::transaction(function () use ($campaign): array {
            $lockedCampaign = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedCampaign->status === 'failed', 422, 'Refund hanya dapat dilakukan untuk campaign berstatus failed.');

            $backings = Backing::query()
                ->where('campaign_id', $lockedCampaign->id)
                ->where('status', 'completed')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $refundedMinor = 0;
            $refundedCount = 0;
            foreach ($backings as $backing) {
                $existing = Transaction::query()
                    ->where('backing_id', $backing->id)
                    ->where('type', 'refund')
                    ->where('status', 'success')
                    ->exists();
                if ($existing) {
                    continue;
                }

                $amountMinor = $this->toMinorUnits((string) $backing->amount);
                $backing->user()->lockForUpdate()->firstOrFail()->increment('balance', $this->fromMinorUnits($amountMinor));
                $backing->update(['status' => 'refunded']);
                if ($backing->tier_id) {
                    $tier = CampaignTier::query()->whereKey($backing->tier_id)->lockForUpdate()->first();
                    if ($tier && $tier->quota > 0) {
                        $tier->increment('remaining_quota');
                    }
                }
                Transaction::create([
                    'user_id' => $backing->user_id,
                    'backing_id' => $backing->id,
                    'type' => 'refund',
                    'amount' => $backing->amount,
                    'status' => 'success',
                    'reference' => 'REFUND-BACKING-'.$backing->id,
                ]);
                $refundedMinor += $amountMinor;
                $refundedCount++;
            }

            return [
                'refunded_count' => $refundedCount,
                'refunded_amount' => $this->fromMinorUnits($refundedMinor),
            ];
        });
    }

    private function createSettlementTransaction(Campaign $campaign, Backing $backing, string $type, int $amountMinor): void
    {
        Transaction::create([
            'user_id' => $campaign->user_id,
            'backing_id' => $backing->id,
            'type' => $type,
            'amount' => $this->fromMinorUnits($amountMinor),
            'status' => 'success',
            'reference' => strtoupper($type).'-BACKING-'.$backing->id,
        ]);
    }

    /** @param Collection<int, int> $amounts @return array<int, int> */
    private function allocateFee(Collection $amounts, int $targetFee): array
    {
        $fees = $amounts->map(fn (int $amount): int => intdiv(($amount * 5) + 50, 100))->values()->all();
        $difference = array_sum($fees) - $targetFee;

        if ($difference > 0) {
            arsort($fees);
            foreach ($fees as $index => $fee) {
                $reduction = min($fee, $difference);
                $fees[$index] -= $reduction;
                $difference -= $reduction;
                if ($difference === 0) {
                    break;
                }
            }
        } elseif ($difference < 0) {
            $needed = abs($difference);
            $indices = array_keys($fees);
            usort($indices, fn (int $left, int $right): int =>
                ($amounts[$right] - $fees[$right]) <=> ($amounts[$left] - $fees[$left]));

            foreach ($indices as $index) {
                $available = $amounts[$index] - $fees[$index];
                $addition = min($available, $needed);
                $fees[$index] += $addition;
                $needed -= $addition;
                if ($needed === 0) {
                    break;
                }
            }
        }

        ksort($fees);

        return array_values($fees);
    }

    private function toMinorUnits(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }

    private function fromMinorUnits(int $amount): string
    {
        return intdiv($amount, 100).'.'.str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
    }
}
