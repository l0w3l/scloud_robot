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
        Schema::table('youtube_videos', function (Blueprint $table) {
            $table->unsignedTinyInteger('metadata_version')->default(1);
        });

        Schema::table('youtube_video_formats', function (Blueprint $table) {
            $table->string('audio_language')->nullable();
            $table->string('audio_label')->nullable();
            $table->boolean('audio_is_original')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('youtube_video_formats', function (Blueprint $table) {
            $table->dropColumn(['audio_language', 'audio_label', 'audio_is_original']);
        });

        Schema::table('youtube_videos', function (Blueprint $table) {
            $table->dropColumn('metadata_version');
        });
    }
};
