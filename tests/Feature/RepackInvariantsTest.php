<?php

declare(strict_types=1);

use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\Exceptions\RepackViolationsException;
use MissionGaming\Tactician\Repack\CapacityExceeded;
use MissionGaming\Tactician\Repack\ContiguityBroken;
use MissionGaming\Tactician\Repack\EventUnplaced;
use MissionGaming\Tactician\Repack\Internal\LoadPlanner;
use MissionGaming\Tactician\Repack\LateStart;
use MissionGaming\Tactician\Repack\MovableEvent;
use MissionGaming\Tactician\Repack\ParticipantDoubleBooked;
use MissionGaming\Tactician\Repack\PinnedEvent;
use MissionGaming\Tactician\Repack\RepackOptions;
use MissionGaming\Tactician\Repack\RepackOutcome;
use MissionGaming\Tactician\Repack\RepackRequest;
use MissionGaming\Tactician\Repack\ScheduleRepacker;
use MissionGaming\Tactician\Repack\SessionGrid;
use MissionGaming\Tactician\Repack\SlotAssignment;
use MissionGaming\Tactician\Repack\UnplacedEvent;
use MissionGaming\Tactician\Repack\UnplacedReason;
use MissionGaming\Tactician\Repack\ViolationKind;
use MissionGaming\Tactician\Tests\Support\RepackBruteForce;
use Random\Engine\Mt19937;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * @return array{0: array<MovableEvent>, 1: array<PinnedEvent>, 2: SessionGrid}
 *
 * @throws \MissionGaming\Tactician\Exceptions\InvalidConfigurationException
 * @throws Random\RandomException
 * @throws Exception
 */
function randomRepackInstance(int $seed): array
{
    $rng = new Randomizer(new Mt19937($seed));

    $participantCount = $rng->getInt(6, 10);
    $participants = [];
    for ($i = 1; $i <= $participantCount; ++$i) {
        $participants[] = new Participant("p{$i}", "P{$i}");
    }

    $sessions = [];
    $sessionCount = $rng->getInt(2, 3);
    for ($i = 0; $i < $sessionCount; ++$i) {
        $sessions[] = new DateTimeImmutable(
            sprintf('2026-08-%02d 20:00', 12 + 7 * $i),
            new DateTimeZone('Europe/London')
        );
    }
    $slotsPerSession = $rng->getInt(3, 4);
    $capacity = $rng->getInt(2, 4);
    $grid = new SessionGrid($sessions, new DateInterval('PT30M'), $slotsPerSession, [], $capacity);

    // A random multigraph: repeated pairings are deliberate
    $movable = [];
    $eventCount = $rng->getInt(8, 20);
    for ($i = 1; $i <= $eventCount; ++$i) {
        $a = $rng->getInt(0, $participantCount - 1);
        $b = $rng->getInt(0, $participantCount - 2);
        if ($b >= $a) {
            ++$b;
        }
        $movable[] = new MovableEvent("m{$i}", $participants[$a], $participants[$b]);
    }

    // Random legal pins: never two pins sharing a participant at one
    // position, never over capacity
    $pinned = [];
    $pinnedAt = [];
    $countAt = [];
    $attempts = $rng->getInt(0, 6);
    for ($i = 1; $i <= $attempts; ++$i) {
        $a = $rng->getInt(0, $participantCount - 1);
        $b = $rng->getInt(0, $participantCount - 2);
        if ($b >= $a) {
            ++$b;
        }
        $session = $rng->getInt(0, $sessionCount - 1);
        $slot = $rng->getInt(0, $slotsPerSession - 1);
        $position = "{$session}:{$slot}";
        if (($countAt[$position] ?? 0) >= $capacity) {
            continue;
        }
        if (isset($pinnedAt["{$position}:{$a}"]) || isset($pinnedAt["{$position}:{$b}"])) {
            continue;
        }
        $pinned[] = new PinnedEvent("x{$i}", $participants[$a], $participants[$b], $session, $slot);
        $pinnedAt["{$position}:{$a}"] = true;
        $pinnedAt["{$position}:{$b}"] = true;
        $countAt[$position] = ($countAt[$position] ?? 0) + 1;
    }

    return [$movable, $pinned, $grid];
}

/**
 * Assert nobody occupies one position twice, counting pins, and that the
 * audit agrees.
 *
 * @param array<MovableEvent> $movable
 * @param array<PinnedEvent> $pinned
 */
function assertProperness(RepackOutcome $outcome, array $movable, array $pinned): void
{
    $participantsByEvent = [];
    foreach ($movable as $event) {
        $participantsByEvent[$event->getId()] = $event->getParticipants();
    }

    $seen = [];
    foreach ($outcome->getAssignments() as $assignment) {
        foreach ($participantsByEvent[$assignment->getEventId()] as $participant) {
            $key = "{$assignment->getSession()}:{$assignment->getSlot()}:{$participant->getId()}";
            expect($seen)->not->toHaveKey($key);
            $seen[$key] = $assignment->getEventId();
        }
    }
    foreach ($pinned as $pin) {
        foreach ($pin->getParticipants() as $participant) {
            $key = "{$pin->getSession()}:{$pin->getSlot()}:{$participant->getId()}";
            expect($seen)->not->toHaveKey($key);
            $seen[$key] = $pin->getId();
        }
    }

    expect($outcome->getViolationsOfKind(ViolationKind::ParticipantDoubleBooked))->toBe([]);
}

/**
 * Assert the "no slot available" reason is literally true: no position
 * on the grid has capacity left with both participants free.
 *
 * @param array<MovableEvent> $movable
 * @param array<PinnedEvent> $pinned
 *
 * @throws \MissionGaming\Tactician\Exceptions\InvalidConfigurationException
 */
function assertNoSlotAvailableIsLiteral(
    RepackOutcome $outcome,
    array $movable,
    array $pinned,
    SessionGrid $grid
): void {
    $participantsByEvent = [];
    foreach ($movable as $event) {
        $participantsByEvent[$event->getId()] = $event->getParticipants();
    }

    $occupancy = [];
    $busy = [];
    foreach ($outcome->getAssignments() as $assignment) {
        $position = "{$assignment->getSession()}:{$assignment->getSlot()}";
        $occupancy[$position] = ($occupancy[$position] ?? 0) + 1;
        foreach ($participantsByEvent[$assignment->getEventId()] as $participant) {
            $busy["{$position}:{$participant->getId()}"] = true;
        }
    }
    foreach ($pinned as $pin) {
        $position = "{$pin->getSession()}:{$pin->getSlot()}";
        $occupancy[$position] = ($occupancy[$position] ?? 0) + 1;
        foreach ($pin->getParticipants() as $participant) {
            $busy["{$position}:{$participant->getId()}"] = true;
        }
    }

    foreach ($outcome->getUnplaced() as $unplaced) {
        if ($unplaced->getReason() !== UnplacedReason::NoSlotAvailable) {
            continue;
        }
        [$a, $b] = $participantsByEvent[$unplaced->getEventId()];
        for ($session = 0; $session < $grid->getSessionCount(); ++$session) {
            for ($slot = 0; $slot < $grid->getSlotCount($session); ++$slot) {
                $position = "{$session}:{$slot}";
                $freePositionExists = ($occupancy[$position] ?? 0) < ($grid->getCapacityLimit() ?? PHP_INT_MAX)
                    && !isset($busy["{$position}:{$a->getId()}"])
                    && !isset($busy["{$position}:{$b->getId()}"]);
                expect($freePositionExists)->toBeFalse();
            }
        }
    }
}

/**
 * Assert pattern violations arrive in scope order within each kind:
 * participant id ascending, then session ascending.
 */
function assertScopeOrder(RepackOutcome $outcome): void
{
    foreach ([ViolationKind::ContiguityBroken, ViolationKind::LateStart] as $kind) {
        $previous = null;
        foreach ($outcome->getViolationsOfKind($kind) as $violation) {
            assert($violation instanceof ContiguityBroken || $violation instanceof LateStart);
            $current = [$violation->getParticipant()->getId(), $violation->getSession()];
            if ($previous !== null) {
                $comparison = strcmp($previous[0], $current[0]) ?: $previous[1] <=> $current[1];
                expect($comparison)->toBeLessThan(1);
            }
            $previous = $current;
        }
    }
}

describe('Repack invariants', function (): void {
    it('assigns or reports every event, never double-books, never moves a pin', function (int $seed): void {
        [$movable, $pinned, $grid] = randomRepackInstance($seed);

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $grid));

        // Exact reconciliation: nothing vanishes
        $accounted = [];
        foreach ($outcome->getAssignments() as $assignment) {
            $accounted[$assignment->getEventId()] = true;
        }
        foreach ($outcome->getUnplaced() as $unplaced) {
            expect($accounted)->not->toHaveKey($unplaced->getEventId());
            $accounted[$unplaced->getEventId()] = true;
        }
        expect(count($accounted))->toBe(count($movable));
        foreach ($movable as $event) {
            expect($accounted)->toHaveKey($event->getId());
        }

        // Pins are never re-emitted, so they hold their input position
        $movableIds = array_fill_keys(array_map(
            static fn(MovableEvent $event): string => $event->getId(),
            $movable
        ), true);
        foreach ($outcome->getAssignments() as $assignment) {
            expect($movableIds)->toHaveKey($assignment->getEventId());
        }

        assertProperness($outcome, $movable, $pinned);

        // The violation stream mirrors the unplaced list exactly
        expect(count($outcome->getViolationsOfKind(ViolationKind::EventUnplaced)))
            ->toBe(count($outcome->getUnplaced()));

        assertNoSlotAvailableIsLiteral($outcome, $movable, $pinned, $grid);
        assertScopeOrder($outcome);
    })->with(range(1, 12));

    it('produces byte-identical output whatever order the input lists are in', function (int $seed): void {
        [$movable, $pinned, $grid] = randomRepackInstance($seed);

        $repacker = new ScheduleRepacker();
        $baseline = $repacker->repack(new RepackRequest($movable, $pinned, $grid))->toArray();

        $rng = new Randomizer(new Mt19937($seed + 1000));
        $shuffledMovable = $rng->shuffleArray($movable);
        $shuffledPinned = $rng->shuffleArray($pinned);

        $shuffled = $repacker->repack(new RepackRequest($shuffledMovable, $shuffledPinned, $grid))->toArray();

        expect(json_encode($shuffled))->toBe(json_encode($baseline));
    })->with([[3], [7], [11]]);

    it('packs a complete even round robin with zero violations', function (): void {
        // K8 decomposes into 7 perfect matchings; a 7-slot session must
        // come back gap-free, late-start-free, everything placed. This is
        // the exactness case the brief says would have caught the old
        // caller-side implementation.
        $participants = [];
        for ($i = 1; $i <= 8; ++$i) {
            $participants[] = new Participant("p{$i}", "P{$i}");
        }
        $movable = [];
        for ($a = 0; $a < 8; ++$a) {
            for ($b = $a + 1; $b < 8; ++$b) {
                $movable[] = new MovableEvent(sprintf('e%d%d', $a, $b), $participants[$a], $participants[$b]);
            }
        }
        $grid = new SessionGrid(
            [new DateTimeImmutable('2026-08-12 20:00', new DateTimeZone('UTC'))],
            new DateInterval('PT30M'),
            7,
            [],
            4
        );

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, [], $grid));

        expect($outcome->isClean())->toBeTrue();
        expect($outcome->getAssignments())->toHaveCount(28);

        // Every participant plays every slot
        $slotsByParticipant = [];
        foreach ($outcome->getAssignments() as $assignment) {
            foreach ($movable as $event) {
                if ($event->getId() === $assignment->getEventId()) {
                    foreach ($event->getParticipants() as $participant) {
                        $slotsByParticipant[$participant->getId()][] = $assignment->getSlot();
                    }
                }
            }
        }
        foreach ($slotsByParticipant as $slots) {
            sort($slots);
            expect($slots)->toBe([0, 1, 2, 3, 4, 5, 6]);
        }
    });

    it('reports an odd complete round robin honestly instead of mangling it', function (): void {
        // K5 has no interval edge colouring: every participant misses one
        // slot of five, and three of the five misses are interior. The
        // contract is a proper schedule plus reported compromises — never
        // an unreported relaxation.
        $participants = [];
        for ($i = 1; $i <= 5; ++$i) {
            $participants[] = new Participant("p{$i}", "P{$i}");
        }
        $movable = [];
        for ($a = 0; $a < 5; ++$a) {
            for ($b = $a + 1; $b < 5; ++$b) {
                $movable[] = new MovableEvent(sprintf('e%d%d', $a, $b), $participants[$a], $participants[$b]);
            }
        }
        $grid = new SessionGrid(
            [new DateTimeImmutable('2026-08-12 20:00', new DateTimeZone('UTC'))],
            new DateInterval('PT30M'),
            5,
            [],
            2
        );

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, [], $grid));

        assertProperness($outcome, $movable, []);
        expect($outcome->getViolations())->not->toBe([]);
        expect(count($outcome->getAssignments()) + count($outcome->getUnplaced()))->toBe(10);
    });

    it('throws the outcome-carrying exception when opted in and the outcome is not clean', function (): void {
        // K5 cannot pack clean (see the honesty test above), so opting
        // into throwing must throw — and lose nothing: the exception
        // carries the exact outcome the default contract returns
        $participants = [];
        for ($i = 1; $i <= 5; ++$i) {
            $participants[] = new Participant("p{$i}", "P{$i}");
        }
        $movable = [];
        for ($a = 0; $a < 5; ++$a) {
            for ($b = $a + 1; $b < 5; ++$b) {
                $movable[] = new MovableEvent(sprintf('e%d%d', $a, $b), $participants[$a], $participants[$b]);
            }
        }
        $grid = new SessionGrid(
            [new DateTimeImmutable('2026-08-12 20:00', new DateTimeZone('UTC'))],
            new DateInterval('PT30M'),
            5,
            [],
            2
        );

        $repacker = new ScheduleRepacker();
        $returned = $repacker->repack(new RepackRequest($movable, [], $grid));

        try {
            $repacker->repack(new RepackRequest(
                $movable,
                [],
                $grid,
                new RepackOptions(throwOnViolations: true)
            ));
            expect(false)->toBeTrue();
        } catch (RepackViolationsException $exception) {
            expect($exception->getOutcome()->toArray())->toBe($returned->toArray());
            expect($exception->getDiagnosticReport())->toContain('Repack violations by kind:');
        }
    });

    it('does not throw on a clean outcome even when opted in', function (): void {
        $participants = [];
        for ($i = 1; $i <= 8; ++$i) {
            $participants[] = new Participant("p{$i}", "P{$i}");
        }
        $movable = [];
        for ($a = 0; $a < 8; ++$a) {
            for ($b = $a + 1; $b < 8; ++$b) {
                $movable[] = new MovableEvent(sprintf('e%d%d', $a, $b), $participants[$a], $participants[$b]);
            }
        }
        $grid = new SessionGrid(
            [new DateTimeImmutable('2026-08-12 20:00', new DateTimeZone('UTC'))],
            new DateInterval('PT30M'),
            7,
            [],
            4
        );

        $outcome = new ScheduleRepacker()->repack(new RepackRequest(
            $movable,
            [],
            $grid,
            new RepackOptions(throwOnViolations: true)
        ));

        expect($outcome->isClean())->toBeTrue();
    });
});

