<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'last_activity_at')) {
                $table->timestamp('last_activity_at')->nullable();
            }
            if (! Schema::hasColumn('users', 'landlord_inactivity_warning_at')) {
                $table->timestamp('landlord_inactivity_warning_at')->nullable();
            }
            if (! Schema::hasColumn('users', 'landlord_inactivity_deactivate_at')) {
                $table->timestamp('landlord_inactivity_deactivate_at')->nullable();
            }
            if (! Schema::hasColumn('users', 'landlord_inactivity_warning_sent_at')) {
                $table->timestamp('landlord_inactivity_warning_sent_at')->nullable();
            }
            if (! Schema::hasColumn('users', 'landlord_deactivated_for_inactivity')) {
                $table->boolean('landlord_deactivated_for_inactivity')->default(false);
            }
            if (! Schema::hasColumn('users', 'landlord_inactivity_recovered_at')) {
                $table->timestamp('landlord_inactivity_recovered_at')->nullable();
            }
        });

        if (! Schema::hasTable('landlord_recovery_tokens')) {
            Schema::create('landlord_recovery_tokens', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
                $table->string('token_hash');
                $table->timestamp('expires_at')->index();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        // Lifecycle state and recovery history are retained by additive-only migrations.
    }
};
