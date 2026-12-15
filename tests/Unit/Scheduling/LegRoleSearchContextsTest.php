<?php

declare(strict_types=1);

use MissionGaming\Tactician\Constraints\ConsecutiveRoleConstraint;
use MissionGaming\Tactician\Constraints\ConstraintSet;
use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\DTO\Round;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\LegStrategies\RepeatedLegStrategy;
use MissionGaming\Tactician\LegStrategies\ShuffledLegStrategy;
use MissionGaming\Tactician\Scheduling\LegRoleSearch;
use MissionGaming\Tactician\Scheduling\LegRoleSearchContexts;
use MissionGaming\Tactician\Scheduling\SchedulingContext;
use MissionGaming\Tactician\Stage\RoundRobinPlan;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * @return list<Participant>
 */
function contextsTestField(int $size): array
{
    $field = [];
    for ($number = 1; $number <= $size; ++$number) {
        $field[] = new Participant("p{$number}", "P{$number}");
    }

    return $field;
}

/**
 * The slots of every leg of a circle-method round robin of the field, in
 * round order: the first leg's events free, the later legs' derived from
 * them.
 *
 * @param list<Participant> $field An even number of participants
 * @return list<array{leg: int, round: int, pairing: array<Participant>, event?: Event, source?: int}>
 */
function contextsTestSlots(array $field, int $legs): array
{
    $size = count($field);
    $roundsPerLeg = $size - 1;
    $seats = $field;
    $slots = [];
    for ($round = 1; $round <= $roundsPerLeg; ++$round) {
        for ($seat = 0; $seat < intdiv($size, 2); ++$seat) {
            $pairing = $round % 2 === 0
                ? [$seats[$seat], $seats[$size - 1 - $seat]]
                : [$seats[$size - 1 - $seat], $seats[$seat]];
            $slots[] = ['leg' => 1, 'round' => $round, 'pairing' => $pairing, 'event' => new Event($pairing, new Round($round))];
        }
        $seats = [...array_slice($seats, 0, 1), ...array_slice($seats, -1), ...array_slice($seats, 1, $size - 2)];
    }

    $firstLeg = count($slots);
    for ($leg = 2; $leg <= $legs; ++$leg) {
        for ($source = 0; $source < $firstLeg; ++$source) {
            $slots[] = [
                'leg' => $leg,
                'round' => $slots[$source]['round'] + ($leg - 1) * $roundsPerLeg,
                'pairing' => $slots[$source]['pairing'],
                'source' => $source,
            ];
        }
    }

    return $slots;
}

/**
 * The context of each slot as the search built them before the contexts
 * were kept apart from it: one slot at a time from the start, appending the
 * event before (own round) or the round before when the round changes, and
 * moving the leg on where it changes.
 *
 * @param list<array{leg: int, round: int, pairing: array<Participant>, event?: Event, source?: int}> $slots
 * @param array<int, Event> $placed
 */
function contextBuiltSlotBySlot(SchedulingContext $start, array $slots, array $placed, int $index, bool $ownRound): SchedulingContext
{
    $context = $start;
    for ($slot = 1; $slot <= $index; ++$slot) {
        $previous = $slots[$slot - 1];
        if ($ownRound) {
            $context = $context->withEvents([$placed[$slot - 1]]);
        } elseif ($slots[$slot]['round'] !== $previous['round']) {
            $roundEvents = [];
            for ($earlier = $slot - 1; $earlier >= 0 && $slots[$earlier]['round'] === $previous['round']; --$earlier) {
                $roundEvents[] = $placed[$earlier];
            }
            $context = $context->withEvents(array_reverse($roundEvents));
        }
        if ($slots[$slot]['leg'] !== $previous['leg']) {
            $context = $context->withNextLeg();
        }
    }

    return $context;
}