/**
 * The grid of a random instance with its capacity replaced, and
 * optionally with its instants taken away.
 *
 * @throws MissionGaming\Tactician\Exceptions\InvalidConfigurationException
 */
function regridded(SessionGrid $grid, ?int $capacityPerSlot, bool $shapeOnly): SessionGrid
{
    $overrides = [];
    for ($session = 0; $session < $grid->getSessionCount(); ++$session) {
        $overrides[$session] = $grid->getSlotCount($session);
    }

    return $shapeOnly
        ? SessionGrid::shapeOnly($grid->getSessionCount(), 1, $overrides, $capacityPerSlot)
        : new SessionGrid(
            array_map($grid->getSessionStart(...), array_keys($overrides)),
            $grid->getSlotInterval(),
            1,
            $overrides,
            $capacityPerSlot
        );
}

/**
 * The repack of a random instance, with one more record of every kind
 * added, so that every class the outcome can hold is in it whatever the
 * instance happened to produce.
 *
 * @throws MissionGaming\Tactician\Exceptions\TacticianException
 * @throws Random\RandomException
 * @throws Exception
 */
function outcomeWithEveryRecord(int $seed): RepackOutcome
{
    [$movable, $pinned, $grid] = randomRepackInstance($seed);
    $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $grid));

    $one = new Participant('extra-1', 'Extra One');
    $two = new Participant('extra-2', 'Extra Two');

    return new RepackOutcome(
        [
            ...$outcome->getAssignments(),
            new SlotAssignment('extra-shape-only', 0, 0, null),
        ],
        [
            ...$outcome->getUnplaced(),
            new UnplacedEvent('extra-u1', UnplacedReason::ParticipantOverCapacity, $one),
            new UnplacedEvent('extra-u2', UnplacedReason::NoSlotAvailable),
        ],
        [
            ...$outcome->getViolations(),
            new ParticipantDoubleBooked($one, 0, 1, ['extra-a', 'extra-b']),
            new EventUnplaced('extra-u1', UnplacedReason::ParticipantOverCapacity, $one),
            new EventUnplaced('extra-u2', UnplacedReason::NoSlotAvailable),
            new ContiguityBroken($two, 1, 2, [0, 3]),
            new LateStart($two, 1, 1),
            new CapacityExceeded($one, 5, 3),
            new CapacityExceeded(null, 9, 8),
        ],
        $outcome->isBudgetExhausted()
    );
}

/**
 * Every copy of an outcome that differs from it in exactly one field of
 * one record, or by one record added or removed, keyed by what was
 * changed.
 *
 * @return array<string, RepackOutcome>
 *
 * @throws MissionGaming\Tactician\Exceptions\TacticianException
 */
function singleChangeMutants(RepackOutcome $outcome): array
{
    $assignments = $outcome->getAssignments();
    $unplaced = $outcome->getUnplaced();
    $violations = $outcome->getViolations();
    $other = new Participant('someone-else', 'Someone Else');

    $mutants = [];

    foreach ($assignments as $i => $a) {
        $kickoff = $a->hasStartsAt() ? $a->getStartsAt() : null;
        $changed = [
            'event id' => new SlotAssignment($a->getEventId() . '~', $a->getSession(), $a->getSlot(), $kickoff),
            'session' => new SlotAssignment($a->getEventId(), $a->getSession() + 1, $a->getSlot(), $kickoff),
            'slot' => new SlotAssignment($a->getEventId(), $a->getSession(), $a->getSlot() + 1, $kickoff),
            'start time' => new SlotAssignment(
                $a->getEventId(),
                $a->getSession(),
                $a->getSlot(),
                $kickoff instanceof DateTimeImmutable
                    ? $kickoff->modify('+1 second')
                    : new DateTimeImmutable('2026-08-12 19:00:00', new DateTimeZone('UTC'))
            ),
        ];
        if ($kickoff instanceof DateTimeImmutable) {
            $changed['kickoff removed'] = new SlotAssignment($a->getEventId(), $a->getSession(), $a->getSlot(), null);
        }
        foreach ($changed as $what => $replacement) {
            $mutants["assignment {$i}: {$what}"] = new RepackOutcome(array_replace($assignments, [$i => $replacement]), $unplaced, $violations);
        }

        $without = $assignments;
        unset($without[$i]);
        $mutants["assignment {$i}: removed"] = new RepackOutcome(array_values($without), $unplaced, $violations);
        $mutants["assignment {$i}: twice"] = new RepackOutcome([...$assignments, $a], $unplaced, $violations);
    }

    foreach ($unplaced as $i => $u) {
        $otherReason = $u->getReason() === UnplacedReason::NoSlotAvailable
            ? UnplacedReason::ParticipantOverCapacity
            : UnplacedReason::NoSlotAvailable;
        $changed = [
            'event id' => new UnplacedEvent($u->getEventId() . '~', $u->getReason(), $u->getParticipant()),
            'reason' => new UnplacedEvent($u->getEventId(), $otherReason, $u->getParticipant()),
            'participant' => new UnplacedEvent($u->getEventId(), $u->getReason(), $u->getParticipant() === null ? $other : null),
        ];
        foreach ($changed as $what => $replacement) {
            $mutants["unplaced {$i}: {$what}"] = new RepackOutcome($assignments, array_replace($unplaced, [$i => $replacement]), $violations);
        }

        $without = $unplaced;
        unset($without[$i]);
        $mutants["unplaced {$i}: removed"] = new RepackOutcome($assignments, array_values($without), $violations);
    }

    foreach ($violations as $i => $v) {
        $changed = match (true) {
            $v instanceof ParticipantDoubleBooked => [
                'participant' => new ParticipantDoubleBooked($other, $v->getSession(), $v->getSlot(), $v->getEventIds()),
                'session' => new ParticipantDoubleBooked($v->getParticipant(), $v->getSession() + 1, $v->getSlot(), $v->getEventIds()),
                'slot' => new ParticipantDoubleBooked($v->getParticipant(), $v->getSession(), $v->getSlot() + 1, $v->getEventIds()),
                'event ids' => new ParticipantDoubleBooked($v->getParticipant(), $v->getSession(), $v->getSlot(), [...$v->getEventIds(), 'one-more']),
            ],
            $v instanceof EventUnplaced => [
                'event id' => new EventUnplaced($v->getEventId() . '~', $v->getReason(), $v->getParticipant()),
                'reason' => new EventUnplaced(
                    $v->getEventId(),
                    $v->getReason() === UnplacedReason::NoSlotAvailable ? UnplacedReason::ParticipantOverCapacity : UnplacedReason::NoSlotAvailable,
                    $v->getParticipant()
                ),
                'participant' => new EventUnplaced($v->getEventId(), $v->getReason(), $v->getParticipant() === null ? $other : null),
            ],
            $v instanceof ContiguityBroken => [
                'participant' => new ContiguityBroken($other, $v->getSession(), $v->getGapSlots(), $v->getOccupiedSlots()),
                'session' => new ContiguityBroken($v->getParticipant(), $v->getSession() + 1, $v->getGapSlots(), $v->getOccupiedSlots()),
                'gap slots' => new ContiguityBroken($v->getParticipant(), $v->getSession(), $v->getGapSlots() + 1, $v->getOccupiedSlots()),
                'occupied slots' => new ContiguityBroken($v->getParticipant(), $v->getSession(), $v->getGapSlots(), [...$v->getOccupiedSlots(), 99]),
            ],
            $v instanceof LateStart => [
                'participant' => new LateStart($other, $v->getSession(), $v->getFirstSlot()),
                'session' => new LateStart($v->getParticipant(), $v->getSession() + 1, $v->getFirstSlot()),
                'first slot' => new LateStart($v->getParticipant(), $v->getSession(), $v->getFirstSlot() + 1),
            ],
            $v instanceof CapacityExceeded => [
                'participant' => new CapacityExceeded($v->getParticipant() === null ? $other : null, $v->getDemand(), $v->getCapacity()),
                'demand' => new CapacityExceeded($v->getParticipant(), $v->getDemand() + 1, $v->getCapacity()),
                'capacity' => new CapacityExceeded($v->getParticipant(), $v->getDemand(), $v->getCapacity() + 1),
            ],
            default => throw new LogicException('A violation class this test does not know: ' . $v::class),
        };
        foreach ($changed as $what => $replacement) {
            $mutants["violation {$i} ({$v->getKind()->value}): {$what}"] = new RepackOutcome($assignments, $unplaced, array_replace($violations, [$i => $replacement]));
        }

        $without = $violations;
        unset($without[$i]);
        $mutants["violation {$i} ({$v->getKind()->value}): removed"] = new RepackOutcome($assignments, $unplaced, array_values($without));
    }

    return $mutants;
}

describe('Repack outcome fingerprint', function (): void {
    it('is the same for the same request, whatever order its lists are in', function (int $seed): void {
        [$movable, $pinned, $grid] = randomRepackInstance($seed);
        $repacker = new ScheduleRepacker();
        $rng = new Randomizer(new Mt19937($seed + 2000));

        $first = $repacker->repack(new RepackRequest($movable, $pinned, $grid));
        $again = $repacker->repack(new RepackRequest($movable, $pinned, $grid));
        $shuffled = $repacker->repack(new RepackRequest($rng->shuffleArray($movable), $rng->shuffleArray($pinned), $grid));

        expect($first->fingerprint())->toMatch('/\Av1:[0-9a-f]{64}\z/');
        expect($again->fingerprint())->toBe($first->fingerprint());
        expect($shuffled->fingerprint())->toBe($first->fingerprint());
    })->with(range(1, 12));

    it('is the same for the same records in any order, and whatever the budget flag says', function (int $seed): void {
        $outcome = outcomeWithEveryRecord($seed);
        $rng = new Randomizer(new Mt19937($seed + 3000));

        for ($round = 0; $round < 5; ++$round) {
            $reordered = new RepackOutcome(
                $rng->shuffleArray($outcome->getAssignments()),
                $rng->shuffleArray($outcome->getUnplaced()),
                $rng->shuffleArray($outcome->getViolations()),
                !$outcome->isBudgetExhausted()
            );

            expect($reordered->fingerprint())->toBe($outcome->fingerprint());
        }
    })->with(range(1, 12));

    it('changes when any one field of any one record changes, or a record comes or goes', function (int $seed): void {
        $outcome = outcomeWithEveryRecord($seed);
        $fingerprint = $outcome->fingerprint();

        $mutants = singleChangeMutants($outcome);

        // The outcome holds every kind of record, so every kind was mutated
        foreach (ViolationKind::cases() as $kind) {
            expect(array_filter(array_keys($mutants), static fn(string $what): bool => str_contains($what, "({$kind->value})")))->not->toBe([]);
        }
        expect(count($mutants))->toBeGreaterThan(40);

        $seen = [$fingerprint => 'the outcome itself'];
        foreach ($mutants as $what => $mutant) {
            // Different from the original, and from every other mutant:
            // no two changes cancel out or collide
            expect($seen)->not->toHaveKey($mutant->fingerprint(), "{$what} has the fingerprint of " . ($seen[$mutant->fingerprint()] ?? ''));
            $seen[$mutant->fingerprint()] = $what;
        }
    })->with(range(1, 12));

    it('differs between different requests', function (): void {
        $fingerprints = [];
        foreach (range(1, 12) as $seed) {
            [$movable, $pinned, $grid] = randomRepackInstance($seed);
            $fingerprints[] = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $grid))->fingerprint();
        }

        expect(array_unique($fingerprints))->toHaveCount(12);
    });

    it('covers a participant by its id and nothing else of it', function (): void {
        $before = new RepackOutcome([], [], [new LateStart(new Participant('p1', 'Before'), 0, 1)]);
        $relabelled = new RepackOutcome([], [], [new LateStart(new Participant('p1', 'After', 3, ['region' => 'north']), 0, 1)]);
        $renamed = new RepackOutcome([], [], [new LateStart(new Participant('p2', 'Before'), 0, 1)]);

        expect($relabelled->fingerprint())->toBe($before->fingerprint());
        expect($renamed->fingerprint())->not->toBe($before->fingerprint());
    });
});

describe('Repacking onto a shape-only grid', function (): void {
    it('gives every event the position the instant-based grid of that shape gives it', function (int $seed): void {
        [$movable, $pinned, $grid] = randomRepackInstance($seed);
        $shape = regridded($grid, $grid->getCapacityPerSlot(), shapeOnly: true);
        $repacker = new ScheduleRepacker();

        $timed = $repacker->repack(new RepackRequest($movable, $pinned, $grid));
        $shaped = $repacker->repack(new RepackRequest($movable, $pinned, $shape));

        $positions = static fn(RepackOutcome $outcome): array => array_map(
            static fn(SlotAssignment $a): array => [$a->getEventId(), $a->getSession(), $a->getSlot()],
            $outcome->getAssignments()
        );

        expect($positions($shaped))->toBe($positions($timed));
        expect($shaped->toArray()['unplaced'])->toBe($timed->toArray()['unplaced']);
        expect($shaped->toArray()['violations'])->toBe($timed->toArray()['violations']);
        expect($shaped->isBudgetExhausted())->toBe($timed->isBudgetExhausted());

        // The one difference: no kickoff, stated as none
        expect($timed->getAssignments())->not->toBe([]);
        foreach ($timed->getAssignments() as $assignment) {
            expect($assignment->hasStartsAt())->toBeTrue();
        }
        foreach ($shaped->getAssignments() as $assignment) {
            expect($assignment->hasStartsAt())->toBeFalse();
            expect($assignment->toArray()['starts_at'])->toBeNull();
        }
        expect($shaped->fingerprint())->not->toBe($timed->fingerprint());
    })->with(range(1, 12));

    it('checks pins against the shape as it does against the instants', function (): void {
        $a = new Participant('a', 'A');
        $b = new Participant('b', 'B');

        expect(fn() => new RepackRequest([], [new PinnedEvent('x1', $a, $b, 2, 0)], SessionGrid::shapeOnly(2, 3)))
            ->toThrow(MissionGaming\Tactician\Exceptions\InvalidConfigurationException::class, 'A pinned event must sit on a grid position');
    });
});

