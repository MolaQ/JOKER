<?php

namespace App\Models;

use App\Models\Concerns\HasMatchMedia;
use App\Models\Concerns\Likeable;
use App\Services\ScheduleImporter;
use App\Support\SiteSettings;
use Database\Factories\GameFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Game extends Model
{
    /** Skąd pochodzi wynik (kolumna result_source, maks. 16 znaków). */
    public const RESULT_MANUAL = 'manual';

    public const RESULT_SITE = 'ws';

    public const RESULT_WZPS = 'wzps';

    /** Rodzaje meczów: ligowy, towarzyski (sparing) i rozegrany w ramach turnieju. */
    public const KIND_LEAGUE = 'league';

    public const KIND_FRIENDLY = 'friendly';

    public const KIND_TOURNAMENT = 'tournament';

    /** @var array<string, string> */
    public const KINDS = [self::KIND_LEAGUE => 'Ligowy', self::KIND_FRIENDLY => 'Sparing', self::KIND_TOURNAMENT => 'Turniejowy'];

    /** @use HasFactory<GameFactory> */
    use HasFactory, HasMatchMedia, Likeable;

    protected $fillable = [
        'team_id',
        'guest_team_id',
        'season_id',
        'competition_id',
        'external_id',
        'opponent',
        'opponent_team_id',
        'opponent_logo_path',
        'opponent_logo_light_path',
        'is_home',
        'game_date',
        'venue',
        'league',
        'round_label',
        'kind',
        'tournament_id',
        'status',
        'home_score',
        'away_score',
        'home_points',
        'away_points',
        'sets_score',
        'result_source',
        'result_note',
        'match_report',
        'video_url',
        'mvp',
    ];

    protected function casts(): array
    {
        return [
            'game_date' => 'datetime',
            'is_home' => 'boolean',
            'sets_score' => 'array',
        ];
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function season(): BelongsTo
    {
        return $this->belongsTo(Season::class);
    }

    public function competition(): BelongsTo
    {
        return $this->belongsTo(Competition::class);
    }

    /**
     * Druga nasza drużyna w meczu (rywal też jest od nas, np. kadeci jako gość w III lidze).
     */
    public function guestTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'guest_team_id');
    }

    /**
     * Mecze drużyny: jej własne i te, w których gra jako nasz rywal.
     */
    public function scopeForTeam($query, int $teamId)
    {
        return $query->where(fn ($games) => $games->where('games.team_id', $teamId)->orWhere('games.guest_team_id', $teamId));
    }

    /**
     * Rywal, który też jest naszą drużyną: wpisany w meczu albo rozpoznany po nazwie z drużyn rozgrywek
     * (np. „LOMS Joker Piła II” = kadeci, gdy tak ich nazwano w Rozgrywkach).
     */
    public function ownOpponentTeam(): ?Team
    {
        if ($this->guest_team_id) {
            return $this->guestTeam;
        }

        if (! $this->competition || blank($this->opponent)) {
            return null;
        }

        $key = ScheduleImporter::key($this->opponent);

        return $this->competition->teams->first(fn (Team $team) => $team->id !== $this->team_id && collect(preg_split('/[;\n]+/', (string) $team->pivot?->external_name) ?: [])
            ->push($team->pivot?->display_name, $team->name)
            ->filter()
            ->contains(fn (string $name) => ScheduleImporter::key(trim($name)) === $key));
    }

    /**
     * Herb rywala: z bazy rywali, logo wgrane przy samym meczu (jednorazowy rywal spoza bazy),
     * a gdy rywal to nasza drużyna albo inna drużyna klubu - herb klubu.
     */
    public function opponentLogoPath(): ?string
    {
        return $this->opponentTeam?->logoPath()
            ?? ($this->opponent_logo_path ?: null)
            ?? $this->ownOpponentTeam()?->logoPath()
            ?? (collect([$this->opponent])->filter()->contains(fn (string $name) => Str::contains(ScheduleImporter::key($name), app(SiteSettings::class)->clubNameKeys()))
                ? (app(SiteSettings::class)->get('logo') ?: asset('img/logo-256.webp'))
                : null);
    }

    /**
     * Logo rywala na ciemne tło: z bazy rywali albo wgrane przy samym meczu.
     */
    public function opponentLogoLightPath(): ?string
    {
        return $this->opponentTeam?->logoLightPath() ?? ($this->opponent_logo_light_path ?: null);
    }

    public function involvesTeam(?Team $team): bool
    {
        return $team !== null && in_array($team->id, [$this->team_id, $this->guest_team_id], true);
    }

    public function opponentTeam(): BelongsTo
    {
        return $this->belongsTo(RivalTeam::class, 'opponent_team_id');
    }

    /**
     * Nazwa przeciwnika do wyświetlenia: z pola „Przeciwnik (nazwa)”, a gdy puste - pełna nazwa drużyny z bazy rywali.
     * Nazwa w bazie bywa z dopiskiem kategorii („AZS Olsztyn (Kadet)”), w meczu wpisujemy ją bez niego.
     */
    public function opponentDisplayName(): string
    {
        return filled($this->opponent) ? $this->opponent : (string) $this->opponentTeam?->full_name;
    }

    /**
     * Krótka nazwa (np. w kalendarzu): skrót ustawiony w bazie rywali, a bez niego nazwa z meczu.
     */
    public function opponentShortName(): string
    {
        return $this->opponentTeam?->short_name ?: $this->opponentDisplayName();
    }

    /**
     * Liczba setów wygranych/przegranych przez naszą drużynę w tym meczu.
     *
     * @return array{0: int, 1: int}|null
     */
    public function ourSetsResult(): ?array
    {
        if (is_null($this->home_score) || is_null($this->away_score)) {
            return null;
        }

        return $this->is_home
            ? [$this->home_score, $this->away_score]
            : [$this->away_score, $this->home_score];
    }

    /**
     * Mecz dwóch drużyn z naszymi zawodnikami (np. KS ASBL Piła - LOMS Joker Piła).
     */
    public function isClubDerby(): bool
    {
        $site = app(SiteSettings::class);
        $keys = $site->clubNameKeys();

        if (! $site['module_derby'] || $keys === []) {
            return false;
        }

        return collect([$this->opponentTeam?->full_name, $this->opponent])
            ->filter()
            ->contains(fn (string $name): bool => Str::contains(ScheduleImporter::key($name), $keys));
    }

    /**
     * Wynik zakończonego meczu z naszej strony: 'win', 'loss' albo 'derby' (wygrała pilska siatkówka).
     */
    public function outcome(): ?string
    {
        $result = $this->ourSetsResult();

        if (! $result || ! $this->isFinished()) {
            return null;
        }

        return match (true) {
            $this->isClubDerby() => 'derby',
            $result[0] > $result[1] => 'win',
            default => 'loss',
        };
    }

    /**
     * Podpis naszej drużyny ustawiony w rozgrywkach meczu (nazwa klubu + plakietka drużyny).
     *
     * @return array{name: string, badge: ?string}
     */
    public function ourLabel(): array
    {
        if ($this->competition) {
            return $this->competition->teamLabel($this->team);
        }

        return ['name' => app(SiteSettings::class)['club_name'], 'badge' => $this->team?->name];
    }

    public function articles(): BelongsToMany
    {
        return $this->belongsToMany(Article::class);
    }

    /**
     * Najnowszy opublikowany artykuł o meczu (wymaga załadowanej relacji articles).
     */
    public function latestArticle(): ?Article
    {
        return $this->articles
            ->filter(fn (Article $article): bool => $article->isPublished())
            ->sortByDesc('published_at')
            ->first();
    }

    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }

    public function isFriendly(): bool
    {
        return $this->kind === self::KIND_FRIENDLY;
    }

    /**
     * Nazwa rozgrywek do opisu meczu: liga, „Sparing” albo nazwa turnieju.
     */
    public function competitionLabel(): ?string
    {
        return match (true) {
            $this->kind === self::KIND_FRIENDLY => __('Sparing'),
            $this->tournament_id !== null => $this->tournament?->fullName() ?? __('Turniej'),
            default => $this->competition?->name ?? $this->league,
        };
    }

    public function comments(): HasMany
    {
        return $this->hasMany(GameComment::class);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(GamePhoto::class);
    }

    public function approvedComments(): HasMany
    {
        return $this->hasMany(GameComment::class)->where('is_approved', true);
    }

    public function scopeUpcoming($query)
    {
        return $query->where('game_date', '>', now())
            ->where('status', 'scheduled')
            ->orderBy('game_date');
    }

    public function scopeFinished($query)
    {
        return $query->where('status', 'finished')
            ->orderBy('game_date', 'desc');
    }

    /**
     * Data i godzina meczu do wyświetlenia. Mecze z importu bez podanej godziny mają 00:00.
     */
    public function kickoffLabel(string $dateFormat = 'D, d M'): string
    {
        if (! $this->game_date) {
            return __('Termin do ustalenia');
        }

        $time = $this->game_date->format('H:i');

        return $this->game_date->translatedFormat($dateFormat).' · '.($time === '00:00' ? __('godz. do ustalenia') : $time);
    }

    /**
     * Gospodarze i goście w kolejności z boiska, np. „LOMS Joker Piła – MKS Kalisz”.
     *
     * @return array{0: string, 1: string}
     */
    public function sidesNames(): array
    {
        $ours = $this->ourLabel()['name'];
        $opponent = (string) $this->opponentDisplayName();

        return $this->is_home ? [$ours, $opponent] : [$opponent, $ours];
    }

    /**
     * Krótki opis meczu z gospodarzem na pierwszym miejscu, np. „Joker Kadeci – MKS Kalisz” albo „MKS Kalisz – Joker Kadeci”.
     * Bez nazwy klubu (np. w pasku LIVE) zostaje sama drużyna: „Kadeci – MKS Kalisz”.
     */
    public function matchup(bool $withClub = true, string $separator = ' – '): string
    {
        $ours = trim(($withClub ? app(SiteSettings::class)['club_short_name'].' ' : '').($this->team?->name ?? ''));
        $opponent = $this->opponentShortName();
        [$home, $away] = $this->is_home ? [$ours, $opponent] : [$opponent, $ours];

        return $home.$separator.$away;
    }

    public function mediaLabel(): string
    {
        [$home, $away] = $this->sidesNames();
        $competition = $this->competitionLabel();

        return collect([
            $this->game_date?->format('d.m.Y H:i'),
            $this->team?->name,
            $home.' – '.$away.($competition ? ' ('.$competition.')' : ''),
        ])->filter()->implode(' · ');
    }

    public function isFinished(): bool
    {
        return $this->status === 'finished';
    }

    public function isUpcoming(): bool
    {
        return $this->status === 'scheduled' && $this->game_date > now();
    }
}
