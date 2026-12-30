<?php

namespace App\Models;

use App\Models\Concerns\HasMatchMedia;
use App\Models\Concerns\Likeable;
use App\Support\LiveNow;
use App\Support\TournamentSchedule;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

/**
 * Mecz turnieju: grupowy, w drabince (ćwierćfinał, półfinał…) albo o konkretne miejsce (np. o 7. miejsce).
 */
class TournamentMatch extends Model
{
    use HasMatchMedia, Likeable;

    public const STAGE_GROUP = 'group';

    public const STAGE_PLAYOFF = 'playoff';

    public const STAGE_PLACEMENT = 'placement';

    /** @var array<string, string> */
    public const STAGES = [
        self::STAGE_GROUP => 'Faza grupowa',
        self::STAGE_PLAYOFF => 'Drabinka (play-off)',
        self::STAGE_PLACEMENT => 'Mecz o miejsce',
    ];

    protected $fillable = [
        'tournament_category_id',
        'tournament_group_id',
        'number',
        'stage',
        'label',
        'phase_name',
        'placement',
        'decides_place',
        'bracket_round',
        'bracket_slot',
        'home_participant_id',
        'away_participant_id',
        'home_placeholder',
        'away_placeholder',
        'home_source',
        'away_source',
        'starts_at',
        'planned_starts_at',
        'court',
        'is_live',
        'home_sets',
        'away_sets',
        'sets_score',
        'mvp',
    ];

    /**
     * Nowy mecz dostaje kolejny numer w swojej kategorii.
     */
    protected static function booted(): void
    {
        static::creating(function (TournamentMatch $match) {
            $match->number ??= (int) static::query()->where('tournament_category_id', $match->tournament_category_id)->max('number') + 1;
            $match->planned_starts_at ??= $match->starts_at;
        });

        // Pasek „Na żywo” na stronie od razu po przełączeniu „Trwa” i po każdym wpisanym secie trwającego meczu.
        static::saved(function (TournamentMatch $match) {
            if ($match->wasChanged('is_live') || ($match->wasRecentlyCreated && $match->is_live) || ($match->is_live && $match->wasChanged(['home_sets', 'away_sets', 'home_participant_id', 'away_participant_id', 'streams', 'sets_score']))) {
                Cache::forget(LiveNow::CACHE_KEY);
            }
        });
        static::deleted(fn () => Cache::forget(LiveNow::CACHE_KEY));
    }

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'planned_starts_at' => 'datetime',
            'is_live' => 'boolean',
            'sets_score' => 'array',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(TournamentCategory::class, 'tournament_category_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(TournamentGroup::class, 'tournament_group_id');
    }

    public function home(): BelongsTo
    {
        return $this->belongsTo(TournamentParticipant::class, 'home_participant_id');
    }

    public function away(): BelongsTo
    {
        return $this->belongsTo(TournamentParticipant::class, 'away_participant_id');
    }

    /**
     * Wynik trwającego meczu (organizator może wpisywać go na bieżąco) nie liczy się jeszcze do tabel i drabinki.
     * Remis w setach (np. 1:1 przy meczach na dwa sety) kończy mecz tylko w fazie grupowej;
     * mecz drabinki i o miejsce musi mieć zwycięzcę.
     */
    public function isFinished(): bool
    {
        return ! $this->is_live && $this->home_sets !== null && $this->away_sets !== null
            && ($this->home_sets !== $this->away_sets || ($this->allowsDraw() && $this->home_sets > 0));
    }

    /**
     * Czy mecz może skończyć się remisem: tylko mecz grupowy, który nie decyduje o miejscu.
     */
    public function allowsDraw(): bool
    {
        return $this->stage === self::STAGE_GROUP && $this->placeAtStake() === null;
    }

    /**
     * Zakończony mecz bez zwycięzcy (równo setów).
     */
    public function isDraw(): bool
    {
        return $this->isFinished() && $this->home_sets === $this->away_sets;
    }

