<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('generic_media', function (Blueprint $table) {
            $table->id();
            $table->string('url_hash', 64)->unique();
            $table->text('source_url');
            $table->text('webpage_url')->nullable();
            $table->string('extractor')->nullable();
            $table->string('media_id')->nullable();
            $table->text('title')->nullable();
            $table->text('uploader')->nullable();
            $table->unsignedInteger('duration')->nullable();
            $table->text('thumbnail')->nullable();
            $table->boolean('is_live')->default(false);
            $table->timestamps();
        });

        Schema::create('generic_media_formats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('generic_media_id')->constrained('generic_media')->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('label', 255);
            $table->text('selector');
            $table->string('format_key', 64);
            $table->unsignedBigInteger('filesize')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('ext', 16)->nullable();
            $table->text('file_id')->nullable();
            $table->timestamps();

            $table->unique(['generic_media_id', 'format_key']);
            $table->index(['generic_media_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('generic_media_formats');
        Schema::dropIfExists('generic_media');
    }
};