describe('Repacking with unbounded capacity', function (): void {
    it('never reports the grid as too small, and never double-books', function (int $seed, bool $shapeOnly): void {
        [$movable, $pinned, $grid] = randomRepackInstance($seed);
        $unbounded = regridded($grid, null, $shapeOnly);

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $unbounded));

        // A CapacityExceeded with no participant is the grid's capacity
        // running out, which unbounded capacity cannot do. One that names
        // a participant is that participant having more events than free
        // positions, which no capacity changes.
        foreach ($outcome->getCapacityExceededViolations() as $violation) {
            expect($violation->getParticipant())->not->toBeNull();
        }

        assertProperness($outcome, $movable, $pinned);
        expect(count($outcome->getAssignments()) + count($outcome->getUnplaced()))->toBe(count($movable));
        expect(count($outcome->getEventUnplacedViolations()))->toBe(count($outcome->getUnplaced()));
    })->with(range(1, 12))->with([false, true]);

    it('is every capacity too large to matter', function (int $seed): void {
        [$movable, $pinned, $grid] = randomRepackInstance($seed);
        $repacker = new ScheduleRepacker();
        $events = count($movable) + count($pinned);

        $unbounded = $repacker->repack(new RepackRequest($movable, $pinned, regridded($grid, null, false)));

        // No slot can hold more than every event of the request
        foreach ([$events, $events + 1, $events * 50] as $capacity) {
            $finite = $repacker->repack(new RepackRequest($movable, $pinned, regridded($grid, $capacity, false)));

            expect($finite->toArray())->toBe($unbounded->toArray());
            expect($finite->fingerprint())->toBe($unbounded->fingerprint());
        }
    })->with(range(1, 12));

    it('places what the default capacity of 1 reports as over capacity', function (): void {
        // Four events with no participant in common, one position
        $movable = [];
        for ($i = 0; $i < 4; ++$i) {
            $movable[] = new MovableEvent("e{$i}", new Participant("a{$i}", "A{$i}"), new Participant("b{$i}", "B{$i}"));
        }
        $repacker = new ScheduleRepacker();

        $one = $repacker->repack(new RepackRequest($movable, [], SessionGrid::shapeOnly(1)));
        expect($one->getAssignments())->toHaveCount(1);
        expect($one->getCapacityExceededViolations())->toHaveCount(1);
        expect($one->getCapacityExceededViolations()[0]->getParticipant())->toBeNull();
        expect($one->getCapacityExceededViolations()[0]->getShortfall())->toBe(3);

        $unbounded = $repacker->repack(new RepackRequest($movable, [], SessionGrid::shapeOnly(1, capacityPerSlot: null)));
        expect($unbounded->isClean())->toBeTrue();
        expect($unbounded->getAssignments())->toHaveCount(4);
    });

    it('still reports a participant with more events than positions', function (): void {
        $a = new Participant('a', 'A');
        $movable = [
            new MovableEvent('e1', $a, new Participant('b', 'B')),
            new MovableEvent('e2', $a, new Participant('c', 'C')),
        ];

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, [], SessionGrid::shapeOnly(1, capacityPerSlot: null)));

        expect($outcome->getAssignments())->toHaveCount(1);
        expect($outcome->getCapacityExceededViolations())->toHaveCount(1);
        expect($outcome->getCapacityExceededViolations()[0]->getParticipant()?->getId())->toBe('a');
        expect($outcome->getCapacityExceededViolations()[0]->getDemand())->toBe(2);
        expect($outcome->getCapacityExceededViolations()[0]->getCapacity())->toBe(1);
    });

    it('leaves an event unplaced, with no capacity violation, when only its participants are in the way', function (): void {
        // Three participants, each meeting both others, two positions: a
        // position holds one of the three events, whatever the capacity
        $a = new Participant('a', 'A');
        $b = new Participant('b', 'B');
        $c = new Participant('c', 'C');
        $movable = [new MovableEvent('ab', $a, $b), new MovableEvent('ac', $a, $c), new MovableEvent('bc', $b, $c)];

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, [], SessionGrid::shapeOnly(1, 2, [], null)));

        expect($outcome->getAssignments())->toHaveCount(2);
        expect($outcome->getUnplaced())->toHaveCount(1);
        expect($outcome->getUnplaced()[0]->getReason())->toBe(UnplacedReason::NoSlotAvailable);
        expect($outcome->getCapacityExceededViolations())->toBe([]);
        assertProperness($outcome, $movable, []);
    });

    it('accepts any number of pins at one position', function (): void {
        $pinned = [];
        for ($i = 0; $i < 6; ++$i) {
            $pinned[] = new PinnedEvent("x{$i}", new Participant("a{$i}", "A{$i}"), new Participant("b{$i}", "B{$i}"), 0, 0);
        }
        $movable = [new MovableEvent('e1', new Participant('y', 'Y'), new Participant('z', 'Z'))];

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, SessionGrid::shapeOnly(1, capacityPerSlot: null)));

        expect($outcome->isClean())->toBeTrue();
        expect($outcome->getAssignmentFor('e1')?->getSlot())->toBe(0);
    });
});

