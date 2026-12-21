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
        Schema::create('talkgroups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('instance_id')->constrained()->cascadeOnDelete();
            // sdrtrunk's id for the alias. Not unique: a removed talkgroup keeps the id it had.
            $table->unsignedBigInteger('alias_id');
            $table->string('alias_list');
            $table->string('name');
            $table->string('alias_group')->nullable();
            $table->string('color', 7)->nullable();
            $table->string('icon')->nullable();
            $table->json('identifiers');
            // The identifiers as text, to show and to search by number
            $table->text('numbers');
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();

            $table->index(['instance_id', 'alias_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('talkgroups');
    }
};
