<?php

declare(strict_types=1);

use MissionGaming\Tactician\Repack\Internal\GapSearch;
use MissionGaming\Tactician\Repack\Internal\PlacementMetrics;
use MissionGaming\Tactician\Repack\Internal\RepackProblem;
use MissionGaming\Tactician\Repack\Internal\StepBudget;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * Four events on sessions of two and four slots, one event per slot:
 * participant 3 plays 2, 1 and 0, and 2 plays 0. All four are in the
 * second session, where participant 2 plays the first slot and the third.
 *
 * @return array{0: list<array{int, int}>, 1: array<int, array{int, int}>}
 */
function gapInOneSession(): array
{
    return [
        [[2, 3], [1, 3], [0, 2], [0, 3]],
        [0 => [1, 2], 1 => [1, 3], 2 => [1, 0], 3 => [1, 1]],
    ];
}

/**
 * The gap slots of a schedule with no pins.
 *
 * @param array<int, array{int, int}> $edges
 * @param array<int, array{int, int}> $positions
 */
function gapSlotsOf(array $edges, array $positions): int
{
    $slots = [];
    foreach ($positions as $eventIndex => [$session, $slot]) {
        foreach ($edges[$eventIndex] as $pid) {
            $slots["{$pid}:{$session}"][] = $slot;
        }
    }

    return array_sum(array_map(
        static fn(array $held): int => max($held) - min($held) + 1 - count($held),
        $slots
    ));
}

/**
 * A problem and a placement of some of its events, at random: three to
 * nine participants, two to fourteen events, one to four sessions of one
 * to five slots, one to three events to a position, and up to four pins
 * (some of participants with no movable event). The placement puts each
 * event, in an order at random, at a position at random that has room
 * and has neither participant, or leaves it out.
 *
 * @return array{RepackProblem, array<int, array{int, int}>, list<int>}
 */
function generatedGapSearchCase(Randomizer $random): array
{
    $participants = $random->getInt(3, 9);
    $events = [];
    $eventCount = $random->getInt(2, 14);
    while (count($events) < $eventCount) {
        $a = $random->getInt(0, $participants - 1);
        $b = $random->getInt(0, $participants - 1);
        if ($a !== $b) {
            $events[] = [$a, $b];
        }
    }
    $slotCounts = [];
    for ($session = $random->getInt(1, 4); $session > 0; --$session) {
        $slotCounts[] = $random->getInt(1, 5);
    }
    $capacity = $random->getInt(1, 3);

    $pins = [];
    $pinCounts = [];
    $pinned = [];
    for ($pin = $random->getInt(0, 4); $pin > 0; --$pin) {
        $session = $random->getInt(0, count($slotCounts) - 1);
        $slot = $random->getInt(0, $slotCounts[$session] - 1);
        $a = $random->getInt(0, $participants + 1);
        $b = $random->getInt(0, $participants + 1);
        if ($a === $b || ($pinCounts[$session][$slot] ?? 0) >= $capacity || isset($pinned[$session][$slot][$a]) || isset($pinned[$session][$slot][$b])) {
            continue;
        }
        $pins[] = [[$a, $b], $session, $slot];
        $pinCounts[$session][$slot] = ($pinCounts[$session][$slot] ?? 0) + 1;
        $pinned[$session][$slot][$a] = true;
        $pinned[$session][$slot][$b] = true;
    }
    $problem = RepackProblem::of($events, $pins, $slotCounts, $capacity);

    $room = $problem->room;
    $busy = $problem->pinnedAt;
    $positions = [];
    $unplaced = [];
    foreach ($random->shuffleArray(array_keys($events)) as $eventIndex) {
        [$a, $b] = $events[$eventIndex];
        $free = [];
        foreach (array_keys($problem->positionList) as $index) {
            if ($room[$index] > 0 && !isset($busy[$index][$a]) && !isset($busy[$index][$b])) {
                $free[] = $index;
            }
        }
        if ($free === [] || $random->getInt(0, 5) === 0) {
            $unplaced[] = $eventIndex;

            continue;
        }
        $index = $free[$random->getInt(0, count($free) - 1)];
        --$room[$index];
        $busy[$index][$a] = true;
        $busy[$index][$b] = true;
        $positions[$eventIndex] = $problem->positionList[$index];
    }
    ksort($positions);
    sort($unplaced);

    return [$problem, $positions, $unplaced];
}

