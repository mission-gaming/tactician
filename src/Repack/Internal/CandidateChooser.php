<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Repack\Internal;

/**
 * Which of two candidate schedules of a repack wins, and which of the
 * ones that lose are kept aside for the polish: every choice between two
 * schedules the repacker makes is made here.
 *
 * A candidate is ranked by its key: the number of events it leaves out,
 * then its figures, compared as PHP compares two lists of equal length,
 * the first entry first, lower being better. A challenger wins only when
 * its key is lower; on a tie the schedule in hand stays. The figures are
 * one of two kinds, which is what the two named constructors make:
 *
 * - {@see self::onRanking()}: the figures of a ranking, most important
 *   first. A schedule made by the search for fewer gap slots then has to
 *   win on them like any other, where the ranking says so.
 * - {@see self::gapSlotsFirst()}: the gap slots, then what breaks their
 *   ties (the objectives after gap slots, and then late starts where the
 *   repacker says they decide). The search for fewer gap slots is then
 *   always taken, since it finds as many events placed with as few gap
 *   slots or fewer; and the first choice, between the planned schedule
 *   and the rounds as they were laid out, is made like every other but
 *   that what breaks the ties of gap slots decides it only between two
 *   schedules with no gap ({@see self::opening()}).
 *
 * The figures are counted by closures the repacker gives, on a schedule
 * in the indexes of the candidates, so that the chooser reads no id and
 * no index space but the one it is given.
 *
 * A schedule that loses a choice made before the polish, and that places
 * every event, is kept aside ({@see self::setAside()}): the polish starts
 * from it too, and takes it where it then ranks better
 * ({@see self::afterPolish()}).
 *
 * @internal
 */
final class CandidateChooser
{
    /** @var list<Candidate> The schedules kept aside for the polish, in the order they were turned down */
    private array $turnedDown = [];

    /**
     * @param \Closure(array<int, array{int, int}>): list<int> $figures A schedule's figures after
     *        the number of events it leaves out, most important first
     * @param (\Closure(array<int, array{int, int}>): int)|null $gapSlots With gap slots first, a
     *        schedule's gap slots; null on a ranking
     */
    private function __construct(
        private readonly \Closure $figures,
        private readonly ?\Closure $gapSlots,
        private readonly bool $lateStartsBreakTies,
        private readonly bool $searchMustWin
    ) {}

    /**
     * A chooser on the figures of a ranking.
     *
     * @param \Closure(array<int, array{int, int}>): list<int> $figures A schedule's figures, most
     *        important first
     * @param bool $searchMustWin Whether a schedule found by the search for fewer gap slots is taken
     *                            only where it wins on these figures, as it is where an objective
     *                            ranks ahead of gap slots; otherwise it is always taken
     */
    public static function onRanking(\Closure $figures, bool $searchMustWin = true): self
    {
        return new self($figures, null, false, $searchMustWin);
    }

    /**
     * A chooser on gap slots, then the objectives after them, then late
     * starts where they break ties.
     *
     * @param \Closure(array<int, array{int, int}>): int $gapSlots A schedule's gap slots
     * @param (\Closure(array<int, array{int, int}>): list<int>)|null $tieBreaks The objectives after gap
     *        slots, in their order; null where there are none
     * @param (\Closure(array<int, array{int, int}>): int)|null $lateStarts A schedule's late starts,
     *        where they break the ties of everything else (no objective acts after the choice); null
     *        otherwise
     */
    public static function gapSlotsFirst(\Closure $gapSlots, ?\Closure $tieBreaks = null, ?\Closure $lateStarts = null): self
    {
        return new self(
            static fn(array $positions): array => [
                $gapSlots($positions),
                ...($tieBreaks instanceof \Closure ? $tieBreaks($positions) : []),
                ...($lateStarts instanceof \Closure ? [$lateStarts($positions)] : []),
            ],
            $gapSlots,
            $lateStarts instanceof \Closure,
            false
        );
    }

    /**
     * What a candidate is ranked by: the events it leaves out, then its
     * figures, lower being better.
     *
     * @return list<int>
     */
    public function key(Candidate $candidate): array
    {
        return [count($candidate->left), ...($this->figures)($candidate->positions)];
    }

    /**
     * Whether one candidate ranks strictly better than another.
     */
    public function prefers(Candidate $challenger, Candidate $holder): bool
    {
        return $this->key($challenger) < $this->key($holder);
    }

    /**
     * Whether a challenger takes the place of the schedule in hand: where
     * it ranks better, or, with $onlyIfMorePlaced, only where it leaves
     * fewer events out (a schedule made on a work limit of its own, below
     * the default budget, with an objective ranked ahead of gap slots:
     * decision 77 of the design note).
     */
    public function takes(Candidate $challenger, Candidate $holder, bool $onlyIfMorePlaced = false): bool
    {
        return $onlyIfMorePlaced
            ? count($challenger->left) < count($holder->left)
            : $this->prefers($challenger, $holder);
    }

    /**
     * The first choice of a schedule: between the planned schedule and the
     * rounds as they were laid out, the planned one on a tie.
     *
     * As every other choice, on the key, with one exception: with gap
     * slots first, two schedules that place as many events with as many
     * gap slots above zero tie, and the planned one stays, whatever the
     * objectives after gap slots or the late starts say. The search for
     * fewer gap slots starts from the schedule chosen here, and from one
     * start it can end with more gap slots than from the other. Chosen by
     * the objectives, that start can leave the repack with more gap slots
     * than the repack with no objective, which no objective may cost;
     * chosen by late starts, it can leave the repack with no objective
     * with more gap slots than the planned one would have, and a list
     * with objectives after gap slots, which does not decide on late
     * starts, with more than it (decision 102 of the design note). Between
     * two schedules with no gap the search does nothing, and the whole key
     * decides.
     */
    public function opening(Candidate $planned, Candidate $rounds): Candidate
    {
        if ($this->gapSlots instanceof \Closure) {
            $ofRounds = [count($rounds->left), ($this->gapSlots)($rounds->positions)];
            if ($ofRounds[1] > 0 && $ofRounds === [count($planned->left), ($this->gapSlots)($planned->positions)]) {
                return $planned;
            }
        }

        return $this->prefers($rounds, $planned) ? $rounds : $planned;
    }

