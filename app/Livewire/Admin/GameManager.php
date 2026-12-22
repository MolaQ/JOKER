<?php

namespace App\Livewire\Admin;

use App\Livewire\Concerns\FiltersList;
use App\Livewire\Concerns\ShowsToasts;
use App\Livewire\Concerns\SortsTable;
use App\Models\AuditLog;
use App\Models\Competition;
use App\Models\Game;
use App\Models\LeagueStanding;
use App\Models\RivalTeam;
use App\Models\Season;
use App\Models\Team;
use App\Models\Tournament;
use App\Services\ScheduleImporter;
use App\Services\StandingsCalculator;
use App\Support\DuplicateGames;
use App\Support\ThumbnailData;
use App\Support\Trash;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Throwable;

class GameManager extends Component
{
    use FiltersList, ShowsToasts, SortsTable, WithFileUploads, WithPagination;

    public bool $showModal = false;

    public ?int $editingId = null;

    public ?int $team_id = null;

    /** Druga nasza drużyna, gdy rywal też jest od nas (mecz pokaże się w obu kalendarzach). */
    public ?int $guest_team_id = null;

    public ?int $season_id = null;

    public ?int $competition_id = null;

    public string $kind = 'league';

    /** Skąd jest obecny wynik edytowanego meczu (ręcznie, strona związku, WZPS). */
    public ?string $resultSource = null;

    public ?int $tournament_id = null;

    public string $opponent = '';

    public ?int $opponent_team_id = null;

    /** Logo rywala spoza bazy (nowe, z edytora jak w panelu Rywale). */
    public $opponentLogo = null;

    /** Wariant logo rywala spoza bazy na ciemne tło. */
    public $opponentLogoLight = null;

    public ?string $existingOpponentLogo = null;

    public ?string $existingOpponentLogoLight = null;

    /** Zaznaczone: rywal spoza bazy (z logo) trafia do bazy rywali; puste: logo zostaje tylko przy tym meczu. */
    public bool $addRivalToBase = false;

    public bool $is_home = true;

    public string $game_date = '';

    public string $venue = '';

    public string $league = '';

    public string $status = 'scheduled';

    public ?int $home_score = null;

    public ?int $away_score = null;

    public ?int $home_points = null;

    public ?int $away_points = null;

    public string $sets_input = '';

    public string $match_report = '';

    public string $video_url = '';