describe('Repack step budget flag', function (): void {
    it('is false when the budget stopped nothing, and then a larger budget changes nothing', function (int $seed): void {
        [$movable, $pinned, $grid] = randomRepackInstance($seed);
        $repacker = new ScheduleRepacker();
        $run = static fn(int $budget): RepackOutcome => $repacker->repack(
            new RepackRequest($movable, $pinned, $grid, new RepackOptions(stepBudget: $budget))
        );

        $ample = $run(PHP_INT_MAX);
        expect($ample->isBudgetExhausted())->toBeFalse();

        // Below the default budget the searches that count their own work
        // (the round layout, the last placement step, the search for fewer
        // gap slots) have a share of their limits and no more, so that is
        // where a false flag has most to answer for: most of these budgets
        // are below it, one is the last below it, and two are above
        $budgets = [1, 3, 10, 30, 100, 300, 1_000, 3_000, 10_000, 30_000, 100_000, 199_999, 200_000, 1_400_000];
        $outcomes = array_map($run, $budgets);

        foreach ($outcomes as $at => $outcome) {
            if (!$outcome->isBudgetExhausted()) {
                // What the docblock promises of a false flag: every larger
                // budget gives this outcome, and stops nothing either
                expect($outcome->toArray())->toBe($ample->toArray());
                foreach (array_slice($outcomes, $at + 1) as $larger) {
                    expect($larger->toArray())->toBe($outcome->toArray())
                        ->and($larger->isBudgetExhausted())->toBeFalse();
                }
            }

            // Whatever the budget, the hard guarantees hold
            assertProperness($outcome, $movable, $pinned);
            expect(count($outcome->getAssignments()) + count($outcome->getUnplaced()))->toBe(count($movable));
        }

        // A single step cannot carry any search of these instances through
        expect($outcomes[0]->isBudgetExhausted())->toBeTrue();
    })->with(range(1, 12));

    it('says so when a budget below the default cuts short a search that counts its own work', function (): void {
        // Participant 1 has nine events for six positions, three against
        // each of three others, and 2 and 3 meet twice: eleven events on
        // three sessions of two slots, three events to a slot. Eight is the
        // most that can be placed, and the default budget places eight.
        //
        // A budget of 100 steps is more than the planning and the packing
        // of this request spend, so no step is ever refused. What it does
        // shorten is the laying out of the events before any session is
        // chosen, which spends no step: that search has 250 position checks
        // where it has 500,000 at the default, stops there, and the outcome
        // is another one. The flag must say so. A budget of 1,000 steps is
        // enough for every search to end, and gives the default's outcome
        $p = [];
        for ($i = 1; $i <= 4; ++$i) {
            $p[$i] = new Participant("p{$i}", "P{$i}");
        }
        $movable = [];
        foreach ([[1, 2], [1, 4], [2, 3], [1, 2], [1, 3], [2, 3], [1, 2], [1, 3], [1, 4], [1, 4], [1, 3]] as $k => [$a, $b]) {
            $movable[] = new MovableEvent(sprintf('m%02d', $k), $p[$a], $p[$b]);
        }
        $repacker = new ScheduleRepacker();
        $run = static fn(?int $budget): RepackOutcome => $repacker->repack(new RepackRequest(
            $movable,
            [],
            SessionGrid::shapeOnly(3, 2, [], 3),
            $budget === null ? new RepackOptions() : new RepackOptions(stepBudget: $budget)
        ));

        $default = $run(null);
        expect($default->getAssignments())->toHaveCount(8)
            ->and($default->isBudgetExhausted())->toBeFalse();

        $short = $run(100);
        expect($short->fingerprint())->not->toBe($default->fingerprint())
            ->and($short->isBudgetExhausted())->toBeTrue();
        assertProperness($short, $movable, []);

        $enough = $run(1_000);
        expect($enough->toArray())->toBe($default->toArray())
            ->and($enough->isBudgetExhausted())->toBeFalse();
    });

    it('reports the over-capacity participants alike at every budget, and says a budget stopped a search where the capacity of the grid is not what the default reports', function (): void {
        // Eleven events among five participants on one session of two
        // slots, two events to a slot: four places. Participant 3 has six
        // events for its two positions, 2 and 4 five each and 1 four, so
        // they are short by four, three, three and two: twelve in all. An
        // event between two of them counts for both, and six such events
        // cover the twelve exactly (three of 3 v 4, and m10, m11 and m04),
        // so six events is the fewest that have to be left out for them.
        // That leaves five events for four places, which is what the
        // default budget reports for the grid.
        //
        // The four participants are counted from the request, so every
        // budget reports them alike. The six events are found by a search,
        // which a budget below the default leaves a share of its nodes:
        // with a smaller set more events are left out for the participants
        // and the grid's own violation has a smaller demand or is missing
        // (it was missing at every budget here up to 100 steps when this
        // was written). The outcome may say less about the grid then; it
        // must say that a budget stopped a search
        $p = [];
        for ($i = 1; $i <= 5; ++$i) {
            $p[$i] = new Participant("p{$i}", "P{$i}");
        }
        $movable = [];
        foreach ([1 => [3, 1], [2, 5], [3, 4], [1, 2], [3, 4], [2, 4], [1, 4], [3, 4], [3, 5], [3, 2], [2, 1]] as $k => [$a, $b]) {
            $movable[] = new MovableEvent(sprintf('m%02d', $k), $p[$a], $p[$b]);
        }
        $repacker = new ScheduleRepacker();
        $run = static fn(?int $budget): RepackOutcome => $repacker->repack(new RepackRequest(
            $movable,
            [],
            SessionGrid::shapeOnly(1, 2, [], 2),
            $budget === null ? new RepackOptions() : new RepackOptions(stepBudget: $budget)
        ));
        $capacity = static fn(RepackOutcome $outcome): array => array_map(
            static fn(CapacityExceeded $violation): array => [
                $violation->getParticipant()?->getId(),
                $violation->getDemand(),
                $violation->getCapacity(),
            ],
            $outcome->getCapacityExceededViolations()
        );
        $ofParticipants = [['p3', 6, 2], ['p2', 5, 2], ['p4', 5, 2], ['p1', 4, 2]];

        $default = $run(null);
        expect($capacity($default))->toBe([...$ofParticipants, [null, 5, 4]])
            ->and($default->isBudgetExhausted())->toBeFalse();

        foreach ([1, 3, 10, 30, 100, 300, 1_000, 10_000, 100_000] as $budget) {
            $outcome = $run($budget);
            $reported = $capacity($outcome);

            expect(array_slice($reported, 0, 4))->toBe($ofParticipants, "budget {$budget}");
            foreach (array_slice($reported, 4) as [$participant, $demand, $places]) {
                // The grid's own, never with more than is true of it
                expect($participant)->toBeNull()
                    ->and($places)->toBe(4)
                    ->and($demand)->toBeLessThanOrEqual(5);
            }
            if ($reported !== $capacity($default)) {
                expect($outcome->isBudgetExhausted())->toBeTrue("budget {$budget}");
            }
            assertProperness($outcome, $movable, []);
        }
    });

    it('is false below the default budget only when a larger budget changes nothing, where the round layout has to search', function (int $n, int $pins): void {
        // A complete round robin with some of its events pinned at
        // scattered positions, on a grid with one position to spare: the
        // first pass of the round layout leaves events over, and how far
        // its search for them gets is what a budget below the default
        // decides. These are the requests on which a budget's share of a
        // work limit, and not its steps, is what stops a search
        $rng = new Randomizer(new Mt19937(7 * $n + $pins));
        $participants = [];
        for ($i = 0; $i < $n; ++$i) {
            $participants[$i] = new Participant("p{$i}", "P{$i}");
        }
        $pairs = [];
        for ($a = 0; $a < $n; ++$a) {
            for ($b = $a + 1; $b < $n; ++$b) {
                $pairs[] = [$a, $b];
            }
        }
        $pairs = $rng->shuffleArray($pairs);
        $slots = 4;
        $sessions = intdiv($n + $slots - 1, $slots);
        $movable = [];
        $pinned = [];
        $taken = [];
        $countAt = [];
        foreach ($pairs as $k => [$a, $b]) {
            $session = $rng->getInt(0, $sessions - 1);
            $slot = $rng->getInt(0, $slots - 1);
            $at = "{$session}:{$slot}";
            if (
                count($pinned) < $pins
                && !isset($taken["{$at}:{$a}"])
                && !isset($taken["{$at}:{$b}"])
                && ($countAt[$at] ?? 0) < intdiv($n, 2)
            ) {
                $pinned[] = new PinnedEvent("x{$k}", $participants[$a], $participants[$b], $session, $slot);
                $taken["{$at}:{$a}"] = true;
                $taken["{$at}:{$b}"] = true;
                $countAt[$at] = ($countAt[$at] ?? 0) + 1;
                continue;
            }
            $movable[] = new MovableEvent("m{$k}", $participants[$a], $participants[$b]);
        }
        $grid = SessionGrid::shapeOnly($sessions, $slots, [], intdiv($n, 2));
        $repacker = new ScheduleRepacker();
        $budgets = [1, 30, 300, 1_000, 3_000, 10_000, 30_000, 100_000, 200_000, 400_000];
        $outcomes = array_map(
            static fn(int $budget): RepackOutcome => $repacker->repack(
                new RepackRequest($movable, $pinned, $grid, new RepackOptions(stepBudget: $budget))
            ),
            $budgets
        );

        foreach ($outcomes as $at => $outcome) {
            if (!$outcome->isBudgetExhausted()) {
                foreach (array_slice($outcomes, $at + 1) as $larger) {
                    expect($larger->toArray())->toBe($outcome->toArray())
                        ->and($larger->isBudgetExhausted())->toBeFalse();
                }
            }
            assertProperness($outcome, $movable, $pinned);
            expect(count($outcome->getAssignments()) + count($outcome->getUnplaced()))->toBe(count($movable));
        }
    })->with([[8, 6], [8, 12], [10, 8], [10, 20], [12, 10], [12, 30]]);

    it('is false below the default budget only when a larger budget changes nothing, on a season with its first rounds pinned in order', function (int $participants, int $legs, int $slots, int $playedOneIn): void {
        // The rounds laid on the positions with room are laid here for
        // late starts as well, on a copy of what the budgets have left and
        // on the layout's share of its work limit. Where that share cut
        // the layout short and the schedule was not kept, the stop was not
        // recorded, and at a larger budget the layout ended and was kept:
        // each of these reported no stopped budget at 1,000, 2,000 or 5,000
        // steps with another outcome at a larger one
        [$movable, $pinned, $grid] = seasonWithRoundsPinnedInOrder($participants, $legs, $slots, $playedOneIn);
        $repacker = new ScheduleRepacker();
        $outcomes = array_map(
            static fn(int $budget): RepackOutcome => $repacker->repack(
                new RepackRequest($movable, $pinned, $grid, new RepackOptions(stepBudget: $budget))
            ),
            [300, 1_000, 2_000, 5_000, 20_000, 200_000]
        );

        foreach ($outcomes as $at => $outcome) {
            if (!$outcome->isBudgetExhausted()) {
                foreach (array_slice($outcomes, $at + 1) as $larger) {
                    expect($larger->toArray())->toBe($outcome->toArray())
                        ->and($larger->isBudgetExhausted())->toBeFalse();
                }
            }
        }
    })->with([
        '12 in 1 leg, 2 slots, 1 in 5 played' => [12, 1, 2, 5],
        '14 in 1 leg, 2 slots, 1 in 4 played' => [14, 1, 2, 4],
        '14 in 1 leg, 3 slots, 1 in 5 played' => [14, 1, 3, 5],
        '16 in 1 leg, 2 slots, 1 in 2 played' => [16, 1, 2, 2],
        '18 in 1 leg, 3 slots, 1 in 4 played' => [18, 1, 3, 4],
        '20 in 1 leg, 2 slots, 1 in 3 played' => [20, 1, 2, 3],
    ]);

    it('is true for some outcome that a larger budget would have changed', function (): void {
        // Without this the property above could hold with the flag stuck on
        $changed = 0;
        foreach (range(1, 12) as $seed) {
            [$movable, $pinned, $grid] = randomRepackInstance($seed);
            $repacker = new ScheduleRepacker();
            $ample = $repacker->repack(new RepackRequest($movable, $pinned, $grid));
            $starved = $repacker->repack(new RepackRequest($movable, $pinned, $grid, new RepackOptions(stepBudget: 1)));

            expect($starved->isBudgetExhausted())->toBeTrue();
            if ($starved->fingerprint() !== $ample->fingerprint()) {
                ++$changed;
            }
        }

        expect($changed)->toBeGreaterThan(0);
    });

    it('is carried by the exception when the caller asked for one', function (): void {
        // K5 cannot pack clean, and one step stops its search
        $participants = [];
        for ($i = 1; $i <= 5; ++$i) {
            $participants[] = new Participant("p{$i}", "P{$i}");
        }
        $movable = [];
        for ($a = 0; $a < 5; ++$a) {
            for ($b = $a + 1; $b < 5; ++$b) {
                $movable[] = new MovableEvent(sprintf('e%d%d', $a, $b), $participants[$a], $participants[$b]);
            }
        }

        try {
            new ScheduleRepacker()->repack(new RepackRequest(
                $movable,
                [],
                SessionGrid::shapeOnly(1, 5, [], 2),
                new RepackOptions(stepBudget: 1, throwOnViolations: true)
            ));
            expect(false)->toBeTrue();
        } catch (RepackViolationsException $exception) {
            expect($exception->getOutcome()->isBudgetExhausted())->toBeTrue();
        }
    });

    it('is false for an outcome the last placement step changed only when a larger budget changes nothing', function (string $name): void {
        [$movable, $pinned, $grid] = smallRepackCorpus()[$name];
        $repacker = new ScheduleRepacker();
        $run = static fn(int $budget): RepackOutcome => $repacker->repack(
            new RepackRequest($movable, $pinned, $grid, new RepackOptions(stepBudget: $budget))
        );

        $ample = $run(PHP_INT_MAX);
        expect($ample->isBudgetExhausted())->toBeFalse();

        foreach ([1, 2, 5, 20, 100, 1_000, 200_000] as $budget) {
            $outcome = $run($budget);
            if (!$outcome->isBudgetExhausted()) {
                expect($outcome->toArray())->toBe($ample->toArray());
            }
            assertProperness($outcome, $movable, $pinned);
            expect(count($outcome->getAssignments()) + count($outcome->getUnplaced()))->toBe(count($movable));
        }
    })->with(array_slice(array_keys(smallRepackCorpus()), 0, 40));

    it('gives the steps after the packing a budget of their own, so a run whose searches spent theirs still closes a gap', function (): void {
        // Three participants who all meet, one event to a slot, on two
        // sessions of three slots. In one session the three events follow
        // each other and the participant of the first and the third waits
        // a slot; two events in one session and one in the other leave no
        // gap. Three steps do not carry the planning and packing through,
        // and what they leave has the gap. The search for fewer gap slots
        // closes it on three steps of its own; on the steps the searches
        // left, which is none, it could not.
        //
        // The count of placed events no longer shows the second budget (a
        // complete round robin of 24 was the case here, and then a request
        // of seven events): the rounds the events are ordered by are a
        // schedule of their own, made without a step of either budget, and
        // they are returned when the planned schedule places fewer
        $p = [];
        for ($i = 1; $i <= 3; ++$i) {
            $p[$i] = new Participant("p{$i}", "P{$i}");
        }
        $movable = [
            new MovableEvent('a', $p[1], $p[2]),
            new MovableEvent('b', $p[2], $p[3]),
            new MovableEvent('c', $p[1], $p[3]),
        ];

        $outcome = new ScheduleRepacker()->repack(new RepackRequest(
            $movable,
            [],
            SessionGrid::shapeOnly(2, 3, [], 1),
            new RepackOptions(stepBudget: 3)
        ));

        expect($outcome->isBudgetExhausted())->toBeTrue()
            ->and($outcome->getUnplaced())->toBe([])
            ->and($outcome->getAssignments())->toHaveCount(3)
            ->and($outcome->getContiguityBrokenViolations())->toBe([]);
        assertProperness($outcome, $movable, []);
    });

    it('spends no budget on the last placement step when every group of participants already fills the positions it can', function (): void {
        // Eight separate single round robins of five participants on four
        // one-slot sessions. A position holds at most two events of a group
        // of five, so 8 of each group's 10 events is the most there is, and
        // the earlier phases place exactly that. Searching for an exchange
        // anyway spent the whole default budget, and the outcome said the
        // budget had stopped a search although no budget could place more
        $participants = [];
        for ($i = 1; $i <= 40; ++$i) {
            $participants[$i] = new Participant("p{$i}", "P{$i}");
        }
        $movable = [];
        for ($group = 0; $group < 8; ++$group) {
            for ($i = 1; $i <= 5; ++$i) {
                for ($j = $i + 1; $j <= 5; ++$j) {
                    $movable[] = new MovableEvent(
                        sprintf('g%d-%d%d', $group, $i, $j),
                        $participants[$group * 5 + $i],
                        $participants[$group * 5 + $j]
                    );
                }
            }
        }

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, [], SessionGrid::shapeOnly(4, 1, [], null)));

        expect($outcome->getAssignments())->toHaveCount(64)
            ->and($outcome->getUnplaced())->toHaveCount(16)
            ->and($outcome->isBudgetExhausted())->toBeFalse();
    });

    it('spends no budget on the last placement step when only the over-capacity drops are left over', function (): void {
        // p1 has five events for the three positions of one session, so
        // two of them cannot be placed, and every other event is. Placing
        // a dropped event would only leave out another of p1's, so there
        // is nothing to search for: the planner tells the last placement
        // step that two events fit nowhere, and the step then searches for
        // no exchange. A budget of 100 steps is more than every search of
        // this request needs (75 are enough) and fewer than a needless
        // search for an exchange spends with them (the flag is true up to
        // 160 steps when the step is not told), so the flag shows which
        // happened.
        //
        // This was shown by a request of ten events at 60 steps until a
        // budget below the default began to shorten the round layout too:
        // on that request the layout's own search is cut short at every
        // budget small enough to notice the exchange search, and the flag
        // reports that. On this one the layout places everything it can
        // within its share. The two halves are also held where they are
        // made, in tests/Unit/Repack/LeftoverRecolourerTest.php: "tells
        // the last placement step how many events no placement can hold"
        // and "searches for no exchange when the events left over are as
        // many as no placement can hold"
        $p = [];
        foreach ([1, 2, 3, 4, 6] as $i) {
            $p[$i] = new Participant("p{$i}", "P{$i}");
        }
        $movable = [];
        foreach ([1 => [1, 6], [2, 6], [1, 3], [3, 1], [1, 4], [3, 4], [1, 2]] as $k => [$a, $b]) {
            $movable[] = new MovableEvent("m0{$k}", $p[$a], $p[$b]);
        }

        $outcome = new ScheduleRepacker()->repack(new RepackRequest(
            $movable,
            [],
            SessionGrid::shapeOnly(1, 3, [], 3),
            new RepackOptions(stepBudget: 100)
        ));

        expect($outcome->getAssignments())->toHaveCount(5)
            ->and(array_map(
                static fn(UnplacedEvent $u): array => [$u->getReason(), $u->getParticipant()?->getId()],
                $outcome->getUnplaced()
            ))
            ->toBe([
                [UnplacedReason::ParticipantOverCapacity, 'p1'],
                [UnplacedReason::ParticipantOverCapacity, 'p1'],
            ])
            ->and($outcome->isBudgetExhausted())->toBeFalse();
    });

    it('reports no exhausted budget when the last placement step ends at limits of its own', function (): void {
        // Four participants with 34 events on three sessions of six slots,
        // capacity 2. 30 events fit (0.2.2 placed 27), and no placement
        // holds 31, which none of the step's bounds can prove: its search
        // for a 31st ends at limits of the step's own (the position-check
        // limit, and without it the exchange limits), not at the budget.
        // So the flag stays false, and a budget as large as there is gives
        // the same outcome. That the position-check limit stops the step is
        // pinned by the unit tests of LeftoverRecolourer
        $edges = [[1, 0], [3, 2], [0, 1], [1, 2], [3, 1], [1, 3], [1, 3], [1, 3], [1, 3], [0, 1], [3, 0], [0, 3], [3, 0], [0, 1], [0, 2], [0, 1], [1, 2], [2, 1], [2, 0], [2, 1], [0, 3], [0, 1], [3, 0], [3, 1], [0, 2], [3, 0], [2, 3], [2, 3], [1, 0], [3, 0], [0, 1], [2, 1], [0, 2], [0, 3]];
        $participant = static fn(int $i): Participant => new Participant("p{$i}", "P{$i}");
        $movable = [];
        foreach ($edges as $k => [$a, $b]) {
            $movable[] = new MovableEvent(sprintf('m%02d', $k), $participant($a), $participant($b));
        }
        $grid = SessionGrid::shapeOnly(3, 6, [], 2);
        $repacker = new ScheduleRepacker();

        $default = $repacker->repack(new RepackRequest($movable, [], $grid));
        $ample = $repacker->repack(new RepackRequest($movable, [], $grid, new RepackOptions(stepBudget: PHP_INT_MAX)));

        expect($default->getAssignments())->toHaveCount(30)
            ->and($default->isBudgetExhausted())->toBeFalse()
            ->and($ample->toArray())->toBe($default->toArray())
            ->and($ample->isBudgetExhausted())->toBeFalse();
        assertProperness($default, $movable, []);
    });
});

/**
 * A single round robin of n participants on ceil(n / 4) sessions of four
 * slots with capacity n / 2: every participant has at least n slots for
 * its n - 1 events, and no slot can hold more than the n / 2 events a
 * perfect matching has, so a placement of every event exists (an even
 * round robin decomposes into n - 1 perfect matchings).
 *
 * Event ids are given in pair order: "1".."E" ('from one'), "1000".. ('from
 * a thousand'), or a non-numeric id whose byte order is unrelated to the
 * pair order ('scrambled').
 *
 * @throws MissionGaming\Tactician\Exceptions\InvalidConfigurationException
 */
function completeGraphRequest(int $n, string $idFormat): RepackRequest
{
    $participants = [];
    for ($i = 1; $i <= $n; ++$i) {
        $participants[$i] = new Participant((string) $i, "P{$i}");
    }

    $movable = [];
    $k = 0;
    for ($i = 1; $i <= $n; ++$i) {
        for ($j = $i + 1; $j <= $n; ++$j) {
            ++$k;
            $id = match ($idFormat) {
                'from one' => (string) $k,
                'from a thousand' => (string) (999 + $k),
                'scrambled' => sprintf('m-%s', dechex($k * 7919 % 10007)),
                default => throw new LogicException("Unknown id format {$idFormat}"),
            };
            $movable[] = new MovableEvent($id, $participants[$i], $participants[$j]);
        }
    }

    return new RepackRequest($movable, [], SessionGrid::shapeOnly(intdiv($n + 3, 4), 4, [], intdiv($n, 2)));
}

/**
 * A random request small enough for RepackBruteForce: three to six
 * participants, one to three sessions of one to three slots, a capacity
 * of 1, 2, 3 or unbounded, three to nine events (repeated pairings
 * included) and up to two legal pins.
 *
 * @return array{0: array<MovableEvent>, 1: array<PinnedEvent>, 2: SessionGrid}
 *
 * @throws MissionGaming\Tactician\Exceptions\InvalidConfigurationException
 * @throws Random\RandomException
 */
function tinyRepackInstance(int $seed): array
{
    $rng = new Randomizer(new Mt19937($seed));
    $participantCount = $rng->getInt(3, 6);
    $participants = [];
    for ($i = 1; $i <= $participantCount; ++$i) {
        $participants[] = new Participant("p{$i}", "P{$i}");
    }
    $sessions = $rng->getInt(1, 3);
    $slots = $rng->getInt(1, 3);
    $capacityChoice = $rng->getInt(0, 3);
    $capacity = $capacityChoice === 0 ? null : $capacityChoice;
    $grid = SessionGrid::shapeOnly($sessions, $slots, [], $capacity);

    $movable = [];
    $eventCount = $rng->getInt(3, 9);
    for ($i = 1; $i <= $eventCount; ++$i) {
        $a = $rng->getInt(0, $participantCount - 1);
        $b = $rng->getInt(0, $participantCount - 2);
        if ($b >= $a) {
            ++$b;
        }
        $movable[] = new MovableEvent(sprintf('m%02d', $i), $participants[$a], $participants[$b]);
    }

    $pinned = [];
    $pinnedAt = [];
    $countAt = [];
    $attempts = $rng->getInt(0, 2);
    for ($i = 1; $i <= $attempts; ++$i) {
        $a = $rng->getInt(0, $participantCount - 1);
        $b = $rng->getInt(0, $participantCount - 2);
        if ($b >= $a) {
            ++$b;
        }
        $session = $rng->getInt(0, $sessions - 1);
        $slot = $rng->getInt(0, $slots - 1);
        $position = "{$session}:{$slot}";
        if ($capacity !== null && ($countAt[$position] ?? 0) >= $capacity) {
            continue;
        }
        if (isset($pinnedAt["{$position}:{$a}"]) || isset($pinnedAt["{$position}:{$b}"])) {
            continue;
        }
        $pinned[] = new PinnedEvent("x{$i}", $participants[$a], $participants[$b], $session, $slot);
        $pinnedAt["{$position}:{$a}"] = true;
        $pinnedAt["{$position}:{$b}"] = true;
        $countAt[$position] = ($countAt[$position] ?? 0) + 1;
    }

    return [$movable, $pinned, $grid];
}

