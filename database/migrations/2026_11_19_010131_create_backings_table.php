
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backings', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained()
                ->restrictOnDelete();

            $table->foreignId('campaign_id')
                ->constrained()
                ->restrictOnDelete();

            $table->foreignId('tier_id')
                ->nullable()
                ->constrained('campaign_tiers')
                ->restrictOnDelete();

            $table->decimal('amount', 15, 2);
            $table->enum('status', ['pending', 'completed', 'refunded'])->default('pending');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['campaign_id', 'status']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backings');
    }
};
