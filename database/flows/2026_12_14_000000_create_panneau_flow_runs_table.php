<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('panneau_flow_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('uid')->unique();
            $table->string('panel');
            $table->string('user_id');
            $table->string('flow');
            $table->string('status', 16);
            $table->string('step')->nullable();
            $table->json('state');
            $table->json('result')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['panel', 'user_id', 'flow', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('panneau_flow_runs');
    }
};