/**
 * The corpus the repacker is compared with RepackBruteForce on: named
 * instances for the cases the issue reported (one-slot sessions, the drop
 * rule, under-reported demand, pins and capacity limits), then 300 random
 * tiny ones. Of the random ones, 458 of the first 3,000 seeds came out
 * below the optimum before the last placement step and the drop rule
 * were changed; the first 300 hold 40 of them.
 *
 * @return array<string, array{0: array<MovableEvent>, 1: array<PinnedEvent>, 2: SessionGrid}>
 *
 * @throws MissionGaming\Tactician\Exceptions\InvalidConfigurationException
 * @throws Random\RandomException
 */
function smallRepackCorpus(): array
{
    static $corpus = null;
    if ($corpus !== null) {
        return $corpus;
    }

    $p = [];
    for ($i = 1; $i <= 6; ++$i) {
        $p[$i] = new Participant("p{$i}", "P{$i}");
    }

    $k6 = [];
    for ($i = 1; $i <= 6; ++$i) {
        for ($j = $i + 1; $j <= 6; ++$j) {
            $k6[] = new MovableEvent("k{$i}{$j}", $p[$i], $p[$j]);
        }
    }

    $corpus = [
        // Fifteen events, six one-slot sessions: the standard rounds fit
        'complete round robin of six on one-slot sessions' => [$k6, [], SessionGrid::shapeOnly(6, 1, [], 3)],
        // One slot: p3 and p5 each have one event too many, and they share one
        'two over-capacity participants sharing an event' => [
            [new MovableEvent('e1', $p[3], $p[5]), new MovableEvent('e2', $p[5], $p[6]), new MovableEvent('e3', $p[3], $p[2])],
            [],
            SessionGrid::shapeOnly(1, 1, [], 3),
        ],
        // p1 and p2 are each two over, and two of their events are shared
        'two over-capacity participants sharing two events' => [
            [
                new MovableEvent('e1', $p[1], $p[2]),
                new MovableEvent('e2', $p[1], $p[2]),
                new MovableEvent('e3', $p[1], $p[3]),
                new MovableEvent('e4', $p[2], $p[4]),
            ],
            [],
            SessionGrid::shapeOnly(1, 1, [], null),
        ],
        // Which over-capacity events go decides whether the rest fit: p4 is
        // pinned at two of three slots, and the pins hold capacity
        'over-capacity drops that decide what fits' => [
            [
                new MovableEvent('m01', $p[2], $p[5]),
                new MovableEvent('m02', $p[2], $p[4]),
                new MovableEvent('m03', $p[4], $p[3]),
                new MovableEvent('m04', $p[2], $p[4]),
            ],
            [new PinnedEvent('x1', $p[4], $p[5], 0, 2), new PinnedEvent('x2', $p[2], $p[4], 0, 1)],
            SessionGrid::shapeOnly(1, 3, [], 2),
        ],
        // Capacity 1 on one-slot sessions: every position holds one event
        'one event per position' => [
            [
                new MovableEvent('e1', $p[1], $p[2]),
                new MovableEvent('e2', $p[3], $p[4]),
                new MovableEvent('e3', $p[1], $p[3]),
                new MovableEvent('e4', $p[2], $p[4]),
                new MovableEvent('e5', $p[1], $p[4]),
            ],
            [new PinnedEvent('x1', $p[5], $p[6], 1, 0)],
            SessionGrid::shapeOnly(4, 1, [], 1),
        ],
    ];

    for ($seed = 1; $seed <= 300; ++$seed) {
        $corpus["random instance {$seed}"] = tinyRepackInstance($seed);
    }

    return $corpus;
}

/**
 * The largest number of events between two over-capacity participants
 * that can count towards both shortfalls (a maximum b-matching, each
 * participant's b its shortfall), by an exhaustive search with no node
 * limit: the reference LoadPlanner::sharedDrops() is compared with.
 *
 * @param list<array{int, int}> $edges
 * @param array<int, int> $need
 */
function largestSharedDrops(array $edges, array $need): int
{
    $shared = array_values(array_filter($edges, static fn(array $e): bool => isset($need[$e[0]], $need[$e[1]])));
    $best = 0;
    $search = static function (int $at, int $chosen) use (&$search, &$best, &$need, $shared): void {
        $best = max($best, $chosen);
        $open = array_sum($need);
        if ($at === count($shared) || $chosen + min(count($shared) - $at, intdiv($open, 2)) <= $best) {
            return;
        }
        [$a, $b] = $shared[$at];
        if ($need[$a] > 0 && $need[$b] > 0) {
            --$need[$a];
            --$need[$b];
            $search($at + 1, $chosen + 1);
            ++$need[$a];
            ++$need[$b];
        }
        $search($at + 1, $chosen);
    };
    $search(0, 0);

    return $best;
}

/**
 * A random request with a few participants in most of the events, small
 * enough for RepackBruteForce: four to eight participants, one to three
 * sessions of one to three slots each, a capacity of 2, 3, 4 or unbounded,
 * six to eleven events of which seven in ten have one of one to three
 * "hub" participants, and up to four legal pins. A hub has more events
 * than positions, so which of its events are left out decides what else
 * fits, which is where the last placement step has to exchange events.
 *
 * @return array{0: array<MovableEvent>, 1: array<PinnedEvent>, 2: SessionGrid}
 *
 * @throws MissionGaming\Tactician\Exceptions\InvalidConfigurationException
 * @throws Random\RandomException
 */
function hubRepackInstance(int $seed): array
{
    $rng = new Randomizer(new Mt19937($seed));
    $participantCount = $rng->getInt(4, 8);
    $participants = [];
    for ($i = 1; $i <= $participantCount; ++$i) {
        $participants[] = new Participant("p{$i}", "P{$i}");
    }
    $sessions = $rng->getInt(1, 3);
    $slotsBySession = [];
    for ($session = 0; $session < $sessions; ++$session) {
        $slotsBySession[$session] = $rng->getInt(1, 3);
    }
    $capacity = [2, 3, 4, null][$rng->getInt(0, 3)];
    $grid = SessionGrid::shapeOnly($sessions, 1, $slotsBySession, $capacity);

    $hubs = $rng->getInt(1, 3);
    $movable = [];
    $eventCount = $rng->getInt(6, 11);
    for ($i = 1; $i <= $eventCount; ++$i) {
        $a = $rng->getInt(0, 9) < 7 ? $rng->getInt(0, $hubs - 1) : $rng->getInt(0, $participantCount - 1);
        $b = $rng->getInt(0, $participantCount - 2);
        if ($b >= $a) {
            ++$b;
        }
        $movable[] = new MovableEvent(sprintf('m%02d', $i), $participants[$a], $participants[$b]);
    }

    $pinned = [];
    $pinnedAt = [];
    $countAt = [];
    $attempts = $rng->getInt(0, 4);
    for ($i = 1; $i <= $attempts; ++$i) {
        $a = $rng->getInt(0, $participantCount - 1);
        $b = $rng->getInt(0, $participantCount - 2);
        if ($b >= $a) {
            ++$b;
        }
        $session = $rng->getInt(0, $sessions - 1);
        $slot = $rng->getInt(0, $slotsBySession[$session] - 1);
        $position = "{$session}:{$slot}";
        if ($capacity !== null && ($countAt[$position] ?? 0) >= $capacity) {
            continue;
        }
        if (isset($pinnedAt["{$position}:{$a}"]) || isset($pinnedAt["{$position}:{$b}"])) {
            continue;
        }
        $pinned[] = new PinnedEvent("x{$i}", $participants[$a], $participants[$b], $session, $slot);
        $pinnedAt["{$position}:{$a}"] = true;
        $pinnedAt["{$position}:{$b}"] = true;
        $countAt[$position] = ($countAt[$position] ?? 0) + 1;
    }

    return [$movable, $pinned, $grid];
}

/**
 * The requests of tests/Fixtures/repack/placed-by-0.2.3.json, each with
 * the number of events release 0.2.3 placed on it.
 *
 * They were found by repacking some 11,860 generated requests, and 151
 * large ones with many pins, with 0.2.3 and with the change that made a
 * repack independent of its ids (issue #49): on these that change, as it
 * first stood or without one of the things it then gained, placed fewer
 * events than 0.2.3 had. The last three are round robins of 40 with 60,
 * 200 and 400 events pinned, which came out short for as long as the
 * last placement step had the same limit on its work for every size of
 * request. The counts were measured with a copy of that release's
 * source, so that this test needs no code of it. A request is plain
 * data there: the participant
 * ids, the slots of each session, the capacity of a slot (null for
 * unbounded), the movable events as [id, participant, participant] and
 * the pinned ones as [id, participant, participant, session, slot], a
 * participant being its place in the list of ids.
 *
 * The file is read again for every request and nothing is kept: the
 * requests are large, and a test process that held them all to the end
 * of the suite would need the memory for it.
 *
 * @return array<string, array{participants: list<string>, slots: list<int>, capacity: int|null, movable: list<array{string, int, int}>, pinned: list<array{string, int, int, int, int}>, placed: int}>
 *
 * @throws JsonException
 */
function requestsPlacedByTheLastRelease(): array
{
    /** @var array<string, array{participants: list<string>, slots: list<int>, capacity: int|null, movable: list<array{string, int, int}>, pinned: list<array{string, int, int, int, int}>, placed: int}> $data */
    $data = json_decode(
        (string) file_get_contents(__DIR__ . '/../Fixtures/repack/placed-by-0.2.3.json'),
        true,
        flags: JSON_THROW_ON_ERROR
    );

    return $data;
}

/**
 * One request of that fixture as the objects a repack takes, with the
 * number of events release 0.2.3 placed on it.
 *
 * @return array{0: array<MovableEvent>, 1: array<PinnedEvent>, 2: SessionGrid, 3: int}
 *
 * @throws MissionGaming\Tactician\Exceptions\InvalidConfigurationException
 * @throws JsonException
 */
function requestPlacedByTheLastRelease(string $name): array
{
    $request = requestsPlacedByTheLastRelease()[$name];

    $participants = [];
    foreach ($request['participants'] as $id) {
        $participants[] = new Participant($id, "P {$id}");
    }
    $movable = [];
    foreach ($request['movable'] as [$id, $a, $b]) {
        $movable[] = new MovableEvent($id, $participants[$a], $participants[$b]);
    }
    $pinned = [];
    foreach ($request['pinned'] as [$id, $a, $b, $session, $slot]) {
        $pinned[] = new PinnedEvent($id, $participants[$a], $participants[$b], $session, $slot);
    }

    return [
        $movable,
        $pinned,
        SessionGrid::shapeOnly(count($request['slots']), 1, $request['slots'], $request['capacity']),
        $request['placed'],
    ];
}

