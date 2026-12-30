<?php

use App\Livewire\Admin\FanMvpVotes;
use App\Livewire\FanMvpPanel;
use App\Models\FanMvpVote;
use App\Models\Game;
use App\Models\Player;
use App\Models\RivalTeam;
use App\Models\Season;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\User;
use App\Permission;
use App\Support\FanMvp;
use App\Support\SiteSettings;
use App\UserRole;
use Livewire\Livewire;

beforeEach(function () {
    $this->season = Season::create(['name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-06-30', 'is_current' => true]);
    $this->team = Team::create(['name' => 'Kadeci', 'slug' => 'kadeci', 'category' => 'youth']);
    $this->game = Game::factory()->create(['team_id' => $this->team->id, 'season_id' => $this->season->id, 'opponent' => 'MKS Kalisz', 'game_date' => now()->subHour(), 'status' => 'live']);
    $this->adam = Player::factory()->create(['team_id' => $this->team->id, 'first_name' => 'Adam', 'last_name' => 'Atakujący', 'is_active' => true]);
    $this->bartek = Player::factory()->create(['team_id' => $this->team->id, 'first_name' => 'Bartek', 'last_name' => 'Blokujący', 'is_active' => true]);
    $this->fan = User::factory()->create(['role' => UserRole::Fan, 'is_active' => true]);
});

test('guests see neither the voting nor the result', function () {
    $this->get(route('games.show', $this->game))->assertOk()->assertDontSee('kibicowskie-mvp', false)->assertDontSee('Atakujący');

    Livewire::test(FanMvpPanel::class, ['type' => 'game', 'id' => $this->game->id])->assertDontSee('Atakujący')->call('vote', $this->adam->id);

    expect(FanMvpVote::count())->toBe(0);
});

test('a logged in fan votes once and can change the vote while the window is open', function () {
    $this->actingAs($this->fan)->get(route('games.show', $this->game))->assertOk()->assertSee('kibicowskie-mvp', false)->assertSee('Atakujący')->assertDontSee('%</span>', false);

    Livewire::actingAs($this->fan)->test(FanMvpPanel::class, ['type' => 'game', 'id' => $this->game->id])
        ->call('vote', $this->adam->id)->assertSee('Twój głos')
        ->call('vote', $this->bartek->id);

    expect(FanMvpVote::count())->toBe(1)->and(FanMvp::votedFor($this->fan, $this->game))->toBe($this->bartek->id);
});

test('a parent can vote for their own child by default', function () {
    $parent = User::factory()->create(['role' => UserRole::Parent, 'is_active' => true]);
    $this->adam->guardians()->attach($parent->id);

    Livewire::actingAs($parent)->test(FanMvpPanel::class, ['type' => 'game', 'id' => $this->game->id])->assertDontSee('Nie można głosować na swoje dziecko')->assertSee('Atakujący');

    expect(FanMvp::vote($parent, $this->game, $this->adam->id))->toBeNull()
        ->and(FanMvp::votedFor($parent, $this->game))->toBe($this->adam->id);
});

test('a player cannot vote for himself and a parent cannot vote for their child when switched off', function () {
    app(SiteSettings::class)->set(['fan_mvp_parents_vote_own' => false]);
    $playerUser = User::factory()->create(['role' => UserRole::Fan, 'is_active' => true]);
    $this->adam->update(['user_id' => $playerUser->id]);
    $parent = User::factory()->create(['role' => UserRole::Parent, 'is_active' => true]);
    $this->adam->guardians()->attach($parent->id);

    expect(FanMvp::vote($playerUser, $this->game, $this->adam->id))->toContain('Nie można oddać głosu na samego siebie')
        ->and(FanMvp::vote($parent, $this->game, $this->adam->id))->toContain('Nie można głosować na swoje dziecko')
        ->and(FanMvp::vote($parent, $this->game, $this->bartek->id))->toBeNull()
        ->and(FanMvp::vote($playerUser, $this->game, $this->bartek->id))->toBeNull()
        ->and(FanMvpVote::where('player_id', $this->adam->id)->count())->toBe(0);

    Livewire::actingAs($parent)->test(FanMvpPanel::class, ['type' => 'game', 'id' => $this->game->id])->assertSee('Nie można głosować na swoje dziecko')->assertDontSee('Atakujący')->assertSee('Blokujący');
    Livewire::actingAs($playerUser)->test(FanMvpPanel::class, ['type' => 'game', 'id' => $this->game->id])->assertSee('Nie można oddać głosu na samego siebie')->assertDontSee('Atakujący');
    Livewire::actingAs($this->fan)->test(FanMvpPanel::class, ['type' => 'game', 'id' => $this->game->id])->assertDontSee('Nie można')->assertSee('Atakujący');
});

