<?php

declare(strict_types=1);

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
        Schema::create('custom_fields', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
            // Entity the custom field belongs to, see App\Enums\CustomFieldEntityType
            $table->string('entity_type');
            // Machine readable key, used as key in the JSON column of the entity and in the API
            $table->string('key');
            // Human readable name, shown in the UI
            $table->string('name');
            // Whether a value may only be used once per organization (e.g. debtor number)
            $table->boolean('is_unique')->default(false);
            $table->timestamps();

            $table->unique(['organization_id', 'entity_type', 'key']);
        });

        Schema::table('clients', function (Blueprint $table): void {
            $table->jsonb('custom_fields')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->dropColumn('custom_fields');
        });
        Schema::dropIfExists('custom_fields');
    }
};
