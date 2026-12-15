<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bouts', function (Blueprint $table): void {
            $table->unsignedInteger('queue_sequence')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bouts', function (Blueprint $table): void {
            $table->dropColumn('queue_sequence');
        });
    }
};