test('voting is closed before the match starts, after the configured window and for matches without a time', function () {
    $this->game->update(['game_date' => now()->addHour()]);
    expect(FanMvp::state($this->game->fresh()))->toBe('before')->and(FanMvp::vote($this->fan, $this->game->fresh(), $this->adam->id))->not->toBeNull();

    $this->game->update(['game_date' => now()->subHours(5)]);
    expect(FanMvp::state($this->game->fresh()))->toBe('closed')->and(FanMvp::vote($this->fan, $this->game->fresh(), $this->adam->id))->not->toBeNull();

    app(SiteSettings::class)->set(['fan_mvp_hours' => '6']);
    expect(FanMvp::state($this->game->fresh()))->toBe('open');

    $this->game->update(['game_date' => now()->startOfDay()]);
    expect(FanMvp::state($this->game->fresh()))->toBe('off');
});

test('the result shows only after the voting ends, as percentages', function () {
    $second = User::factory()->create(['role' => UserRole::Fan, 'is_active' => true]);
    $third = User::factory()->create(['role' => UserRole::Fan, 'is_active' => true]);
    FanMvp::vote($this->fan, $this->game, $this->adam->id);
    FanMvp::vote($second, $this->game, $this->adam->id);
    FanMvp::vote($third, $this->game, $this->bartek->id);

    Livewire::actingAs($this->fan)->test(FanMvpPanel::class, ['type' => 'game', 'id' => $this->game->id])->assertDontSee('67%');
    expect(FanMvp::winners($this->game))->toBeEmpty();

    $this->travel(4)->hours();

    Livewire::actingAs($this->fan)->test(FanMvpPanel::class, ['type' => 'game', 'id' => $this->game->id])->assertSee('67%')->assertSee('33%')->assertSee('★ MVP');
    expect(FanMvp::winners($this->game)->pluck('player.id')->all())->toBe([$this->adam->id]);

    $this->actingAs($this->fan)->get(route('players.show', $this->adam))->assertOk()->assertSee('fan-mvp-badge', false);
    auth()->logout();
    $this->get(route('players.show', $this->adam))->assertOk()->assertDontSee('fan-mvp-badge', false);
});

test('an admin removes a player and the title passes to the next one', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $second = User::factory()->create(['role' => UserRole::Fan, 'is_active' => true]);
    FanMvp::vote($this->fan, $this->game, $this->adam->id);
    FanMvp::vote($second, $this->game, $this->adam->id);
    FanMvp::vote($admin, $this->game, $this->bartek->id);

    Livewire::actingAs($this->fan)->test(FanMvpPanel::class, ['type' => 'game', 'id' => $this->game->id])->call('exclude', $this->adam->id);
    expect(FanMvp::candidates($this->game))->toHaveCount(2);

    $this->travel(4)->hours();

    Livewire::actingAs($admin)->test(FanMvpPanel::class, ['type' => 'game', 'id' => $this->game->id])->assertSee('Usuń z głosowania')->call('exclude', $this->adam->id);

    expect(FanMvp::winners($this->game)->pluck('player.id')->all())->toBe([$this->bartek->id])
        ->and(FanMvp::winsFor($this->adam))->toBeEmpty()
        ->and(FanMvp::winsFor($this->bartek))->toHaveCount(1);
});

test('removing a player during the voting gives the votes back to fans', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    FanMvp::vote($this->fan, $this->game, $this->adam->id);

    Livewire::actingAs($admin)->test(FanMvpPanel::class, ['type' => 'game', 'id' => $this->game->id])->call('exclude', $this->adam->id);

    expect(FanMvpVote::count())->toBe(0)
        ->and(FanMvp::vote($this->fan, $this->game, $this->adam->id))->not->toBeNull()
        ->and(FanMvp::vote($this->fan, $this->game, $this->bartek->id))->toBeNull();
});

test('the module can be switched off globally and for a single match', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);

    Livewire::actingAs($admin)->test(FanMvpPanel::class, ['type' => 'game', 'id' => $this->game->id])->call('toggleDisabled');
    expect(FanMvp::state($this->game))->toBe('off');
    $this->actingAs($this->fan)->get(route('games.show', $this->game))->assertOk()->assertDontSee('kibicowskie-mvp', false);

    Livewire::actingAs($admin)->test(FanMvpPanel::class, ['type' => 'game', 'id' => $this->game->id])->call('toggleDisabled');
    expect(FanMvp::state($this->game))->toBe('open');

    app(SiteSettings::class)->set(['fan_mvp_enabled' => false]);
    expect(FanMvp::state($this->game))->toBe('off');
    $this->actingAs($admin)->get(route('games.show', $this->game))->assertOk()->assertDontSee('kibicowskie-mvp', false);
});

