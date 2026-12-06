<?php

declare(strict_types=1);

use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\Repack\Internal\IndexedRequest;
use MissionGaming\Tactician\Repack\Internal\RepackProblem;
use MissionGaming\Tactician\Repack\MovableEvent;
use MissionGaming\Tactician\Repack\PinnedEvent;
use MissionGaming\Tactician\Repack\RepackObjective;
use MissionGaming\Tactician\Repack\RepackOptions;
use MissionGaming\Tactician\Repack\RepackRequest;
use MissionGaming\Tactician\Repack\SessionGrid;

/**
 * One request under the participant and event ids a naming gives. No two
 * of its participants are alike (each has another number of events, or
 * is pinned elsewhere, or meets others that are not alike), so the ids
 * decide nothing about the problem it is made into.
 *
 * @param Closure(string): string $name The id of a participant or an event, from its plain name
 * @param list<RepackObjective> $objectives
 *
 * @throws InvalidConfigurationException
 */
function namedRequest(Closure $name, bool $reversed = false, array $objectives = []): RepackRequest
{
    $participants = [];
    foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $plain) {
        $participants[$plain] = new Participant($name($plain), strtoupper($plain));
    }
    $movable = [
        new MovableEvent($name('ab'), $participants['a'], $participants['b'], 0, 1),
        new MovableEvent($name('ac'), $participants['a'], $participants['c']),
        new MovableEvent($name('ad'), $participants['d'], $participants['a'], 1, 0),
        new MovableEvent($name('bc'), $participants['b'], $participants['c']),
        new MovableEvent($name('de'), $participants['d'], $participants['e'], 0, 0),
        new MovableEvent($name('ae'), $participants['a'], $participants['e']),
    ];
    $pinned = [
        new PinnedEvent($name('pb'), $participants['b'], $participants['f'], 0, 2),
        new PinnedEvent($name('pe'), $participants['f'], $participants['e'], 1, 1),
    ];
    if ($reversed) {
        $movable = array_reverse($movable);
        $pinned = array_reverse($pinned);
    }

    return new RepackRequest($movable, $pinned, SessionGrid::shapeOnly(2, 3, [], 2), new RepackOptions(objectives: $objectives));
}

describe('IndexedRequest', function (): void {
    it('makes two requests that differ only in their ids into the same problem', function (bool $leastChurn): void {
        $objectives = $leastChurn ? [RepackObjective::LeastChurn] : [];
        // The second naming writes every letter as its mirror in the
        // alphabet (a as z, b as y), which orders the participants and the
        // events the other way round from the first, by id
        $mirror = static fn(string $text): string => implode('', array_map(
            static fn(string $letter): string => chr(ord('a') + ord('z') - ord($letter)),
            str_split($text)
        ));
        $plain = IndexedRequest::of(namedRequest(static fn(string $plain): string => "id-{$plain}", objectives: $objectives));
        $renamed = IndexedRequest::of(namedRequest(static fn(string $plain): string => 'id-' . $mirror($plain), objectives: $objectives));

        expect($renamed->problem)->toEqual($plain->problem)
            ->and(array_map(static fn(string $id): string => $mirror(substr($id, 3)), $renamed->eventIds))
            ->toBe(array_map(static fn(string $id): string => substr($id, 3), $plain->eventIds))
            ->and(array_map(static fn(Participant $participant): string => $participant->getLabel(), $renamed->participants))
            ->toBe(array_map(static fn(Participant $participant): string => $participant->getLabel(), $plain->participants));
    })->with([
        'with no objective' => [false],
        'with the fewest moved events' => [true],
    ]);

    it('makes a request into the same problem whatever order its lists are in', function (): void {
        $name = static fn(string $plain): string => "id-{$plain}";

        expect(IndexedRequest::of(namedRequest($name, true)))->toEqual(IndexedRequest::of(namedRequest($name)));
    });

    it('holds the pinned events in id order, and the way back to the ids and participants', function (): void {
        $indexed = IndexedRequest::of(namedRequest(static fn(string $plain): string => "id-{$plain}", true));

        expect(array_map(static fn(PinnedEvent $pin): string => $pin->getId(), $indexed->pins))->toBe(['id-pb', 'id-pe'])
            ->and($indexed->eventIds)->toHaveCount(6)
            ->and($indexed->problem->events)->toHaveCount(6)
            ->and($indexed->problem->pins)->toHaveCount(2);
        foreach ($indexed->participants as $index => $participant) {
            expect($indexed->participantIndexes[$participant->getId()])->toBe($index);
        }
        // Each event's participants are those of the event of that id, lower index first
        foreach ($indexed->eventIds as $eventIndex => $id) {
            $labels = array_map(
                static fn(int $pid): string => strtolower($indexed->participants[$pid]->getLabel()),
                $indexed->problem->events[$eventIndex]
            );
            sort($labels);
            expect(implode('', $labels))->toBe(substr($id, 3));
            expect($indexed->problem->events[$eventIndex][0])->toBeLessThan($indexed->problem->events[$eventIndex][1]);
        }
    });

    it('gives an unbounded grid the number of events in the request as its capacity', function (): void {
        $participants = [new Participant('a', 'A'), new Participant('b', 'B'), new Participant('c', 'C')];
        $request = new RepackRequest(
            [new MovableEvent('m1', $participants[0], $participants[1]), new MovableEvent('m2', $participants[1], $participants[2])],
            [new PinnedEvent('p1', $participants[0], $participants[2], 0, 0)],
            SessionGrid::shapeOnly(1, 3, [], null)
        );

        expect(IndexedRequest::of($request)->problem->capacityPerSlot)->toBe(3)
            ->and(IndexedRequest::of($request)->problem)->toBeInstanceOf(RepackProblem::class);
    });
});