    public function winner(): ?TournamentParticipant
    {
        if (! $this->isFinished() || $this->isDraw()) {
            return null;
        }

        return $this->home_sets > $this->away_sets ? $this->home : $this->away;
    }

    public function loser(): ?TournamentParticipant
    {
        if (! $this->isFinished() || $this->isDraw()) {
            return null;
        }

        return $this->home_sets > $this->away_sets ? $this->away : $this->home;
    }

    public function homeName(): string
    {
        return $this->home?->name() ?? ($this->home_placeholder ?: '?');
    }

    public function awayName(): string
    {
        return $this->away?->name() ?? ($this->away_placeholder ?: '?');
    }

    /**
     * Nazwa meczu: własna („Półfinał 1”), o miejsce („Mecz o 7. miejsce”) albo grupa.
     */
    public function title(): string
    {
        return match (true) {
            filled($this->label) => $this->label,
            $this->decides_place !== null => $this->decides_place === 1 ? __('Finał') : __('Mecz o :place. miejsce', ['place' => $this->decides_place]),
            $this->stage === self::STAGE_PLACEMENT && $this->placement !== null => $this->placement === 1 ? __('Finał') : __('Mecz o :place. miejsce', ['place' => $this->placement]),
            $this->stage === self::STAGE_PLAYOFF && $this->bracketFrom() > 1 => __('Play-off o miejsca od :place.', ['place' => $this->bracketFrom()]),
            $this->group !== null => $this->group->name,
            default => __(self::STAGES[$this->stage] ?? ''),
        };
    }

    /**
     * Miejsce, o które toczy się mecz: wpisane w panelu albo wynikające z meczu o miejsce.
     */
    public function placeAtStake(): ?int
    {
        return $this->decides_place ?? ($this->stage === self::STAGE_PLACEMENT ? $this->placement : null);
    }

    /**
     * Drabinka, do której należy mecz play-off: 1 = główna, 5 = o miejsca 5-8 itd.
     */
    public function bracketFrom(): int
    {
        return $this->stage === self::STAGE_PLAYOFF ? max(1, (int) $this->placement) : 0;
    }

    public function mediaLabel(): string
    {
        $category = $this->category;

        return collect([
            $this->starts_at?->format('d.m.Y H:i'),
            $category?->tournament?->fullName(),
            $category?->name,
            trim($this->title().': '.$this->homeName().' – '.$this->awayName(), ': '),
        ])->filter()->implode(' · ');
    }

    public function tournament(): ?Tournament
    {
        return $this->category?->tournament;
    }

    /**
     * Czy mecz już się zaczął (trwa albo ma wynik).
     */
    public function hasStarted(): bool
    {
        return $this->is_live || $this->home_sets !== null;
    }

    /**
     * Godzina z harmonogramu: przed meczem to po prostu jego godzina (zmiana w panelu to nowy plan),
     * po rozpoczęciu godzina planowana sprzed wpisania rzeczywistego początku.
     */
    public function scheduledAt(): ?CarbonInterface
    {
        return $this->hasStarted() ? ($this->planned_starts_at ?? $this->starts_at) : $this->starts_at;
    }

    /**
     * Minuty opóźnienia rozpoczętego meczu względem harmonogramu (ujemne: zaczął się wcześniej); null przed meczem
     * albo gdy różnica jest mniejsza niż 5 minut.
     */
    public function delayMinutes(): ?int
    {
        if (! $this->hasStarted() || $this->starts_at === null || $this->planned_starts_at === null) {
            return null;
        }

        $minutes = (int) $this->planned_starts_at->diffInMinutes($this->starts_at, false);

        return abs($minutes) >= 5 ? $minutes : null;
    }

