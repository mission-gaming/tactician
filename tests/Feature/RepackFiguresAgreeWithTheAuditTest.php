<?php

declare(strict_types=1);

use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\Repack\Internal\IndexedRequest;
use MissionGaming\Tactician\Repack\Internal\PlacementMetrics;
use MissionGaming\Tactician\Repack\MovableEvent;
use MissionGaming\Tactician\Repack\PinnedEvent;
use MissionGaming\Tactician\Repack\RepackObjective;
use MissionGaming\Tactician\Repack\RepackOptions;
use MissionGaming\Tactician\Repack\RepackRequest;
use MissionGaming\Tactician\Repack\ScheduleRepacker;
use MissionGaming\Tactician\Repack\SessionGrid;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * The searches of the repacker count gap slots and late starts with the
 * one definition of each (PlacementMetrics::gapSlotsOfSession() and
 * PlacementMetrics::startsLateInSession()), and choose between schedules
 * on those counts. The outcome reports what the audit (RepackAuditor)
 * counts on the schedule returned, from the request's own events and
 * apart from that definition. The two must agree, or the repacker would
 * choose a schedule for figures other than the ones it then reports.
 */

/**
 * A request at random, shaped as seasons are: the rounds of a round
 * robin of three to twelve participants, one leg or two, sometimes with
 * events taken out; the rounds laid in order on an old grid, and none,
 * some at random or the first rounds in order pinned where they were; a
 * grid of sessions of one to six slots, some of them of another length;
 * a capacity of half the field, less, or none; current positions for
 * none, some or all of the events, sometimes shifted to later sessions;
 * a budget from a single step to the default; and the objectives in an
 * order at random, or none.
 *
 * @throws InvalidConfigurationException Never: every value it builds is in range
 */
function auditedRequest(Randomizer $random): RepackRequest
{
    $count = $random->getInt(3, 12);
    $participants = [];
    foreach ($random->shuffleArray(range(1, $count)) as $number) {
        $participants[] = new Participant("p{$number}");
    }

    // The rounds of a round robin by the circle method, the second leg
    // with the roles exchanged
    $circle = $participants;
    if (count($circle) % 2 === 1) {
        $circle[] = null;
    }
    $size = count($circle);
    $rounds = [];
    $legs = $random->getInt(1, 4) === 1 ? 2 : 1;
    // One request in six is a season with a fifth of its events taken out
    $takenOut = $random->getInt(1, 6) === 1 ? 20 : 0;
    for ($leg = 0; $leg < $legs; ++$leg) {
        $turn = $circle;
        for ($round = 0; $round < $size - 1; ++$round) {
            $events = [];
            for ($at = 0; $at < $size / 2; ++$at) {
                $a = $turn[$at];
                $b = $turn[$size - 1 - $at];
                if ($a !== null && $b !== null && $random->getInt(1, 100) > $takenOut) {
                    $events[] = $leg === 0 ? [$a, $b] : [$b, $a];
                }
            }
            $rounds[] = $events;
            $fixed = array_shift($turn);
            array_unshift($turn, array_pop($turn));
            array_unshift($turn, $fixed);
        }
    }

    $capacityChoice = $random->getInt(1, 10);
    $capacity = match (true) {
        $capacityChoice === 1 => null,
        $capacityChoice <= 5 => max(1, intdiv($count, 2)),
        default => $random->getInt(1, max(1, intdiv($count, 2))),
    };
    $slots = $random->getInt(1, 6);
    $needed = 0;
    foreach ($rounds as $events) {
        $needed += max(1, (int) ceil(count($events) / max(1, min($capacity ?? PHP_INT_MAX, intdiv($count, 2)))));
    }
    $sessions = max(1, (int) ceil($needed / $slots) + $random->getInt(-2, 3));
    $overrides = [];
    if ($random->getInt(0, 1) === 1) {
        for ($session = 0; $session < $sessions; ++$session) {
            if ($random->getInt(1, 10) <= 4) {
                $overrides[$session] = $random->getInt(1, 8);
            }
        }
    }
    $slotCount = static fn(int $session): int => $overrides[$session] ?? $slots;

    // The schedule as it was: each round from the next slot of an old
    // grid on, each event at the first position with room and neither of
    // its participants
    $oldSlots = $random->getInt(1, 10) <= 6 ? $slots : $random->getInt(1, 6);
    $layout = [];
    $held = [];
    $session = 0;
    $slot = 0;
    foreach ($rounds as $roundIndex => $events) {
        foreach ($events as $eventIndex => [$a, $b]) {
            while (
                count($held[$session][$slot] ?? []) >= 2 * ($capacity ?? PHP_INT_MAX >> 1)
                || isset($held[$session][$slot][$a->getId()])
                || isset($held[$session][$slot][$b->getId()])
            ) {
                if (++$slot >= $oldSlots) {
                    $slot = 0;
                    ++$session;
                }
            }
            $held[$session][$slot][$a->getId()] = true;
            $held[$session][$slot][$b->getId()] = true;
            $layout["{$roundIndex}:{$eventIndex}"] = [$session, $slot];
        }
        if (++$slot >= $oldSlots) {
            $slot = 0;
            ++$session;
        }
    }

    $pinned = [];
    $pinMode = $random->getInt(0, 4);
    $firstRounds = $random->getInt(1, max(1, intdiv(count($rounds), 2)));
    $share = $random->getInt(5, 35);
    $pinCounts = [];
    foreach ($layout as $key => [$at, $atSlot]) {
        $roundIndex = (int) explode(':', $key)[0];
        $wanted = match ($pinMode) {
            2 => $random->getInt(1, 100) <= $share,
            3, 4 => $roundIndex < $firstRounds,
            default => false,
        };
        if (
            !$wanted
            || $at >= $sessions
            || $atSlot >= $slotCount($at)
            || ($capacity !== null && ($pinCounts["{$at}:{$atSlot}"] ?? 0) >= $capacity)
        ) {
            continue;
        }
        $pinCounts["{$at}:{$atSlot}"] = ($pinCounts["{$at}:{$atSlot}"] ?? 0) + 1;
        $pinned[$key] = true;
    }

    $currentMode = $random->getInt(0, 3);
    $shift = $random->getInt(1, 5) === 1 ? $random->getInt(0, 2) : 0;
    $movable = [];
    $pins = [];
    $number = 0;
    foreach ($rounds as $roundIndex => $events) {
        foreach ($events as $eventIndex => [$a, $b]) {
            $key = "{$roundIndex}:{$eventIndex}";
            $id = 'e' . (++$number);
            [$at, $atSlot] = $layout[$key];
            if (isset($pinned[$key])) {
                $pins[] = new PinnedEvent($id, $a, $b, $at, $atSlot);
            } elseif ($currentMode === 1 || ($currentMode >= 2 && $random->getInt(1, 10) <= 6)) {
                $movable[] = new MovableEvent($id, $a, $b, $at + $shift, $atSlot);
            } else {
                $movable[] = new MovableEvent($id, $a, $b);
            }
        }
    }

    $objectives = $random->getInt(1, 10) <= 3
        ? []
        : array_slice($random->shuffleArray(RepackObjective::cases()), 0, $random->getInt(1, count(RepackObjective::cases())));
    $budgets = [200_000, 50_000, 5_000, 500, 50, 1];

    return new RepackRequest(
        $random->shuffleArray($movable),
        $random->shuffleArray($pins),
        SessionGrid::shapeOnly($sessions, $slots, $overrides, $capacity),
        new RepackOptions(stepBudget: $budgets[$random->getInt(0, count($budgets) - 1)], objectives: $objectives)
    );
}

