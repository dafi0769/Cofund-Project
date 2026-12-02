<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCampaignRequest;
use App\Models\Campaign;
use App\Services\CampaignService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class CampaignController extends Controller
{
    public function index(Request $request, CampaignService $campaigns)
    {
        $result = $campaigns->index(Auth::guard('sanctum')->user(), $request->only(['category_id', 'status', 'sort']));

        return response()->json([
            'success' => true,
            'message' => 'Daftar campaign berhasil diambil.',
            'data' => $result,
        ]);
    }

    public function show(Campaign $campaign, CampaignService $campaigns)
    {
        return response()->json([
            'success' => true,
            'message' => 'Detail campaign berhasil diambil.',
            'data' => $campaigns->show($campaign, Auth::guard('sanctum')->user()),
        ]);
    }

    public function store(StoreCampaignRequest $request, CampaignService $campaigns)
    {
        return response()->json([
            'success' => true,
            'message' => 'Campaign berhasil dibuat.',
            'data' => $campaigns->create($request->user(), $request->validated()),
        ], 201);
    }

    public function update(Request $request, Campaign $campaign, CampaignService $campaigns)
    {
        $validated = $request->validate([
            'category_id' => ['sometimes', 'required', 'integer', 'exists:categories,id'],
            'title' => ['sometimes', 'required', 'string', 'max:100'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255', Rule::unique('campaigns', 'slug')->ignore($campaign->id)],
            'description' => ['sometimes', 'required', 'string'],
            'target_amount' => ['sometimes', 'required', 'numeric', 'min:100000', 'max:9999999999999.99'],
            'deadline' => ['sometimes', 'required', 'date', 'after_or_equal:'.today()->toDateString()],
            'video_url' => ['sometimes', 'nullable', 'url', 'max:255', 'regex:/^https?:\/\/(www\.)?(youtube\.com|youtu\.be|vimeo\.com)\//i'],
            'photos' => ['sometimes', 'array', 'min:1', 'max:5'],
            'photos.*' => ['required_with:photos', function ($attribute, $value, $fail) {
                $this->validatePhoto($attribute, $value, $fail);
            }],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Campaign berhasil diperbarui.',
            'data' => $campaigns->update($request->user(), $campaign, $validated),
        ]);
    }

    public function destroy(Request $request, Campaign $campaign, CampaignService $campaigns)
    {
        $campaigns->deleteDraft($request->user(), $campaign);

        return response()->json([
            'success' => true,
            'message' => 'Campaign draft berhasil dihapus.',
            'data' => null,
        ]);
    }

    public function submit(Request $request, Campaign $campaign, CampaignService $campaigns)
    {
        return response()->json([
            'success' => true,
            'message' => 'Campaign dikirim untuk review.',
            'data' => $campaigns->submitForReview($request->user(), $campaign),
        ]);
    }

    public function approve(Campaign $campaign, CampaignService $campaigns)
    {
        return response()->json([
            'success' => true,
            'message' => 'Campaign disetujui dan aktif.',
            'data' => $campaigns->approve($campaign),
        ]);
    }

    public function reject(Request $request, Campaign $campaign, CampaignService $campaigns)
    {
        $validated = $request->validate(['note' => ['required', 'string', 'max:2000']]);
        $result = $campaigns->reject($campaign, $validated['note']);

        return response()->json([
            'success' => true,
            'message' => $result['already_rejected']
                ? 'Campaign ini sudah ditolak sebelumnya.'
                : 'Campaign ditolak dan dikembalikan ke draft.',
            'data' => $result['campaign'],
        ]);
    }

    private function validatePhoto(string $attribute, mixed $value, callable $fail): void
    {
        if ($value instanceof UploadedFile) {
            if (! $value->isValid() || ! str_starts_with((string) $value->getMimeType(), 'image/')) {
                $fail('Setiap foto harus berupa file gambar yang valid.');
            } elseif ($value->getSize() > 5 * 1024 * 1024) {
                $fail('Ukuran setiap foto maksimal 5 MB.');
            }

            return;
        }

        if (! is_string($value) || ! filter_var($value, FILTER_VALIDATE_URL)) {
            $fail('Setiap foto harus berupa upload gambar atau URL gambar yang valid.');
        } elseif (strlen($value) > 2048) {
            $fail('URL foto maksimal 2048 karakter. Gunakan URL langsung ke gambar, bukan URL halaman pencarian.');
        }
    }
}
