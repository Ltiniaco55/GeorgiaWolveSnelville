<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When a player leaves the club. Active players (no date) are the quantity of
     * the family's subscription: a withdrawal lowers it by one.
     */
    public function up(): void
    {
        Schema::table('registration_players', function (Blueprint $table) {
            $table->timestamp('withdrawn_at')->nullable()->after('medical_notes');
        });
    }

    public function down(): void
    {
        Schema::table('registration_players', function (Blueprint $table) {
            $table->dropColumn('withdrawn_at');
        });
    }
};
