<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Logo jednorazowego rywala, którego nie dopisujemy do bazy rywali: zapisane tylko przy meczu.
     */
    public function up(): void
    {
        if (Schema::hasTable('games') && ! Schema::hasColumn('games', 'opponent_logo_path')) {
            Schema::table('games', function (Blueprint $table) {
                $table->string('opponent_logo_path')->nullable()->after('opponent_team_id');
                $table->string('opponent_logo_light_path')->nullable()->after('opponent_logo_path');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('games', 'opponent_logo_path')) {
            Schema::table('games', function (Blueprint $table) {
                $table->dropColumn(['opponent_logo_path', 'opponent_logo_light_path']);
            });
        }
    }
};
