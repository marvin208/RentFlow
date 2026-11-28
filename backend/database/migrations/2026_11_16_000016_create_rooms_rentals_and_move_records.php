<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('rooms')) {
            Schema::create('rooms', function (Blueprint $table) {
                $table->id();
                $table->foreignId('landlord_id')->constrained('users')->restrictOnDelete();
                $table->string('room_number', 60);
                $table->enum('room_type', ['single', 'double']);
                $table->decimal('monthly_rent', 12, 2);
                $table->enum('status', ['available', 'occupied', 'archived'])->default('available');
                $table->timestamp('archived_at')->nullable();
                $table->timestamps();
                $table->unique(['landlord_id', 'room_number']);
                $table->index(['landlord_id', 'status']);
            });
        }

        if (! Schema::hasTable('rentals')) {
            Schema::create('rentals', function (Blueprint $table) {
                $table->id();
                $table->foreignId('landlord_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('room_id')->constrained('rooms')->restrictOnDelete();
                $table->foreignId('tenant_user_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->string('tenant_full_name', 160);
                $table->enum('tenant_gender', ['Male', 'Female']);
                $table->string('tenant_contact_number', 30);
                $table->string('tenant_email')->nullable();
                $table->text('tenant_address');
                $table->string('emergency_contact_name', 160);
                $table->string('emergency_contact_number', 30);
                $table->decimal('monthly_rent', 12, 2);
                $table->decimal('advance_required', 12, 2)->default(0);
                $table->decimal('security_deposit_required', 12, 2)->default(0);
                $table->unsignedTinyInteger('rent_due_day');
                $table->date('planned_move_in_date');
                $table->date('actual_move_in_date')->nullable();
                $table->date('planned_move_out_date')->nullable();
                $table->date('actual_move_out_date')->nullable();
                $table->enum('status', ['invitation_pending', 'move_in_pending', 'active', 'move_out_pending', 'ended', 'cancelled'])->default('invitation_pending');
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->timestamps();
                $table->index(['room_id', 'status']);
                $table->index(['landlord_id', 'status']);
                $table->index(['tenant_user_id', 'status']);
                $table->index(['status', 'planned_move_in_date']);
                $table->index(['status', 'planned_move_out_date']);
            });
        }

        if (! Schema::hasTable('additional_occupants')) {
            Schema::create('additional_occupants', function (Blueprint $table) {
                $table->id();
                $table->foreignId('rental_id')->constrained('rentals')->restrictOnDelete();
                $table->string('full_name', 160);
                $table->enum('gender', ['Male', 'Female'])->nullable();
                $table->string('contact_number', 30)->nullable();
                $table->string('relationship', 60)->nullable();
                $table->timestamps();
                $table->index(['rental_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('move_in_out_records')) {
            Schema::create('move_in_out_records', function (Blueprint $table) {
                $table->id();
                $table->foreignId('rental_id')->constrained('rentals')->restrictOnDelete();
                $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->enum('event_type', ['move_in', 'move_out']);
                $table->date('event_date');
                $table->json('inspection_details')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
                $table->index(['rental_id', 'event_type', 'event_date']);
            });
        }

        if (Schema::hasTable('tenant_invitations') && ! Schema::hasColumn('tenant_invitations', 'rental_id')) {
            Schema::table('tenant_invitations', function (Blueprint $table) {
                $table->foreignId('rental_id')->nullable()->after('lease_id')->constrained('rentals')->restrictOnDelete();
            });
        }
        if (Schema::hasTable('tenant_invitations') && Schema::hasColumn('tenant_invitations', 'lease_id')) {
            Schema::table('tenant_invitations', function (Blueprint $table) {
                $table->foreignId('lease_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        // Intentionally non-destructive: this schema contains rental history once used.
        // Rollback must be a separately reviewed migration, never an automatic drop.
    }
};
