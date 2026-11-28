<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('leases')) {
            Schema::create('leases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained()->restrictOnDelete();
            $table->foreignId('unit_id')->constrained()->restrictOnDelete();
            $table->foreignId('landlord_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('tenant_user_id')->nullable()->unique()->constrained('users')->restrictOnDelete();
            $table->string('tenant_full_name', 160);
            $table->enum('tenant_gender', ['Male', 'Female']);
            $table->string('tenant_contact_number', 30);
            $table->string('tenant_email')->nullable();
            $table->text('tenant_address')->nullable();
            $table->string('emergency_contact_name')->nullable();
            $table->string('emergency_contact_number', 30)->nullable();
            $table->decimal('monthly_rent', 12, 2);
            $table->decimal('advance_amount', 12, 2)->default(0);
            $table->decimal('security_deposit', 12, 2)->default(0);
            $table->unsignedTinyInteger('rent_due_day')->default(1);
            $table->date('move_in_date');
            $table->date('lease_end_date')->nullable();
            $table->date('move_out_date')->nullable();
            $table->enum('status', ['invitation_pending', 'active', 'ended', 'cancelled'])->default('invitation_pending');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['unit_id', 'status']);
            $table->index(['landlord_id', 'status']);
            $table->index(['tenant_user_id', 'status']);
            });
        }

        if (! Schema::hasTable('tenant_invitations')) {
            Schema::create('tenant_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lease_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->char('code_hash', 64)->unique();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->foreignId('used_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['lease_id', 'used_at', 'revoked_at']);
            });
        }

        if (! Schema::hasTable('lease_documents')) {
            Schema::create('lease_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lease_id')->constrained()->restrictOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('document_type', 50)->default('agreement');
            $table->string('storage_path', 500);
            $table->string('original_name');
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->timestamps();
            $table->index(['lease_id', 'document_type']);
            });
        }

        if (! Schema::hasTable('lease_charges')) {
            Schema::create('lease_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lease_id')->constrained()->restrictOnDelete();
            $table->enum('charge_type', ['rent', 'advance', 'deposit', 'utility', 'late_fee', 'other']);
            $table->string('description');
            $table->date('billing_period_start');
            $table->date('billing_period_end')->nullable();
            $table->date('due_date');
            $table->decimal('amount', 12, 2);
            $table->string('source_key', 120)->nullable()->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['lease_id', 'due_date']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('lease_charges');
        Schema::dropIfExists('lease_documents');
        Schema::dropIfExists('tenant_invitations');
        Schema::dropIfExists('leases');
    }
};
