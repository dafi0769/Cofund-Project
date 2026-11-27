<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\NotificationRecord;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CampaignUpdateController extends Controller
{
    public function store(Request $request, Campaign $campaign)
    {
        abort_unless($campaign->user_id === $request->user()->id, 403, 'Hanya pemilik campaign yang dapat membuat update.');
        abort_unless($campaign->status === 'active', 409, 'Update hanya dapat diposting saat campaign aktif.');

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'content' => ['required', 'string'],
        ]);

        $update = DB::transaction(function () use ($campaign, $validated) {
            $update = $campaign->updates()->create($validated);
            $backerIds = $campaign->backings()
                ->where('status', 'completed')
                ->distinct()
                ->pluck('user_id');

            foreach ($backerIds as $userId) {
                NotificationRecord::create([
                    'user_id' => $userId,
                    'type' => 'campaign_update',
                    'title' => 'Update campaign baru',
                    'body' => $campaign->title.': '.$update->title,
                    'data' => [
                        'campaign_id' => $campaign->id,
                        'campaign_update_id' => $update->id,
                    ],
                ]);
            }

            return $update;
        });

        return response()->json([
            'success' => true,
            'message' => 'Update campaign berhasil diposting.',
            'data' => $update,
        ], 201);
    }
}
