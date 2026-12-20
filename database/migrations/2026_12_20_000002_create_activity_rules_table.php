<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rules of a user that turn matching activity into suggested time entries of a project in an organization.
 * Like activity, rules belong to the user and are not visible to other members.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_rules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->uuid('organization_id');
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->uuid('project_id')->nullable();
            $table->foreign('project_id')->references('id')->on('projects')->nullOnDelete();
            $table->uuid('task_id')->nullable();
            $table->foreign('task_id')->references('id')->on('tasks')->nullOnDelete();
            $table->string('description', 500)->nullable();
            // Null: use the default of the project
            $table->boolean('billable')->nullable();
            $table->string('app_pattern', 255)->nullable();
            $table->string('app_match', 20)->default('equals');
            $table->string('title_pattern', 500)->nullable();
            $table->string('title_match', 20)->default('contains');
            $table->string('url_pattern', 500)->nullable();
            $table->string('url_match', 20)->default('contains');
            $table->integer('priority')->default(0);
            $table->unsignedSmallInteger('merge_gap_minutes')->default(5);
            $table->unsignedSmallInteger('min_duration_minutes')->default(5);
            $table->timestamps();

            $table->index(['user_id', 'organization_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_rules');
    }
};
