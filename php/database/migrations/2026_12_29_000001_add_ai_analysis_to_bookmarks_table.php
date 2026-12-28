<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookmarks', function (Blueprint $table) {
            // none | pending | ready | failed, like thumbnail_status.
            $table->string('ai_status')->default('none');
            $table->json('suggested_tags')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bookmarks', function (Blueprint $table) {
            $table->dropColumn(['ai_status', 'suggested_tags']);
        });
    }
};