/**
 * The peak memory a role search under a limit of two in a row allocates
 * beyond what was in use before it, and that it found roles for every slot.
 *
 * Where the context holds its own round, it is the search of every leg
 * that a backtracking search runs (repeated legs). Where it holds the
 * earlier rounds only, it is the search of the later legs (shuffled legs),
 * which starts after the first leg.
 *
 * @param list<Participant> $field
 * @throws InvalidConfigurationException
 */
function roleSearchPeakMemory(array $field, int $legs, bool $ownRound): int
{
    $plan = new RoundRobinPlan($field, $legs);
    $slots = contextsTestSlots($field, $legs);
    if ($ownRound) {
        $search = new LegRoleSearch(new ConstraintSet([ConsecutiveRoleConstraint::byPosition(2)]), new RepeatedLegStrategy(), false, true);
        $start = new SchedulingContext($field, $plan, [], 1);
    } else {
        $search = new LegRoleSearch(new ConstraintSet([ConsecutiveRoleConstraint::byPosition(2)]), new ShuffledLegStrategy(seed: 1), true, false);
        $firstLeg = [];
        $laterSlots = [];
        foreach ($slots as $slot) {
            if (isset($slot['event'])) {
                $firstLeg[] = $slot['event'];
            } else {
                $laterSlots[] = ['leg' => $slot['leg'], 'round' => $slot['round'], 'pairing' => $slot['pairing']];
            }
        }
        $start = new SchedulingContext($field, $plan, $firstLeg, 2);
        $slots = $laterSlots;
    }

    gc_collect_cycles();
    $before = memory_get_usage();
    memory_reset_peak_usage();
    $events = $search->search($start, $slots, PHP_INT_MAX, PHP_INT_MAX);
    $peak = memory_get_peak_usage() - $before;

    expect($events)->toHaveCount(count($slots));

    return $peak;
}

