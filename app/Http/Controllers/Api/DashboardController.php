<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Backing;
use App\Models\Campaign;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function creator(Request $request)
    {
        $userId = $request->user()->id;

        $campaigns = Campaign::query()
            ->where('user_id', $userId)
            ->with('category:id,name')
            ->withCount([
                'backings as completed_backings_count' => fn ($query) =>
                    $query->where('status', 'completed'),
            ])
            ->latest('created_at')
            ->get();

        foreach ($campaigns as $campaign) {
            $target = (float) $campaign->target_amount;
            $campaign->setAttribute(
                'progress_percentage',
                $target > 0 ? round(((float) $campaign->collected_amount / $target) * 100, 2) : 0,
            );
        }

        $totalCollected = (float) $campaigns->sum(fn ($campaign) => (float) $campaign->collected_amount);
        $totalTarget = (float) $campaigns->sum(fn ($campaign) => (float) $campaign->target_amount);

        $totalBackers = DB::table('backings')
            ->join('campaigns', 'campaigns.id', '=', 'backings.campaign_id')
            ->where('campaigns.user_id', $userId)
            ->whereIn('backings.status', ['completed', 'refunded'])
            ->distinct()
            ->count('backings.user_id');

        $dailyRows = DB::table('transactions')
            ->join('backings', 'backings.id', '=', 'transactions.backing_id')
            ->join('campaigns', 'campaigns.id', '=', 'backings.campaign_id')
            ->where('campaigns.user_id', $userId)
            ->where('transactions.type', 'payment')
            ->where('transactions.status', 'success')
            ->selectRaw('DATE(transactions.created_at) as date, SUM(transactions.amount) as daily_amount')
            ->groupByRaw('DATE(transactions.created_at)')
            ->orderBy('date')
            ->get();

        $cumulative = 0.0;
        $dailyFunding = $dailyRows->map(function ($row) use (&$cumulative): array {
            $dailyAmount = (float) $row->daily_amount;
            $cumulative += $dailyAmount;

            return [
                'date' => $row->date,
                'daily_amount' => number_format($dailyAmount, 2, '.', ''),
                'cumulative_amount' => number_format($cumulative, 2, '.', ''),
            ];
        });

        return response()->json([
            'success' => true,
            'message' => 'Dashboard creator berhasil diambil.',
            'data' => [
                'campaign_count' => $campaigns->count(),
                'active_campaign_count' => $campaigns
                    ->where('status', 'active')
                    ->count(),
                'total_backers' => $totalBackers,
                'total_collected' => number_format($totalCollected, 2, '.', ''),
                'target_amount' => number_format($totalTarget, 2, '.', ''),
                'progress_percentage' => $totalTarget > 0
                    ? round(($totalCollected / $totalTarget) * 100, 2)
                    : 0,
                'daily_funding' => $dailyFunding,
                'campaigns' => $campaigns,
            ],
        ]);
    }

    public function backer(Request $request)
    {
        $userId = $request->user()->id;

        $backings = Backing::query()
            ->where('user_id', $userId)
            ->with([
                'campaign:id,title,slug,status',
                'tier:id,name',
            ])
            ->latest('created_at');

        $totalBacked = (clone $backings)
            ->whereIn('status', ['completed', 'refunded'])
            ->sum('amount');

        $totalRefunded = (clone $backings)
            ->where('status', 'refunded')
            ->sum('amount');

        return response()->json([
            'success' => true,
            'message' => 'Dashboard backer berhasil diambil.',
            'data' => [
                'completed_backing_count' => (clone $backings)
                    ->where('status', 'completed')
                    ->count(),
                'total_backed' => $totalBacked,
                'total_refunded' => $totalRefunded,
                'backings' => (clone $backings)->paginate(20),
                'recent_backings' => $backings->limit(10)->get(),
            ],
        ]);
    }
}