describe('Repacking every placeable event', function (): void {
    it('places every event of a complete round robin that fits the grid', function (int $n, string $idFormat): void {
        $request = completeGraphRequest($n, $idFormat);

        $outcome = new ScheduleRepacker()->repack($request);

        expect($outcome->getUnplaced())->toBe([])
            ->and($outcome->getAssignments())->toHaveCount(intdiv($n * ($n - 1), 2))
            ->and($outcome->getCapacityExceededViolations())->toBe([]);
        assertProperness($outcome, $request->getMovableEvents(), []);

        // No slot holds more than the capacity
        $perSlot = [];
        foreach ($outcome->getAssignments() as $assignment) {
            $key = "{$assignment->getSession()}:{$assignment->getSlot()}";
            $perSlot[$key] = ($perSlot[$key] ?? 0) + 1;
        }
        foreach ($perSlot as $count) {
            expect($count)->toBeLessThanOrEqual(intdiv($n, 2));
        }
    })->with(range(6, 40, 2))->with(['from one', 'from a thousand', 'scrambled']);

    it('places as many events as the best placement there is', function (string $name): void {
        [$movable, $pinned, $grid] = smallRepackCorpus()[$name];

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $grid));

        expect(count($outcome->getAssignments()))->toBe(RepackBruteForce::maxPlaced($movable, $pinned, $grid));
        assertProperness($outcome, $movable, $pinned);
        assertNoSlotAvailableIsLiteral($outcome, $movable, $pinned, $grid);
        expect(count($outcome->getAssignments()) + count($outcome->getUnplaced()))->toBe(count($movable))
            ->and(count($outcome->getEventUnplacedViolations()))->toBe(count($outcome->getUnplaced()));

        // Pins hold capacity: no position holds more than the grid allows
        $capacity = $grid->getCapacityLimit();
        if ($capacity !== null) {
            $perPosition = [];
            foreach ($pinned as $pin) {
                $key = "{$pin->getSession()}:{$pin->getSlot()}";
                $perPosition[$key] = ($perPosition[$key] ?? 0) + 1;
            }
            foreach ($outcome->getAssignments() as $assignment) {
                $key = "{$assignment->getSession()}:{$assignment->getSlot()}";
                $perPosition[$key] = ($perPosition[$key] ?? 0) + 1;
            }
            expect($perPosition === [] ? 0 : max($perPosition))->toBeLessThanOrEqual($capacity);
        }

        // Every over-capacity participant has at least its shortfall of
        // events unplaced as over capacity, each naming it or the other
        // over-capacity participant of the event
        $overCapacity = [];
        foreach ($outcome->getCapacityExceededViolations() as $violation) {
            if ($violation->getParticipant() !== null) {
                $overCapacity[$violation->getParticipant()->getId()] = $violation->getShortfall();
            }
        }
        $participantsOf = [];
        foreach ($movable as $event) {
            $participantsOf[$event->getId()] = [$event->getParticipantA()->getId(), $event->getParticipantB()->getId()];
        }
        $covered = [];
        foreach ($outcome->getUnplaced() as $unplaced) {
            if ($unplaced->getReason() !== UnplacedReason::ParticipantOverCapacity) {
                continue;
            }
            $named = $unplaced->getParticipant()?->getId();
            expect($overCapacity)->toHaveKey((string) $named)
                ->and($participantsOf[$unplaced->getEventId()])->toContain($named);
            foreach ($participantsOf[$unplaced->getEventId()] as $id) {
                $covered[$id] = ($covered[$id] ?? 0) + 1;
            }
        }
        foreach ($overCapacity as $id => $shortfall) {
            expect($covered[$id] ?? 0)->toBeGreaterThanOrEqual($shortfall);
        }
    })->with(array_keys(smallRepackCorpus()));

    it('places as many events as the best placement there is where a few participants have most of the events', function (int $from): void {
        // A hundred hub instances to a row. Three seeds came out one event
        // short before: 350 while the last placement step could not take
        // two events out for one, 257 while a path could not move an event
        // an exchange had brought in, and 792 while there was no third
        // schedule from another order of the events
        for ($seed = $from; $seed < $from + 100; ++$seed) {
            [$movable, $pinned, $grid] = hubRepackInstance($seed);

            $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $grid));

            expect(count($outcome->getAssignments()))
                ->toBe(RepackBruteForce::maxPlaced($movable, $pinned, $grid), "hub instance {$seed}");
            assertProperness($outcome, $movable, $pinned);
            assertNoSlotAvailableIsLiteral($outcome, $movable, $pinned, $grid);
        }
    })->with(range(1, 701, 100));

    it('places at least as many events as release 0.2.3 did on the requests an order of events once lost one on', function (string $name): void {
        [$movable, $pinned, $grid, $placedBefore] = requestPlacedByTheLastRelease($name);

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $grid));

        expect(count($outcome->getAssignments()))->toBeGreaterThanOrEqual($placedBefore);
        assertProperness($outcome, $movable, $pinned);
        assertNoSlotAvailableIsLiteral($outcome, $movable, $pinned, $grid);
        expect(count($outcome->getAssignments()) + count($outcome->getUnplaced()))->toBe(count($movable));

        // Pins hold capacity: no position holds more than the grid allows
        $capacity = $grid->getCapacityLimit();
        if ($capacity !== null) {
            $perPosition = [];
            foreach ($pinned as $pin) {
                $key = "{$pin->getSession()}:{$pin->getSlot()}";
                $perPosition[$key] = ($perPosition[$key] ?? 0) + 1;
            }
            foreach ($outcome->getAssignments() as $assignment) {
                $key = "{$assignment->getSession()}:{$assignment->getSlot()}";
                $perPosition[$key] = ($perPosition[$key] ?? 0) + 1;
            }
            expect($perPosition === [] ? 0 : max($perPosition))->toBeLessThanOrEqual($capacity);
        }
    })->with(array_keys(requestsPlacedByTheLastRelease()));

    it('places every event it can when the search for shared drops stops at its node limit', function (): void {
        // Thirteen participants on one session of six slots, no capacity
        // limit, most of them pinned at several slots: the 37 events are
        // all between two over-capacity participants. The planner's search
        // for shared drops stops at its node limit with a smaller set than
        // the largest, so it drops more events than the shortfalls need,
        // and the number of events no placement can hold must not be taken
        // from its drops
        $edges = [[6, 10], [9, 3], [8, 0], [2, 4], [10, 4], [4, 8], [3, 5], [2, 9], [11, 1], [6, 2], [9, 2], [2, 6], [2, 6], [4, 2], [5, 1], [6, 7], [9, 11], [5, 1], [1, 9], [3, 7], [11, 1], [6, 1], [9, 2], [11, 10], [6, 2], [9, 12], [2, 3], [11, 12], [10, 6], [5, 10], [5, 8], [1, 2], [7, 8], [7, 2], [4, 8], [2, 12], [8, 5]];
        $pins = [[0, 1000, 0], [0, 1001, 5], [0, 1002, 4], [0, 1003, 1], [0, 1004, 2], [0, 1005, 3], [3, 1006, 0], [3, 1007, 4], [3, 1008, 3], [3, 1009, 2], [3, 1010, 1], [4, 1011, 5], [4, 1012, 0], [5, 1013, 3], [5, 1014, 5], [5, 1015, 2], [5, 1016, 1], [5, 1017, 0], [5, 1018, 4], [7, 1019, 4], [7, 1020, 1], [7, 1021, 3], [7, 1022, 0], [7, 1023, 5], [7, 1024, 2], [8, 1025, 1], [8, 1026, 5], [8, 1027, 2], [8, 1028, 4], [8, 1029, 0], [9, 1030, 3], [10, 1031, 4], [10, 1032, 5], [11, 1033, 4], [11, 1034, 1], [11, 1035, 3], [11, 1036, 5], [12, 1037, 3], [12, 1038, 2], [12, 1039, 5], [12, 1040, 0]];

        $participant = static fn(int $i): Participant => new Participant("p{$i}", "P{$i}");
        $movable = [];
        foreach ($edges as $k => [$a, $b]) {
            $movable[] = new MovableEvent(sprintf('m%02d', $k), $participant($a), $participant($b));
        }
        $pinned = [];
        $pinnedSlots = [];
        foreach ($pins as $k => [$a, $partner, $slot]) {
            $pinned[] = new PinnedEvent("x{$k}", $participant($a), $participant($partner), 0, $slot);
            $pinnedSlots[$a] = ($pinnedSlots[$a] ?? 0) + 1;
        }

        $demand = [];
        foreach ($edges as [$a, $b]) {
            $demand[$a] = ($demand[$a] ?? 0) + 1;
            $demand[$b] = ($demand[$b] ?? 0) + 1;
        }
        $need = [];
        foreach ($demand as $pid => $count) {
            $free = 6 - ($pinnedSlots[$pid] ?? 0);
            if ($count > $free) {
                $need[$pid] = $count - $free;
            }
        }
        LoadPlanner::sharedDrops($edges, $need, $exact);
        expect($exact)->toBeFalse();

        // No placement leaves out fewer events than the shortfalls less the
        // largest set of shared drops, so this many is the most that fit
        $most = count($edges) - (array_sum($need) - largestSharedDrops($edges, $need));

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, SessionGrid::shapeOnly(1, 6, [], null)));

        expect($most)->toBe(16)
            ->and($outcome->getAssignments())->toHaveCount($most);
        assertProperness($outcome, $movable, $pinned);
    });

    it('drops the event two over-capacity participants share before any other', function (): void {
        // One slot of capacity 3. p3 plays p5 and p2, p5 plays p3 and p6:
        // each has two events and one position, and one event between
        // them fixes both, leaving p5 v p6 and p3 v p2 to share the slot
        $p2 = new Participant('p2', 'P2');
        $p3 = new Participant('p3', 'P3');
        $p5 = new Participant('p5', 'P5');
        $p6 = new Participant('p6', 'P6');
        $movable = [new MovableEvent('e1', $p3, $p5), new MovableEvent('e2', $p5, $p6), new MovableEvent('e3', $p3, $p2)];

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, [], SessionGrid::shapeOnly(1, 1, [], 3)));

        expect(array_map(static fn(SlotAssignment $a): string => $a->getEventId(), $outcome->getAssignments()))->toBe(['e2', 'e3'])
            ->and(array_map(static fn(UnplacedEvent $u): array => $u->toArray(), $outcome->getUnplaced()))->toBe([
                ['format_version' => 1, 'event_id' => 'e1', 'reason' => 'participant_over_capacity', 'participant' => 'p3'],
            ])
            ->and(array_map(static fn(CapacityExceeded $v): array => $v->toArray(), $outcome->getCapacityExceededViolations()))->toBe([
                ['format_version' => 1, 'kind' => 'capacity_exceeded', 'participant' => 'p3', 'demand' => 2, 'capacity' => 1, 'shortfall' => 1],
                ['format_version' => 1, 'kind' => 'capacity_exceeded', 'participant' => 'p5', 'demand' => 2, 'capacity' => 1, 'shortfall' => 1],
            ]);
    });

    it('reports an over-capacity participant with its demand before any event was dropped', function (): void {
        // One slot, no capacity limit. p1 plays p2 twice and p3 once, p2
        // plays p1 twice and p4 once: three events each for one position.
        // Dropping p1 v p3 and one p1 v p2 first, as the earlier rule did,
        // made p2's demand look like two
        $p1 = new Participant('p1', 'P1');
        $p2 = new Participant('p2', 'P2');
        $p3 = new Participant('p3', 'P3');
        $p4 = new Participant('p4', 'P4');
        $movable = [
            new MovableEvent('e1', $p1, $p2),
            new MovableEvent('e2', $p1, $p2),
            new MovableEvent('e3', $p1, $p3),
            new MovableEvent('e4', $p2, $p4),
        ];

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, [], SessionGrid::shapeOnly(1, 1, [], null)));

        expect(array_map(static fn(CapacityExceeded $v): array => $v->toArray(), $outcome->getCapacityExceededViolations()))->toBe([
            ['format_version' => 1, 'kind' => 'capacity_exceeded', 'participant' => 'p1', 'demand' => 3, 'capacity' => 1, 'shortfall' => 2],
            ['format_version' => 1, 'kind' => 'capacity_exceeded', 'participant' => 'p2', 'demand' => 3, 'capacity' => 1, 'shortfall' => 2],
        ]);
        // The two events they share are the two dropped, and both others fit
        expect(array_map(static fn(SlotAssignment $a): string => $a->getEventId(), $outcome->getAssignments()))->toBe(['e3', 'e4']);
    });

    it('reports an over-capacity participant that dropping another participant\'s events would have fixed', function (): void {
        // Two slots; p1 is pinned at the second, so it has one free
        // position for three events, and p2 has two for three. The events
        // p1 must lose include one against p2, which fixes p2 as well; the
        // earlier rule then left p2 out of the report
        $p1 = new Participant('p1', 'P1');
        $p2 = new Participant('p2', 'P2');
        $p3 = new Participant('p3', 'P3');
        $p4 = new Participant('p4', 'P4');
        $p5 = new Participant('p5', 'P5');
        $movable = [
            new MovableEvent('e1', $p1, $p2),
            new MovableEvent('e2', $p1, $p2),
            new MovableEvent('e3', $p1, $p3),
            new MovableEvent('e4', $p2, $p4),
        ];
        $pinned = [new PinnedEvent('x1', $p1, $p5, 0, 1)];

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, SessionGrid::shapeOnly(1, 2, [], null)));

        expect(array_map(static fn(CapacityExceeded $v): array => $v->toArray(), $outcome->getCapacityExceededViolations()))->toBe([
            ['format_version' => 1, 'kind' => 'capacity_exceeded', 'participant' => 'p1', 'demand' => 3, 'capacity' => 1, 'shortfall' => 2],
            ['format_version' => 1, 'kind' => 'capacity_exceeded', 'participant' => 'p2', 'demand' => 3, 'capacity' => 2, 'shortfall' => 1],
        ]);
        expect($outcome->getAssignments())->toHaveCount(2);
    });
});

/**
 * The gap slots an outcome reports, over all its ContiguityBroken
 * violations.
 */
function reportedGapSlots(RepackOutcome $outcome): int
{
    return array_sum(array_map(
        static fn(ContiguityBroken $violation): int => $violation->getGapSlots(),
        $outcome->getContiguityBrokenViolations()
    ));
}

/**
 * The same request under other names: every participant and every event
 * is given a new id by a seeded shuffle, the two participants of an event
 * change places at random, and both lists come in another order. The grid
 * is the same object.
 *
 * @param array<MovableEvent> $movable
 * @param array<PinnedEvent> $pinned
 *
 * @return array{0: RepackRequest, 1: array<string, string>} The request, and old participant id by new one
 *
 * @throws MissionGaming\Tactician\Exceptions\InvalidConfigurationException
 */
function relabelledRequest(array $movable, array $pinned, SessionGrid $grid, int $seed, ?RepackOptions $options = null): array
{
    $rng = new Randomizer(new Mt19937($seed));

    $oldIds = [];
    foreach ([...$movable, ...$pinned] as $event) {
        foreach ($event->getParticipants() as $participant) {
            $oldIds[$participant->getId()] = true;
        }
    }
    $oldIds = array_map(strval(...), array_keys($oldIds));
    $names = $rng->shuffleArray(array_map(static fn(int $i): string => 'q' . dechex(4096 + $i * 37 % 1009), array_keys($oldIds)));
    $renamed = [];
    $oldByNew = [];
    foreach ($oldIds as $i => $oldId) {
        $renamed[$oldId] = new Participant($names[$i], "Renamed {$names[$i]}");
        $oldByNew[$names[$i]] = $oldId;
    }

    $eventNames = $rng->shuffleArray(array_map(static fn(int $i): string => 'z' . ($i * 7919 % 10007), array_keys(array_values($movable))));
    $newMovable = [];
    foreach (array_values($movable) as $i => $event) {
        $pair = [$renamed[$event->getParticipantA()->getId()], $renamed[$event->getParticipantB()->getId()]];
        if ($rng->getInt(0, 1) === 1) {
            $pair = array_reverse($pair);
        }
        $newMovable[] = new MovableEvent($eventNames[$i], $pair[0], $pair[1]);
    }
    $newPinned = [];
    foreach (array_values($pinned) as $i => $pin) {
        $newPinned[] = new PinnedEvent(
            'y' . (9973 - $i),
            $renamed[$pin->getParticipantB()->getId()],
            $renamed[$pin->getParticipantA()->getId()],
            $pin->getSession(),
            $pin->getSlot()
        );
    }

    return [
        new RepackRequest($rng->shuffleArray($newMovable), $rng->shuffleArray($newPinned), $grid, $options ?? new RepackOptions()),
        $oldByNew,
    ];
}

/**
 * What an outcome says, with no event id in it and every participant
 * under the name the map gives: each assignment as its two participants
 * and its position, each unplaced event as its two participants, its
 * reason and the participant it names, and each violation as its wire
 * shape. Two outcomes with the same description are the same schedule up
 * to which of the events between the same two participants is which.
 *
 * @param array<MovableEvent> $movable The request's movable events
 * @param array<string, string>|null $oldByNew Null when the ids are the ones to describe by
 *
 * @return array{assignments: list<string>, unplaced: list<string>, violations: list<string>}
 *
 * @throws JsonException
 */
function outcomeDescription(RepackOutcome $outcome, array $movable, ?array $oldByNew = null): array
{
    $name = static fn(?string $id): ?string => $id === null || $oldByNew === null ? $id : $oldByNew[$id];
    $pairOf = [];
    foreach ($movable as $event) {
        $pair = [(string) $name($event->getParticipantA()->getId()), (string) $name($event->getParticipantB()->getId())];
        sort($pair);
        $pairOf[$event->getId()] = implode(' v ', $pair);
    }

    $assignments = [];
    foreach ($outcome->getAssignments() as $assignment) {
        $assignments[] = "{$pairOf[$assignment->getEventId()]} at {$assignment->getSession()}:{$assignment->getSlot()}";
    }
    $unplaced = [];
    foreach ($outcome->getUnplaced() as $event) {
        $unplaced[] = "{$pairOf[$event->getEventId()]}: {$event->getReason()->value} for " . ($name($event->getParticipant()?->getId()) ?? 'nobody');
    }
    $violations = [];
    foreach ($outcome->getViolations() as $violation) {
        $shape = $violation->toArray();
        if (isset($shape['event_id']) && is_string($shape['event_id'])) {
            $shape['event_id'] = $pairOf[$shape['event_id']];
        }
        if (isset($shape['participant']) && is_string($shape['participant'])) {
            $shape['participant'] = $name($shape['participant']);
        }
        $violations[] = json_encode($shape, JSON_THROW_ON_ERROR);
    }
    sort($assignments);
    sort($unplaced);
    sort($violations);

    return ['assignments' => $assignments, 'unplaced' => $unplaced, 'violations' => $violations];
}

/**
 * What an outcome says that can be said without an id: how many events
 * each position holds, how many are unplaced for each reason, and every
 * violation with its numbers and without its participant or event.
 *
 * @return array{positions: array<string, int>, unplaced: array<string, int>, violations: list<string>}
 *
 * @throws JsonException
 */
