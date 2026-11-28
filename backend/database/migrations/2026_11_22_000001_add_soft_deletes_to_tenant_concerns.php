<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('tenant_concerns') && ! Schema::hasColumn('tenant_concerns', 'deleted_at')) {
            Schema::table('tenant_concerns', function (Blueprint $table) {
                $table->softDeletes();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('tenant_concerns') && Schema::hasColumn('tenant_concerns', 'deleted_at')) {
            Schema::table('tenant_concerns', function (Blueprint $table) {
                $table->dropSoftDeletes();
            });
        }
    }
};