    /**
     * Możliwe opóźnienie meczu, który jeszcze się nie zaczął: tyle, ile spóźnił się ostatni rozpoczęty mecz
     * na tym samym boisku tego dnia. Po zakończeniu tamtego meczu liczy się tylko, o ile skończył się po planowanym
     * początku tego meczu. Godziny w harmonogramie się nie zmieniają; gdy turniej nadrobi, informacja znika.
     */
    public function possibleDelay(): ?int
    {
        if ($this->hasStarted()) {
            return null;
        }

        $tournamentId = $this->category?->tournament_id;

        if (! $tournamentId) {
            return null;
        }

        return self::possibleDelays($tournamentId)[$this->id] ?? null;
    }

    /**
     * @return array<int, int>
     */
    public static function possibleDelays(int $tournamentId): array
    {
        return once(fn () => self::computePossibleDelays($tournamentId));
    }

    /**
     * @return array<int, int>
     */
    private static function computePossibleDelays(int $tournamentId): array
    {
        $matches = static::query()
            ->whereIn('tournament_category_id', TournamentCategory::where('tournament_id', $tournamentId)->select('id'))
            ->whereNotNull('starts_at')
            ->get(['id', 'court', 'starts_at', 'planned_starts_at', 'is_live', 'home_sets', 'away_sets', 'updated_at']);

        $delays = [];

        foreach ($matches->groupBy(fn (self $match) => $match->scheduledAt()->toDateString().'|'.TournamentSchedule::sector($match->court)) as $queue) {
            $last = 0;
            // Kiedy zwolniło się boisko: zakończony mecz (moment zapisania wyniku) nie przenosi już swojego opóźnienia,
            // tylko tyle, o ile skończył się po planowanym początku następnego meczu.
            $freeAt = null;

            foreach ($queue->sortBy(fn (self $match) => [$match->scheduledAt()->getTimestamp(), $match->id]) as $match) {
                if ($match->hasStarted()) {
                    $last = (int) $match->scheduledAt()->diffInMinutes($match->starts_at, false);
                    $freeAt = $match->is_live ? null : $match->updated_at;

                    continue;
                }

                if ($freeAt !== null) {
                    $last = max(0, (int) $match->scheduledAt()->diffInMinutes($freeAt, false));
                    $freeAt = null;
                }

                if ($last >= 5) {
                    $delays[$match->id] = $last;
                }
            }
        }

        return $delays;
    }

    /**
     * Zakończone sety, np. „25:20, 23:25”. W trwającym meczu bez seta, który jeszcze trwa (zob. currentSet()).
     */
    public function setsLabel(): ?string
    {
        $sets = array_values((array) ($this->sets_score ?? []));

        if ($this->currentSet() !== null) {
            array_pop($sets);
        }

        if ($sets === []) {
            return null;
        }

        return collect($sets)->map(fn ($set) => implode(':', (array) $set))->implode(', ');
    }

    /**
     * Set skończony już po samym wyniku: 25 punktów i 2 punkty przewagi. Krótszy set (np. tie-break do 15)
     * uznajemy za skończony dopiero, gdy stolik dopisze następny set albo zakończy mecz.
     *
     * @param  array<int, int|string>  $set
     */
    public static function setDone(array $set): bool
    {
        [$home, $away] = array_map('intval', array_values($set) + [0, 0]);

        return max($home, $away) >= 25 && abs($home - $away) >= 2;
    }

    /**
     * Set, który trwa: w trwającym meczu ostatni wpisany set, dopóki nie jest skończony
     * (stolik wpisuje co jakiś czas np. „25:23, 13:10”, a 13:10 to stan drugiego seta).
     *
     * @return array{number: int, home: int, away: int}|null
     */
    public function currentSet(): ?array
    {
        $sets = array_values((array) ($this->sets_score ?? []));

        if (! $this->is_live || $sets === [] || self::setDone((array) end($sets))) {
            return null;
        }

        [$home, $away] = array_map('intval', array_values((array) end($sets)) + [0, 0]);

        return ['number' => count($sets), 'home' => $home, 'away' => $away];
    }

    /**
     * Stan seta dla kibiców, np. „2. set 13:10”.
     */
    public function currentSetLabel(): ?string
    {
        $set = $this->currentSet();

        return $set ? __(':number. set :home::away', $set) : null;
    }
}