test('the home page shows the voting banner only to logged in users', function () {
    $this->get(route('home'))->assertOk()->assertDontSee('Zagłosuj');
    $this->actingAs($this->fan)->get(route('home'))->assertOk()->assertSee('Zagłosuj');
});

test('a manager adds a player from outside the roster and fans can vote for him', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $juniors = Team::create(['name' => 'Juniorzy', 'slug' => 'juniorzy', 'category' => 'youth']);
    $guest = Player::factory()->create(['team_id' => $juniors->id, 'first_name' => 'Gustaw', 'last_name' => 'Gościnny', 'is_active' => true]);

    expect(FanMvp::vote($this->fan, $this->game, $guest->id))->not->toBeNull();

    Livewire::actingAs($this->fan)->test(FanMvpPanel::class, ['type' => 'game', 'id' => $this->game->id])->set('extraPlayerId', (string) $guest->id)->call('addPlayer');
    expect(FanMvp::candidates($this->game)->contains('id', $guest->id))->toBeFalse();

    Livewire::actingAs($admin)->test(FanMvpPanel::class, ['type' => 'game', 'id' => $this->game->id])->assertSee('Gościnny Gustaw')->set('extraPlayerId', (string) $guest->id)->call('addPlayer');

    expect(FanMvp::candidates($this->game)->contains('id', $guest->id))->toBeTrue()
        ->and(FanMvp::vote($this->fan, $this->game, $guest->id))->toBeNull();
});

test('the separate permission lets a trainer manage voting only for own teams', function () {
    $trainer = User::factory()->create(['role' => UserRole::Trainer, 'is_active' => true]);
    $other = Team::create(['name' => 'Juniorzy', 'slug' => 'juniorzy', 'category' => 'youth']);
    $otherGame = Game::factory()->create(['team_id' => $other->id, 'season_id' => $this->season->id, 'game_date' => now()->subHour(), 'status' => 'live']);
    $this->team->update(['trainer_id' => $trainer->id]);

    expect($trainer->hasPermission(Permission::FanMvp))->toBeTrue()
        ->and(FanMvp::canManage($trainer, $this->game->fresh()))->toBeTrue()
        ->and(FanMvp::canManage($trainer, $otherGame))->toBeFalse()
        ->and(FanMvp::canManage($this->fan, $this->game))->toBeFalse();
});

test('the team page shows the season ranking only to logged in users', function () {
    FanMvp::vote($this->fan, $this->game, $this->adam->id);
    $this->travel(4)->hours();

    expect(FanMvp::ranking($this->team, $this->season)->map(fn ($row) => [$row['player']->id, $row['wins']])->all())->toBe([[$this->adam->id, 1]]);

    $this->actingAs($this->fan)->get(route('teams.show', $this->team))->assertOk()->assertSee('fan-mvp-title', false);
    app(SiteSettings::class)->set(['fan_mvp_ranking' => false]);
    $this->actingAs($this->fan)->get(route('teams.show', $this->team))->assertOk()->assertDontSee('fan-mvp-title', false);
    app(SiteSettings::class)->set(['fan_mvp_ranking' => true]);
    auth()->logout();
    $this->get(route('teams.show', $this->team))->assertOk()->assertDontSee('fan-mvp-title', false);
});

test('switching the player badge off hides the count on the profile but keeps the result on the match page', function () {
    FanMvp::vote($this->fan, $this->game, $this->adam->id);
    $this->travel(4)->hours();
    app(SiteSettings::class)->set(['fan_mvp_player_badge' => false]);

    $this->actingAs($this->fan)->get(route('players.show', $this->adam))->assertOk()->assertDontSee('fan-mvp-badge', false);
    $this->actingAs($this->fan)->get(route('games.show', $this->game))->assertOk()->assertSee('★ MVP');
});

