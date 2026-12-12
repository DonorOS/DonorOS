<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('households', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->string('name');
            $table->string('formal_salutation');
            $table->string('informal_salutation');
            $table->boolean('has_custom_naming')->default(false);
            $table->jsonb('custom_fields')->default('{}');
            $table->timestampsTz();
        });

        Schema::create('constituents', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->enum('type', ['individual', 'organization']);
            $table->foreignId('household_id')->nullable()->constrained()->restrictOnDelete();
            $table->enum('household_role', ['primary', 'spouse', 'child', 'other'])->nullable();
            $table->string('prefix', 32)->nullable();
            $table->string('first_name', 100)->nullable();
            $table->string('middle_name', 100)->nullable();
            $table->string('last_name', 100)->nullable();
            $table->string('suffix', 32)->nullable();
            $table->string('preferred_name', 100)->nullable();
            $table->string('organization_name')->nullable();
            $table->string('display_name');
            $table->string('sort_name');
            $table->boolean('is_deceased')->default(false);
            $table->boolean('do_not_email')->default(false);
            $table->boolean('do_not_mail')->default(false);
            $table->boolean('do_not_call')->default(false);
            $table->boolean('email_receipts_only')->default(false);
            $table->boolean('anonymous_donor')->default(false);
            $table->jsonb('custom_fields')->default('{}');
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();

            $table->index('household_id');
            $table->index('sort_name');
        });

        // One primary member per household.
        DB::statement("CREATE UNIQUE INDEX constituents_household_primary_unique ON constituents (household_id) WHERE household_role = 'primary'");

        Schema::create('email_addresses', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->foreignId('constituent_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->enum('type', ['personal', 'work', 'other'])->default('personal');
            $table->boolean('is_primary')->default(false);
            $table->timestampsTz();

            $table->unique(['constituent_id', 'email']);
            $table->index('email');
        });

        DB::statement('CREATE UNIQUE INDEX email_addresses_primary_unique ON email_addresses (constituent_id) WHERE is_primary');

        Schema::create('phone_numbers', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->foreignId('constituent_id')->constrained()->cascadeOnDelete();
            $table->string('number', 32);
            $table->string('extension', 16)->nullable();
            $table->enum('type', ['mobile', 'home', 'work', 'other'])->default('mobile');
            $table->boolean('is_primary')->default(false);
            $table->timestampsTz();

            $table->index('constituent_id');
            $table->index('number');
        });

        DB::statement('CREATE UNIQUE INDEX phone_numbers_primary_unique ON phone_numbers (constituent_id) WHERE is_primary');

        Schema::create('addresses', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->foreignId('household_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('constituent_id')->nullable()->constrained()->cascadeOnDelete();
            $table->enum('type', ['home', 'work', 'seasonal', 'other'])->default('home');
            $table->string('line1');
            $table->string('line2')->nullable();
            $table->string('city', 120)->nullable();
            $table->string('region', 64)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->char('country', 2)->default('US');
            $table->boolean('is_primary')->default(false);
            $table->timestampsTz();

            $table->index('household_id');
            $table->index('constituent_id');
            $table->index('postal_code');
        });

        DB::statement('CREATE UNIQUE INDEX addresses_household_primary_unique ON addresses (household_id) WHERE is_primary AND household_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX addresses_constituent_primary_unique ON addresses (constituent_id) WHERE is_primary AND constituent_id IS NOT NULL');

        Schema::create('affiliations', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->foreignId('constituent_id')->constrained()->cascadeOnDelete();
            $table->foreignId('organization_id')->constrained('constituents')->cascadeOnDelete();
            $table->enum('role', ['board_member', 'employee', 'daf_advisor', 'owner', 'other']);
            $table->string('title')->nullable();
            $table->boolean('is_primary_contact')->default(false);
            $table->date('started_on')->nullable();
            $table->date('ended_on')->nullable();
            $table->timestampsTz();

            $table->unique(['constituent_id', 'organization_id', 'role']);
            $table->index('organization_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('affiliations');
        Schema::dropIfExists('addresses');
        Schema::dropIfExists('phone_numbers');
        Schema::dropIfExists('email_addresses');
        Schema::dropIfExists('constituents');
        Schema::dropIfExists('households');
    }
};
