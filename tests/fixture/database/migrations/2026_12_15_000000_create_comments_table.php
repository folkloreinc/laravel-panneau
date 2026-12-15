<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The comments of posts and documents, with a trash: the items that go with them, which their
 * delete offers to delete with them (panneau-js decision 0137).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('comments', function (Blueprint $table) {
            $table->id();
            $table->string('body');
            $table->unsignedBigInteger('post_id')->nullable()->index();
            $table->string('document_uid')->nullable()->index();
            // By the primary key of the document, which isn't its route key: a filter by the
            // relation is a whereHas(), which leaves out the documents in the trash
            $table->unsignedBigInteger('document_id')->nullable()->index();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comments');
    }
};
