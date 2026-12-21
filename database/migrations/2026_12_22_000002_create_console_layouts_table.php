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
        Schema::create('console_layouts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            // The width of each column, in cards
            $table->json('columns');
            // [{id, name, column: number of the column, cards: [talkgroup id]}]
            $table->json('groups');
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            // The layout in use, and the volume, side and mute of the cards
            $table->json('console_settings')->nullable()->after('disabled_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('console_settings');
        });

        Schema::dropIfExists('console_layouts');
    }
};
