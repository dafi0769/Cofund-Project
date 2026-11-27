<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('backing_id')->constrained('backings')->restrictOnDelete();
            $table->enum('type', ['payment', 'refund', 'disbursement', 'platform_fee']);
            $table->decimal('amount', 15, 2);
            $table->enum('status', ['pending', 'success', 'failed'])->default('pending');
            $table->string('reference')->unique();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'type', 'status']);
            $table->index(['backing_id', 'type', 'status']);
        });

        // Backfill escrow history for backings created before the ledger existed.
        DB::table('backings')->orderBy('id')->chunkById(500, function ($backings): void {
            foreach ($backings as $backing) {
                $paid = $backing->status !== 'pending';
                $createdAt = $backing->created_at ?? now();

                DB::table('transactions')->insert([
                    'user_id' => $backing->user_id,
                    'backing_id' => $backing->id,
                    'type' => 'payment',
                    'amount' => $backing->amount,
                    'status' => $paid ? 'success' : 'pending',
                    'reference' => 'PAYMENT-BACKING-'.$backing->id,
                    'created_at' => $createdAt,
                ]);

                if ($backing->status === 'refunded') {
                    DB::table('transactions')->insert([
                        'user_id' => $backing->user_id,
                        'backing_id' => $backing->id,
                        'type' => 'refund',
                        'amount' => $backing->amount,
                        'status' => 'success',
                        'reference' => 'REFUND-BACKING-'.$backing->id,
                        'created_at' => $createdAt,
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
