<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Icons of apps and favicons of websites, uploaded by the desktop app so the activity timeline can show them.
 * They belong to the user, like the activity itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_icons', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            // "app" (keyed by lower case app name) or "domain" (keyed by domain)
            $table->string('kind', 20);
            $table->string('name', 255);
            // Small image as data URL
            $table->text('icon');
            $table->timestamps();

            $table->unique(['user_id', 'kind', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_icons');
    }
};
