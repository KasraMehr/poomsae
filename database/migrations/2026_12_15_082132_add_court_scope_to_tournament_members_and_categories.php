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
        Schema::table('tournament_user', function (Blueprint $table) {
            $table->foreignId('court_id')->nullable()->constrained('courts')->nullOnDelete();
        });
        Schema::table('categories', function (Blueprint $table) {
            $table->json('allowed_court_ids')->nullable();
        });
        DB::table('tournament_user')->where('role', 'operator')->whereNull('court_id')->get()->each(function ($membership): void {
            $courtId = DB::table('courts')->where('tournament_id', $membership->tournament_id)->orderBy('id')->value('id');
            if ($courtId !== null) {
                DB::table('tournament_user')->where('tournament_id', $membership->tournament_id)->where('user_id', $membership->user_id)->update(['court_id' => $courtId]);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn('allowed_court_ids');
        });
        Schema::table('tournament_user', function (Blueprint $table) {
            $table->dropConstrainedForeignId('court_id');
        });
    }
};
