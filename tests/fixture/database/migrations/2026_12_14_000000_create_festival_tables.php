<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The festival of the guided flows' tests: an edition, its selections, their films
        Schema::create('editions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('year')->nullable();
            $table->timestamps();
        });
        Schema::create('selections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('edition_id')->nullable();
            $table->string('title');
            $table->timestamps();
        });
        Schema::create('films', function (Blueprint $table) {
            $table->id();
            $table->foreignId('selection_id')->nullable();
            $table->string('title');
            $table->timestamps();
        });
    }
};
