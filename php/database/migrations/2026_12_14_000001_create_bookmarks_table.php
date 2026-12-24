<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bookmarks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('url');
            $table->string('title');
            $table->text('description')->nullable();
            $table->text('favicon_url')->nullable();
            // Screenshot state: none (not requested), pending, ready, failed.
            $table->string('thumbnail_status')->default('none')->index();
            $table->string('thumbnail_path')->nullable();
            $table->boolean('is_favorite')->default(false);
            $table->boolean('is_public')->default(false);
            $table->string('share_token')->nullable()->unique();
            $table->timestamps();

            // The dashboard lists a user's bookmarks newest first.
            $table->index(['user_id', 'created_at', 'id']);
        });

        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');

            $table->unique(['user_id', 'name']);
        });

        Schema::create('bookmark_tag', function (Blueprint $table) {
            $table->foreignId('bookmark_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained()->cascadeOnDelete()->index();

            $table->primary(['bookmark_id', 'tag_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bookmark_tag');
        Schema::dropIfExists('tags');
        Schema::dropIfExists('bookmarks');
    }
};
