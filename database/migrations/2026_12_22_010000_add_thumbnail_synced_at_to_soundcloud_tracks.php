<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('soundcloud_tracks', function (Blueprint $table) {
            $table->timestamp('thumbnail_synced_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('soundcloud_tracks', function (Blueprint $table) {
            $table->dropColumn('thumbnail_synced_at');
        });
    }
};
