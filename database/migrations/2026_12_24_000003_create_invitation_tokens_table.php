<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Apart from the password reset tokens, so that neither can be used as the other
        Schema::create('invitation_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        // Invitations that were sent and not accepted yet keep working
        $pending = DB::table('password_reset_tokens')
            ->whereIn('email', DB::table('users')->whereNull('activated_at')->select('email'))
            ->get();

        foreach ($pending as $token) {
            DB::table('invitation_tokens')->insert((array) $token);
            DB::table('password_reset_tokens')->where('email', $token->email)->delete();
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('invitation_tokens');
    }
};
