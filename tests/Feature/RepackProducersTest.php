<?php

declare(strict_types=1);

use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\Repack\Internal\Producer;
use MissionGaming\Tactician\Repack\Internal\Producers;
use MissionGaming\Tactician\Repack\MovableEvent;
use MissionGaming\Tactician\Repack\PinnedEvent;
use MissionGaming\Tactician\Repack\RepackObjective;
use MissionGaming\Tactician\Repack\RepackOptions;
use MissionGaming\Tactician\Repack\RepackOutcome;
use MissionGaming\Tactician\Repack\RepackRequest;
use MissionGaming\Tactician\Repack\ScheduleRepacker;
use MissionGaming\Tactician\Repack\SessionGrid;

/**
 * Every step of a repack that makes a schedule hands it to one chooser,
 * and a test can switch such a step off (Internal\Producers) through the
 * repacker's private repackWith(), which repack() calls with every one.
 */

/**
 * A round robin of an even number of participants by the circle method,
 * its first rounds pinned in order, one round to a slot, on a grid of
 * sessions of a number of slots, half the field to a slot.
 *
 * @throws InvalidConfigurationException Never: every value it builds is in range
 */
function seasonWithItsFirstRoundsPinned(int $participants, int $pinnedRounds, int $sessions, int $slots, RepackOptions $options = new RepackOptions()): RepackRequest
{
    $field = [];
    for ($number = 1; $number <= $participants; ++$number) {
        $field[] = new Participant("p{$number}");
    }
    // In round r the participant at place p > 0 of the circle is the one
    // that was at place p - r in the first round, counting round the
    // places 1 to n - 1
    $at = static fn(int $round, int $place): Participant => $place === 0
        ? $field[0]
        : $field[1 + ((($place - 1 - $round) % ($participants - 1)) + $participants - 1) % ($participants - 1)];
    $movable = [];
    $pinned = [];
    for ($round = 0; $round < $participants - 1; ++$round) {
        for ($place = 0; $place < $participants / 2; ++$place) {
            $id = "r{$round}e{$place}";
            $a = $at($round, $place);
            $b = $at($round, $participants - 1 - $place);
            if ($round < $pinnedRounds) {
                $pinned[] = new PinnedEvent($id, $a, $b, intdiv($round, $slots), $round % $slots);
            } else {
                $movable[] = new MovableEvent($id, $a, $b);
            }
        }
    }

    return new RepackRequest(
        $movable,
        $pinned,
        SessionGrid::shapeOnly($sessions, $slots, [], intdiv($participants, 2)),
        $options
    );
}

function repackWithout(RepackRequest $request, Producer ...$off): RepackOutcome
{
    $outcome = new ReflectionMethod(ScheduleRepacker::class, 'repackWith')
        ->invoke(new ScheduleRepacker(), $request, Producers::allBut(...$off));
    assert($outcome instanceof RepackOutcome);

    return $outcome;
}

describe('A repack', function (): void {
    it('runs every producer through repack()', function (RepackOptions $options): void {
        $request = seasonWithItsFirstRoundsPinned(8, 3, 3, 3, $options);

        expect(repackWithout($request)->fingerprint())->toBe(new ScheduleRepacker()->repack($request)->fingerprint());
    })->with([
        'no objective' => [new RepackOptions()],
        'an objective after gap slots' => [new RepackOptions(objectives: [RepackObjective::FewestLoneEventSessions])],
        'an objective ahead of gap slots' => [new RepackOptions(objectives: [RepackObjective::FewestIdleSessions, RepackObjective::FewestGapSlots])],
    ]);

    it('can have a producer switched off, and needs the rounds laid on the positions with room for a season with its first rounds pinned', function (): void {
        // Six participants, the first two rounds pinned in the first two
        // slots of two sessions of three: the first layout counts those
        // full slots among its rounds and has too few left for the rest.
        // The planned schedule still places every event, but has two
        // participants start the second session late; only the rounds laid
        // on the positions with room place everything with no violation
        $request = seasonWithItsFirstRoundsPinned(6, 2, 2, 3);

        $all = new ScheduleRepacker()->repack($request);
        $without = repackWithout($request, Producer::FreePositionLayout);

        expect($all->isClean())->toBeTrue()
            ->and($all->getUnplaced())->toBe([])
            ->and($without->getUnplaced())->toBe([])
            ->and($without->getContiguityBrokenViolations())->toBe([])
            ->and($without->getLateStartViolations())->not->toBe([]);
    });

    it('accounts for every event with only the planned schedule made', function (RepackOptions $options): void {
        $request = seasonWithItsFirstRoundsPinned(8, 3, 3, 3, $options);
        $optional = array_values(array_filter(Producer::cases(), static fn(Producer $producer): bool => $producer !== Producer::Planned));

        $outcome = repackWithout($request, ...$optional);

        // Every movable event is assigned or unplaced, once
        $ids = array_merge(
            array_map(static fn($assignment): string => $assignment->getEventId(), $outcome->getAssignments()),
            array_map(static fn($unplaced): string => $unplaced->getEventId(), $outcome->getUnplaced())
        );
        sort($ids);
        $expected = array_map(static fn(MovableEvent $event): string => $event->getId(), $request->getMovableEvents());
        sort($expected);

        expect($ids)->toBe($expected);
    })->with([
        'no objective' => [new RepackOptions()],
        'an objective ahead of gap slots' => [new RepackOptions(objectives: [RepackObjective::FewestIdleSessions, RepackObjective::FewestGapSlots])],
    ]);
});
