<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('instances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('url');
            $table->text('api_token');
            $table->boolean('enabled')->default(true);
            $table->string('status')->default('offline');
            $table->string('status_detail')->nullable();
            // When the relay observed the status, in epoch milliseconds, so that a late job can't replace a newer one
            $table->unsignedBigInteger('status_observed_at')->default(0);
            $table->timestamp('last_seen_at')->nullable();
            $table->string('sdrtrunk_version')->nullable();
            $table->timestamp('directory_synced_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('instances');
    }
};