describe('LegRoleSearchContexts', function (): void {
    it('gives every slot the context that building them one slot at a time gives, however the search goes back', function (bool $ownRound): void {
        $field = contextsTestField(8);
        $plan = new RoundRobinPlan($field, 4);
        $slots = contextsTestSlots($field, 4);
        // A start that already holds events, as the search of later legs has
        $start = new SchedulingContext($field, $plan, [new Event([$field[0], $field[1]], new Round(1))], 1);
        $contexts = new LegRoleSearchContexts($start, $slots, $ownRound);
        $randomizer = new Randomizer(new Mt19937(156));

        $placed = [];
        $index = 0;
        $steps = 0;
        $furthest = 0;
        while ($steps < 3_000) {
            ++$steps;
            $context = $contexts->at($index, $placed);
            $expected = contextBuiltSlotBySlot($start, $slots, $placed, $index, $ownRound);

            expect($context->getExistingEvents())->toBe($expected->getExistingEvents())
                ->and($context->getCurrentLeg())->toBe($expected->getCurrentLeg())
                ->and($contexts->keptCount())->toBeLessThanOrEqual(LegRoleSearchContexts::CHECKPOINTS + LegRoleSearchContexts::RECENT);

            if ($index === count($slots) - 1) {
                break;
            }

            // Forward seven times in eight; back otherwise, mostly a short
            // way and now and then far
            if ($randomizer->getInt(0, 7) > 0 || $index === 0) {
                $pairing = $slots[$index]['pairing'];
                $placed[$index] = new Event($randomizer->getInt(0, 1) === 0 ? $pairing : array_reverse($pairing), new Round($slots[$index]['round']));
                ++$index;
                $furthest = max($furthest, $index);
            } else {
                $index = $randomizer->getInt(0, 15) === 0 ? $randomizer->getInt(0, $index - 1) : max(0, $index - $randomizer->getInt(1, 6));
                $contexts->goBackTo($index);
            }
        }

        // The walk reached the last slot, going back many times on the way
        expect($furthest)->toBe(count($slots) - 1)
            ->and($steps)->toBeGreaterThan(count($slots) * 2);
    })->with([
        'the context holds its own round' => [true],
        'the context holds the earlier rounds only' => [false],
    ]);

    it('gives every slot its context in a search of fewer slots than checkpoints, with a new leg at every round', function (bool $ownRound): void {
        $field = contextsTestField(4);
        $plan = new RoundRobinPlan($field, 6);

        for ($slotCount = 1; $slotCount <= 6; ++$slotCount) {
            // One slot a round and a leg a round: every slot starts a round
            // and a leg, so a leg changes exactly at every checkpoint
            $slots = [];
            for ($slot = 0; $slot < $slotCount; ++$slot) {
                $slots[] = ['leg' => $slot + 1, 'round' => $slot + 1, 'pairing' => [$field[$slot % 4], $field[($slot + 1) % 4]]];
            }
            $start = new SchedulingContext($field, $plan, [], 1);
            $contexts = new LegRoleSearchContexts($start, $slots, $ownRound);

            // Forward to each slot in turn, then back to every slot before
            // it, the start among them, and forward again with other events
            $placed = [];
            for ($furthest = 0; $furthest < $slotCount; ++$furthest) {
                for ($back = $furthest; $back >= 0; --$back) {
                    $contexts->goBackTo($back);
                    for ($index = $back; $index <= $furthest; ++$index) {
                        $context = $contexts->at($index, $placed);
                        $expected = contextBuiltSlotBySlot($start, $slots, $placed, $index, $ownRound);

                        expect($context->getExistingEvents())->toBe($expected->getExistingEvents())
                            ->and($context->getCurrentLeg())->toBe($expected->getCurrentLeg())
                            ->and($context->getCurrentLeg())->toBe($index + 1);

                        $pairing = $slots[$index]['pairing'];
                        $placed[$index] = new Event(($back + $index) % 2 === 0 ? $pairing : array_reverse($pairing), new Round($index + 1));
                    }
                }
            }
        }
    })->with([
        'the context holds its own round' => [true],
        'the context holds the earlier rounds only' => [false],
    ]);

    it('keeps no more contexts than its bound, whatever the number of slots', function (bool $ownRound): void {
        $field = contextsTestField(24);
        $plan = new RoundRobinPlan($field, 4);
        $slots = contextsTestSlots($field, 4);
        $contexts = new LegRoleSearchContexts(new SchedulingContext($field, $plan, [], 1), $slots, $ownRound);

        $placed = [];
        $mostKept = 0;
        foreach ($slots as $index => $slot) {
            $contexts->at($index, $placed);
            $mostKept = max($mostKept, $contexts->keptCount());
            $placed[$index] = $slot['event'] ?? new Event($slot['pairing'], new Round($slot['round']));
        }

        // 1,104 slots, and 92 rounds where the context holds the earlier
        // rounds only
        expect(count($slots))->toBe(1_104)
            ->and($mostKept)->toBeLessThanOrEqual(LegRoleSearchContexts::CHECKPOINTS + LegRoleSearchContexts::RECENT)
            ->and($mostKept)->toBeGreaterThan(LegRoleSearchContexts::RECENT);
    })->with([
        'the context holds its own round' => [true],
        'the context holds the earlier rounds only' => [false],
    ]);
});

describe('The memory of a role search', function (): void {
    // Twice the field is four times the events (4.1 times, 20 to 40
    // participants). Memory that grows with the events grows about four
    // times (3.6 to 3.9 measured); when the search kept a context for every
    // slot (#156) it grew 10.6 times where the context holds its own round,
    // and 8.2 times where it holds the earlier rounds only. The bound sits
    // between, with room for what the runtime allocates besides.
    it('grows with the events and not with their square', function (bool $ownRound, int $legs): void {
        $memoryRatio = roleSearchPeakMemory(contextsTestField(40), $legs, $ownRound)
            / roleSearchPeakMemory(contextsTestField(20), $legs, $ownRound);

        // 40 * 39 / (20 * 19) events
        expect($memoryRatio)->toBeLessThan(1.5 * 4.1);
    })->with([
        'the context holds its own round (the backtracking search)' => [true, 2],
        'the context holds the earlier rounds only (the later legs, shuffled)' => [false, 4],
    ]);
});
