<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Repack\Internal;

use MissionGaming\Tactician\Exceptions\InvalidInputException;

/**
 * The problem a repack works on, in dense integer indexes and nothing
 * else: who meets whom, what is held where, the shape of the grid, the
 * room of a position and where the events say they are now. It knows no
 * id. IndexedRequest makes one from a RepackRequest and keeps the ids for
 * the way back; the unit tests make one from plain integers through the
 * same named constructor (of()).
 *
 * The movable events are lists of participant indexes, as the pinned
 * events are, so that what is counted over the participants of an event
 * (PlacementMetrics, ObjectivePolish) is written for any number of them.
 * The searches that place events are pairwise by nature and read the
 * pairwise view ($pairs, through pairwise()), which exists only where
 * every event has two participants; asked for it on a problem with a
 * larger event, they refuse the problem (ADR 0003). A repack never makes
 * such a problem: a movable event takes two participants.
 *
 * The pins are held in one list, and everything the modules read of them
 * is computed from that list once, when the problem is made, as plain
 * arrays: the pinned slots of each participant in each session, the pins
 * at each position, the pinned slots of each participant by session for
 * the figures, and the empty board (the positions in grid order, the
 * index of each, the room each has after its pins, and who is pinned at
 * each). The board is not an object: a search copies the arrays it
 * changes into its own fields and changes its copy, so its inner loops
 * read arrays exactly as they did and make no call.
 *
 * A smaller problem is made from this one by a method (withEvents(),
 * holding(), withSlotCounts(), firstPositions()), each indexed exactly as
 * the code it replaces indexed it: every tie-break of a search is an
 * index tie-break, so another indexing could change an outcome.
 *
 * @internal
 */
