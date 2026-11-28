<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('leases', function (Blueprint $table) {
            $table->enum('status', ['invitation_pending', 'scheduled', 'active', 'ended', 'cancelled'])->default('invitation_pending')->change();
        });
    }

    public function down(): void
    {
        DB::table('leases')->where('status', 'scheduled')->update(['status' => 'active']);
        Schema::table('leases', function (Blueprint $table) {
            $table->enum('status', ['invitation_pending', 'active', 'ended', 'cancelled'])->default('invitation_pending')->change();
        });
    }
};
