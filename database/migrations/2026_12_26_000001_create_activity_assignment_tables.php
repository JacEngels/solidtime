<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Assigning activity to projects. A line is the work on a project on one day with its description; a project can have
 * several lines on a day. Like activity, both belong to the user and are not visible to other members.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_lines', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->uuid('organization_id');
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->uuid('project_id');
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
            $table->uuid('task_id')->nullable();
            $table->foreign('task_id')->references('id')->on('tasks')->cascadeOnDelete();
            // Day in the timezone of the user
            $table->date('date');
            // The default line gets the activity of the project (and task) that isn't assigned to a specific line
            $table->boolean('is_default')->default(false);
            $table->text('description')->nullable();
            // Null: use the preference of the user
            $table->string('entry_mode', 20)->nullable();
            // Activity in seconds when the time entries were created or last updated
            $table->unsignedInteger('logged_seconds')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'organization_id', 'date']);
        });
        DB::statement(
            'create unique index activity_lines_default_unique on activity_lines '.
            "(user_id, project_id, date, coalesce(task_id, '00000000-0000-0000-0000-000000000000'::uuid)) where is_default"
        );

        Schema::create('activity_line_time_entries', function (Blueprint $table): void {
            $table->uuid('activity_line_id');
            $table->foreign('activity_line_id')->references('id')->on('activity_lines')->cascadeOnDelete();
            $table->uuid('time_entry_id');
            $table->foreign('time_entry_id')->references('id')->on('time_entries')->cascadeOnDelete();

            $table->primary(['activity_line_id', 'time_entry_id']);
            // A time entry comes from at most one line
            $table->unique('time_entry_id');
        });

        Schema::create('activity_assignments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->uuid('organization_id');
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->uuid('activity_id');
            $table->foreign('activity_id')->references('id')->on('activities')->cascadeOnDelete();
            // Part of the activity; null means from its start / until its end, also when the activity still grows
            $table->dateTime('start')->nullable();
            $table->dateTime('end')->nullable();
            $table->string('type', 20);
            $table->uuid('project_id')->nullable();
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
            $table->uuid('activity_line_id')->nullable();
            $table->foreign('activity_line_id')->references('id')->on('activity_lines')->nullOnDelete();
            $table->timestamps();

            $table->index(['activity_id', 'organization_id']);
            $table->index(['user_id', 'organization_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_assignments');
        Schema::dropIfExists('activity_line_time_entries');
        Schema::dropIfExists('activity_lines');
    }
};
