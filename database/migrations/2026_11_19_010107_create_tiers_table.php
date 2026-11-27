<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaign_tiers', function (Blueprint $table) {
            $table->id();

            $table->foreignId('campaign_id')
                ->constrained()
                ->restrictOnDelete();

            $table->string('name', 100);
            $table->decimal('min_amount', 15, 2);
            $table->unsignedInteger('quota')->default(0);
            $table->unsignedInteger('remaining_quota')->default(0);
            $table->text('reward_description')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_tiers');
    }
};