final readonly class RepackProblem
{
    /**
     * @param list<list<int>> $events Movable event index => its participant indexes
     * @param list<array{int, int}>|null $pairs The same events as pairs, null when one has more than two
     * @param list<array{list<int>, int, int}> $pins Each pinned or held event: its participant
     *                                               indexes, its session and its slot
     * @param array<int, int> $slotCounts Session => slot count, in grid order
     * @param array<int, array{int, int}> $current Movable event index => its current [session, slot],
     *                                             for the events that state one
     * @param array<int, array<int, list<int>>> $pinSlots Session => participant => its pinned slots,
     *                                                    ascending
     * @param array<int, array<int, int>> $pinCounts Session => slot => pinned events there
     * @param array<int, array<int, list<int>>> $pinnedSlotsOf Participant => session => its pinned
     *                                                         slots, in the order of the pins
     * @param list<array{int, int}> $positionList Position index => [session, slot], in grid order
     * @param array<int, array<int, int>> $indexOf Session => slot => position index
     * @param array<int, int> $room Position index => places left after the pins
     * @param array<int, array<int, true>> $pinnedAt Position index => participants pinned there
     * @param array<int, list<int>> $positionsOfSession Session => its position indexes, in slot order
     */
    private function __construct(
        public array $events,
        public ?array $pairs,
        public array $pins,
        public array $slotCounts,
        public int $capacityPerSlot,
        public array $current,
        public array $pinSlots,
        public array $pinCounts,
        public array $pinnedSlotsOf,
        public array $positionList,
        public array $indexOf,
        public array $room,
        public array $pinnedAt,
        public array $positionsOfSession
    ) {}

    /**
     * A problem from plain integers.
     *
     * @param list<list<int>> $events Movable event index => its participant indexes, two or more
     * @param list<array{list<int>, int, int}> $pins Each pinned event: its participant indexes (two
     *                                               or more), its session and its slot, in the order
     *                                               the pinned slots are listed in
     * @param array<int, int> $slotCounts Session => slot count, in grid order
     * @param array<int, array{int, int}> $current Movable event index => its current [session, slot],
     *                                             for the events that state one; it need not be a
     *                                             position of the grid
     *
     * @throws InvalidInputException When an event or a pin has fewer than two participants, or a pin
     *                               is not at a position of the grid
     */
    public static function of(
        array $events,
        array $pins,
        array $slotCounts,
        int $capacityPerSlot,
        array $current = []
    ): self {
        foreach ($events as $eventIndex => $participants) {
            if (count($participants) < 2) {
                throw new InvalidInputException("Event {$eventIndex} has fewer than two participants.");
            }
        }
        foreach ($pins as $at => [$participants, $session, $slot]) {
            if (count($participants) < 2) {
                throw new InvalidInputException("Pin {$at} has fewer than two participants.");
            }
            if ($slot < 0 || $slot >= ($slotCounts[$session] ?? 0)) {
                throw new InvalidInputException("Pin {$at} is not at a position of the grid.");
            }
        }

        return self::made($events, self::pairsOf($events), $pins, $slotCounts, $capacityPerSlot, $current);
    }

    /**
     * The pairwise view, for a search that places events.
     *
     * @return list<array{int, int}>
     *
     * @throws InvalidInputException When an event has more than two participants: the searches are
     *                               pairwise and do not answer for such an event as if it were not
     */
    public function pairwise(): array
    {
        return $this->pairs ?? throw new InvalidInputException(
            'The repack places events of two participants only; this problem has an event of more.'
        );
    }

    /**
     * The problem of some of the events, in the order given: event i of
     * it is event $chosen[i] of this one, with its current position. The
     * pins and the grid are this problem's. Its pairwise view is that of
     * the events chosen: it has one when each of them has two
     * participants, whatever the events left out have.
     *
     * @param list<int> $chosen Event indexes of this problem, each once
     *
     * @return array{self, list<int>} The problem, and the way back: its event index => the index here
     */
    public function withEvents(array $chosen): array
    {
        $events = [];
        $current = [];
        foreach ($chosen as $at => $eventIndex) {
            $events[] = $this->events[$eventIndex];
            if (isset($this->current[$eventIndex])) {
                $current[$at] = $this->current[$eventIndex];
            }
        }

        return [
            new self(
                $events,
                self::pairsOf($events),
                $this->pins,
                $this->slotCounts,
                $this->capacityPerSlot,
                $current,
                $this->pinSlots,
                $this->pinCounts,
                $this->pinnedSlotsOf,
                $this->positionList,
                $this->indexOf,
                $this->room,
                $this->pinnedAt,
                $this->positionsOfSession
            ),
            $chosen,
        ];
    }

    /**
     * The problem with some events held where they are, as a pinned event
     * is: they are added to the pins after the pins of this problem, in
     * the order given, with the participants of the event. The events keep
     * their indexes, and the held ones are still among them, so the way
     * back is to add the held positions to a schedule of the other events.
     *
     * @param array<int, array{int, int}> $held Event index => the position it is held at, on the grid
     */
    public function holding(array $held): self
    {
        $pins = $this->pins;
        foreach ($held as $eventIndex => [$session, $slot]) {
            $pins[] = [$this->events[$eventIndex], $session, $slot];
        }

        return self::made($this->events, $this->pairs, $pins, $this->slotCounts, $this->capacityPerSlot, $this->current);
    }

    /**
     * The problem on a grid of other slot counts, with the same events and
     * pins: for a grid cut to its first sessions or with fewer slots in
     * some of them, every pin still on it. A position of that grid is the
     * position of the same session and slot here, so the way back is the
     * identity: a schedule of it is a schedule of this problem.
     *
     * @param array<int, int> $slotCounts Session => slot count, in grid order
     */
    public function withSlotCounts(array $slotCounts): self
    {
        return self::made($this->events, $this->pairs, $this->pins, $slotCounts, $this->capacityPerSlot, $this->current);
    }

    /**
     * The problem on the first positions of the grid in grid order, up to
     * a number of them: the sessions those positions are in, the last of
     * them cut to the slots it has among them, and the pins at those
     * positions only. The way back is the identity, as for
     * withSlotCounts().
     *
     * @param int $through How many positions, from the first, are kept
     */
    public function firstPositions(int $through): self
    {
        $slotCounts = [];
        $before = 0;
        foreach ($this->slotCounts as $session => $slotCount) {
            if ($before >= $through) {
                break;
            }
            $slotCounts[$session] = min($slotCount, $through - $before);
            $before += $slotCount;
        }
        $pins = [];
        foreach ($this->pins as $pin) {
            if ($pin[2] < ($slotCounts[$pin[1]] ?? 0)) {
                $pins[] = $pin;
            }
        }

        return self::made($this->events, $this->pairs, $pins, $slotCounts, $this->capacityPerSlot, $this->current);
    }

    /**
     * Whether the pins close a position of the grid to every movable
     * event: the one case in which the rounds RoundColouring lays on the
     * positions an event can take differ from the rounds it lays on every
     * position.
     */
    public function closesAPosition(): bool
    {
        return $this->closedPositions() !== [];
    }

    /**
     * The positions no movable event can take because of the pins: those
     * the pins fill, and those with room where every movable event has a
     * participant pinned. A round of a season pinned in order closes its
     * position either way, whether or not the slot has places to spare.
     *
     * @return array<int, true> Position index => true, in grid order
     */
    public function closedPositions(): array
    {
        $closed = [];
        foreach ($this->room as $index => $places) {
            $pinned = $this->pinnedAt[$index] ?? [];
            if ($places > 0 && ($pinned === [] || self::anEventAvoids($this->events, $pinned))) {
                continue;
            }
            $closed[$index] = true;
        }

        return $closed;
    }

    /**
     * Whether an event has none of its participants among those given.
     *
     * @param list<list<int>> $events
     * @param array<int, true> $participants
     */
    private static function anEventAvoids(array $events, array $participants): bool
    {
        foreach ($events as $event) {
            foreach ($event as $participant) {
                if (isset($participants[$participant])) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * @param list<list<int>> $events
     *
     * @return list<array{int, int}>|null
     */
    private static function pairsOf(array $events): ?array
    {
        $pairs = [];
        foreach ($events as $participants) {
            if (count($participants) !== 2) {
                return null;
            }
            $pairs[] = $participants;
        }

        return $pairs;
    }

    /**
     * The problem with every view of its pins and its grid computed.
     *
     * @param list<list<int>> $events
     * @param list<array{int, int}>|null $pairs
     * @param list<array{list<int>, int, int}> $pins
     * @param array<int, int> $slotCounts
     * @param array<int, array{int, int}> $current
     */
    private static function made(
        array $events,
        ?array $pairs,
        array $pins,
        array $slotCounts,
        int $capacityPerSlot,
        array $current
    ): self {
        /** @var array<int, array<int, list<int>>> $pinSlots */
        $pinSlots = [];
        /** @var array<int, array<int, int>> $pinCounts */
        $pinCounts = [];
        /** @var array<int, array<int, list<int>>> $pinnedSlotsOf */
        $pinnedSlotsOf = [];
        foreach ($pins as [$participants, $session, $slot]) {
            foreach ($participants as $pid) {
                $pinSlots[$session][$pid][] = $slot;
                $pinnedSlotsOf[$pid][$session][] = $slot;
            }
            $pinCounts[$session][$slot] = ($pinCounts[$session][$slot] ?? 0) + 1;
        }
        foreach ($pinSlots as &$byParticipant) {
            foreach ($byParticipant as &$slots) {
                sort($slots);
            }
            unset($slots);
        }
        unset($byParticipant);

        /** @var list<array{int, int}> $positionList */
        $positionList = [];
        /** @var array<int, array<int, int>> $indexOf */
        $indexOf = [];
        /** @var array<int, int> $room */
        $room = [];
        /** @var array<int, list<int>> $positionsOfSession */
        $positionsOfSession = [];
        foreach ($slotCounts as $session => $slotCount) {
            for ($slot = 0; $slot < $slotCount; ++$slot) {
                $index = count($positionList);
                $indexOf[$session][$slot] = $index;
                $positionList[] = [$session, $slot];
                $positionsOfSession[$session][] = $index;
                $room[$index] = $capacityPerSlot - ($pinCounts[$session][$slot] ?? 0);
            }
        }
        /** @var array<int, array<int, true>> $pinnedAt */
        $pinnedAt = [];
        foreach ($pinSlots as $session => $byParticipant) {
            foreach ($byParticipant as $pid => $slots) {
                foreach ($slots as $slot) {
                    $pinnedAt[$indexOf[$session][$slot]][$pid] = true;
                }
            }
        }

        return new self(
            $events,
            $pairs,
            $pins,
            $slotCounts,
            $capacityPerSlot,
            $current,
            $pinSlots,
            $pinCounts,
            $pinnedSlotsOf,
            $positionList,
            $indexOf,
            $room,
            $pinnedAt,
            $positionsOfSession
        );
    }
}
