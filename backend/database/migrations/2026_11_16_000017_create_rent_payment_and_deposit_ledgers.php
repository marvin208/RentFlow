<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('rent_charges')) {
            Schema::create('rent_charges', function (Blueprint $table) {
                $table->id();
                $table->foreignId('rental_id')->constrained('rentals')->restrictOnDelete();
                $table->char('billing_month', 7);
                $table->date('due_date');
                $table->decimal('amount', 12, 2);
                $table->enum('status', ['unpaid', 'paid', 'paid_via_advance', 'overdue', 'cancelled'])->default('unpaid');
                $table->timestamp('settled_at')->nullable();
                $table->timestamps();
                $table->unique(['rental_id', 'billing_month']);
                $table->index(['rental_id', 'due_date', 'status']);
            });
        }

        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table) {
                if (! Schema::hasColumn('payments', 'rental_id')) {
                    $table->foreignId('rental_id')->nullable()->after('lease_id')->constrained('rentals')->restrictOnDelete();
                }
                if (! Schema::hasColumn('payments', 'payment_type')) {
                    $table->enum('payment_type', ['rent', 'advance', 'security_deposit', 'advance_refund', 'deposit_refund', 'correction'])->nullable()->after('rental_id');
                }
                if (! Schema::hasColumn('payments', 'rent_charge_id')) {
                    $table->foreignId('rent_charge_id')->nullable()->after('payment_type')->constrained('rent_charges')->restrictOnDelete();
                }
            });
            Schema::table('payments', function (Blueprint $table) {
                $table->foreignId('lease_id')->nullable()->change();
                $table->enum('method', ['cash', 'gcash', 'bank_transfer', 'e_wallet', 'other'])->change();
            });
        }

        if (! Schema::hasTable('payment_submissions')) {
            Schema::create('payment_submissions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('payment_id')->unique()->constrained('payments')->restrictOnDelete();
                $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
                $table->string('reference_number', 120)->nullable();
                $table->string('receipt_path', 500);
                $table->string('original_name');
                $table->string('mime_type', 100);
                $table->unsignedBigInteger('size_bytes');
                $table->timestamp('submitted_at');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('advance_payments')) {
            Schema::create('advance_payments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('rental_id')->unique()->constrained('rentals')->restrictOnDelete();
                $table->decimal('required_amount', 12, 2);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('advance_payment_transactions')) {
            Schema::create('advance_payment_transactions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('advance_payment_id')->constrained('advance_payments')->restrictOnDelete();
                $table->foreignId('payment_id')->nullable()->constrained('payments')->restrictOnDelete();
                $table->enum('transaction_type', ['received', 'refund', 'adjustment']);
                $table->decimal('amount', 12, 2);
                $table->enum('status', ['pending_verification', 'verified', 'rejected'])->default('pending_verification');
                $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->text('notes')->nullable();
                $table->timestamps();
                $table->index(['advance_payment_id', 'status', 'transaction_type'], 'apt_status_type_idx');
            });
        }
        if (Schema::hasTable('advance_payment_transactions') && ! Schema::hasIndex('advance_payment_transactions', 'apt_status_type_idx')) {
            Schema::table('advance_payment_transactions', fn (Blueprint $table) => $table->index(['advance_payment_id', 'status', 'transaction_type'], 'apt_status_type_idx'));
        }

        if (! Schema::hasTable('advance_usage_requests')) {
            Schema::create('advance_usage_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('advance_payment_id')->constrained('advance_payments')->restrictOnDelete();
                $table->foreignId('rent_charge_id')->constrained('rent_charges')->restrictOnDelete();
                $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
                $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->text('response')->nullable();
                $table->timestamps();
                $table->unique(['advance_payment_id', 'rent_charge_id']);
                $table->index(['status', 'created_at']);
            });
        }

        if (! Schema::hasTable('advance_payment_allocations')) {
            Schema::create('advance_payment_allocations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('advance_usage_request_id')->unique()->constrained('advance_usage_requests')->restrictOnDelete();
                $table->foreignId('advance_payment_id')->constrained('advance_payments')->restrictOnDelete();
                $table->foreignId('rent_charge_id')->unique()->constrained('rent_charges')->restrictOnDelete();
                $table->decimal('amount', 12, 2);
                $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
                $table->timestamp('created_at')->useCurrent();
            });
        }

        if (! Schema::hasTable('security_deposits')) {
            Schema::create('security_deposits', function (Blueprint $table) {
                $table->id();
                $table->foreignId('rental_id')->unique()->constrained('rentals')->restrictOnDelete();
                $table->decimal('required_amount', 12, 2);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('security_deposit_transactions')) {
            Schema::create('security_deposit_transactions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('security_deposit_id')->constrained('security_deposits')->restrictOnDelete();
                $table->foreignId('payment_id')->nullable()->constrained('payments')->restrictOnDelete();
                $table->enum('transaction_type', ['received', 'refund']);
                $table->decimal('amount', 12, 2);
                $table->enum('status', ['pending_verification', 'verified', 'rejected'])->default('pending_verification');
                $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->text('notes')->nullable();
                $table->timestamps();
                $table->index(['security_deposit_id', 'status', 'transaction_type'], 'sdt_status_type_idx');
            });
        }
        if (Schema::hasTable('security_deposit_transactions') && ! Schema::hasIndex('security_deposit_transactions', 'sdt_status_type_idx')) {
            Schema::table('security_deposit_transactions', fn (Blueprint $table) => $table->index(['security_deposit_id', 'status', 'transaction_type'], 'sdt_status_type_idx'));
        }

        if (! Schema::hasTable('deposit_deductions')) {
            Schema::create('deposit_deductions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('security_deposit_id')->constrained('security_deposits')->restrictOnDelete();
                $table->string('category', 80);
                $table->text('reason');
                $table->decimal('amount', 12, 2);
                $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
                $table->timestamps();
                $table->index(['security_deposit_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('payment_correction_requests')) {
            Schema::create('payment_correction_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('payment_id')->constrained('payments')->restrictOnDelete();
                $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
                $table->text('reason');
                $table->json('requested_change')->nullable();
                $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();
                $table->index(['status', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        // Intentionally non-destructive; rental and financial history must be preserved.
    }
};
