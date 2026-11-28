<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->enum('payment_type', ['rent', 'advance', 'security_deposit', 'advance_refund', 'deposit_refund', 'correction', 'initial_payment'])->nullable()->change();
                $table->foreignId('payer_user_id')->nullable()->change();
            });
        }
        if (Schema::hasTable('rentals')) {
            Schema::table('rentals', function (Blueprint $table) {
                $table->string('emergency_contact_name', 160)->nullable()->change();
                $table->string('emergency_contact_number', 30)->nullable()->change();
                if (! Schema::hasColumn('rentals', 'archived_at')) $table->timestamp('archived_at')->nullable();
            });
        }
        if (! Schema::hasTable('rental_payment_allocations')) {
            Schema::create('rental_payment_allocations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('payment_id')->constrained('payments')->restrictOnDelete();
                $table->enum('category', ['advance', 'security_deposit', 'rent']);
                $table->decimal('amount', 12, 2);
                $table->timestamps();
                $table->unique(['payment_id', 'category']);
            });
        }
        if (! Schema::hasTable('landlord_requirements')) {
            Schema::create('landlord_requirements', function (Blueprint $table) {
                $table->id();
                $table->foreignId('landlord_id')->unique()->constrained('users')->restrictOnDelete();
                $table->json('requirements');
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('tenant_requirement_submissions')) {
            Schema::create('tenant_requirement_submissions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('landlord_requirements_id')->constrained('landlord_requirements')->restrictOnDelete();
                $table->foreignId('tenant_invitation_id')->unique()->constrained('tenant_invitations')->restrictOnDelete();
                $table->foreignId('tenant_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->json('requirements_snapshot')->nullable();
                $table->json('responses');
                $table->enum('status', ['pending', 'meets_requirements', 'does_not_meet'])->default('pending');
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->text('review_note')->nullable();
                $table->timestamps();
                $table->index(['landlord_requirements_id', 'status'], 'tenant_req_landlord_status_idx');
            });
        }
        if (Schema::hasTable('tenant_requirement_submissions') && ! Schema::hasIndex('tenant_requirement_submissions', 'tenant_req_landlord_status_idx')) {
            Schema::table('tenant_requirement_submissions', function (Blueprint $table) {
                $table->index(['landlord_requirements_id', 'status'], 'tenant_req_landlord_status_idx');
            });
        }
    }

    public function down(): void
    {
        // Preserve payment allocations and tenant requirement history on rollback.
    }
};
