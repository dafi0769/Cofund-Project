<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\NotificationRecord;
use App\Notifications\CoFundEventEmail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Http\UploadedFile;

class CampaignController extends Controller
{
    public function index(Request $request)
    {
        $viewer = Auth::guard('sanctum')->user();

        $campaigns = Campaign::query()
            ->with(['category:id,name,slug', 'user:id,name', 'images'])
            ->withCount(['backings as backers_count' => fn ($query) => $query->where('status', 'completed')])
            ->where(function ($query) use ($viewer) {
                $query->where('status', 'active');

                if ($viewer) {
                    if ($viewer->hasRole('admin')) {
                        $query->orWhereIn('status', ['draft', 'review', 'success', 'failed']);
                    } else {
                        $query->orWhere('user_id', $viewer->id);
                    }
                }
            })
            ->when($request->filled('category_id'), fn ($query) =>
                $query->where('category_id', $request->integer('category_id')))
            ->when($request->filled('status'), fn ($query) =>
                $query->where('status', $request->input('status')))
            ->when($request->input('sort') === 'popular', fn ($query) => $query->orderByDesc('backings_count'), fn ($query) => $query->latest())
            ->paginate(15);

        return response()->json(['success' => true, 'data' => $campaigns]);
    }

    public function show(Campaign $campaign)
    {
        $viewer = Auth::guard('sanctum')->user();
        abort_unless(
            $campaign->status === 'active'
                || ($viewer && ($viewer->hasRole('admin') || $viewer->id === $campaign->user_id)),
            404,
        );

        $campaign->load([
            'category:id,name,slug',
            'user:id,name',
            'images',
            'tiers' => fn ($query) => $query->orderBy('min_amount'),
            'updates' => fn ($query) => $query->latest('created_at')->latest('id'),
        ]);

        $backers = $campaign->backings()
            ->where('status', 'completed')
            ->with(['user:id,name', 'tier:id,name'])
            ->latest('created_at')
            ->get()
            ->map(fn ($backing) => [
                'user' => $backing->user,
                'tier' => $backing->tier,
                'amount' => $backing->amount,
                'created_at' => $backing->created_at,
            ])
            ->values();

        $campaign->setAttribute('backers', $backers);
        $targetAmount = (float) $campaign->target_amount;
        $campaign->setAttribute(
            'progress_percentage',
            $targetAmount > 0 ? round(((float) $campaign->collected_amount / $targetAmount) * 100, 2) : 0,
        );
        $campaign->setAttribute(
            'remaining_days',
            $campaign->deadline ? max(0, (int) today()->diffInDays($campaign->deadline, false)) : null,
        );

        return response()->json(['success' => true, 'data' => $campaign]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'title' => ['required', 'string', 'max:100'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255', 'unique:campaigns,slug'],
            'description' => ['required', 'string'],
            'target_amount' => ['required', 'numeric', 'min:100000', 'max:9999999999999.99'],
            'deadline' => ['required', 'date', 'after_or_equal:'.today()->toDateString()],
            'video_url' => ['nullable', 'url', 'max:255', 'regex:/^https?:\/\/(www\.)?(youtube\.com|youtu\.be|vimeo\.com)\//i'],
            'photos' => ['required', 'array', 'min:1', 'max:5'],
            'photos.*' => ['required', function ($attribute, $value, $fail) {
                $this->validatePhoto($attribute, $value, $fail);
            }],
        ]);

        $photos = $validated['photos'];
        unset($validated['photos']);

        $validated['user_id'] = $request->user()->id;
        $validated['slug'] = $this->uniqueSlug($validated['slug'] ?? $validated['title']);
        $validated['status'] = 'draft';

        $campaign = Campaign::create($validated);
        foreach ($photos as $photo) {
            $campaign->images()->create(['path' => $this->storePhoto($photo)]);
        }
        $campaign->load(['category:id,name,slug', 'user:id,name', 'images']);

        return response()->json(['success' => true, 'message' => 'Campaign berhasil dibuat.', 'data' => $campaign], 201);
    }

    public function update(Request $request, Campaign $campaign)
    {
        abort_unless($request->user()->id === $campaign->user_id, 403, 'Hanya pemilik campaign yang dapat mengubahnya.');
        abort_unless($campaign->status === 'draft', 409, 'Campaign hanya dapat diedit saat berstatus draft.');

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

        if (array_key_exists('photos', $validated)) {
            $photos = $validated['photos'];
            unset($validated['photos']);
            foreach ($campaign->images as $image) {
                if (! str_starts_with($image->path, 'http://') && ! str_starts_with($image->path, 'https://')) {
                    Storage::disk('public')->delete($image->path);
                }
                $image->delete();
            }
            foreach ($photos as $photo) {
                $campaign->images()->create(['path' => $this->storePhoto($photo)]);
            }
        }

        if (isset($validated['title']) && $validated['title'] !== $campaign->title) {
            $validated['slug'] = $this->uniqueSlug($validated['slug'] ?? $validated['title'], $campaign->id);
        } elseif (isset($validated['slug'])) {
            $validated['slug'] = $this->uniqueSlug($validated['slug'], $campaign->id);
        }

        $campaign->update($validated);
        $campaign->load(['category:id,name,slug', 'user:id,name', 'images']);

        return response()->json(['success' => true, 'message' => 'Campaign berhasil diperbarui.', 'data' => $campaign]);
    }

