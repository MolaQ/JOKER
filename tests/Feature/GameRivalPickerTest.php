<?php

use App\Livewire\Admin\GameManager;
use App\Models\Competition;
use App\Models\Game;
use App\Models\LeagueStanding;
use App\Models\RivalTeam;
use App\Models\Season;
use App\Models\Team;
use App\Models\User;
use App\Support\MissingLogos;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->admin()->create());
    $this->season = Season::factory()->current()->create();
    $this->team = Team::factory()->create(['name' => 'Kadeci']);
});

test('picking a rival from the base fills its name without the category and the only matching league', function () {
    $rival = RivalTeam::factory()->create(['full_name' => 'AZS Olsztyn (Kadet)', 'short_name' => null]);
    $league = Competition::factory()->create(['season_id' => $this->season->id, 'name' => 'Liga kadetów']);
    $other = Competition::factory()->create(['season_id' => $this->season->id, 'name' => 'III liga']);
    $league->teams()->attach($this->team);
    $other->teams()->attach($this->team);
    LeagueStanding::factory()->create(['competition_id' => $league->id, 'season_id' => $this->season->id, 'competitor_type' => 'rival_team', 'competitor_id' => $rival->id]);

    Livewire::test(GameManager::class)
        ->call('openCreateModal')
        ->assertSet('season_id', $this->season->id)
        ->set('team_id', $this->team->id)
        ->set('opponent_team_id', $rival->id)
        ->assertSet('opponent', 'AZS Olsztyn')
        ->assertSet('competition_id', $league->id)
        ->set('game_date', '2026-12-28T17:00')
        ->call('save')
        ->assertHasNoErrors();

    $game = Game::firstOrFail();

    expect($game->opponentDisplayName())->toBe('AZS Olsztyn')
        ->and($game->opponentShortName())->toBe('AZS Olsztyn');
});

test('a one-off rival keeps its logo only with the game', function () {
    Storage::fake('public');

    Livewire::test(GameManager::class)
        ->call('openCreateModal')
        ->set('team_id', $this->team->id)
        ->set('opponent', 'UKS Gość Jednorazowy')
        ->set('kind', 'friendly')
        ->set('game_date', '2026-12-28T17:00')
        ->set('opponentLogo', UploadedFile::fake()->image('logo.png'))
        ->call('save')
        ->assertHasNoErrors();

    $game = Game::firstOrFail();

    expect(RivalTeam::count())->toBe(0)
        ->and($game->opponent_logo_path)->not->toBeNull()
        ->and($game->opponentLogoPath())->toBe($game->opponent_logo_path)
        ->and(MissingLogos::upcoming())->toBeEmpty();
    Storage::disk('public')->assertExists($game->opponent_logo_path);
});

test('a one-off rival with the checkbox goes to the rival base with its logo', function () {
    Storage::fake('public');

    Livewire::test(GameManager::class)
        ->call('openCreateModal')
        ->set('team_id', $this->team->id)
        ->set('opponent', 'UKS Nowy Rywal')
        ->set('kind', 'friendly')
        ->set('game_date', '2026-12-28T17:00')
        ->set('opponentLogo', UploadedFile::fake()->image('logo.png'))
        ->set('addRivalToBase', true)
        ->call('save')
        ->assertHasNoErrors();

    $game = Game::firstOrFail();
    $rival = RivalTeam::firstOrFail();

    expect($rival->full_name)->toBe('UKS Nowy Rywal')
        ->and($rival->logo_path)->not->toBeNull()
        ->and($game->opponent_team_id)->toBe($rival->id)
        ->and($game->opponent_logo_path)->toBeNull();
});

test('the name without category strips only the trailing bracket', function () {
    expect(RivalTeam::nameWithoutCategory('AZS Olsztyn (Kadet)'))->toBe('AZS Olsztyn')
        ->and(RivalTeam::nameWithoutCategory('MKS (Piła) Juniorzy'))->toBe('MKS (Piła) Juniorzy')
        ->and(RivalTeam::nameWithoutCategory('(Kadet)'))->toBe('(Kadet)');
});