test('voting by players can be switched off so only fans and parents vote', function () {
    $playerUser = User::factory()->create(['role' => UserRole::Fan, 'is_active' => true]);
    $this->adam->update(['user_id' => $playerUser->id]);
    $roleOnly = User::factory()->create(['role' => UserRole::Player, 'is_active' => true]);
    $parent = User::factory()->create(['role' => UserRole::Parent, 'is_active' => true]);

    expect(FanMvp::vote($playerUser, $this->game, $this->bartek->id))->toBeNull();

    app(SiteSettings::class)->set(['fan_mvp_players_vote' => false]);

    expect(FanMvp::vote($playerUser, $this->game, $this->bartek->id))->toContain('Zawodnicy nie głosują')
        ->and(FanMvp::vote($roleOnly, $this->game, $this->bartek->id))->toContain('Zawodnicy nie głosują')
        ->and(FanMvp::vote($parent, $this->game, $this->bartek->id))->toBeNull()
        ->and(FanMvp::vote($this->fan, $this->game, $this->adam->id))->toBeNull()
        ->and(FanMvpVote::where('user_id', $roleOnly->id)->exists())->toBeFalse();

    Livewire::actingAs($roleOnly)->test(FanMvpPanel::class, ['type' => 'game', 'id' => $this->game->id])
        ->assertSee('Zawodnicy nie głosują')->assertSee('Blokujący')->call('vote', $this->bartek->id);

    expect(FanMvpVote::where('user_id', $roleOnly->id)->exists())->toBeFalse();

    // Głos zawodnika oddany przed wyłączeniem nie liczy się do wyniku.
    $this->travel(5)->hours();
    $results = FanMvp::results($this->game)->keyBy(fn ($row) => $row['player']->id);
    expect($results[$this->bartek->id]['votes'])->toBe(1)->and($results[$this->adam->id]['votes'])->toBe(1);
});

test('only an admin sees who voted for whom', function () {
    $this->fan->update(['name' => 'Kibic Kowalski']);
    FanMvp::vote($this->fan, $this->game, $this->adam->id);
    $trainer = User::factory()->create(['role' => UserRole::Trainer, 'is_active' => true]);
    $this->team->update(['trainer_id' => $trainer->id]);

    Livewire::actingAs(User::factory()->admin()->create())->test(FanMvpPanel::class, ['type' => 'game', 'id' => $this->game->id])
        ->assertSee('Kto na kogo głosował')->assertSee('Kibic Kowalski')->assertSee('Adam Atakujący');

    Livewire::actingAs($trainer->fresh())->test(FanMvpPanel::class, ['type' => 'game', 'id' => $this->game->id])
        ->assertSee('Zarządzanie')->assertDontSee('Kto na kogo głosował')->assertDontSee('Kibic Kowalski');
});

test('the admin panel lists who voted for whom in every match', function () {
    $this->fan->update(['name' => 'Kibic Nowak']);
    FanMvp::vote($this->fan, $this->game, $this->bartek->id);

    $this->actingAs(User::factory()->admin()->create())->get(route('admin.fan-mvp.index'))->assertOk()->assertSee('Głosy MVP kibiców');
    Livewire::test(FanMvpVotes::class)
        ->assertSee('Głosy: 1')->assertSee('prowadzi Bartek Blokujący')->assertDontSee('Kibic Nowak')
        ->call('toggle', 'game-'.$this->game->id)
        ->assertSee('Kibic Nowak');

    $trainer = User::factory()->create(['role' => UserRole::Trainer, 'is_active' => true]);
    $this->actingAs($trainer)->get(route('admin.fan-mvp.index'))->assertForbidden();
});

test('w meczu turnieju rozpoczętym przed godziną z harmonogramu można głosować od razu, także w trakcie remisu', function () {
    $tournament = Tournament::create(['name' => 'Memoriał', 'start_date' => today()->toDateString(), 'has_page' => true]);
    $category = $tournament->categories()->create(['name' => 'Kadeci', 'display_order' => 0]);
    $own = $category->participants()->create(['competitor_type' => 'team', 'competitor_id' => $this->team->id]);
    $rival = $category->participants()->create(['competitor_type' => 'rival_team', 'competitor_id' => RivalTeam::create(['full_name' => 'Sparta'])->id]);
    // Turniej idzie szybciej: stolik rozpoczął mecz z godziną planowaną, która jeszcze nie minęła.
    $match = $category->matches()->create(['stage' => 'group', 'home_participant_id' => $own->id, 'away_participant_id' => $rival->id, 'starts_at' => now()->addMinutes(40), 'court' => 'Boisko 1']);

    expect(FanMvp::state($match->fresh()))->toBe('before');

    $match->update(['is_live' => true, 'sets_score' => [[25, 20], [20, 25]], 'home_sets' => 1, 'away_sets' => 1]);

    expect(FanMvp::state($match->fresh()))->toBe('open')
        ->and(FanMvp::vote($this->fan, $match->fresh(), $this->adam->id))->toBeNull()
        ->and(FanMvp::openNow()->pluck('url')->all())->toContain(route('tournaments.matches.show', [$tournament, $match]).'#kibicowskie-mvp');

    $this->actingAs($this->fan)->get(route('tournaments.matches.show', [$tournament, $match]))->assertOk()->assertSee('kibicowskie-mvp', false)->assertSee('Atakujący');
});
