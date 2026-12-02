<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\RefundBackersJob;
use App\Models\Backing;
use App\Models\Campaign;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminController extends Controller
{
    public function reviewQueue()
    {
        $campaigns = Campaign::query()
            ->where('status', 'review')
            ->with(['user:id,name,email', 'category:id,name,slug', 'images', 'tiers'])
            ->withCount(['backings as completed_backings_count' => fn ($query) => $query->where('status', 'completed')])
            ->oldest('created_at')
            ->paginate(20);

        return response()->json(['success' => true, 'message' => 'Antrean review campaign berhasil diambil.', 'data' => $campaigns]);
    }

    public function creatorUpgradeRequests(Request $request)
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'string', 'in:pending,approved,rejected'],
        ]);

        $requests = DB::table('creator_upgrade_requests as requests')
            ->join('users', 'users.id', '=', 'requests.user_id')
            ->where('requests.status', $validated['status'] ?? 'pending')
            ->orderBy('requests.created_at')
            ->select([
                'requests.id',
                'requests.user_id',
                'users.name',
                'users.email',
                'requests.status',
                'requests.created_at',
            ])
            ->paginate(20);

        return response()->json(['success' => true, 'message' => 'Daftar permintaan upgrade creator berhasil diambil.', 'data' => $requests]);
    }

    public function approveCreatorUpgradeRequest(int $upgradeRequestId)
    {
        return DB::transaction(function () use ($upgradeRequestId) {
            $upgradeRequest = DB::table('creator_upgrade_requests')
                ->where('id', $upgradeRequestId)
                ->lockForUpdate()
                ->first();

            abort_unless($upgradeRequest, 404, 'Permintaan upgrade creator tidak ditemukan.');
            abort_unless($upgradeRequest->status === 'pending', 409, 'Permintaan ini sudah diproses.');

            $user = User::query()->lockForUpdate()->findOrFail($upgradeRequest->user_id);
            $creatorRoleId = DB::table('roles')->where('name', 'creator')->value('id');
            abort_unless($creatorRoleId, 500, 'Role creator belum tersedia.');

            $user->roles()->syncWithoutDetaching([$creatorRoleId]);
            $user->update(['role' => 'creator']);

            DB::table('creator_upgrade_requests')
                ->where('id', $upgradeRequestId)
                ->update(['status' => 'approved']);

            return response()->json([
                'success' => true,
                'message' => 'Permintaan disetujui. Role creator sudah diberikan.',
                'data' => [
                    'request_id' => $upgradeRequestId,
                    'status' => 'approved',
                    'user' => $user->fresh()->load('roles:id,name'),
                ],
            ]);
        });
    }

    public function campaigns(Request $request)
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'string', 'in:draft,review,active,success,failed'],
        ]);

        $campaigns = Campaign::query()
            ->with(['user:id,name,email', 'category:id,name,slug'])
            ->withCount('backings')
            ->when(isset($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->latest('created_at')
            ->paginate(20);

        return response()->json(['success' => true, 'message' => 'Daftar campaign admin berhasil diambil.', 'data' => $campaigns]);
    }

    public function campaignDetail(Campaign $campaign)
    {
        return response()->json([
            'success' => true,
            'message' => 'Detail campaign admin berhasil diambil.',
            'data' => $campaign->load([
                'user:id,name,email',
                'category:id,name,slug',
                'images',
                'tiers',
                'updates',
                'backings.user:id,name,email',
                'backings.tier:id,name,min_amount',
                'backings.transactions',
            ]),
        ]);
    }

    public function forceFail(Campaign $campaign)
    {
        abort_unless($campaign->status === 'active', 409, 'Force-fail hanya berlaku untuk campaign aktif.');

        DB::transaction(function () use ($campaign): void {
            $locked = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'active', 409, 'Campaign sudah tidak aktif.');
            $locked->update(['status' => 'failed']);
            DB::afterCommit(fn () => RefundBackersJob::dispatch($locked->id));
        });

        return response()->json([
            'success' => true,
            'message' => 'Campaign dipaksa menjadi failed; job refund dikirim ke queue.',
            'data' => $campaign->fresh(),
        ]);
    }

    public function users(Request $request)
    {
        $validated = $request->validate([
            'role' => ['sometimes', 'string', 'in:backer,creator,admin,guest'],
            'status' => ['sometimes', 'string', 'in:active,suspended'],
            'search' => ['sometimes', 'string', 'max:255'],
        ]);

        $users = User::query()
            ->with('roles:id,name')
            ->withCount(['backings', 'transactions'])
            ->when(isset($validated['role']), fn ($query) => $query->where(function ($q) use ($validated): void {
                $q->where('role', $validated['role'])
                    ->orWhereHas('roles', fn ($roleQuery) => $roleQuery->where('name', $validated['role']));
            }))
            ->when(isset($validated['status']), fn ($query) => $validated['status'] === 'suspended'
                ? $query->whereNotNull('suspended_at')
                : $query->whereNull('suspended_at'))
            ->when(isset($validated['search']), fn ($query) => $query->where(function ($q) use ($validated): void {
                $search = '%'.$validated['search'].'%';
                $q->where('name', 'like', $search)->orWhere('email', 'like', $search);
            }))
            ->latest('created_at')
            ->paginate(20);

        return response()->json(['success' => true, 'message' => 'Daftar user berhasil diambil.', 'data' => $users]);
    }

    public function updateUserStatus(Request $request, User $user)
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:active,suspended'],
        ]);

        abort_if($request->user()->is($user), 422, 'Admin tidak dapat menonaktifkan akunnya sendiri.');
        abort_if($user->hasRole('admin'), 422, 'Status akun admin tidak dapat diubah melalui endpoint ini.');

        $user->suspended_at = $validated['status'] === 'suspended' ? ($user->suspended_at ?? now()) : null;
        $user->save();

        if ($validated['status'] === 'suspended') {
            $user->tokens()->delete();
        }

        return response()->json([
            'success' => true,
            'message' => $validated['status'] === 'suspended' ? 'Akun user ditangguhkan.' : 'Akun user diaktifkan kembali.',
            'data' => $user->fresh()->load('roles:id,name'),
        ]);
    }

    public function userTransactions(User $user)
    {
        $transactions = Transaction::query()
            ->where('user_id', $user->id)
            ->with(['backing:id,campaign_id,amount', 'backing.campaign:id,title'])
            ->latest('created_at')
            ->paginate(20);

        return response()->json([
            'success' => true,
            'message' => 'Riwayat transaksi user berhasil diambil.',
            'user' => $user->only(['id', 'name', 'email', 'role']),
            'data' => $transactions,
        ]);
    }

    public function overview()
    {
        $campaignStatuses = Campaign::query()
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $totalCollected = Transaction::query()
            ->where('type', 'payment')->where('status', 'success')->sum('amount');
        $totalPlatformFee = Transaction::query()
            ->where('type', 'platform_fee')->where('status', 'success')->sum('amount');

        $campaignsByMonth = Campaign::query()
            ->where('created_at', '>=', now()->subMonths(11)->startOfMonth())
            ->orderBy('created_at')
            ->get(['created_at'])
            ->groupBy(fn (Campaign $campaign) => $campaign->created_at->format('Y-m'))
            ->map(fn ($campaigns, $month) => ['month' => $month, 'total' => $campaigns->count()])
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Ringkasan admin berhasil diambil.',
            'data' => [
                'campaigns_by_status' => collect(['draft', 'review', 'active', 'success', 'failed'])
                    ->mapWithKeys(fn ($status) => [$status => (int) ($campaignStatuses[$status] ?? 0)]),
                'total_collected' => number_format((float) $totalCollected, 2, '.', ''),
                'total_platform_fee' => number_format((float) $totalPlatformFee, 2, '.', ''),
                'new_campaigns_by_month' => $campaignsByMonth,
            ],
        ]);
    }
}
