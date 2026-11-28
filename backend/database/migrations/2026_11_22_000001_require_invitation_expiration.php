<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration {
    public function up(): void
    {
        // Kept as a no-op so existing migration histories remain intact. Invitation
        // codes do not expire; expires_at remains nullable legacy metadata.
    }

    public function down(): void
    {
        // No schema change to roll back.
    }
};
