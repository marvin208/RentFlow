<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('amenities', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('slug', 120)->unique();
            $table->string('category', 60)->nullable();
            $table->timestamps();
        });

        Schema::create('property_amenities', function (Blueprint $table) {
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();
            $table->foreignId('amenity_id')->constrained()->restrictOnDelete();
            $table->primary(['property_id', 'amenity_id']);
        });

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained()->restrictOnDelete();
            $table->string('unit_number', 60);
            $table->string('unit_type', 40)->default('room');
            $table->string('floor_label', 30)->nullable();
            $table->decimal('bedrooms', 3, 1)->default(0);
            $table->decimal('bathrooms', 3, 1)->default(1);
            $table->decimal('floor_area_sqm', 9, 2)->nullable();
            $table->decimal('monthly_rent', 12, 2);
            $table->decimal('security_deposit', 12, 2)->default(0);
            $table->text('description')->nullable();
            $table->enum('status', ['available', 'reserved', 'occupied', 'maintenance', 'archived'])->default('available');
            $table->timestamps();
            $table->unique(['property_id', 'unit_number']);
            $table->index(['property_id', 'status']);
        });

        Schema::create('unit_amenities', function (Blueprint $table) {
            $table->foreignId('unit_id')->constrained()->cascadeOnDelete();
            $table->foreignId('amenity_id')->constrained()->restrictOnDelete();
            $table->primary(['unit_id', 'amenity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unit_amenities');
        Schema::dropIfExists('units');
        Schema::dropIfExists('property_amenities');
        Schema::dropIfExists('amenities');
    }
};
