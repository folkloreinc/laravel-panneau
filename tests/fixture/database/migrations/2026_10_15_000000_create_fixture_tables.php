<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('authors', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('posts', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('team_id')->nullable();
            $table->foreignId('author_id')->nullable();
            $table->json('subtitle')->nullable();
            $table->json('blocks')->nullable();
            $table->json('seo')->nullable();
            $table->json('details')->nullable();
            $table->json('address')->nullable();
            $table->json('link')->nullable();
            $table->dateTime('published_at')->nullable();
            // A DateRange with the AsDateRange cast, and a Money with the AsMoney cast
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->string('time_zone')->nullable();
            $table->boolean('all_day')->default(false);
            $table->bigInteger('price_cents')->nullable();
            $table->char('currency', 3)->nullable();
            $table->string('title');
            $table->string('status')->default('draft');
            $table->text('body')->nullable();
            $table->boolean('featured')->default(false);
            $table->string('secret')->nullable();
            $table->string('preview_password')->nullable();
            $table->json('slug')->nullable();
            $table->timestamps();
        });

        // A log, read through its aggregates (RunsResource, panneau-js decision 0084)
        Schema::create('runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('team_id')->nullable();
            $table->string('title');
            $table->string('status')->nullable();
            $table->string('tool')->nullable();
            $table->boolean('retried')->default(false);
            $table->foreignId('author_id')->nullable();
            $table->json('labels')->nullable();
            $table->decimal('cost', 10, 2)->nullable();
            $table->unsignedInteger('tokens')->nullable();
            $table->unsignedInteger('margin')->nullable();
            $table->bigInteger('amount_cents')->nullable();
            $table->char('currency', 3)->nullable();
            $table->dateTime('ran_at')->nullable();
            $table->date('day')->nullable();
            $table->timestamps();
        });

        Schema::create('author_run', function (Blueprint $table) {
            $table->foreignId('author_id');
            $table->foreignId('run_id');
        });

        Schema::create('pages', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('team_id')->nullable();
            $table->foreignId('parent_id')->nullable();
            $table->string('handle')->nullable();
            $table->json('title')->nullable();
            $table->json('slug')->nullable();
            $table->timestamps();
        });

        // Items of several types (EntriesResource): the fields of each type are columns
        Schema::create('entries', function (Blueprint $table) {
            $table->id();
            $table->string('type')->nullable();
            $table->string('title');
            $table->string('location')->nullable();
            $table->text('intro')->nullable();
            $table->date('starts_on')->nullable();
            $table->string('venue')->nullable();
            $table->string('slug')->nullable();
            $table->text('summary')->nullable();
            $table->foreignId('author_id')->nullable();
            $table->string('secret')->nullable();
            // The blocks of the landing pages of the conformance app
            $table->json('blocks')->nullable();
            $table->timestamps();
        });

        Schema::create('post_tag', function (Blueprint $table) {
            $table->foreignId('post_id');
            $table->foreignId('tag_id');
        });

        Schema::create('taggables', function (Blueprint $table) {
            $table->foreignId('tag_id');
            $table->morphs('taggable');
        });

        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->string('uid')->unique();
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        // Media of the Eloquent libraries: ImagesResource and DocumentsResource
        Schema::create('assets', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('team_id')->nullable();
            $table->string('library')->nullable();
            $table->string('type')->nullable()->index();
            $table->json('file')->nullable();
            $table->string('name')->nullable();
            $table->json('alt')->nullable();
            // The media's own transform: ImagesResource
            $table->json('transform')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('articles', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->json('cover')->nullable();
            $table->json('gallery')->nullable();
            $table->string('attachment')->nullable();
            $table->json('blocks')->nullable();
            $table->json('download')->nullable();
            $table->json('video')->nullable();
            $table->json('credits')->nullable();
            $table->json('sections')->nullable();
            // Relations at the top, kept as ids: NestedArticlesResource
            $table->string('editor')->nullable();
            $table->json('byline')->nullable();
            $table->json('contributors')->nullable();
            $table->timestamps();
        });

        // Searched through Laravel Scout: NotesResource
        Schema::create('notes', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('team_id')->nullable();
            $table->string('title');
            $table->text('body')->nullable();
            $table->string('status')->default('draft');
            $table->timestamps();
        });

        Schema::create('reports', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->json('terms')->nullable();
            $table->json('cover')->nullable();
            $table->json('attachments')->nullable();
            $table->json('sections')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reports');
        Schema::dropIfExists('notes');
        Schema::dropIfExists('articles');
        Schema::dropIfExists('assets');
        Schema::dropIfExists('documents');
        Schema::dropIfExists('taggables');
        Schema::dropIfExists('post_tag');
        Schema::dropIfExists('entries');
        Schema::dropIfExists('pages');
        Schema::dropIfExists('author_run');
        Schema::dropIfExists('runs');
        Schema::dropIfExists('posts');
        Schema::dropIfExists('tags');
        Schema::dropIfExists('authors');
    }
};
