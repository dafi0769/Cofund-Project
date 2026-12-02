<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreBackingRequest;
use App\Models\Backing;
use App\Models\Campaign;
use App\Services\BackingService;
use App\Services\EscrowService;
use Illuminate\Http\Request;

class BackingController extends Controller
{
    public function store(StoreBackingRequest $request, Campaign $campaign, BackingService $backings)
    {
        $backing = $backings->create($request->user(), $campaign, $request->validated());

        return response()->json([
            'success' => true,
            'message' => 'Backing dibuat dan menunggu konfirmasi mock payment.',
            'data' => $backing,
        ], 201);
    }

    public function confirm(Request $request, Backing $backing, BackingService $backings, EscrowService $escrowService)
    {
        $result = $backings->confirm($request->user(), $backing, $escrowService);

        return response()->json([
            'success' => true,
            'message' => 'Mock payment berhasil; dana backing tercatat di escrow.',
            'data' => $result['backing'],
            'transaction' => $result['transaction'],
        ]);
    }
}