    public string $mvp = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'status', except: '')]
    public string $statusFilter = '';

    #[Url(as: 'materialy', except: '')]
    public string $mediaFilter = '';

    #[Url(as: 'druzyna', except: '')]
    public string $teamFilter = '';

    #[Url(as: 'rodzaj', except: '')]
    public string $kindFilter = '';

    #[Url(as: 'miejsce', except: '')]
    public string $placeFilter = '';

    #[Url(as: 'wynik', except: '')]
    public string $resultFilter = '';

    #[Url(as: 'sezon', except: '')]
    public string $seasonFilter = '';

    /** Filtr wyniku z perspektywy naszej drużyny. */
    public const RESULT_FILTERS = [
        'win' => 'Wygrane',
        'loss' => 'Przegrane',
        'none' => 'Bez wyniku',
    ];

    /** Filtr materiałów meczu: wiadomość, wideo, galeria, relacja albo brak czegokolwiek. */
    public const MEDIA_FILTERS = [
        'wiadomosc' => 'Z wiadomością',
        'wideo' => 'Z wideo',
        'galeria' => 'Z galerią',
        'relacja' => 'Z relacją',
        'bez' => 'Bez żadnej wzmianki',
    ];

    protected function rules(): array
    {
        return [
            'team_id' => ['required', Rule::in(Team::managedBy(Auth::user())->pluck('id'))],
            'guest_team_id' => 'nullable|different:team_id|exists:teams,id',
            'season_id' => 'required|exists:seasons,id',
            'competition_id' => 'nullable|exists:competitions,id',
            'kind' => 'required|in:league,friendly,tournament',
            'tournament_id' => 'nullable|required_if:kind,tournament|exists:tournaments,id',
            'opponent' => 'required|string|max:255',
            'opponent_team_id' => 'nullable|exists:rival_teams,id',
            'opponentLogo' => 'nullable|image|max:2048',
            'opponentLogoLight' => 'nullable|image|max:2048',
            'addRivalToBase' => 'boolean',
            'is_home' => 'boolean',
            'game_date' => 'required|date',
            'venue' => 'nullable|string|max:255',
            'league' => 'nullable|string|max:255',
            'status' => 'required|in:scheduled,live,finished,cancelled',
            'home_score' => 'nullable|integer|min:0',
            'away_score' => 'nullable|integer|min:0',
            'home_points' => 'nullable|integer|min:0',
            'away_points' => 'nullable|integer|min:0',
            'sets_input' => 'nullable|string|max:1000',
            'match_report' => 'nullable|string',
            'video_url' => 'nullable|url',
            'mvp' => 'nullable|string|max:120',
        ];
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatedOpponentTeamId(): void
    {
        if ($this->opponent_team_id && $rivalTeam = RivalTeam::find($this->opponent_team_id)) {
            // Nazwa do kalendarza bez dopisku kategorii z bazy, np. „AZS Olsztyn (Kadet)” → „AZS Olsztyn”.
            $this->opponent = RivalTeam::nameWithoutCategory($rivalTeam->full_name);
        }

        $this->pickOnlyCompetition();
    }

    public function updatedTeamId(): void
    {
        $this->pickOnlyCompetition();
    }

    public function updatedSeasonId(): void
    {
        $this->pickOnlyCompetition();
    }

    public function updatedGuestTeamId(): void
    {
        $this->pickOnlyCompetition();
    }

    /**
     * Ligi do wyboru: z wybranego sezonu, w których gra nasza drużyna i rywal (z bazy albo nasza druga drużyna).
     * Gdy żadna nie pasuje (np. rywal jeszcze bez tabeli), wszystkie ligi sezonu; obecna liga meczu zawsze zostaje na liście.
     *
     * @return Collection<int, Competition>
     */
    public function availableCompetitions(): Collection
    {
        $seasonCompetitions = Competition::query()->with('teams')
            ->when($this->season_id, fn (Builder $query) => $query->where('season_id', $this->season_id))
            ->orderBy('name')
            ->get();

        $matching = $seasonCompetitions
            ->when($this->team_id, fn (Collection $list) => $list->filter(fn (Competition $competition) => $competition->teams->contains('id', $this->team_id)))
            ->when($this->opponent_team_id, function (Collection $list) {
                $rivalCompetitionIds = LeagueStanding::where('competitor_type', 'rival_team')->where('competitor_id', $this->opponent_team_id)->pluck('competition_id');

                return $list->filter(fn (Competition $competition) => $rivalCompetitionIds->contains($competition->id));
            })
            ->when($this->guest_team_id, fn (Collection $list) => $list->filter(fn (Competition $competition) => $competition->teams->contains('id', $this->guest_team_id)));

        $list = $matching->isNotEmpty() && ($this->team_id || $this->opponent_team_id || $this->guest_team_id) ? $matching : $seasonCompetitions;

        if ($this->competition_id && ! $list->contains('id', $this->competition_id) && $current = Competition::find($this->competition_id)) {
            $list->push($current);
        }

        return $list->values();
    }

    /**
     * Gdy do drużyny i rywala pasuje dokładnie jedna liga, wybiera się sama.
     */
    private function pickOnlyCompetition(): void
    {
        if ($this->kind !== Game::KIND_LEAGUE || ! $this->team_id || (! $this->opponent_team_id && ! $this->guest_team_id)) {
            return;
        }

        $list = $this->availableCompetitions();

        if ($list->count() === 1) {
            $this->competition_id = $list->first()->id;
        } elseif ($this->competition_id && ! $list->contains('id', $this->competition_id)) {
            $this->competition_id = null;
        }
    }

    public function removeOpponentLogo(): void
    {
        $this->managedGames()->whereKey($this->editingId)->update(['opponent_logo_path' => null]);
        $this->existingOpponentLogo = null;
    }

    public function removeOpponentLogoLight(): void
    {
        $this->managedGames()->whereKey($this->editingId)->update(['opponent_logo_light_path' => null]);
        $this->existingOpponentLogoLight = null;
    }

    /**
     * Obrazek, od którego zaczyna się wariant logo na ciemne tło: dopiero wybrane logo albo logo zapisane przy meczu.
     */
    private function lightSource(): ?string
    {
        if (! $this->showModal) {
            return null;
        }

        if ($this->opponentLogo && method_exists($this->opponentLogo, 'temporaryUrl')) {
            return $this->opponentLogo->temporaryUrl();
        }

        return $this->existingOpponentLogo ? ThumbnailData::src($this->existingOpponentLogo) : null;
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatingMediaFilter(): void
    {
        $this->resetPage();
    }

    public function updatingTeamFilter(): void
    {
        $this->resetPage();
    }

    /**
     * Mecze z wybranym rodzajem materiałów (albo bez żadnych: wiadomości, wideo, galerii i relacji).
     */
    private function applyMediaFilter(Builder $games): Builder
    {
        $hasVideo = fn (Builder $query) => $query->where(fn (Builder $video) => $video
            ->where(fn (Builder $url) => $url->whereNotNull('video_url')->where('video_url', '!=', ''))
            ->orWhereJsonLength('streams', '>', 0));
        $hasReport = fn (Builder $query) => $query->whereNotNull('match_report')->where('match_report', '!=', '');

        return match ($this->mediaFilter) {
            'wiadomosc' => $games->whereHas('articles'),
            'wideo' => $hasVideo($games),
            'galeria' => $games->whereHas('galleries'),
            'relacja' => $hasReport($games),
            // Warunki wprost (nie przez NOT), bo puste pola NULL dałyby w SQL wynik nieokreślony.
            'bez' => $games->whereDoesntHave('articles')
                ->whereDoesntHave('galleries')
                ->where(fn (Builder $url) => $url->whereNull('video_url')->orWhere('video_url', ''))
                ->where(fn (Builder $streams) => $streams->whereNull('streams')->orWhereJsonLength('streams', 0))
                ->where(fn (Builder $report) => $report->whereNull('match_report')->orWhere('match_report', '')),
            default => $games,
        };
    }

    public function openCreateModal(): void
    {
        $this->resetForm();
        $this->season_id = Season::current()->value('id');
        $this->showModal = true;
    }

    public function openEditModal(int $id): void
    {
        $game = $this->managedGames()->findOrFail($id);

        $this->editingId = $game->id;
        $this->team_id = $game->team_id;
        $this->guest_team_id = $game->guest_team_id;
        $this->season_id = $game->season_id;
        $this->competition_id = $game->competition_id;
        $this->resultSource = $game->result_source;
        $this->kind = $game->kind ?? Game::KIND_LEAGUE;
        $this->tournament_id = $game->tournament_id;
        $this->opponent = $game->opponent;
        $this->opponent_team_id = $game->opponent_team_id;
        $this->existingOpponentLogo = $game->opponent_logo_path;
        $this->existingOpponentLogoLight = $game->opponent_logo_light_path;
        $this->is_home = $game->is_home;
        $this->game_date = $game->game_date?->format('Y-m-d\TH:i');
        $this->venue = (string) $game->venue;
        $this->league = (string) $game->league;
        $this->status = $game->status;
        $this->home_score = $game->home_score;
        $this->away_score = $game->away_score;
        $this->home_points = $game->home_points;
        $this->away_points = $game->away_points;
        $this->sets_input = collect($game->sets_score ?? [])
            ->map(function ($set) {
                if (! is_array($set) || count($set) !== 2) {
                    return null;
                }

                return ((int) $set[0]).':'.((int) $set[1]);
            })
            ->filter()
            ->implode(', ');
        $this->match_report = (string) $game->match_report;
        $this->video_url = (string) $game->video_url;
        $this->mvp = (string) $game->mvp;

        $this->showModal = true;
    }

    public function save(): void
    {
        $validated = $this->validate();
        unset($validated['opponentLogo'], $validated['opponentLogoLight'], $validated['addRivalToBase']);
        $validated += $this->opponentLogoData($validated);
        $validated['mvp'] = trim((string) $validated['mvp']) ?: null;
        $this->applySetResults($validated);

        // Sparing i mecz turniejowy nie liczą się do tabeli ligowej.
        if ($validated['kind'] !== Game::KIND_LEAGUE) {
            $validated['competition_id'] = null;
        }

        if ($validated['kind'] !== Game::KIND_TOURNAMENT) {
            $validated['tournament_id'] = null;
        }

        if ($this->editingId) {
            $game = $this->managedGames()->findOrFail($this->editingId);
            $game->update($validated);

            if ($game->wasChanged(['home_score', 'away_score', 'sets_score', 'status'])) {
                // Wynik poprawiony ręcznie - import ze związku go nie nadpisze.
                $game->forceFill(['result_source' => Game::RESULT_MANUAL])->save();
            }

            $this->toast('Mecz został zaktualizowany.');
        } else {
            $game = Game::create($validated + ['result_source' => ($validated['home_score'] ?? null) !== null ? Game::RESULT_MANUAL : null]);
            $this->toast('Mecz został dodany.');
        }

        if ($game->competition_id && $competition = Competition::find($game->competition_id)) {
            StandingsCalculator::recalculate($competition);
        }

        $this->closeModal();
    }

    /**
     * Rywal spoza bazy: z polem „Dodaj rywala do bazy” zapisuje go (z logo) w bazie rywali i przypina do meczu,
     * bez niego logo zostaje tylko przy meczu.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function opponentLogoData(array &$validated): array
    {
        if ($validated['opponent_team_id'] ?? null) {
            return [];
        }

        $logo = $this->opponentLogo?->store('rival-teams', 'public');
        $logoLight = $this->opponentLogoLight?->store('rival-teams', 'public');

        if ($this->addRivalToBase && ! $this->guest_team_id) {
            $rival = RivalTeam::findByName($validated['opponent']) ?? RivalTeam::create(['full_name' => $validated['opponent']]);
            $rival->update(array_filter([
                'logo_path' => $rival->logo_path ?: ($logo ?: $this->existingOpponentLogo),
                'logo_light_path' => $rival->logo_light_path ?: ($logoLight ?: $this->existingOpponentLogoLight),
            ]));
            $validated['opponent_team_id'] = $rival->id;

            return ['opponent_logo_path' => null, 'opponent_logo_light_path' => null];
        }

        return array_filter([
            'opponent_logo_path' => $logo,
            'opponent_logo_light_path' => $logoLight,
        ]);
    }

    public function delete(int $id): void
    {
        $game = $this->managedGames()->findOrFail($id);
        $competitionId = $game->competition_id;
        Trash::delete($game);

        if ($competitionId && $competition = Competition::find($competitionId)) {
            StandingsCalculator::recalculate($competition);
        }

        $this->toast('Mecz trafił do kosza. Przywrócisz go w: System → Kosz.');
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->resetForm();
    }

    private function resetForm(): void
    {
        $this->editingId = null;
        $this->resultSource = null;
        $this->team_id = null;
        $this->guest_team_id = null;
        $this->season_id = null;
        $this->competition_id = null;
        $this->kind = Game::KIND_LEAGUE;
        $this->tournament_id = null;
        $this->opponent = '';
        $this->opponent_team_id = null;
        $this->reset('opponentLogo', 'opponentLogoLight', 'existingOpponentLogo', 'existingOpponentLogoLight', 'addRivalToBase');
        $this->is_home = true;
        $this->game_date = '';
        $this->venue = '';
        $this->league = '';
        $this->status = 'scheduled';
        $this->home_score = null;
        $this->away_score = null;
        $this->home_points = null;
        $this->away_points = null;
        $this->sets_input = '';
        $this->match_report = '';
        $this->video_url = '';
        $this->mvp = '';
        $this->resetErrorBag();
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function applySetResults(array &$validated): void
    {
        $setsInput = trim($this->sets_input);

        if ($setsInput === '') {
            return;
        }

        $parsedSets = $this->parseSetsScore($setsInput);

        if ($parsedSets === []) {
            return;
        }

        $homeSetsWon = 0;
        $awaySetsWon = 0;
        $homeSmallPoints = 0;
        $awaySmallPoints = 0;

        foreach ($parsedSets as [$homeSetPoints, $awaySetPoints]) {
            if ($homeSetPoints === $awaySetPoints) {
                throw ValidationException::withMessages([
                    'sets_input' => 'W secie nie może być remisu.',
                ]);
            }

            $homeSmallPoints += $homeSetPoints;
            $awaySmallPoints += $awaySetPoints;

            if ($homeSetPoints > $awaySetPoints) {
                $homeSetsWon++;
            } else {
                $awaySetsWon++;
            }
        }

        $validated['sets_score'] = $parsedSets;
        $validated['home_score'] = $homeSetsWon;
        $validated['away_score'] = $awaySetsWon;
        $validated['home_points'] = $homeSmallPoints;
        $validated['away_points'] = $awaySmallPoints;
        $validated['status'] = 'finished';
    }

    /**
     * @return array<int, array{0: int, 1: int}>
     */
    private function parseSetsScore(string $input): array
    {
        preg_match_all('/(\d{1,3})\s*[:\-]\s*(\d{1,3})/', $input, $matches, PREG_SET_ORDER);

        if ($matches === []) {
            throw ValidationException::withMessages([
                'sets_input' => 'Podaj sety w formacie np. 25:23, 22:25, 25:20.',
            ]);
        }

        /** @var array<int, array{0: int, 1: int}> $sets */
        $sets = [];

        foreach ($matches as $match) {
            $home = (int) $match[1];
            $away = (int) $match[2];

            if ($home < 0 || $away < 0) {
                throw ValidationException::withMessages([
                    'sets_input' => 'Wyniki setów muszą być dodatnie.',
                ]);
            }

            $sets[] = [$home, $away];
        }

        return $sets;
    }

    /**
     * Odblokowuje wynik wpisany ręcznie: od teraz import ze związku znów go aktualizuje.
     * Od razu próbuje pobrać oficjalny wynik.
     */
    public function restoreOfficialResult(): void
    {
        $game = $this->managedGames()->with('competition')->findOrFail($this->editingId);
        abort_unless($game->competition !== null, 422);

        $game->forceFill(['result_source' => null])->save();
        AuditLog::record('game.result_restored', 'Przywrócono wynik ze związku: '.$game->mediaLabel(), $game);

        try {
            app(ScheduleImporter::class)->sync($game->competition);
            $fetched = $game->fresh()->result_source !== null;
            $this->toast($fetched ? 'Pobrano wynik ze związku.' : 'Odblokowano. Wynik pojawi się przy najbliższym imporcie, gdy związek go poda.');
        } catch (Throwable $exception) {
            report($exception);
            $this->toast('Odblokowano. Nie udało się teraz połączyć ze stroną związku, wynik pobierze najbliższy import.');
        }

        $this->openEditModal($game->id);
    }

    /**
     * Mecze drużyn, którymi użytkownik zarządza (trener tylko swoich).
     */
    private function managedGames()
    {
        $teamIds = Auth::user()->managedTeamIds();

        return Game::query()->when($teamIds !== null, fn ($games) => $games->whereIn('team_id', $teamIds));
    }

    protected function filterDefaults(): array
    {
        return [
            'search' => '',
            'statusFilter' => '',
            'mediaFilter' => '',
            'teamFilter' => '',
            'kindFilter' => '',
            'placeFilter' => '',
            'resultFilter' => '',
            'seasonFilter' => '',
        ];
    }

    /**
     * Wynik z perspektywy naszej drużyny: wygrane, przegrane albo mecze bez wpisanego wyniku.
     */
    private function applyResultFilter(Builder $games): Builder
    {
        $ours = 'CASE WHEN is_home THEN home_score ELSE away_score END';
        $theirs = 'CASE WHEN is_home THEN away_score ELSE home_score END';

        return match ($this->resultFilter) {
            'win' => $games->whereNotNull('home_score')->whereNotNull('away_score')->whereRaw("{$ours} > {$theirs}"),
            'loss' => $games->whereNotNull('home_score')->whereNotNull('away_score')->whereRaw("{$ours} < {$theirs}"),
            'none' => $games->where(fn (Builder $q) => $q->whereNull('home_score')->orWhereNull('away_score')),
            default => $games,
        };
    }

    protected function sortableColumns(): array
    {
        return [
            'data' => 'game_date',
            'rodzaj' => 'kind',
            // Różnica setów z perspektywy naszej drużyny; mecze bez wyniku na końcu.
            'wynik' => fn ($q, $d) => $q->orderByRaw('home_score IS NULL')
                ->orderByRaw('(CASE WHEN is_home THEN home_score - away_score ELSE away_score - home_score END) '.$d),
            'druzyna' => fn ($q, $d) => $q->orderBy(Team::select('display_order')->whereColumn('teams.id', 'games.team_id'), $d),
            'przeciwnik' => 'opponent',
            'status' => 'status',
            'materialy' => fn ($q, $d) => $q->orderByRaw('(articles_count + galleries_count) '.$d),
        ];
    }

    protected function sortDescendingFirst(): array
    {
        return ['data', 'materialy', 'wynik'];
    }

    public function render()
    {
        $games = $this->applySort($this->applyMediaFilter($this->managedGames())
            ->with(['team', 'opponentTeam'])
            ->withCount(['articles', 'galleries'])
            ->when(trim($this->search) !== '', function (Builder $q) {
                $term = '%'.trim($this->search).'%';
                // Przeciwnik, hala, liga, kolejka albo nazwa naszej drużyny.
                $q->where(fn (Builder $w) => $w->where('opponent', 'like', $term)
                    ->orWhere('venue', 'like', $term)
                    ->orWhere('league', 'like', $term)
                    ->orWhere('round_label', 'like', $term)
                    ->orWhereHas('team', fn (Builder $team) => $team->where('name', 'like', $term))
                    ->orWhereHas('competition', fn (Builder $competition) => $competition->where('name', 'like', $term)));
            })
            ->when($this->statusFilter, fn ($q) => $q->where('status', $this->statusFilter))
            ->when($this->teamFilter, fn ($q) => $q->where('team_id', $this->teamFilter))
            ->when($this->kindFilter, fn ($q) => $q->where('kind', $this->kindFilter))
            ->when($this->placeFilter, fn ($q) => $q->where('is_home', $this->placeFilter === 'home'))
            ->when($this->seasonFilter, fn ($q) => $q->where('season_id', $this->seasonFilter))
            ->tap(fn (Builder $q) => $this->applyResultFilter($q))
            ->tap(fn (Builder $q) => $this->applyDateFilter($q, 'game_date'))
            ->orderBy('game_date', 'desc')
        )->paginate(15);

        $teams = Team::managedBy(Auth::user())->orderBy('display_order')->get();
        $seasons = Season::orderBy('start_date', 'desc')->get();
        $competitions = $this->showModal ? $this->availableCompetitions() : collect();
        $tournaments = Tournament::orderByDesc('start_date')->get();
        $rivalTeams = RivalTeam::orderBy('full_name')->get();

        return view('livewire.admin.game-manager', [
            'games' => $games,
            'teams' => $teams,
            'seasons' => $seasons,
            'competitions' => $competitions,
            'tournaments' => $tournaments,
            'rivalTeams' => $rivalTeams,
            'allTeams' => Team::orderBy('display_order')->get(['id', 'name']),
            'lightSource' => $this->lightSource(),
            'duplicateIds' => array_flip(DuplicateGames::gameIds(Auth::user())),
        ]);
    }
}
