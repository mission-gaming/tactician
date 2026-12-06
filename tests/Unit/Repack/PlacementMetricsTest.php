<?php

declare(strict_types=1);

use MissionGaming\Tactician\Repack\Internal\PlacementMetrics;
use MissionGaming\Tactician\Repack\Internal\RepackProblem;
use MissionGaming\Tactician\Repack\RepackObjective;

/** A grid that holds every pin below: the figures read no grid */
const METRICS_GRID = [4, 4, 4, 4, 4, 4];

describe('PlacementMetrics', function (): void {
    it('counts the gap slots of a participant in a session, pins included, where it has a movable event there', function (): void {
        // Participant 0: a movable event at slot 0 and a pin at slot 3 of
        // session 0, so slots 1 and 2 are a gap. Participant 1 has the same
        // slots in session 1 with pins only, which is no gap of the repack's
        $metrics = new PlacementMetrics(
            RepackProblem::of(
                [0 => [0, 2]],
                [[[0, 3], 0, 3], [[1, 4], 1, 0], [[1, 5], 1, 3]],
                METRICS_GRID,
                1
            )
        );

        expect($metrics->gapSlots([0 => [0, 0]]))->toBe(2)
            ->and($metrics->gaps([0 => [0, 0]]))->toBe([0 => [0 => 2]])
            ->and($metrics->gapSlots([]))->toBe(0);
    });

    it('counts a gap once for each session it is in', function (): void {
        $metrics = new PlacementMetrics(RepackProblem::of([0 => [0, 1], 1 => [0, 2], 2 => [0, 1], 3 => [0, 2]], [], METRICS_GRID, 1));
        $positions = [0 => [0, 0], 1 => [0, 2], 2 => [1, 0], 3 => [1, 3]];

        // Participant 0 waits one slot in session 0 and two in session 1
        expect($metrics->gaps($positions))->toBe([0 => [0 => 1, 1 => 2]])
            ->and($metrics->gapSlots($positions))->toBe(3);
    });

    it('lists the sessions that hold one event, and that one movable', function (): void {
        // Session 0: one pin. Session 1: one movable event. Session 2: a
        // movable event and a pin. Session 3: two movable events. Session 4
        // is empty. Session 5: one movable event
        $metrics = new PlacementMetrics(
            RepackProblem::of(
                [0 => [0, 1], 1 => [2, 3], 2 => [4, 5], 3 => [6, 7], 4 => [0, 1]],
                [[[8, 9], 0, 0], [[8, 9], 2, 1]],
                METRICS_GRID,
                1
            )
        );

        expect($metrics->loneEventSessions([0 => [1, 0], 1 => [2, 0], 2 => [3, 0], 3 => [3, 1], 4 => [5, 0]]))->toBe([1, 5]);
    });

    it('counts the sessions a participant sits out between its first and its last, pins included', function (): void {
        // Participant 0: a pin in session 0, movable events in sessions 2
        // and 5: sessions 1, 3 and 4 are idle. Participant 1: session 2
        // only. Participant 2: session 5 only. Participant 3 is pinned in
        // sessions 0 and 4 and has no movable event: not counted
        $metrics = new PlacementMetrics(
            RepackProblem::of(
                [0 => [0, 1], 1 => [0, 2]],
                [[[0, 3], 0, 0], [[3, 4], 4, 0]],
                METRICS_GRID,
                1
            )
        );
        $positions = [0 => [2, 0], 1 => [5, 0]];

        expect($metrics->idleSessionsByParticipant($positions))->toBe([0 => [1, 3, 4]])
            ->and($metrics->idleSessions($positions))->toBe(3)
            ->and($metrics->idleSessions([0 => [2, 0]]))->toBe(1)
            ->and($metrics->idleSessions([]))->toBe(0);
    });

    it('lists the lone-event sessions ascending, whatever order the events come in', function (): void {
        $metrics = new PlacementMetrics(RepackProblem::of([0 => [0, 1], 1 => [2, 3], 2 => [4, 5]], [], METRICS_GRID, 1));

        expect($metrics->loneEventSessions([0 => [4, 0], 1 => [1, 0], 2 => [3, 0]]))->toBe([1, 3, 4]);
    });

    it('counts the idle sessions of every participant, after one that has none', function (): void {
        // Participant 0 plays in sessions 0 and 1, with no session between
        // them; participant 2, met after it, plays in sessions 0 and 3
        $metrics = new PlacementMetrics(RepackProblem::of([0 => [0, 1], 1 => [0, 3], 2 => [2, 4], 3 => [2, 5]], [], METRICS_GRID, 1));
        $positions = [0 => [0, 0], 1 => [1, 0], 2 => [0, 1], 3 => [3, 0]];

        expect($metrics->idleSessionsByParticipant($positions))->toBe([2 => [1, 2]])
            ->and($metrics->idleSessions($positions))->toBe(2);
    });

    it('counts a placed event as moved when it is not at its current position', function (): void {
        $metrics = new PlacementMetrics(
            RepackProblem::of(
                [0 => [0, 1], 1 => [2, 3], 2 => [4, 5], 3 => [6, 7], 4 => [8, 9]],
                [],
                METRICS_GRID,
                1,
                // Event 3 states none; event 4's is not a position of any grid here
                [0 => [0, 0], 1 => [0, 1], 2 => [1, 0], 4 => [9, 9]]
            )
        );

        // 0 stays; 1 changes slot; 2 is unplaced; 3 has no current position; 4 cannot be where it says
        expect($metrics->moved([0 => [0, 0], 1 => [0, 2], 3 => [1, 0], 4 => [1, 1]]))->toBe([1, 4]);
    });

    it('scores a schedule by the objectives in their order', function (): void {
        $metrics = new PlacementMetrics(
            RepackProblem::of(
                [0 => [0, 1], 1 => [0, 2]],
                [],
                METRICS_GRID,
                1,
                [0 => [0, 0], 1 => [0, 1]]
            )
        );
        // Event 0 moved to session 2: one moved event, two lone-event
        // sessions, one idle session (participant 0 sits out session 1)
        $positions = [0 => [2, 0], 1 => [0, 1]];

        expect($metrics->score($positions, []))->toBe([])
            ->and($metrics->score($positions, [RepackObjective::LeastChurn]))->toBe([1])
            ->and($metrics->score($positions, [RepackObjective::FewestLoneEventSessions, RepackObjective::FewestIdleSessions, RepackObjective::LeastChurn]))
            ->toBe([2, 1, 1]);
    });

    it('counts every participant of an event, however many it has', function (): void {
        // The repacker takes pairwise events only; the figures themselves
        // are written over a list of participants. One event of three
        // participants in session 2, and each of the three pinned in
        // session 0 with a fourth
        $metrics = new PlacementMetrics(
            RepackProblem::of(
                [0 => [0, 1, 2]],
                [[[0, 3], 0, 0], [[1, 3], 0, 1], [[2, 3], 0, 2]],
                METRICS_GRID,
                1
            )
        );

        // Session 1 is idle for each of the three, and one event in a
        // session is one lone-event session, not three. At slot 3 of
        // session 0 the three wait two slots, one slot and none
        expect($metrics->idleSessions([0 => [2, 0]]))->toBe(3)
            ->and($metrics->loneEventSessions([0 => [2, 0]]))->toBe([2])
            ->and($metrics->gapSlots([0 => [0, 3]]))->toBe(3);
    });

    it('defines the gap slots of one participant\'s session from its movable and pinned slots', function (): void {
        // Movable events at slots 1 and 4: slots 2 and 3 are a gap
        expect(PlacementMetrics::gapSlotsOfSession([1 => true, 4 => true], []))->toBe(2)
            // A pin at slot 3 is a slot played: one gap slot is left
            ->and(PlacementMetrics::gapSlotsOfSession([1 => true, 4 => true], [3]))->toBe(1)
            // A pin before the first movable slot widens the span
            ->and(PlacementMetrics::gapSlotsOfSession([4 => true], [0]))->toBe(3)
            // Pins and a movable event with no hole between them
            ->and(PlacementMetrics::gapSlotsOfSession([2 => true], [0, 1, 3]))->toBe(0)
            // One slot is no gap, wherever it is
            ->and(PlacementMetrics::gapSlotsOfSession([5 => true], []))->toBe(0)
            // A pin at the slot of a movable event is one slot played, not two
            ->and(PlacementMetrics::gapSlotsOfSession([0 => true, 2 => true], [2]))->toBe(1)
            // A session of pins only is history: never a gap of the repack's
            ->and(PlacementMetrics::gapSlotsOfSession([], [0, 3]))->toBe(0);
    });

    it('defines a late start of one participant\'s session from its movable and pinned slots', function (): void {
        expect(PlacementMetrics::startsLateInSession([2 => true], []))->toBeTrue()
            ->and(PlacementMetrics::startsLateInSession([0 => true], []))->toBeFalse()
            // A pin at the first slot is a start at the first slot
            ->and(PlacementMetrics::startsLateInSession([2 => true], [0]))->toBeFalse()
            // A pin after the first slot starts late as a movable event does
            ->and(PlacementMetrics::startsLateInSession([3 => true], [1]))->toBeTrue()
            // A session of pins only is history: never a late start of the repack's
            ->and(PlacementMetrics::startsLateInSession([], [2]))->toBeFalse();
    });

    it('counts the late starts of a schedule, one for each participant and session, pins included', function (): void {
        // Session 0: 0 and 1 play at slot 1, and 0 is pinned at slot 0, so
        // only 1 starts late. Session 1: 2 and 3 play at slot 2, both late.
        // Session 2: 4 is pinned at slot 1 and has no movable event there,
        // which is not counted
        $metrics = new PlacementMetrics(
            RepackProblem::of(
                [0 => [0, 1], 1 => [2, 3]],
                [[[0, 5], 0, 0], [[4, 5], 2, 1]],
                METRICS_GRID,
                1
            )
        );

        expect($metrics->lateStarts([0 => [0, 1], 1 => [1, 2]]))->toBe(3)
            ->and($metrics->lateStarts([0 => [0, 1], 1 => [1, 0]]))->toBe(1)
            ->and($metrics->lateStarts([]))->toBe(0);
    });

    it('gives the lowest and the highest of some indexes', function (): void {
        expect(PlacementMetrics::span([4, 1, 3]))->toBe([1, 4])
            ->and(PlacementMetrics::span([0]))->toBe([0, 0]);
    });
});
