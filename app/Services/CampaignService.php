<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\User;
use App\Notifications\CoFundEventEmail;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CampaignService
{
    public function index(?User $viewer, array $filters = []): LengthAwarePaginator
    {
        return Campaign::query()
            ->with(['category:id,name,slug', 'user:id,name', 'images'])
            ->withCount(['backings as backers_count' => fn ($query) => $query->where('status', 'completed')])
            ->where(function ($query) use ($viewer): void {
                $query->where('status', 'active');

                if ($viewer) {
                    if ($viewer->hasRole('admin')) {
                        $query->orWhereIn('status', ['draft', 'review', 'success', 'failed']);
                    } else {
                        $query->orWhere('user_id', $viewer->id);
                    }
                }
            })
            ->when(isset($filters['category_id']) && $filters['category_id'] !== '', fn ($query) => $query->where('category_id', (int) $filters['category_id']))
            ->when(isset($filters['status']) && $filters['status'] !== '', fn ($query) => $query->where('status', $filters['status']))
            ->when(($filters['sort'] ?? null) === 'popular', fn ($query) => $query->orderByDesc('backers_count'), fn ($query) => $query->latest())
            ->paginate(15);
    }

    public function show(Campaign $campaign, ?User $viewer): Campaign
    {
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

        return $campaign;
    }

    public function create(User $creator, array $validated): Campaign
    {
        $photos = $validated['photos'];
        unset($validated['photos']);

        $validated['user_id'] = $creator->id;
        $validated['slug'] = $this->uniqueSlug($validated['slug'] ?? $validated['title']);
        $validated['status'] = 'draft';

        $campaign = Campaign::create($validated);
        foreach ($photos as $photo) {
            $campaign->images()->create(['path' => $this->storePhoto($photo)]);
        }

        return $campaign->load(['category:id,name,slug', 'user:id,name', 'images']);
    }

    public function update(User $creator, Campaign $campaign, array $validated): Campaign
    {
        abort_unless($creator->id === $campaign->user_id, 403, 'Hanya pemilik campaign yang dapat mengubahnya.');
        abort_unless($campaign->status === 'draft', 409, 'Campaign hanya dapat diedit saat berstatus draft.');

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

        return $campaign->load(['category:id,name,slug', 'user:id,name', 'images']);
    }

    public function deleteDraft(User $creator, Campaign $campaign): void
    {
        abort_unless($campaign->user_id === $creator->id, 403, 'Hanya pemilik campaign yang dapat menghapusnya.');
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
    }

    public function submitForReview(User $creator, Campaign $campaign): Campaign
    {
        abort_unless($campaign->user_id === $creator->id, 403, 'Anda tidak berhak mengirim campaign ini.');
        abort_unless($campaign->status === 'draft', 409, 'Hanya campaign draft yang dapat dikirim untuk review.');
        abort_if(! $campaign->deadline || $campaign->deadline->lt(today()->addDays(7)), 422, 'Deadline campaign harus minimal 7 hari dari tanggal submit.');
        abort_if($campaign->tiers()->count() < 1, 422, 'Campaign harus memiliki minimal satu tier.');
        abort_if($campaign->images()->count() < 1 || $campaign->images()->count() > 5, 422, 'Campaign harus memiliki 1 sampai 5 foto.');

        $campaign->update(['status' => 'review', 'review_note' => null]);

        return $campaign->fresh();
    }

    public function approve(Campaign $campaign): Campaign
    {
        abort_unless($campaign->status === 'review', 409, 'Hanya campaign review yang dapat disetujui.');
        $campaign->update(['status' => 'active', 'review_note' => null]);
        $this->notifyCreator(
            $campaign,
            'campaign_approved',
            'Campaign disetujui',
            'Campaign '.$campaign->title.' telah disetujui dan sekarang aktif.',
        );

        return $campaign->fresh();
    }

    /** @return array{campaign: Campaign, already_rejected: bool} */
    public function reject(Campaign $campaign, string $note): array
    {
        if ($campaign->status === 'draft' && $campaign->review_note === $note) {
            return ['campaign' => $campaign, 'already_rejected' => true];
        }

        abort_unless($campaign->status === 'review', 409, 'Hanya campaign review yang dapat ditolak.');
        $campaign->update(['status' => 'draft', 'review_note' => $note]);
        $this->notifyCreator(
            $campaign,
            'campaign_rejected',
            'Campaign perlu diperbaiki',
            'Campaign '.$campaign->title.' dikembalikan ke draft. Catatan admin: '.$note,
        );

        return ['campaign' => $campaign->fresh(), 'already_rejected' => false];
    }

    private function uniqueSlug(string $value, ?int $ignoreId = null): string
    {
        $baseSlug = Str::slug($value) ?: 'campaign';
        $slug = $baseSlug;
        $suffix = 2;

        while (Campaign::where('slug', $slug)
            ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->exists()) {
            $slug = $baseSlug.'-'.$suffix++;
        }

        return $slug;
    }

    private function storePhoto(mixed $photo): string
    {
        return $photo instanceof UploadedFile
            ? $photo->store('campaigns', 'public')
            : $photo;
    }

    private function notifyCreator(Campaign $campaign, string $type, string $title, string $body): void
    {
        $creator = $campaign->user;
        $creator->notifications()->create([
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'data' => ['campaign_id' => $campaign->id],
        ]);
        $creator->notify(new CoFundEventEmail($title, [$body]));
    }
}