describe('The repacker', function (): void {
    it('chooses by the gap slots and late starts that the audit then reports, on generated requests', function (): void {
        $random = new Randomizer(new Xoshiro256StarStar(262_010));
        $gapSlots = 0;
        $lateStarts = 0;
        $withPins = 0;
        for ($run = 0; $run < 160; ++$run) {
            $request = auditedRequest($random);
            $outcome = new ScheduleRepacker()->repack($request);

            // The schedule returned, in the indexes the searches use
            $indexed = IndexedRequest::of($request);
            $indexOfEvent = array_flip($indexed->eventIds);
            $positions = [];
            foreach ($outcome->getAssignments() as $assignment) {
                $positions[$indexOfEvent[$assignment->getEventId()]] = [$assignment->getSession(), $assignment->getSlot()];
            }
            $problem = $indexed->problem;
            $metrics = new PlacementMetrics($problem);

            // What the audit counts, cell by cell
            $auditedGaps = [];
            foreach ($outcome->getContiguityBrokenViolations() as $violation) {
                $auditedGaps[$indexed->participantIndexes[$violation->getParticipant()->getId()]][$violation->getSession()] = $violation->getGapSlots();
            }
            $auditedLate = [];
            foreach ($outcome->getLateStartViolations() as $violation) {
                $auditedLate[] = $indexed->participantIndexes[$violation->getParticipant()->getId()] . ':' . $violation->getSession();
            }
            sort($auditedLate);

            // What the one definition counts, cell by cell
            $movableSlots = [];
            foreach ($positions as $eventIndex => [$session, $slot]) {
                foreach ($problem->events[$eventIndex] as $pid) {
                    $movableSlots[$pid][$session][$slot] = true;
                }
            }
            $late = [];
            foreach ($movableSlots as $pid => $bySession) {
                foreach ($bySession as $session => $slots) {
                    if (PlacementMetrics::startsLateInSession($slots, $problem->pinnedSlotsOf[$pid][$session] ?? [])) {
                        $late[] = "{$pid}:{$session}";
                    }
                }
            }
            sort($late);

            expect($metrics->gaps($positions))->toEqual($auditedGaps)
                ->and($metrics->gapSlots($positions))->toBe($outcome->getGapSlotCount())
                ->and($late)->toBe($auditedLate)
                ->and($metrics->lateStarts($positions))->toBe(count($outcome->getLateStartViolations()))
                // The searches never put a participant at a position twice,
                // and the audit, which looks, finds no such position
                ->and($outcome->getParticipantDoubleBookedViolations())->toBe([]);

            $gapSlots += $outcome->getGapSlotCount();
            $lateStarts += count($auditedLate);
            $withPins += (int) ($request->getPinnedEvents() !== []);
        }

        // The requests reach what is compared: gaps, late starts and pins
        expect($gapSlots)->toBeGreaterThan(100)
            ->and($lateStarts)->toBeGreaterThan(100)
            ->and($withPins)->toBeGreaterThan(40);
    });
});
