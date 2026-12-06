<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Repack\Internal;

use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\Repack\MovableEvent;
use MissionGaming\Tactician\Repack\PinnedEvent;
use MissionGaming\Tactician\Repack\RepackObjective;
use MissionGaming\Tactician\Repack\RepackRequest;

/**
 * A repack request in dense integer indexes: the RepackProblem the
 * searches work on, and the ids and participants that take an answer
 * back to the caller's terms.
 *
 * The two lists of the request are put in id order first, so that
 * nothing depends on the order they came in. The indexes are then given
 * in an order made from what the request says about each participant and
 * event (StructuralOrder), and from an id only where that says nothing.
 * Every tie-break of a search is an index tie-break, so two requests
 * that differ only in their ids are made into the same problem wherever
 * the ids decided nothing but which of two participants a symmetry of
 * the request exchanges is which (see ScheduleRepacker and
 * StructuralOrder for when an id decides more).
 *
 * An unbounded capacity becomes the number of events in the request: no
 * slot can ever hold more than all of them, so that limit never binds,
 * and no arithmetic on it can overflow.
 *
 * @internal
 */
final readonly class IndexedRequest
{
    /**
     * @param list<string> $eventIds Movable event index => its id
     * @param list<Participant> $participants Participant index => the participant
     * @param array<string, int> $participantIndexes Participant id => its index
     * @param list<PinnedEvent> $pins The pinned events of the request, in id order
     */
    private function __construct(
        public RepackProblem $problem,
        public array $eventIds,
        public array $participants,
        public array $participantIndexes,
        public array $pins
    ) {}

    /**
     * @throws \MissionGaming\Tactician\Exceptions\InvalidConfigurationException Never in practice:
     *         only sessions the grid has are asked about
     */
    public static function of(RepackRequest $request): self
    {
        $grid = $request->getGrid();
        $options = $request->getOptions();
        $sessionCount = $grid->getSessionCount();

        $slotCounts = [];
        for ($session = 0; $session < $sessionCount; ++$session) {
            $slotCounts[$session] = $grid->getSlotCount($session);
        }

        $movables = $request->getMovableEvents();
        usort(
            $movables,
            static fn(MovableEvent $x, MovableEvent $y): int => strcmp($x->getId(), $y->getId())
        );
        $pins = $request->getPinnedEvents();
        usort(
            $pins,
            static fn(PinnedEvent $x, PinnedEvent $y): int => strcmp($x->getId(), $y->getId())
        );

        /** @var array<string, Participant> $participantsById */
        $participantsById = [];
        foreach ($movables as $movable) {
            foreach ($movable->getParticipants() as $participant) {
                $participantsById[$participant->getId()] ??= $participant;
            }
        }
        foreach ($pins as $pin) {
            foreach ($pin->getParticipants() as $participant) {
                $participantsById[$participant->getId()] ??= $participant;
            }
        }
        ksort($participantsById, SORT_STRING);

        /** @var array<string, int> $rankById Participant id => its place in id order */
        $rankById = [];
        /** @var list<Participant> $inIdOrder */
        $inIdOrder = [];
        foreach ($participantsById as $id => $participant) {
            $rankById[(string) $id] = count($inIdOrder);
            $inIdOrder[] = $participant;
        }

        $rankedEvents = [];
        foreach ($movables as $movable) {
            $rankedEvents[] = [
                $rankById[$movable->getParticipantA()->getId()],
                $rankById[$movable->getParticipantB()->getId()],
            ];
        }
        $rankedPins = [];
        foreach ($pins as $pin) {
            $rankedPins[] = [
                $rankById[$pin->getParticipantA()->getId()],
                $rankById[$pin->getParticipantB()->getId()],
                $pin->getSession(),
                $pin->getSlot(),
            ];
        }

        // Where the fewest moved events are asked for, the current positions
        // decide between participants, and between events of the same two,
        // that the request does not otherwise tell apart, where an id would
        // decide: the events that can stay are then the same events, and
        // the schedule the same, whatever the ids. With no such objective
        // they decide nothing, and the order is the one it always was
        $byCurrent = in_array(RepackObjective::LeastChurn, $options->objectives, true);
        $rankedCurrent = [];
        if ($byCurrent) {
            foreach ($movables as $at => $movable) {
                $currentSession = $movable->getCurrentSession();
                $currentSlot = $movable->getCurrentSlot();
                if ($currentSession !== null && $currentSlot !== null) {
                    $rankedCurrent[] = [...$rankedEvents[$at], $currentSession, $currentSlot];
                }
            }
        }

        /** @var array<string, int> $participantIndexes */
        $participantIndexes = [];
        /** @var list<Participant> $participants */
        $participants = [];
        foreach (StructuralOrder::of(count($inIdOrder), $rankedEvents, $rankedPins, StructuralOrder::WORK_LIMIT, $rankedCurrent) as $rank) {
            $participantIndexes[$inIdOrder[$rank]->getId()] = count($participants);
            $participants[] = $inIdOrder[$rank];
        }

        $capacityPerSlot = $grid->getCapacityLimit() ?? max(1, count($movables) + count($pins));

        // The events by their two participants, lower index first, and by
        // id only between events of the same two: which of those is which
        // is all an event id decides. Where the fewest moved events are
        // asked for, the current positions decide between those first
        // (an event that states none after those that do). This is the
        // repacker's order of events, and the index of an event from here on
        $byPair = [];
        $byPosition = [];
        foreach ($movables as $at => $movable) {
            $a = $participantIndexes[$movable->getParticipantA()->getId()];
            $b = $participantIndexes[$movable->getParticipantB()->getId()];
            $byPair[$at] = [min($a, $b), max($a, $b)];
            $currentSession = $movable->getCurrentSession();
            $currentSlot = $movable->getCurrentSlot();
            $byPosition[$at] = !$byCurrent || $currentSession === null || $currentSlot === null
                ? [1, 0, 0]
                : [0, $currentSession, $currentSlot];
        }
        $order = array_keys($byPair);
        usort(
            $order,
            static fn(int $x, int $y): int => [$byPair[$x], $byPosition[$x], $x] <=> [$byPair[$y], $byPosition[$y], $y]
        );

        /** @var list<list<int>> $events */
        $events = [];
        /** @var list<string> $eventIds */
        $eventIds = [];
        /** @var array<int, array{int, int}> $current Event => its current position, where it states one */
        $current = [];
        foreach ($order as $at) {
            $currentSession = $movables[$at]->getCurrentSession();
            $currentSlot = $movables[$at]->getCurrentSlot();
            if ($currentSession !== null && $currentSlot !== null) {
                $current[count($events)] = [$currentSession, $currentSlot];
            }
            $events[] = $byPair[$at];
            $eventIds[] = $movables[$at]->getId();
        }

        // The pinned events by position and then by their participants, the
        // lower index first: what a search reads of them is which
        // participants are held where, and in this order the list itself
        // does not depend on the ids either
        /** @var list<array{list<int>, int, int}> $pinned Each pinned event: its participants and its position */
        $pinned = [];
        foreach ($pins as $pin) {
            $ofPin = [];
            foreach ($pin->getParticipants() as $participant) {
                $ofPin[] = $participantIndexes[$participant->getId()];
            }
            sort($ofPin);
            $pinned[] = [$ofPin, $pin->getSession(), $pin->getSlot()];
        }
        usort(
            $pinned,
            static fn(array $x, array $y): int => [$x[1], $x[2], $x[0]] <=> [$y[1], $y[2], $y[0]]
        );

        return new self(
            RepackProblem::of($events, $pinned, $slotCounts, $capacityPerSlot, $current),
            $eventIds,
            $participants,
            $participantIndexes,
            $pins
        );
    }
}