    public function destroy(Request $request, Campaign $campaign)
    {
        abort_unless($campaign->user_id === $request->user()->id, 403, 'Hanya pemilik campaign yang dapat menghapusnya.');
        abort_unless($campaign->status === 'draft', 409, 'Campaign hanya dapat dihapus saat berstatus draft.');
        abort_if($campaign->backings()->exists(), 409, 'Campaign yang memiliki riwayat backing tidak dapat dihapus.');

        $images = $campaign->images()->get();

        DB::transaction(function () use ($campaign): void {
            $campaign->updates()->delete();
            $campaign->images()->delete();
            $campaign->tiers()->delete();
            $campaign->delete();
        });

        foreach ($images as $image) {
            if (! str_starts_with($image->path, 'http://') && ! str_starts_with($image->path, 'https://')) {
                Storage::disk('public')->delete($image->path);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Campaign draft berhasil dihapus.',
        ]);
    }

    public function submit(Request $request, Campaign $campaign)
    {
        abort_unless($campaign->user_id === $request->user()->id, 403, 'Anda tidak berhak mengirim campaign ini.');
        abort_unless($campaign->status === 'draft', 409, 'Hanya campaign draft yang dapat dikirim untuk review.');

        abort_if(! $campaign->deadline || $campaign->deadline->lt(today()->addDays(7)), 422, 'Deadline campaign harus minimal 7 hari dari tanggal submit.');
        abort_if($campaign->tiers()->count() < 1, 422, 'Campaign harus memiliki minimal satu tier.');
        abort_if($campaign->images()->count() < 1 || $campaign->images()->count() > 5, 422, 'Campaign harus memiliki 1 sampai 5 foto.');
        $campaign->update(['status' => 'review', 'review_note' => null]);

        return response()->json(['success' => true, 'message' => 'Campaign dikirim untuk review.', 'data' => $campaign->fresh()]);
    }

    public function approve(Campaign $campaign)
    {
        abort_unless($campaign->status === 'review', 409, 'Hanya campaign review yang dapat disetujui.');
        $campaign->update(['status' => 'active', 'review_note' => null]);
        $this->notifyCreator(
            $campaign,
            'campaign_approved',
            'Campaign disetujui',
            'Campaign '.$campaign->title.' telah disetujui dan sekarang aktif.',
        );

        return response()->json(['success' => true, 'message' => 'Campaign disetujui dan aktif.', 'data' => $campaign->fresh()]);
    }

    public function reject(Request $request, Campaign $campaign)
    {
        $validated = $request->validate(['note' => ['required', 'string', 'max:2000']]);

        // A repeated identical reject request is successful and does not notify twice.
        if ($campaign->status === 'draft' && $campaign->review_note === $validated['note']) {
            return response()->json([
                'success' => true,
                'message' => 'Campaign ini sudah ditolak sebelumnya.',
                'data' => $campaign,
            ]);
        }

        abort_unless($campaign->status === 'review', 409, 'Hanya campaign review yang dapat ditolak.');
        $campaign->update(['status' => 'draft', 'review_note' => $validated['note']]);
        $this->notifyCreator(
            $campaign,
            'campaign_rejected',
            'Campaign perlu diperbaiki',
            'Campaign '.$campaign->title.' dikembalikan ke draft. Catatan admin: '.$validated['note'],
        );

        return response()->json(['success' => true, 'message' => 'Campaign ditolak dan dikembalikan ke draft.', 'data' => $campaign->fresh()]);
    }

    private function uniqueSlug(string $title, ?int $ignoreId = null): string
    {
        $baseSlug = Str::slug($title) ?: 'campaign';
        $slug = $baseSlug;
        $suffix = 2;

        while (Campaign::where('slug', $slug)
            ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->exists()) {
            $slug = $baseSlug.'-'.$suffix++;
        }

        return $slug;
    }

    private function notifyCreator(Campaign $campaign, string $type, string $title, string $body): void
    {
        $creator = $campaign->user;
        NotificationRecord::create([
            'user_id' => $creator->id,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'data' => ['campaign_id' => $campaign->id],
        ]);
        $creator->notify(new CoFundEventEmail($title, [$body]));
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

    private function storePhoto(mixed $photo): string
    {
        return $photo instanceof UploadedFile
            ? $photo->store('campaigns', 'public')
            : $photo;
    }

}