    /**
     * Which of a schedule and what the search for fewer gap slots made of
     * it is kept, and the other where it is turned down.
     *
     * With gap slots first the search's schedule is kept, and nothing is
     * turned down. On a ranking that says the search must win, it is kept
     * only where it ranks better; the other one is then returned as turned
     * down where the two differ, for the caller to keep aside
     * ({@see self::setAside()}) wherever its list of schedules for the
     * polish is. Where the search found the same schedule (the same
     * positions and events left out, in any order), the one in hand is
     * kept and nothing is turned down.
     *
     * @return array{Candidate, Candidate|null} The schedule kept, and the one turned down or null
     */
    public function afterSearch(Candidate $before, Candidate $after): array
    {
        if (!$this->searchMustWin) {
            return [$after, null];
        }
        if (self::sameSchedule($before, $after)) {
            return [$before, null];
        }

        return $this->prefers($after, $before) ? [$after, $before] : [$before, $after];
    }

    /**
     * Whether two candidates are the same schedule: the same position for
     * every event and the same events left out, in whatever order either
     * lists them. Both are put in ascending event order before they are
     * compared, as setAside() and afterPolish() do, so that a step that
     * lists its positions or its events left out in another order is not
     * taken for one that made another schedule.
     */
    private static function sameSchedule(Candidate $one, Candidate $other): bool
    {
        $onePositions = $one->positions;
        $otherPositions = $other->positions;
        ksort($onePositions);
        ksort($otherPositions);
        $oneLeft = $one->left;
        $otherLeft = $other->left;
        sort($oneLeft);
        sort($otherLeft);

        return $onePositions === $otherPositions && $oneLeft === $otherLeft;
    }

    /**
     * Keeps a schedule a choice turned down aside for the polish, where it
     * places every event: the polish takes no schedule that leaves an
     * event out. Its positions are kept in ascending event order, which is
     * how the polish compares them with the schedules it has tried.
     */
    public function setAside(?Candidate $candidate): void
    {
        if (!$candidate instanceof Candidate || !$candidate->placesEveryEvent()) {
            return;
        }

        $positions = $candidate->positions;
        ksort($positions);
        $this->turnedDown[] = new Candidate($positions, [], $candidate->madeBy);
    }

    /**
     * The schedules kept aside, in the order they were turned down.
     *
     * @return list<Candidate>
     */
    public function turnedDown(): array
    {
        return $this->turnedDown;
    }

    /**
     * Whether no candidate can rank better than this one: it leaves no
     * event out and every figure is zero.
     */
    public function cannotBeBeaten(Candidate $candidate): bool
    {
        return array_sum($this->key($candidate)) === 0;
    }

    /**
     * Whether a figure of the ranking is above zero for a candidate, on a
     * chooser on a ranking: there is something another schedule could
     * gain on it. With gap slots first, never: the caller counts the gap
     * slots itself, and the objectives that break their ties do not call
     * for another schedule.
     */
    public function ranksAboveZero(Candidate $candidate): bool
    {
        return !$this->gapSlots instanceof \Closure && array_sum(($this->figures)($candidate->positions)) > 0;
    }

    /**
     * Whether only late starts are left to gain on a candidate, where
     * they do not break ties here: it places every event with no gap, on
     * a chooser with gap slots first whose late starts decide nothing.
     * A schedule made for its late starts alone is then not chosen, since
     * the steps of the objectives start from the schedule chosen and
     * could end worse from it (decision 76 of the design note), but kept
     * aside for the polish. On a ranking, never.
     */
    public function onlyLateStartsToGain(Candidate $held): bool
    {
        return $this->gapSlots instanceof \Closure
            && !$this->lateStartsBreakTies
            && $held->placesEveryEvent()
            && ($this->gapSlots)($held->positions) === 0;
    }

    /**
     * The schedule that wins once the polish has had the one chosen and
     * every schedule kept aside: the chosen one polished, unless one kept
     * aside ranks better once polished, the first such on a tie. A
     * schedule kept aside that is the one chosen, or one tried already,
     * is not polished again.
     *
     * @param \Closure(array<int, array{int, int}>, list<int>): array<int, array{int, int}> $polish
     *        The polish: the positions after it, given a schedule's positions and the events it
     *        leaves out
     *
     * @return array{Candidate, bool} The schedule that wins, and whether it is one kept aside
     */
    public function afterPolish(Candidate $chosen, \Closure $polish): array
    {
        // A schedule kept aside that is the one chosen, before either is
        // polished, would only be polished to the same schedule again
        $sorted = $chosen->positions;
        ksort($sorted);
        $best = new Candidate($polish($chosen->positions, $chosen->left), $chosen->left, Producer::Polish);
        $fromAside = false;
        $tried = [$sorted];
        foreach ($this->turnedDown as $aside) {
            if (in_array($aside->positions, $tried, true)) {
                continue;
            }
            $tried[] = $aside->positions;
            $polished = new Candidate($polish($aside->positions, []), [], Producer::Polish);
            if ($this->prefers($polished, $best)) {
                $best = $polished;
                $fromAside = true;
            }
        }

        return [$best, $fromAside];
    }
}