function labelFreeDescription(RepackOutcome $outcome): array
{
    $positions = [];
    foreach ($outcome->getAssignments() as $assignment) {
        $key = "{$assignment->getSession()}:{$assignment->getSlot()}";
        $positions[$key] = ($positions[$key] ?? 0) + 1;
    }
    ksort($positions);

    $unplaced = [];
    foreach ($outcome->getUnplaced() as $event) {
        $unplaced[$event->getReason()->value] = ($unplaced[$event->getReason()->value] ?? 0) + 1;
    }
    ksort($unplaced);

    $violations = [];
    foreach ($outcome->getViolations() as $violation) {
        $shape = $violation->toArray();
        unset($shape['event_id'], $shape['event_ids']);
        if (isset($shape['participant'])) {
            $shape['participant'] = 'somebody';
        }
        $violations[] = json_encode($shape, JSON_THROW_ON_ERROR);
    }
    sort($violations);

    return ['positions' => $positions, 'unplaced' => $unplaced, 'violations' => $violations];
}

/**
 * Every renaming of the participants that leaves a request as it is: the
 * same number of movable events between every two of them, and the same
 * pins at the same positions. The first is always the renaming of each to
 * itself. Found by trying every renaming that keeps what each participant
 * has for itself, one participant at a time; it returns null, for "not
 * tried", when the request has more than ten participants or more than
 * $limit symmetries.
 *
 * @param array<MovableEvent> $movable
 * @param array<PinnedEvent> $pinned
 *
 * @return list<array<string, string>>|null Each as new id by old id
 */
function requestSymmetries(array $movable, array $pinned, int $limit = 2_000): ?array
{
    $between = [];
    $own = [];
    foreach ($movable as $event) {
        $a = $event->getParticipantA()->getId();
        $b = $event->getParticipantB()->getId();
        $between[$a][$b]['events'] = ($between[$a][$b]['events'] ?? 0) + 1;
        $between[$b][$a]['events'] = ($between[$b][$a]['events'] ?? 0) + 1;
        $own[$a]['events'] = ($own[$a]['events'] ?? 0) + 1;
        $own[$b]['events'] = ($own[$b]['events'] ?? 0) + 1;
    }
    foreach ($pinned as $pin) {
        $a = $pin->getParticipantA()->getId();
        $b = $pin->getParticipantB()->getId();
        $at = "{$pin->getSession()}:{$pin->getSlot()}";
        $between[$a][$b]['pins'][] = $at;
        $between[$b][$a]['pins'][] = $at;
        $own[$a]['pins'][] = $at;
        $own[$b]['pins'][] = $at;
    }
    $normal = static function (?array $facts): string {
        $pins = $facts['pins'] ?? [];
        sort($pins);

        return ($facts['events'] ?? 0) . '|' . implode(',', $pins);
    };
    $ids = array_map(strval(...), array_keys($own));
    if (count($ids) > 10) {
        // Trying renamings one participant at a time does not end in
        // reasonable time on a larger request in which all are alike
        return null;
    }

    $found = [];
    $image = [];
    $used = [];
    $extend = static function (int $at) use (&$extend, &$found, &$image, &$used, $ids, $own, $between, $normal, $limit): bool {
        if ($at === count($ids)) {
            $found[] = $image;

            return count($found) <= $limit;
        }
        $id = $ids[$at];
        foreach ($ids as $candidate) {
            if (isset($used[$candidate]) || $normal($own[$id]) !== $normal($own[$candidate])) {
                continue;
            }
            foreach (array_slice($ids, 0, $at) as $earlier) {
                if ($normal($between[$id][$earlier] ?? null) !== $normal($between[$candidate][$image[$earlier]] ?? null)) {
                    continue 2;
                }
            }
            $image[$id] = $candidate;
            $used[$candidate] = true;
            $more = $extend($at + 1);
            unset($image[$id], $used[$candidate]);
            if (!$more) {
                return false;
            }
        }

        return true;
    };

    return $extend(0) ? $found : null;
}

/**
 * Assert that a relabelled request was repacked as the original was: the
 * same in everything that can be said without an id, and the same
 * schedule, participant for participant, up to a symmetry of the request
 * (where two participants are alike in the request, their ids decide
 * which of them gets which part of the schedule, and nothing else).
 *
 * @param array<MovableEvent> $movable
 * @param array<PinnedEvent> $pinned
 * @param array<string, string> $oldByNew
 *
 * @throws JsonException
 */
function expectSameRepack(
    RepackOutcome $original,
    array $movable,
    array $pinned,
    RepackOutcome $renamed,
    RepackRequest $renamedRequest,
    array $oldByNew
): void {
    expect(labelFreeDescription($renamed))->toBe(labelFreeDescription($original));

    $symmetries = requestSymmetries($movable, $pinned);
    if ($symmetries === null) {
        return;
    }
    $expected = outcomeDescription($original, $movable);
    $matched = false;
    foreach ($symmetries as $symmetry) {
        $names = array_map(static fn(string $old): string => $symmetry[$old], $oldByNew);
        if (outcomeDescription($renamed, $renamedRequest->getMovableEvents(), $names) === $expected) {
            $matched = true;
            break;
        }
    }
    expect($matched)->toBeTrue();
}

describe('Repacking the same request under other ids', function (): void {
    it('gives the same schedule, the same unplaced events and the same violations', function (int $seed): void {
        [$movable, $pinned, $grid] = randomRepackInstance($seed);
        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $grid));

        foreach ([1, 2, 3] as $shuffle) {
            [$request, $oldByNew] = relabelledRequest($movable, $pinned, $grid, 1000 * $seed + $shuffle);
            $renamed = new ScheduleRepacker()->repack($request);

            expectSameRepack($outcome, $movable, $pinned, $renamed, $request, $oldByNew);

            // What is ordered by id is still ordered by id
            assertScopeOrder($renamed);
            $ids = array_map(static fn(SlotAssignment $a): string => $a->getEventId(), $renamed->getAssignments());
            $sorted = $ids;
            usort($sorted, strcmp(...));
            expect($ids)->toBe($sorted);
        }
    })->with(range(1, 40));

    it('gives the same schedule under other ids at a budget below the default too', function (int $seed, int $budget): void {
        // A small budget shortens searches and so changes the schedule. It
        // does not change what the schedule is made from: the order of the
        // participants is worked out in full whatever the budget, so the
        // ids decide no more at one step than they do at the default
        [$movable, $pinned, $grid] = randomRepackInstance($seed);
        $options = new RepackOptions(stepBudget: $budget);
        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $grid, $options));

        [$request, $oldByNew] = relabelledRequest($movable, $pinned, $grid, 1000 * $seed + $budget, $options);

        expectSameRepack($outcome, $movable, $pinned, new ScheduleRepacker()->repack($request), $request, $oldByNew);
    })->with(range(1, 12))->with([1, 100, 2_000, 20_000]);

    it('gives the same schedule on the small corpus, where pins, capacity and over-capacity drops decide it', function (string $name): void {
        [$movable, $pinned, $grid] = smallRepackCorpus()[$name];
        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $grid));

        foreach ([1, 2] as $shuffle) {
            [$request, $oldByNew] = relabelledRequest($movable, $pinned, $grid, $shuffle);

            expectSameRepack($outcome, $movable, $pinned, new ScheduleRepacker()->repack($request), $request, $oldByNew);
        }
    })->with(array_keys(smallRepackCorpus()));

    it('gives a complete round robin the same clean schedule whatever its events are called', function (int $n): void {
        $described = [];
        foreach (['from one', 'from a thousand', 'scrambled'] as $idFormat) {
            $request = completeGraphRequest($n, $idFormat);
            $outcome = new ScheduleRepacker()->repack($request);

            // No gap, no late start, nothing unplaced: on the ids from one
            // and from a thousand, 0.2.3 reported gaps for most n from 10
            expect($outcome->isClean())->toBeTrue();
            $described[] = outcomeDescription($outcome, $request->getMovableEvents());
        }

        expect($described[1])->toBe($described[0])
            ->and($described[2])->toBe($described[0]);
    })->with(range(6, 40, 2));

    it('gives a round robin with rounds already played the same schedule under other participant ids', function (int $n): void {
        // The first three rounds of the circle method are pinned in the
        // first session; every participant then has the same number of
        // events and pins at the same positions, so only who plays whom
        // tells them apart
        $participants = [];
        for ($i = 0; $i < $n; ++$i) {
            $participants[$i] = new Participant(sprintf('t%02d', $i), "T{$i}");
        }
        $movable = [];
        $pinned = [];
        for ($i = 0; $i < $n; ++$i) {
            for ($j = $i + 1; $j < $n; ++$j) {
                $round = $j === $n - 1 ? (2 * $i) % ($n - 1) : ($i + $j) % ($n - 1);
                if ($round < 3) {
                    $pinned[] = new PinnedEvent("x{$i}-{$j}", $participants[$i], $participants[$j], 0, $round);
                } else {
                    $movable[] = new MovableEvent("m{$i}-{$j}", $participants[$i], $participants[$j]);
                }
            }
        }
        $grid = SessionGrid::shapeOnly(intdiv($n + 2, 4), 4, [], intdiv($n, 2));
        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $grid));

        foreach ([1, 2, 3] as $shuffle) {
            [$request, $oldByNew] = relabelledRequest($movable, $pinned, $grid, $shuffle);

            expectSameRepack($outcome, $movable, $pinned, new ScheduleRepacker()->repack($request), $request, $oldByNew);
        }

        // And at budgets below the default, where every search but the
        // ordering of the participants is cut short
        foreach ([1, 2_000, 20_000] as $budget) {
            $options = new RepackOptions(stepBudget: $budget);
            $short = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $grid, $options));
            [$request, $oldByNew] = relabelledRequest($movable, $pinned, $grid, $budget, $options);

            expectSameRepack($short, $movable, $pinned, new ScheduleRepacker()->repack($request), $request, $oldByNew);
        }
    })->with([8, 12, 16, 20]);

    it('gives a large round robin with one round played the same counts under other participant ids', function (int $n): void {
        // One round played is the hardest request of its size to order:
        // everybody has the same events and the same pin, and no two
        // participants can simply be exchanged. With the ordering's work
        // limit at 600,000 these fell back to the ids, and a round robin
        // of 40 on sessions of four, five and six slots came back with no
        // gap under one naming and with nine and ten gaps under two others
        $participants = [];
        for ($i = 0; $i < $n; ++$i) {
            $participants[$i] = new Participant(sprintf('t%02d', $i), "T{$i}");
        }
        $movable = [];
        $pinned = [];
        for ($i = 0; $i < $n; ++$i) {
            for ($j = $i + 1; $j < $n; ++$j) {
                $round = $j === $n - 1 ? (2 * $i) % ($n - 1) : ($i + $j) % ($n - 1);
                if ($round === 0) {
                    $pinned[] = new PinnedEvent("x{$i}-{$j}", $participants[$i], $participants[$j], 0, 0);
                } else {
                    $movable[] = new MovableEvent("m{$i}-{$j}", $participants[$i], $participants[$j]);
                }
            }
        }
        $slots = [];
        for ($positions = 0; $positions < $n + 1; $positions += 4 + (count($slots) - 1) % 3) {
            $slots[] = 4 + count($slots) % 3;
        }
        $grid = SessionGrid::shapeOnly(count($slots), 4, $slots, intdiv($n, 2));
        $described = labelFreeDescription(new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $grid)));

        foreach ([1, 2] as $shuffle) {
            [$request] = relabelledRequest($movable, $pinned, $grid, $shuffle);

            expect(labelFreeDescription(new ScheduleRepacker()->repack($request)))->toBe($described);
        }
    })->with([36, 40]);
});

describe('Repacking without an avoidable gap', function (): void {
    it('reports no more gap slots than the best placement of as many events has', function (string $name): void {
        [$movable, $pinned, $grid] = smallRepackCorpus()[$name];

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $grid));

        expect(count($outcome->getAssignments()))->toBe(RepackBruteForce::maxPlaced($movable, $pinned, $grid))
            ->and(reportedGapSlots($outcome))->toBe(RepackBruteForce::fewestGapSlots($movable, $pinned, $grid))
            ->and($outcome->isBudgetExhausted())->toBeFalse();
        assertProperness($outcome, $movable, $pinned);
        assertNoSlotAvailableIsLiteral($outcome, $movable, $pinned, $grid);
    })->with(array_keys(smallRepackCorpus()));

    it('splits events over two sessions where one session cannot hold them without a gap', function (): void {
        // Sessions of two and four slots, one event per slot. p4 plays p3,
        // p2 and p1, and p3 plays p1: in one session the three events
        // between p4, p3 and p1 follow each other, and one of the three
        // participants waits a slot between its two. Two events in each
        // session leave no gap. The consolidation weight alone puts all
        // four in the second session
        $p = [];
        for ($i = 1; $i <= 4; ++$i) {
            $p[$i] = new Participant("p{$i}", "P{$i}");
        }
        $movable = [
            new MovableEvent('100', $p[4], $p[3]),
            new MovableEvent('101', $p[4], $p[2]),
            new MovableEvent('102', $p[3], $p[1]),
            new MovableEvent('103', $p[4], $p[1]),
        ];

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, [], SessionGrid::shapeOnly(2, 2, [1 => 4], 1)));

        expect($outcome->getAssignments())->toHaveCount(4)
            ->and($outcome->getContiguityBrokenViolations())->toBe([])
            ->and($outcome->isBudgetExhausted())->toBeFalse();
        assertProperness($outcome, $movable, []);
    });

    it('packs a complete round robin of six without a gap however wide the one session is', function (int $slots): void {
        // Five slots of three events hold it. A session of more than 20
        // slots is not searched for gap-free runs, and was packed with
        // slot loads of 3, 2, 2, 2, 2, 2, 2 and four gaps
        $participants = [];
        for ($i = 1; $i <= 6; ++$i) {
            $participants[$i] = new Participant("p{$i}", "P{$i}");
        }
        $movable = [];
        for ($i = 1; $i <= 6; ++$i) {
            for ($j = $i + 1; $j <= 6; ++$j) {
                $movable[] = new MovableEvent("k{$i}{$j}", $participants[$i], $participants[$j]);
            }
        }

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, [], SessionGrid::shapeOnly(1, $slots, [], 3)));

        expect($outcome->isClean())->toBeTrue()
            ->and($outcome->getAssignments())->toHaveCount(15);
    })->with([5, 6, 10, 20, 21, 22, 30]);

    it('stops looking for fewer gap slots where no placement has fewer, whatever the budget', function (int $slots, int $stepBudget): void {
        // Three participants who all meet, and a ring of five, one event to
        // a slot on one wide session: one of the three waits a slot
        // whatever the placement, and the ring needs three gap slots. The
        // search for fewer gap slots used to look through every slot for
        // them until a budget below the default stopped it (and said so),
        // or its own limit did, which took most of a second at 1,000 slots
        $participants = [];
        for ($i = 1; $i <= 5; ++$i) {
            $participants[$i] = new Participant("p{$i}", "P{$i}");
        }
        $requests = [
            1 => [[1, 2], [2, 3], [1, 3]],
            3 => [[1, 2], [2, 3], [3, 4], [4, 5], [1, 5]],
        ];
        foreach ($requests as $fewest => $pairs) {
            $movable = [];
            foreach ($pairs as $index => [$a, $b]) {
                $movable[] = new MovableEvent("e{$index}", $participants[$a], $participants[$b]);
            }

            $outcome = new ScheduleRepacker()->repack(new RepackRequest(
                $movable,
                [],
                SessionGrid::shapeOnly(1, $slots),
                new RepackOptions(stepBudget: $stepBudget)
            ));

            expect($outcome->getAssignments())->toHaveCount(count($pairs))
                ->and($outcome->getGapSlotCount())->toBe($fewest)
                ->and($outcome->isBudgetExhausted())->toBeFalse();
            assertProperness($outcome, $movable, []);
        }
    })->with([
        'a session of 100 slots, 2,000 steps' => [100, 2_000],
        'a session of 1,000 slots, 2,000 steps' => [1_000, 2_000],
        'a session of 1,000 slots, 20,000 steps' => [1_000, 20_000],
        'a session of 1,000 slots, the default budget' => [1_000, 200_000],
    ]);
});

