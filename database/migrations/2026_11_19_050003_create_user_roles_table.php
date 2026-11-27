<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
        });

        Schema::create('user_roles', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'role_id']);
        });

        DB::table('roles')->insert([
            ['name' => 'backer'],
            ['name' => 'creator'],
            ['name' => 'admin'],
        ]);

        $roleIds = DB::table('roles')->pluck('id', 'name');
        foreach (DB::table('users')->select('id', 'role')->get() as $user) {
            if (isset($roleIds[$user->role])) {
                DB::table('user_roles')->insert([
                    'user_id' => $user->id,
                    'role_id' => $roleIds[$user->role],
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_roles');
        Schema::dropIfExists('roles');
    }
};
