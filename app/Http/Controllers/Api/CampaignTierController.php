<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\CampaignTier;
use App\Models\Backing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CampaignTierController extends Controller
{
    public function index(Request $request, Campaign $campaign)
    {
        $this->ensureCampaignIsVisible($request, $campaign);

        return response()->json([
            'success' => true,
            'message' => 'Daftar tier berhasil diambil.',
            'data' => $campaign->tiers()->orderBy('min_amount')->get(),
        ]);
    }

    public function show(Request $request, CampaignTier $campaignTier)
    {
        $this->ensureCampaignIsVisible($request, $campaignTier->campaign);

        return response()->json(['success' => true, 'message' => 'Detail tier berhasil diambil.', 'data' => $campaignTier]);
    }

    public function store(Request $request, Campaign $campaign)
    {
        $this->ensureCanManageCampaign($request, $campaign);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'min_amount' => ['required', 'numeric', 'decimal:0,2', 'min:1', 'max:9999999999999.99'],
            'quota' => ['required', 'integer', 'min:0'],
            'reward_description' => ['nullable', 'string'],
        ]);

        $validated['campaign_id'] = $campaign->id;
        $validated['remaining_quota'] = $validated['quota'];

        $tier = CampaignTier::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Tier berhasil dibuat.',
            'data' => $tier,
        ], 201);
    }

    public function update(Request $request, CampaignTier $campaignTier)
    {
        $this->ensureCanManageCampaign($request, $campaignTier->campaign);
        abort_if(Backing::query()->where('tier_id', $campaignTier->id)->exists(), 409,
            'Tier yang sudah dipakai dalam backing tidak dapat diubah.');

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'min_amount' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'min:1', 'max:9999999999999.99'],
            'quota' => ['sometimes', 'required', 'integer', 'min:0'],
            'reward_description' => ['sometimes', 'nullable', 'string'],
        ]);
        abort_if($validated === [], 422, 'Isi setidaknya satu field tier untuk diubah.');

        if (array_key_exists('quota', $validated)) {
            $validated['remaining_quota'] = $validated['quota'];
        }

        $campaignTier->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Tier berhasil diperbarui.',
            'data' => $campaignTier->fresh(),
        ]);
    }

    public function destroy(Request $request, CampaignTier $campaignTier)
    {
        $this->ensureCanManageCampaign($request, $campaignTier->campaign);
        abort_if(Backing::query()->where('tier_id', $campaignTier->id)->exists(), 409,
            'Tier yang sudah dipakai dalam backing tidak dapat dihapus.');

        $campaignTier->delete();

        return response()->json([
            'success' => true,
            'message' => 'Tier berhasil dihapus.',
            'data' => null,
        ]);
    }

    private function ensureCampaignIsVisible(Request $request, Campaign $campaign): void
    {
        $viewer = Auth::guard('sanctum')->user();

        abort_unless(
            $campaign->status === 'active'
                || ($viewer && ($viewer->hasRole('admin') || $viewer->id === $campaign->user_id)),
            404,
        );
    }

    private function ensureCanManageCampaign(Request $request, Campaign $campaign): void
    {
        abort_unless(
            $request->user()->id === $campaign->user_id,
            403,
            'Hanya pemilik campaign yang dapat mengelola tier.',
        );
        abort_unless($campaign->status === 'draft', 409, 'Tier hanya dapat ditambahkan saat campaign berstatus draft.');
    }
}