/**
 * A season of a round robin of an even number, laid out round by round
 * on sessions of the same number of slots by the circle method, with its
 * first rounds played and pinned in order and every other event movable
 * with no current position: the shape of a season in progress handed to
 * a repack whole. The grid has as many positions as the season has
 * rounds (the last session may have spare ones), half the field to a
 * slot, so a pinned round fills its position, unless the slot is given
 * places to spare.
 *
 * @param int $playedOneIn One in this many of the rounds are played, rounded down: a fifth (5), a half (2)
 * @param int $spare Places to a slot beyond the half of the field a round fills
 *
 * @return array{0: list<MovableEvent>, 1: list<PinnedEvent>, 2: SessionGrid}
 *
 * @throws MissionGaming\Tactician\Exceptions\InvalidConfigurationException
 */
function seasonWithRoundsPinnedInOrder(int $participants, int $legs, int $slots, int $playedOneIn, int $spare = 0): array
{
    $entrants = [];
    for ($i = 0; $i < $participants; ++$i) {
        $entrants[] = new Participant(sprintf('p%02d', $i), "P{$i}");
    }
    $rounds = [];
    for ($leg = 0; $leg < $legs; ++$leg) {
        $seats = range(0, $participants - 1);
        for ($round = 0; $round < $participants - 1; ++$round) {
            $pairs = [];
            for ($i = 0; $i < intdiv($participants, 2); ++$i) {
                $pair = [$seats[$i], $seats[$participants - 1 - $i]];
                $pairs[] = $leg === 0 ? $pair : array_reverse($pair);
            }
            $rounds[] = $pairs;
            array_splice($seats, 1, 0, [array_pop($seats)]);
        }
    }
    $played = intdiv(count($rounds), $playedOneIn);

    $movable = [];
    $pinned = [];
    $next = 0;
    foreach ($rounds as $round => $pairs) {
        foreach ($pairs as [$a, $b]) {
            $id = sprintf('e%04d', $next++);
            if ($round < $played) {
                $pinned[] = new PinnedEvent($id, $entrants[$a], $entrants[$b], intdiv($round, $slots), $round % $slots);
            } else {
                $movable[] = new MovableEvent($id, $entrants[$a], $entrants[$b]);
            }
        }
    }

    return [
        $movable,
        $pinned,
        SessionGrid::shapeOnly(intdiv(count($rounds) + $slots - 1, $slots), $slots, capacityPerSlot: intdiv($participants, 2) + $spare),
    ];
}

/**
 * A round robin of an even number of 10 to 14 participants with an eighth
 * to a half of its events pinned at random legal positions, on a grid of
 * exactly as many positions as it has rounds or one more, half the field
 * to a slot, and every other event movable with no current position: the
 * scattered-pin shape of #162, smaller. With 8 and 20 as the fewest and
 * most pairs, the seeds 1 to 200 are #162's corpus itself, of 16 to 40
 * participants.
 *
 * @return array{0: list<MovableEvent>, 1: list<PinnedEvent>, 2: SessionGrid}
 *
 * @throws MissionGaming\Tactician\Exceptions\InvalidConfigurationException
 */
function roundRobinPinnedAtRandom(int $seed, int $fewestPairs = 5, int $mostPairs = 7): array
{
    $random = new Randomizer(new Xoshiro256StarStar($seed));
    $participants = 2 * $random->getInt($fewestPairs, $mostPairs);
    $entrants = [];
    for ($i = 0; $i < $participants; ++$i) {
        $entrants[] = new Participant(sprintf('p%02d', $i), sprintf('p%02d', $i));
    }
    $events = [];
    $seats = range(0, $participants - 1);
    for ($round = 0; $round < $participants - 1; ++$round) {
        for ($i = 0; $i < intdiv($participants, 2); ++$i) {
            $events[] = [$seats[$i], $seats[$participants - 1 - $i]];
        }
        array_splice($seats, 1, 0, [array_pop($seats)]);
    }
    $events = $random->shuffleArray($events);
    $slots = $random->getInt(2, 4);
    $positions = $participants - 1 + $random->getInt(0, 1);
    $sessions = intdiv($positions + $slots - 1, $slots);
    $overrides = $positions % $slots === 0 ? [] : [$sessions - 1 => $positions % $slots];
    $capacity = intdiv($participants, 2);
    $positionList = [];
    for ($session = 0; $session < $sessions; ++$session) {
        for ($slot = 0; $slot < ($overrides[$session] ?? $slots); ++$slot) {
            $positionList[] = [$session, $slot];
        }
    }
    $toPin = (int) round($random->getInt(125, 500) / 1000 * count($events));
    $room = array_fill(0, count($positionList), $capacity);
    $busy = [];
    $movable = [];
    $pinned = [];
    foreach ($events as $k => [$a, $b]) {
        $id = sprintf('e%04d', $k);
        if ($k < $toPin) {
            $legal = [];
            foreach (array_keys($positionList) as $index) {
                if ($room[$index] > 0 && !isset($busy[$index][$a]) && !isset($busy[$index][$b])) {
                    $legal[] = $index;
                }
            }
            if ($legal !== []) {
                $index = $legal[$random->getInt(0, count($legal) - 1)];
                --$room[$index];
                $busy[$index][$a] = true;
                $busy[$index][$b] = true;
                $pinned[] = new PinnedEvent($id, $entrants[$a], $entrants[$b], $positionList[$index][0], $positionList[$index][1]);

                continue;
            }
        }
        $movable[] = new MovableEvent($id, $entrants[$a], $entrants[$b]);
    }

    return [$movable, $pinned, SessionGrid::shapeOnly($sessions, $slots, $overrides, $capacity)];
}

describe('Repacking seasons with their first rounds pinned in order', function (): void {
    it('places every event of the season and leaves no gap slot, as 0.2.3 did', function (int $participants, int $legs, int $slots, int $playedOneIn): void {
        // The rounds left over fit the positions after the pinned ones
        // exactly, so a placement of every event with no gap is there to
        // be found. Before the rounds were also laid on the positions with
        // room, the layout counted the positions the pinned rounds fill
        // among its rounds, and five of these came out with gap slots: 18
        // in two legs on sessions of four slots with half the rounds played
        // (4), 20 in two legs on sessions of three with a fifth played (4)
        // and with half played (2), 20 in two legs on sessions of four with
        // a fifth played (4), and 22 in two legs on sessions of four with
        // half played (2)
        [$movable, $pinned, $grid] = seasonWithRoundsPinnedInOrder($participants, $legs, $slots, $playedOneIn);

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $grid));

        expect($outcome->getUnplaced())->toBe([])
            ->and($outcome->getAssignments())->toHaveCount(count($movable))
            ->and($outcome->getGapSlotCount())->toBe(0);
        assertProperness($outcome, $movable, $pinned);
    })->with(function (): Generator {
        foreach ([16, 18, 20, 22] as $participants) {
            foreach ([1, 2] as $legs) {
                foreach ([2, 3, 4] as $slots) {
                    foreach ([5, 2] as $playedOneIn) {
                        yield "{$participants} in {$legs} legs, {$slots} slots, 1 in {$playedOneIn} played" => [$participants, $legs, $slots, $playedOneIn];
                    }
                }
            }
        }
    });

    it('starts every participant at the first slot of each session it plays in', function (int $participants, int $legs, int $slots, int $playedOneIn): void {
        // With no objective, late starts break the ties of events placed
        // and gap slots between the schedules of a repack, and a schedule
        // with late starts is offered the rounds laid on the positions
        // with room even where it has no gap. Once
        // the exact search packed the planned schedule of these seasons
        // without a gap, that schedule was no longer offered them and kept
        // its late starts: 20 in one leg on sessions of four slots with a
        // fourth or a third of the rounds played had 4 where they had none
        // before, and so did 24 with a fourth played (#246). Most of the
        // others had some before as well (18 in one leg on sessions of
        // four with half played, 8)
        [$movable, $pinned, $grid] = seasonWithRoundsPinnedInOrder($participants, $legs, $slots, $playedOneIn);

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $grid));

        expect($outcome->getUnplaced())->toBe([])
            ->and($outcome->getGapSlotCount())->toBe(0)
            ->and($outcome->getLateStartViolations())->toBe([]);
        assertProperness($outcome, $movable, $pinned);
    })->with(function (): Generator {
        yield '20 in 1 leg, 4 slots, 1 in 4 played' => [20, 1, 4, 4];
        yield '20 in 1 leg, 4 slots, 1 in 3 played' => [20, 1, 4, 3];
        yield '24 in 1 leg, 4 slots, 1 in 4 played' => [24, 1, 4, 4];
        foreach ([16, 18, 20, 22] as $participants) {
            foreach ([1, 2] as $legs) {
                foreach ([2, 3, 4] as $slots) {
                    foreach ([5, 2] as $playedOneIn) {
                        yield "{$participants} in {$legs} legs, {$slots} slots, 1 in {$playedOneIn} played" => [$participants, $legs, $slots, $playedOneIn];
                    }
                }
            }
        }
    });

    it('places every event of the season at the default budget with no gap, no late start and no stopped budget', function (int $participants, int $legs, int $slots, int $playedOneIn, int $spare): void {
        // The common shape of a repack request. The packing of the planned
        // schedule spent the whole first budget on each of these, and the
        // budget was reported stopped, though every event was placed; on
        // those with places to spare in a slot the pinned rounds closed
        // their positions without filling them, so the rounds were not laid
        // on the positions an event can take, and they kept gap slots and
        // late starts as well (#242). With no objective the rounds are now
        // laid on those positions first, and a layout that leaves nothing
        // to gain is the outcome
        [$movable, $pinned, $grid] = seasonWithRoundsPinnedInOrder($participants, $legs, $slots, $playedOneIn, $spare);

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $grid));

        expect($outcome->getUnplaced())->toBe([])
            ->and($outcome->getAssignments())->toHaveCount(count($movable))
            ->and($outcome->getGapSlotCount())->toBe(0)
            ->and($outcome->getLateStartViolations())->toBe([])
            ->and($outcome->isBudgetExhausted())->toBeFalse();
        assertProperness($outcome, $movable, $pinned);
    })->with([
        '22 in 2 legs, 4 slots, a fifth played' => [22, 2, 4, 5, 0],
        '22 in 1 leg, 4 slots, half played' => [22, 1, 4, 2, 0],
        '40 in 2 legs, 4 slots, a fifth played' => [40, 2, 4, 5, 0],
        '22 in 1 leg, 4 slots, half played, a place to spare' => [22, 1, 4, 2, 1],
        '24 in 2 legs, 4 slots, a fifth played, a place to spare' => [24, 2, 4, 5, 1],
    ]);

    it('places no fewer events where the pins are scattered, nor as many with more gap slots, than the repack did before', function (int $seed, int $placedBefore, int $gapSlotsBefore): void {
        // The figures were measured with the repacker as it stood before
        // the rounds were also laid on the positions with room (after the
        // polish of what a ranked choice turned down, #231). The default
        // budget, no objective
        [$movable, $pinned, $grid] = roundRobinPinnedAtRandom($seed);

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $grid));

        $placed = count($outcome->getAssignments());
        expect($placed)->toBeGreaterThanOrEqual($placedBefore);
        if ($placed === $placedBefore) {
            expect($outcome->getGapSlotCount())->toBeLessThanOrEqual($gapSlotsBefore);
        }
        assertProperness($outcome, $movable, $pinned);
    })->with([
        [1, 56, 0], [2, 44, 0], [3, 35, 0], [4, 32, 3], [5, 56, 2],
        [6, 44, 0], [7, 37, 4], [8, 28, 0], [9, 49, 0], [10, 30, 0],
        [11, 30, 0], [12, 64, 0], [13, 24, 0], [14, 47, 2], [15, 47, 2],
        [16, 70, 0], [17, 43, 0], [18, 68, 0], [19, 32, 0], [20, 44, 2],
        [21, 37, 0], [22, 34, 0], [23, 49, 0], [24, 43, 0], [25, 37, 0],
        [26, 52, 0], [27, 64, 0], [28, 67, 0], [29, 41, 0], [30, 50, 0],
    ]);

    it('places as many events as 0.2.3 where the pins of a round robin of 16 to 40 are scattered', function (int $seed, int $movableEvents, int $placedBy023, int $placedBefore): void {
        // The four requests of #162's corpus that still placed an event or
        // two fewer than release 0.2.3 after the fifth schedule: the last
        // placement step ran to its work limit on every schedule, almost
        // all of it on searches that failed. The pass of short paths, which
        // makes its moves again with every search cut short, finds what
        // 0.2.3's order of the events found. The default budget, no
        // objective
        [$movable, $pinned, $grid] = roundRobinPinnedAtRandom($seed, 8, 20);

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $grid));

        expect($movable)->toHaveCount($movableEvents)
            ->and(count($outcome->getAssignments()))->toBeGreaterThanOrEqual($placedBy023)
            ->and(count($outcome->getAssignments()))->toBeGreaterThan($placedBefore);
        assertProperness($outcome, $movable, $pinned);
    })->with([
        'seed 47, 40 participants' => [47, 431, 415, 414],
        'seed 64, 30 participants' => [64, 265, 261, 260],
        'seed 77, 24 participants' => [77, 156, 153, 152],
        'seed 161, 30 participants' => [161, 363, 363, 361],
    ]);

    it('plans the events once more in a scrambled order where the schedule places fewer than the ceiling', function (): void {
        // 14 participants, 46 of the 91 events movable. The round order,
        // the order of the participants and the rounds laid on the
        // positions with room all place 43 of them, below the ceiling of
        // the last placement step; planned in the scrambled order, the
        // events find room for one more (#162). Of 200 such requests this
        // is the one the fifth schedule changes
        [$movable, $pinned, $grid] = roundRobinPinnedAtRandom(149);

        $outcome = new ScheduleRepacker()->repack(new RepackRequest($movable, $pinned, $grid));

        expect($movable)->toHaveCount(46)
            ->and($outcome->getAssignments())->toHaveCount(44)
            ->and($outcome->getGapSlotCount())->toBe(0);
        assertProperness($outcome, $movable, $pinned);
    });
});
