<?php

declare(strict_types=1);

use MissionGaming\Tactician\Exceptions\InvalidInputException;
use MissionGaming\Tactician\Repack\Internal\GapLowerBound;
use MissionGaming\Tactician\Repack\Internal\GapSearch;
use MissionGaming\Tactician\Repack\Internal\LeftoverRecolourer;
use MissionGaming\Tactician\Repack\Internal\RepackProblem;
use MissionGaming\Tactician\Repack\Internal\RoundColouring;
use MissionGaming\Tactician\Repack\Internal\StepBudget;

describe('RepackProblem', function (): void {
    it('computes the views of its pins and its empty board once, from the one list of pins', function (): void {
        // Two sessions of two and three slots, two events to a slot. Pins:
        // 0 v 3 at 1:2, 0 v 4 at 1:0, 1 v 2 at 0:1
        $problem = RepackProblem::of(
            [[0, 1], [1, 2]],
            [[[0, 3], 1, 2], [[0, 4], 1, 0], [[1, 2], 0, 1]],
            [2, 3],
            2
        );

        expect($problem->pinSlots)->toBe([1 => [0 => [0, 2], 3 => [2], 4 => [0]], 0 => [1 => [1], 2 => [1]]])
            ->and($problem->pinCounts)->toBe([1 => [2 => 1, 0 => 1], 0 => [1 => 1]])
            ->and($problem->pinnedSlotsOf)->toBe([0 => [1 => [2, 0]], 3 => [1 => [2]], 4 => [1 => [0]], 1 => [0 => [1]], 2 => [0 => [1]]])
            ->and($problem->positionList)->toBe([[0, 0], [0, 1], [1, 0], [1, 1], [1, 2]])
            ->and($problem->indexOf)->toBe([0 => [0, 1], 1 => [2, 3, 4]])
            ->and($problem->positionsOfSession)->toBe([0 => [0, 1], 1 => [2, 3, 4]])
            ->and($problem->room)->toBe([2, 1, 1, 2, 1])
            ->and($problem->pinnedAt)->toBe([2 => [0 => true, 4 => true], 4 => [0 => true, 3 => true], 1 => [1 => true, 2 => true]])
            ->and($problem->pairs)->toBe([[0, 1], [1, 2]])
            ->and($problem->pairwise())->toBe([[0, 1], [1, 2]]);
    });

    it('has a pairwise view only where every event has two participants', function (): void {
        $problem = RepackProblem::of([[0, 1], [0, 1, 2]], [], [3], 1);

        expect($problem->pairs)->toBeNull()
            ->and($problem->events)->toBe([[0, 1], [0, 1, 2]])
            ->and(static fn(): array => $problem->pairwise())->toThrow(InvalidInputException::class);
    });

    it('is refused by every search that places events when it has an event of more than two participants', function (Closure $search): void {
        $problem = RepackProblem::of([[0, 1], [0, 1, 2]], [], [3], 1);

        expect(static fn(): mixed => $search($problem))->toThrow(InvalidInputException::class);
    })->with([
        'the round layout' => [static fn(RepackProblem $problem): array => RoundColouring::of($problem, new StepBudget(100))],
        'the bound on gap slots' => [static fn(RepackProblem $problem): int => GapLowerBound::of($problem)],
        'the search for fewer gap slots' => [static function (RepackProblem $problem): array {
            $positions = [0 => [0, 0]];

            return new GapSearch(new StepBudget(100))->improve($problem, $positions, [1]);
        }],
        'the last placement step' => [static function (RepackProblem $problem): array {
            $positions = [0 => [0, 0]];

            return new LeftoverRecolourer(new StepBudget(100))->place($problem, $positions, [1]);
        }],
    ]);

    it('refuses an event or a pin of fewer than two participants, and a pin off the grid', function (Closure $make): void {
        expect($make)->toThrow(InvalidInputException::class);
    })->with([
        'an event of one participant' => [static fn(): RepackProblem => RepackProblem::of([[0]], [], [2, 1], 1)],
        'a pin of one participant' => [static fn(): RepackProblem => RepackProblem::of([[0, 1]], [[[2], 0, 0]], [2, 1], 1)],
        'a pin past the slots of its session' => [static fn(): RepackProblem => RepackProblem::of([[0, 1]], [[[2, 3], 1, 1]], [2, 1], 1)],
        'a pin in no session of the grid' => [static fn(): RepackProblem => RepackProblem::of([[0, 1]], [[[2, 3], 2, 0]], [2, 1], 1)],
        'a pin at a negative slot' => [static fn(): RepackProblem => RepackProblem::of([[0, 1]], [[[2, 3], 0, -1]], [2, 1], 1)],
    ]);

    it('takes some of its events in another order, with their current positions, and says where each came from', function (): void {
        $problem = RepackProblem::of([[0, 1], [1, 2], [2, 3]], [[[0, 4], 0, 0]], [2], 2, [0 => [0, 1], 2 => [0, 0]]);

        [$some, $back] = $problem->withEvents([2, 0]);

        expect($some->events)->toBe([[2, 3], [0, 1]])
            ->and($some->pairs)->toBe([[2, 3], [0, 1]])
            ->and($some->current)->toBe([0 => [0, 0], 1 => [0, 1]])
            ->and($back)->toBe([2, 0])
            ->and($some->pins)->toBe($problem->pins)
            ->and($some->pinSlots)->toBe($problem->pinSlots)
            ->and($some->room)->toBe($problem->room)
            ->and($some->pinnedAt)->toBe($problem->pinnedAt);
    });

    it('gives some of its events the pairwise view those events have, not the one of the events left out', function (): void {
        $problem = RepackProblem::of([[0, 1], [0, 1, 2], [2, 3]], [], [3], 1);

        [$pairwise] = $problem->withEvents([2, 0]);
        [$one] = $pairwise->withEvents([0]);
        [$withTheLarger] = $problem->withEvents([1, 2]);

        expect($problem->pairs)->toBeNull()
            ->and($pairwise->pairs)->toBe([[2, 3], [0, 1]])
            ->and($pairwise->pairwise())->toBe([[2, 3], [0, 1]])
            ->and($one->pairs)->toBe([[2, 3]])
            ->and($withTheLarger->pairs)->toBeNull();
    });

    it('holds events where they are as pins after its own, as a request with those pins would', function (): void {
        $problem = RepackProblem::of([[0, 1], [1, 2], [0, 2]], [[[0, 3], 0, 1]], [3], 2, [1 => [0, 0]]);

        $held = $problem->holding([2 => [0, 2], 1 => [0, 0]]);

        expect($held)->toEqual(RepackProblem::of(
            [[0, 1], [1, 2], [0, 2]],
            [[[0, 3], 0, 1], [[0, 2], 0, 2], [[1, 2], 0, 0]],
            [3],
            2,
            [1 => [0, 0]]
        ));
    });

    it('lays its events and pins on a grid of other slot counts', function (): void {
        $problem = RepackProblem::of([[0, 1]], [[[2, 3], 0, 1]], [3, 3, 3], 1);

        expect($problem->withSlotCounts([3, 2]))->toEqual(RepackProblem::of([[0, 1]], [[[2, 3], 0, 1]], [3, 2], 1));
    });

    it('cuts its grid to its first positions, with the pins at them only', function (): void {
        $problem = RepackProblem::of([[0, 1]], [[[2, 3], 1, 1], [[2, 3], 0, 0], [[4, 5], 1, 0]], [2, 3, 2], 1);

        expect($problem->firstPositions(3))->toEqual(RepackProblem::of([[0, 1]], [[[2, 3], 0, 0], [[4, 5], 1, 0]], [2, 1], 1))
            ->and($problem->firstPositions(2))->toEqual(RepackProblem::of([[0, 1]], [[[2, 3], 0, 0]], [2], 1))
            ->and($problem->firstPositions(7))->toEqual($problem);
    });

    it('says whether its pins close a position to every event', function (): void {
        expect(RepackProblem::of([[0, 1]], [[[2, 3], 0, 0]], [2], 2)->closesAPosition())->toBeFalse()
            ->and(RepackProblem::of([[0, 1]], [[[2, 3], 0, 0], [[4, 5], 0, 0]], [2], 2)->closesAPosition())->toBeTrue()
            ->and(RepackProblem::of([[0, 1]], [], [2], 1)->closesAPosition())->toBeFalse();
    });

    it('closes a position its pins fill, and one with room where every event has a participant pinned', function (): void {
        // Two slots of two places. The first holds a pin of 0 and 2: one
        // place is left, and the events 0-1 and 2-3 each have a
        // participant pinned there, but 1-3 has none
        $open = RepackProblem::of([[0, 1], [2, 3], [1, 3]], [[[0, 2], 0, 0]], [2], 2);
        // Without 1-3, nothing can take the place that is left
        $closed = RepackProblem::of([[0, 1], [2, 3]], [[[0, 2], 0, 0]], [2], 2);
        // And a slot of one place, which the pin fills
        $full = RepackProblem::of([[0, 1], [2, 3], [1, 3]], [[[0, 2], 0, 1]], [2], 1);

        expect($open->closedPositions())->toBe([])
            ->and($open->closesAPosition())->toBeFalse()
            ->and($closed->closedPositions())->toBe([0 => true])
            ->and($closed->closesAPosition())->toBeTrue()
            ->and($full->closedPositions())->toBe([1 => true]);
    });
});
