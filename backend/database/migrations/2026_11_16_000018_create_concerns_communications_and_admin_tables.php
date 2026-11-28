<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('announcement_recipients')) {
            Schema::create('announcement_recipients', function (Blueprint $table) {
                $table->foreignId('announcement_id')->constrained('announcements')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->timestamp('read_at')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->primary(['announcement_id', 'user_id']);
            });
        }

        if (! Schema::hasTable('tenant_concerns')) {
            Schema::create('tenant_concerns', function (Blueprint $table) {
                $table->id();
                $table->foreignId('rental_id')->constrained('rentals')->restrictOnDelete();
                $table->foreignId('tenant_user_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('landlord_id')->constrained('users')->restrictOnDelete();
                $table->string('subject', 180);
                $table->text('description');
                $table->enum('status', ['pending', 'in_progress', 'resolved'])->default('pending');
                $table->text('landlord_response')->nullable();
                $table->timestamp('responded_at')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->timestamps();
                $table->index(['tenant_user_id', 'status', 'created_at']);
                $table->index(['landlord_id', 'status', 'created_at']);
            });
        }

        if (! Schema::hasTable('activity_logs')) {
            Schema::create('activity_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('action', 120);
                $table->string('record_type', 100)->nullable();
                $table->string('record_id', 64)->nullable();
                $table->json('before_data')->nullable();
                $table->json('after_data')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['actor_user_id', 'created_at']);
                $table->index(['record_type', 'record_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('archive_records')) {
            Schema::create('archive_records', function (Blueprint $table) {
                $table->id();
                $table->foreignId('owner_user_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('record_type', 100);
                $table->string('record_id', 64);
                $table->enum('status', ['archived', 'restored', 'permanently_deleted'])->default('archived');
                $table->json('snapshot')->nullable();
                $table->timestamp('archived_at')->useCurrent();
                $table->timestamp('restored_at')->nullable();
                $table->timestamp('permanently_deleted_at')->nullable();
                $table->timestamps();
                $table->index(['owner_user_id', 'status', 'archived_at']);
                $table->index(['record_type', 'record_id']);
            });
        }

        if (! Schema::hasTable('database_backups')) {
            Schema::create('database_backups', function (Blueprint $table) {
                $table->id();
                $table->foreignId('owner_user_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->enum('scope', ['platform', 'landlord']);
                $table->string('file_path', 500);
                $table->char('sha256', 64);
                $table->unsignedBigInteger('size_bytes');
                $table->enum('status', ['complete', 'failed', 'restored'])->default('complete');
                $table->text('failure_reason')->nullable();
                $table->timestamps();
                $table->index(['owner_user_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('database_restore_logs')) {
            Schema::create('database_restore_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('backup_id')->nullable()->constrained('database_backups')->nullOnDelete();
                $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
                $table->enum('scope', ['platform', 'landlord']);
                $table->enum('status', ['validated', 'completed', 'failed', 'cancelled']);
                $table->json('details')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['requested_by', 'created_at']);
            });
        }

        if (! Schema::hasTable('database_user_privileges')) {
            Schema::create('database_user_privileges', function (Blueprint $table) {
                $table->id();
                $table->string('mysql_username', 100);
                $table->string('database_name', 120);
                $table->string('table_name', 120)->nullable();
                $table->string('privilege_name', 60);
                $table->enum('action', ['grant', 'revoke']);
                $table->foreignId('changed_by')->constrained('users')->restrictOnDelete();
                $table->enum('status', ['completed', 'failed'])->default('completed');
                $table->text('result_message')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['mysql_username', 'database_name', 'created_at'], 'dbpriv_user_db_date_idx');
            });
        }

        if (! Schema::hasTable('landlord_deletion_requests')) {
            Schema::create('landlord_deletion_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('landlord_user_id')->unique()->constrained('users')->restrictOnDelete();
                $table->timestamp('last_activity_at')->nullable();
                $table->timestamp('warning_email_sent_at')->nullable();
                $table->timestamp('grace_period_started_at')->nullable();
                $table->timestamp('purge_eligible_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->enum('status', ['monitoring', 'warning_sent', 'grace_period', 'cancelled', 'pending_admin_review'])->default('monitoring');
                $table->boolean('purge_enabled')->default(false);
                $table->timestamps();
                $table->index(['status', 'purge_eligible_at']);
            });
        }

        if (! Schema::hasTable('test_reminder_previews')) {
            Schema::create('test_reminder_previews', function (Blueprint $table) {
                $table->id();
                $table->foreignId('landlord_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->date('preview_date');
                $table->json('preview_data');
                $table->timestamp('created_at')->useCurrent();
                $table->index(['landlord_id', 'preview_date', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        // Intentionally non-destructive; records and audit history are retained.
    }
};
