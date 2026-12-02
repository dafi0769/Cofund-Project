<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use Illuminate\Http\Request;

class BalanceController extends Controller
{
    public function show(Request $request)
    {
        $validated = $request->validate([
            'type' => ['sometimes', 'string', 'in:payment,refund,disbursement,platform_fee'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
        ]);

        $transactions = Transaction::query()
            ->where('user_id', $request->user()->id)
            ->with(['backing:id,campaign_id,amount', 'backing.campaign:id,title'])
            ->when(isset($validated['type']), fn ($query) => $query->where('type', $validated['type']))
            ->when(isset($validated['from']), fn ($query) => $query->whereDate('created_at', '>=', $validated['from']))
            ->when(isset($validated['to']), fn ($query) => $query->whereDate('created_at', '<=', $validated['to']))
            ->latest('created_at')
            ->paginate(20);

        return response()->json([
            'success' => true,
            'message' => 'Saldo dan riwayat transaksi berhasil diambil.',
            'balance' => $request->user()->fresh()->balance,
            'data' => $transactions,
        ]);
    }
}
