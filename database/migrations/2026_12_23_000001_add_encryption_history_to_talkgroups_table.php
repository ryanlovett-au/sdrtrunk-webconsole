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
        Schema::table('talkgroups', function (Blueprint $table) {
            // What the relay learned about whether the talkgroup is normally encrypted, see App\Relay\EncryptionHistory
            $table->boolean('normally_encrypted')->default(false)->after('numbers');
            $table->unsignedTinyInteger('encrypted_streak')->default(0)->after('normally_encrypted');
            $table->unsignedTinyInteger('clear_streak')->default(0)->after('encrypted_streak');
            $table->unsignedBigInteger('encryption_observed_at')->default(0)->after('clear_streak');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('talkgroups', function (Blueprint $table) {
            $table->dropColumn(['normally_encrypted', 'encrypted_streak', 'clear_streak', 'encryption_observed_at']);
        });
    }
};