/**
 * What a search holds between two of its moves, read from its fields.
 *
 * @return array{current: array<int, int>, room: array<int, int>, busy: array<int, array<int, true>>, total: int, cellGaps: array<int, array<int, int>>, gaps: array<int, int>, open: array<int, int>, bound: int}
 */
function gapSearchState(GapSearch $search): array
{
    return (fn(): array => [
        'current' => $this->current,
        'room' => $this->room,
        'busy' => $this->busy,
        'total' => $this->totalGaps,
        'cellGaps' => $this->cellGaps,
        'gaps' => $this->gaps,
        'open' => $this->open,
        'bound' => $this->bound,
    ])->call($search);
}

describe('GapSearch', function (): void {
    it('moves events to another session where that leaves no gap', function (): void {
        [$edges, $positions] = gapInOneSession();
        expect(gapSlotsOf($edges, $positions))->toBe(1);
        $budget = new StepBudget(10_000);

        $unplaced = new GapSearch($budget)->improve(RepackProblem::of($edges, [], [2, 4], 1), $positions, []);

        expect($unplaced)->toBe([])
            ->and($positions)->toHaveCount(4)
            ->and(gapSlotsOf($edges, $positions))->toBe(0)
            ->and(count(array_unique(array_map(static fn(array $p): string => "{$p[0]}:{$p[1]}", $positions))))->toBe(4)
            ->and($budget->stoppedASearch())->toBeFalse();
    });

    it('leaves a schedule with no gap as it is, and spends no step on it', function (): void {
        // 1 plays 0 and then 2, in the last two of three slots: late, and
        // no gap. A budget with no step would be recorded as having stopped
        // a search if one were started
        $edges = [[0, 1], [1, 2]];
        $positions = [0 => [0, 1], 1 => [0, 2]];
        $budget = new StepBudget(0);

        $unplaced = new GapSearch($budget)->improve(RepackProblem::of($edges, [], [3], 1), $positions, []);

        expect($unplaced)->toBe([])
            ->and($positions)->toBe([0 => [0, 1], 1 => [0, 2]])
            ->and($budget->stoppedASearch())->toBeFalse();
    });

    it('counts a pinned slot as played, as the audit does', function (): void {
        // 0 is pinned at slot 0 and has its one movable event at slot 2:
        // a gap at slot 1, which moving the event there closes
        $edges = [[0, 1]];
        $positions = [0 => [0, 2]];

        new GapSearch(new StepBudget(100))->improve(RepackProblem::of($edges, [[[0, 9], 0, 0]], [3], 1), $positions, []);

        expect($positions)->toBe([0 => [0, 1]]);
    });

    it('keeps the schedule it was given when its step budget ends the search, and says so', function (): void {
        [$edges, $positions] = gapInOneSession();
        $before = $positions;
        $budget = new StepBudget(2);

        $unplaced = new GapSearch($budget)->improve(RepackProblem::of($edges, [], [2, 4], 1), $positions, []);

        expect($unplaced)->toBe([])
            ->and($positions)->toBe($before)
            ->and($budget->stoppedASearch())->toBeTrue();
    });

    it('keeps the schedule it was given when it reaches its own limit, which is not the budget', function (): void {
        [$edges, $positions] = gapInOneSession();
        $before = $positions;
        $budget = new StepBudget(10_000, workLimit: 3);

        $unplaced = new GapSearch($budget)->improve(RepackProblem::of($edges, [], [2, 4], 1), $positions, []);

        expect($unplaced)->toBe([])
            ->and($positions)->toBe($before)
            ->and($budget->stoppedASearch())->toBeFalse();
    });

    it('has the share of its limit that a budget below the default leaves, and tells the budget when that stops it', function (): void {
        // The same request on steps that do not run out. At the default
        // budget the search has its whole limit and closes the gap; at a
        // budget of one step it has one position check, which the first
        // event uses up, and a larger budget would have let it go on
        [$edges, $positions] = gapInOneSession();
        $before = $positions;

        $default = new StepBudget(PHP_INT_MAX, StepBudget::DEFAULT_STEPS);
        new GapSearch($default)->improve(RepackProblem::of($edges, [], [2, 4], 1), $positions, []);
        expect(gapSlotsOf($edges, $positions))->toBe(0)
            ->and($default->stoppedASearch())->toBeFalse();

        $positions = $before;
        $oneStep = new StepBudget(PHP_INT_MAX, 1);
        $unplaced = new GapSearch($oneStep)->improve(RepackProblem::of($edges, [], [2, 4], 1), $positions, []);
        expect($unplaced)->toBe([])
            ->and($positions)->toBe($before)
            ->and($oneStep->stoppedASearch())->toBeTrue();
    });

    it('does not start on a schedule with no more gap slots than every placement has', function (): void {
        // Three participants who all meet, on one session of 100 slots:
        // one of them waits a slot whatever the placement (GapLowerBound),
        // and this schedule has that one gap slot. Without the bound the
        // search would look through the 100 slots for each event until its
        // limit stopped it; with a budget of no step, a search that was
        // started would be recorded as stopped
        $edges = [[0, 1], [1, 2], [0, 2]];
        $positions = [0 => [0, 0], 1 => [0, 1], 2 => [0, 2]];
        $budget = new StepBudget(0);

        $unplaced = new GapSearch($budget)->improve(RepackProblem::of($edges, [], [100], 1), $positions, []);

        expect($unplaced)->toBe([])
            ->and($positions)->toBe([0 => [0, 0], 1 => [0, 1], 2 => [0, 2]])
            ->and($budget->stoppedASearch())->toBeFalse();
    });

    it('stops at the first placement with as few gap slots as every placement has', function (): void {
        // Five participants in a ring, one event to a slot, on a session of
        // twelve: every placement has three gap slots at least, and this
        // one has eleven (0 plays slots 0 and 8, and 4 slots 3 and 8). The
        // search finds three and stops there, where it used to search on
        // for fewer to its limit
        $edges = [[0, 1], [1, 2], [2, 3], [3, 4], [0, 4]];
        $positions = [0 => [0, 0], 1 => [0, 1], 2 => [0, 2], 3 => [0, 3], 4 => [0, 8]];
        expect(gapSlotsOf($edges, $positions))->toBe(11);
        $budget = new StepBudget(PHP_INT_MAX);

        new GapSearch($budget)->improve(RepackProblem::of($edges, [], [12], 1), $positions, []);

        expect(gapSlotsOf($edges, $positions))->toBe(3)
            ->and(PHP_INT_MAX - $budget->stepsLeft())->toBeLessThan(100)
            ->and($budget->stoppedASearch())->toBeFalse();
    });

    it('may change which event is left out, and never leaves out more', function (): void {
        // One session of three slots. Participant 0 has four events, one
        // more than there are slots, so one is left out: the one against
        // 4. Participant 1 is pinned at slot 2 and plays 0 at slot 0, a
        // gap at slot 1, which closes when the events against 1 and 2
        // change slots. As many events are placed afterwards as before
        $edges = [[0, 1], [0, 2], [0, 3], [0, 4]];
        $positions = [0 => [0, 0], 1 => [0, 1], 2 => [0, 2]];
        $problem = RepackProblem::of($edges, [[[1, 5], 0, 2]], [3], 2);

        $unplaced = new GapSearch(new StepBudget(10_000))->improve($problem, $positions, [3]);

        expect($unplaced)->toHaveCount(1)
            ->and($positions)->toHaveCount(3)
            ->and($positions[0])->toBe([0, 1]);
    });

    it('keeps its count of gap slots equal to the one definition after every move', function (): void {
        // The search keeps its gap slots up to date move by move (put(),
        // take(), and decided() for the bound) and never counts them
        // afresh. On generated problems and placements, it is first run as
        // the repacker runs it, and then made to take any sequence of
        // those moves: placing an open event at a position it fits,
        // taking a placed one off, and deciding an event or opening it
        // again, at random. That covers every sequence its search makes,
        // and more. After every move its figures must be those of
        // PlacementMetrics over the whole placement it holds: the total,
        // each participant's session with a gap, each participant's sum,
        // and the bound it prunes by
        $random = new Randomizer(new Xoshiro256StarStar(262));
        $moves = 0;
        $withGaps = 0;
        for ($run = 0; $run < 300; ++$run) {
            [$problem, $positions, $unplaced] = generatedGapSearchCase($random);
            $search = new GapSearch(new StepBudget($random->getInt(0, 2_000)));
            $search->improve($problem, $positions, $unplaced);

            $edges = $problem->pairwise();
            $metrics = new PlacementMetrics($problem);
            /** @var array<int, true> $decided */
            $decided = [];
            for ($move = 0; $move < 60; ++$move) {
                $state = gapSearchState($search);
                $eventIndex = $random->getInt(0, count($edges) - 1);
                [$a, $b] = $edges[$eventIndex];
                $kind = $random->getInt(0, 2);
                if ($kind === 2) {
                    $change = isset($decided[$eventIndex]) ? 1 : -1;
                    (fn() => $this->decided($a, $b, $change))->call($search);
                    if ($change === -1) {
                        $decided[$eventIndex] = true;
                    } else {
                        unset($decided[$eventIndex]);
                    }
                } elseif (isset($state['current'][$eventIndex])) {
                    (fn() => $this->take($eventIndex))->call($search);
                } else {
                    $free = [];
                    foreach (array_keys($problem->positionList) as $index) {
                        if ($state['room'][$index] > 0 && !isset($state['busy'][$index][$a]) && !isset($state['busy'][$index][$b])) {
                            $free[] = $index;
                        }
                    }
                    if ($free === []) {
                        continue;
                    }
                    $at = $free[$random->getInt(0, count($free) - 1)];
                    (fn() => $this->put($eventIndex, $at))->call($search);
                }
                ++$moves;

                $state = gapSearchState($search);
                $placement = [];
                foreach ($state['current'] as $placed => $index) {
                    $placement[$placed] = $problem->positionList[$index];
                }
                $cells = array_filter(array_map(
                    static fn(array $bySession): array => array_filter($bySession, static fn(int $gapSlots): bool => $gapSlots !== 0),
                    $state['cellGaps']
                ));
                $expected = $metrics->gaps($placement);
                ksort($cells);
                ksort($expected);
                $bound = 0;
                foreach ($state['gaps'] as $pid => $gapSlots) {
                    expect($gapSlots)->toBe(array_sum($expected[$pid] ?? []));
                    $bound += max(0, $gapSlots - $state['open'][$pid]);
                }
                expect($state['total'])->toBe($metrics->gapSlots($placement))
                    ->and($cells)->toEqual($expected)
                    ->and($state['bound'])->toBe($bound);
                $withGaps += (int) ($state['total'] > 0);
            }
        }

        // The moves reached placements with gaps, and many of them
        expect($moves)->toBeGreaterThan(10_000)
            ->and($withGaps)->toBeGreaterThan(2_000);
    });

    it('does not take a placement that leaves out an event a free position could hold', function (): void {
        // Three slots with room for two events each. 0 plays 1 at slot 0
        // and 2 at slot 2, a gap at slot 1. The event of 3 and 4 came
        // without a position although every slot could hold it. Closing
        // the gap and leaving that event out again would be a placement of
        // as many events with fewer gap slots; it is not taken, because an
        // event that fits a free position is never left out
        $edges = [[0, 1], [0, 2], [3, 4]];
        $positions = [0 => [0, 0], 1 => [0, 2]];

        $unplaced = new GapSearch(new StepBudget(10_000))->improve(RepackProblem::of($edges, [], [3], 2), $positions, [2]);

        expect(gapSlotsOf($edges, $positions))->toBe(0)
            ->and($unplaced)->toBe([])
            ->and($positions)->toHaveCount(3);
    });
});
