<?php

declare(strict_types=1);

use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\DTO\Round;

describe('Event', function (): void {
    beforeEach(function (): void {
        $this->participant1 = new Participant('p1', 'Alice');
        $this->participant2 = new Participant('p2', 'Bob');
        $this->participant3 = new Participant('p3', 'Carol');
    });

    // Tests creating a basic event with only the required participants array,
    // verifying default values for optional fields (null round, empty metadata)
    it('creates an event with required fields', function (): void {
        $event = new Event([$this->participant1, $this->participant2]);

        expect($event->getParticipants())->toBe([$this->participant1, $this->participant2]);
        expect($event->getRound())->toBeNull();
        expect($event->getMetadata())->toBe([]);
        expect($event->getParticipantCount())->toBe(2);
    });

    // Tests creating an event with all optional fields populated (round, metadata),
    // ensuring the event properly stores and returns these additional data
    it('creates an event with optional fields', function (): void {
        $metadata = ['court' => 1, 'time' => '10:00'];
        $round = new Round(3);
        $event = new Event([$this->participant1, $this->participant2], $round, $metadata);

        expect($event->getParticipants())->toBe([$this->participant1, $this->participant2]);
        expect($event->getRound())->toBe($round);
        expect($event->getMetadata())->toBe($metadata);
    });

    // Tests the hasParticipant method to verify it correctly identifies whether
    // a specific participant is involved in the event or not
    it('checks if participant is in event', function (): void {
        $event = new Event([$this->participant1, $this->participant2]);

        expect($event->hasParticipant($this->participant1))->toBeTrue();
        expect($event->hasParticipant($this->participant2))->toBeTrue();
        expect($event->hasParticipant($this->participant3))->toBeFalse();
    });

    // Tests validation that prevents creating invalid events with only 1 participant,
    // since tournament events require at least 2 participants to compete
    it('throws exception with less than 2 participants', function (): void {
        expect(fn() => new Event([$this->participant1]))
            ->toThrow(InvalidArgumentException::class, 'An event must have at least 2 participants');
    });

    // Tests validation that prevents creating completely empty events with no participants,
    // ensuring events always have at least the minimum required participants
    it('throws exception with no participants', function (): void {
        expect(fn() => new Event([]))
            ->toThrow(InvalidArgumentException::class, 'An event must have at least 2 participants');
    });

    // Tests that events can support more than 2 participants (for team tournaments,
    // multi-way matches, etc.) and properly track all involved participants
    it('handles more than 2 participants', function (): void {
        $event = new Event([$this->participant1, $this->participant2, $this->participant3]);

        expect($event->getParticipantCount())->toBe(3);
        expect($event->hasParticipant($this->participant1))->toBeTrue();
        expect($event->hasParticipant($this->participant2))->toBeTrue();
        expect($event->hasParticipant($this->participant3))->toBeTrue();
    });

    // Tests the hasMetadata method to verify it correctly identifies whether
    // specific metadata keys exist on the event or not
    it('checks metadata existence', function (): void {
        $metadata = ['court' => 1];
        $event = new Event([$this->participant1, $this->participant2], null, $metadata);

        expect($event->hasMetadata('court'))->toBeTrue();
        expect($event->hasMetadata('time'))->toBeFalse();
    });

    // Tests retrieving metadata values with support for default values when
    // the requested metadata key doesn't exist on the event
    it('gets metadata values with defaults', function (): void {
        $metadata = ['court' => 1];
        $event = new Event([$this->participant1, $this->participant2], null, $metadata);

        expect($event->getMetadataValue('court'))->toBe(1);
        expect($event->getMetadataValue('time'))->toBeNull();
        expect($event->getMetadataValue('time', '12:00'))->toBe('12:00');
    });

    it('rejects malformed serialized data and round-trips metadata', function (): void {
        $alice = new Participant('p1', 'Alice');
        $bob = new Participant('p2', 'Bob');
        $registry = ['p1' => $alice, 'p2' => $bob];

        expect(fn() => Event::fromArray(['round' => null, 'metadata' => []], $registry))
            ->toThrow(InvalidArgumentException::class, 'participants array');
        expect(fn() => Event::fromArray(['participants' => ['p1', 'p2'], 'round' => 'first'], $registry))
            ->toThrow(InvalidArgumentException::class, 'round');
        expect(fn() => Event::fromArray(['participants' => ['p1', 'p2'], 'round' => null, 'metadata' => 'nope'], $registry))
            ->toThrow(InvalidArgumentException::class, 'metadata');

        $event = new Event([$alice, $bob], new Round(2), ['pitch' => 'A']);
        $rebuilt = Event::fromArray($event->toArray(), $registry);
        expect($rebuilt->getMetadataValue('pitch'))->toBe('A');
        expect($rebuilt->getRound()?->getNumber())->toBe(2);
    });
    // The keys of the array an event is built from are not kept (#147): an
    // event holds its participants as a list in the order given, so that
    // index 0 is first-named whatever the keys were, and the array form
    // lists the IDs (a JSON array, never an object).
    it('holds its participants as a list whatever the keys it was given', function (array $keys): void {
        $alice = new Participant('p1', 'Alice');
        $bob = new Participant('p2', 'Bob');
        $event = new Event(array_combine($keys, [$alice, $bob]), new Round(1));

        expect($event->getParticipants())->toBe([$alice, $bob])
            ->and(array_is_list($event->getParticipants()))->toBeTrue()
            ->and($event->getParticipants()[0])->toBe($alice)
            ->and($event->getParticipants()[1])->toBe($bob)
            ->and($event->getParticipantCount())->toBe(2)
            ->and($event->hasParticipant($bob))->toBeTrue();

        $array = $event->toArray();
        expect($array['participants'])->toBe(['p1', 'p2'])
            ->and(json_encode($array['participants'], JSON_THROW_ON_ERROR))->toBe('["p1","p2"]');

        $rebuilt = Event::fromArray($array, ['p1' => $alice, 'p2' => $bob]);
        expect($rebuilt->getParticipants())->toBe([$alice, $bob])
            ->and($rebuilt->toArray())->toBe($array);
    })->with([
        'string keys' => [['home', 'away']],
        'sparse integer keys' => [[3, 7]],
        'integer keys out of order' => [[1, 0]],
    ]);

    // fromArray() reads the participants in the order the data lists them,
    // whatever its keys: data written before #147 by an event built with
    // string keys held the IDs under those keys, and reads back as a list.
    it('reads participant IDs stored under keys as a list in their order', function (): void {
        $alice = new Participant('p1', 'Alice');
        $bob = new Participant('p2', 'Bob');

        $event = Event::fromArray(
            ['participants' => ['away' => 'p2', 'home' => 'p1'], 'round' => null, 'metadata' => []],
            ['p1' => $alice, 'p2' => $bob]
        );

        expect($event->getParticipants())->toBe([$bob, $alice]);
    });

    // Dropping the keys changes no check: a keyed array of one participant,
    // or of one participant twice under two keys, is refused as a list of
    // them is, and an event of three keeps its three in the order given.
    it('checks a keyed participant array as it checks the list of its values', function (): void {
        $alice = new Participant('p1', 'Alice');
        $bob = new Participant('p2', 'Bob');
        $carol = new Participant('p3', 'Carol');

        expect(fn() => new Event(['home' => $alice]))
            ->toThrow(InvalidArgumentException::class, 'An event must have at least 2 participants');
        expect(fn() => new Event(['home' => $alice, 'away' => new Participant('p1', 'Alice again')]))
            ->toThrow(InvalidArgumentException::class, 'p1');
        expect(new Event([9 => $carol, 'x' => $alice, 2 => $bob])->getParticipants())->toBe([$carol, $alice, $bob]);
    });
});
