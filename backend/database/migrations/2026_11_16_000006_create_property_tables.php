<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('properties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landlord_id')->constrained('users')->restrictOnDelete();
            $table->string('name', 160);
            $table->string('slug', 190)->unique();
            $table->string('property_type', 40)->default('rooms');
            $table->text('description')->nullable();
            $table->string('address_line_1', 190);
            $table->string('address_line_2', 190)->nullable();
            $table->string('barangay', 120)->nullable();
            $table->string('city', 120);
            $table->string('province', 120);
            $table->string('postal_code', 20)->nullable();
            $table->char('country_code', 2)->default('PH');
            $table->enum('status', ['draft', 'published', 'archived'])->default('draft');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['landlord_id', 'status']);
            $table->index(['status', 'city']);
        });

        Schema::create('property_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('storage_path', 500);
            $table->string('original_name')->nullable();
            $table->string('alt_text')->nullable();
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_cover')->default(false);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['property_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_images');
        Schema::dropIfExists('properties');
    }
};
