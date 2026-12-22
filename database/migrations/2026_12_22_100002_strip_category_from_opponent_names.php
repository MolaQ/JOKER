<?php

use App\Models\RivalTeam;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kalendarz pokazuje teraz nazwę z pola „Przeciwnik (nazwa)”: w meczach bieżącego sezonu
     * usuwamy z niej dopisek kategorii z bazy rywali, np. „AZS Olsztyn (Kadet)” → „AZS Olsztyn”.
     */
    public function up(): void
    {
        if (! Schema::hasTable('games') || ! Schema::hasTable('seasons')) {
            return;
        }

        $seasonIds = DB::table('seasons')->where('is_current', true)->pluck('id');

        DB::table('games')->whereIn('season_id', $seasonIds)->where('opponent', 'like', '%)')
            ->get(['id', 'opponent'])
            ->each(function (object $game) {
                $name = RivalTeam::nameWithoutCategory((string) $game->opponent);

                if ($name !== '' && $name !== $game->opponent) {
                    DB::table('games')->where('id', $game->id)->update(['opponent' => $name]);
                }
            });
    }

    public function down(): void
    {
        //
    }
};
