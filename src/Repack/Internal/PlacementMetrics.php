<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Repack\Internal;

use MissionGaming\Tactician\Repack\RepackObjective;

/**
 * The figures of a schedule that an outcome reports and an objective
 * ranks by: gap slots, lone-event sessions, lone participant-sessions,
 * idle sessions and moved events, each counted from where the events are
 * and from nothing else, and the late starts the repacker breaks ties by.
 * The gap slots and the late starts of one participant's session are
 * defined here once (gapSlotsOfSession(), startsLateInSession()), for
 * every count of them outside the audit.
 *
 * One instance is made for a request (from its RepackProblem: the
 * participants of every movable event, the pinned events, the current
 * positions), and is then asked about any number of schedules of it. Every figure is counted afresh for
 * each schedule; nothing is kept between two questions.
 *
 * An event is a list of participants here, of whatever length: nothing
 * below reads a first and a second one.
 *
 * @internal
 */
final readonly class PlacementMetrics
{
    /** @var array<int, list<int>> Movable event index => its participant indexes */
    private array $participantsOf;

    /** @var array<int, array<int, int>> Session => slot => pinned events there */
    private array $pinCounts;

    /** @var array<int, array<int, list<int>>> Participant => session => its pinned slots */
    private array $pinnedSlots;

    /** @var array<int, array{int, int}> Movable event index => its current [session, slot] */
    private array $current;

    /**
     * @param RepackProblem $problem The request: its events (of any number of participants), its
     *                               pins and the current positions of its events
     */
    public function __construct(RepackProblem $problem)
    {
        $this->participantsOf = $problem->events;
        $this->pinCounts = $problem->pinCounts;
        $this->pinnedSlots = $problem->pinnedSlotsOf;
        $this->current = $problem->current;
    }

    /**
     * The gap slots of a schedule: those of every participant's session
     * (gapSlotsOfSession()), added up.
     *
     * @param array<int, array{int, int}> $positions Placed movable event index => [session, slot]
     */
    public function gapSlots(array $positions): int
    {
        $gapSlots = 0;
        foreach ($this->gaps($positions) as $bySession) {
            $gapSlots += array_sum($bySession);
        }

        return $gapSlots;
    }

    /**
     * Where the gaps are: for each participant with one, the sessions it
     * has a gap in and how many gap slots it has there
     * (gapSlotsOfSession()).
     *
     * @param array<int, array{int, int}> $positions Placed movable event index => [session, slot]
     *
     * @return array<int, array<int, int>> Participant => session => gap slots, one or more
     */
    public function gaps(array $positions): array
    {
        $gaps = [];
        foreach ($this->movableSlots($positions) as $pid => $bySession) {
            foreach ($bySession as $session => $slots) {
                $gapSlots = self::gapSlotsOfSession($slots, $this->pinnedSlots[$pid][$session] ?? []);
                if ($gapSlots > 0) {
                    $gaps[$pid][$session] = $gapSlots;
                }
            }
        }

        return $gaps;
    }

    /**
     * The late starts of a schedule: the participants and sessions that
     * start late (startsLateInSession()), counted.
     *
     * @param array<int, array{int, int}> $positions Placed movable event index => [session, slot]
     */
    public function lateStarts(array $positions): int
    {
        $lateStarts = 0;
        foreach ($this->movableSlots($positions) as $pid => $bySession) {
            foreach ($bySession as $session => $slots) {
                if (self::startsLateInSession($slots, $this->pinnedSlots[$pid][$session] ?? [])) {
                    ++$lateStarts;
                }
            }
        }

        return $lateStarts;
    }

    /**
     * The gap slots of one participant's session: the definition every
     * count of them in the repacker follows. Where the participant has a
     * movable event in the session, they are the slots between its first
     * slot there and its last, pinned and movable slots together, that
     * hold none of its events; where it has none, there are none, since a
     * session of pins only is history the repack does not arrange.
     *
     * GapSearch keeps the same count up to date move by move, and its
     * unit test holds it to this one after every move; the audit counts
     * the gap slots of an outcome apart from this, and
     * tests/Feature/RepackFiguresAgreeWithTheAuditTest.php holds the two
     * equal.
     *
     * @param array<int, true> $movableSlots The slots of its movable events in the session, as keys
     * @param array<int> $pinnedSlots Its pinned slots in the session
     */
    public static function gapSlotsOfSession(array $movableSlots, array $pinnedSlots): int
    {
        if ($movableSlots === []) {
            return 0;
        }
        foreach ($pinnedSlots as $slot) {
            $movableSlots[$slot] = true;
        }
        [$first, $last] = self::span(array_keys($movableSlots));

        return $last - $first + 1 - count($movableSlots);
    }

    /**
     * Whether one participant's session starts late: the participant has
     * a movable event in the session, and its first slot there, pinned or
     * movable, is not the session's first. A session of pins only does not
     * start late, for the reason gapSlotsOfSession() gives.
     *
     * The audit counts the late starts of an outcome apart from this, and
     * tests/Feature/RepackFiguresAgreeWithTheAuditTest.php holds the two
     * equal.
     *
     * @param array<int, true> $movableSlots The slots of its movable events in the session, as keys
     * @param array<int> $pinnedSlots Its pinned slots in the session
     */
    public static function startsLateInSession(array $movableSlots, array $pinnedSlots): bool
    {
        if ($movableSlots === []) {
            return false;
        }

        return min([...array_keys($movableSlots), ...$pinnedSlots]) > 0;
    }

    /**
     * The slots of each participant's movable events in each session it
     * has one in.
     *
     * @param array<int, array{int, int}> $positions Placed movable event index => [session, slot]
     *
     * @return array<int, array<int, array<int, true>>> Participant => session => slots, as keys
     */
    private function movableSlots(array $positions): array
    {
        $held = [];
        foreach ($positions as $eventIndex => [$session, $slot]) {
            foreach ($this->participantsOf[$eventIndex] as $pid) {
                $held[$pid][$session][$slot] = true;
            }
        }

        return $held;
    }

    /**
     * The sessions that hold exactly one event, pinned events counted,
     * where that event is a movable one. Ascending.
     *
     * @param array<int, array{int, int}> $positions Placed movable event index => [session, slot]
     *
     * @return list<int>
     */
    public function loneEventSessions(array $positions): array
    {
        /** @var array<int, int> $movable Session => movable events in it */
        $movable = [];
        foreach ($positions as [$session]) {
            $movable[$session] = ($movable[$session] ?? 0) + 1;
        }

        $lone = [];
        foreach ($movable as $session => $count) {
            if ($count === 1 && !isset($this->pinCounts[$session])) {
                $lone[] = $session;
            }
        }
        sort($lone);

        return $lone;
    }

    /**
     * The lone participant-sessions of each participant that has one: the
     * sessions in which it has exactly one event, pinned events counted,
     * where that event is a movable one. A session in which its one event
     * is pinned is history and is not counted.
     *
     * @param array<int, array{int, int}> $positions Placed movable event index => [session, slot]
     *
     * @return array<int, array<int, int>> Participant => session => its one movable event there
     */
    public function loneParticipantSessionsByParticipant(array $positions): array
    {
        /** @var array<int, array<int, list<int>>> $eventsOf Participant => session => its movable events there */
        $eventsOf = [];
        foreach ($positions as $eventIndex => [$session]) {
            foreach ($this->participantsOf[$eventIndex] as $pid) {
                $eventsOf[$pid][$session][] = $eventIndex;
            }
        }

        $lone = [];
        foreach ($eventsOf as $pid => $bySession) {
            foreach ($bySession as $session => $events) {
                if (count($events) === 1 && !isset($this->pinnedSlots[$pid][$session])) {
                    $lone[$pid][$session] = $events[0];
                }
            }
        }

        return $lone;
    }

    /**
     * How many lone participant-sessions there are, over every
     * participant.
     *
     * @param array<int, array{int, int}> $positions Placed movable event index => [session, slot]
     */
    public function loneParticipantSessions(array $positions): int
    {
        $count = 0;
        foreach ($this->loneParticipantSessionsByParticipant($positions) as $sessions) {
            $count += count($sessions);
        }

        return $count;
    }

    /**
     * The idle sessions of each participant that has one: the sessions
     * strictly between its first and its last session with an event in
     * which it has none. Pinned events count as events; a participant
     * with no placed movable event is left out.
     *
     * @param array<int, array{int, int}> $positions Placed movable event index => [session, slot]
     *
     * @return array<int, list<int>> Participant => its idle sessions, ascending
     */
    public function idleSessionsByParticipant(array $positions): array
    {
        /** @var array<int, array<int, true>> $active Participant => sessions with an event of it */
        $active = [];
        foreach ($positions as $eventIndex => [$session]) {
            foreach ($this->participantsOf[$eventIndex] as $pid) {
                $active[$pid][$session] = true;
            }
        }

        $idle = [];
        foreach ($active as $pid => $sessions) {
            foreach (array_keys($this->pinnedSlots[$pid] ?? []) as $session) {
                $sessions[$session] = true;
            }
            [$first, $last] = self::span(array_keys($sessions));
            if ($last - $first + 1 === count($sessions)) {
                continue;
            }
            for ($session = $first + 1; $session < $last; ++$session) {
                if (!isset($sessions[$session])) {
                    $idle[$pid][] = $session;
                }
            }
        }

        return $idle;
    }

    /**
     * How many idle sessions there are, summed over the participants.
     *
     * @param array<int, array{int, int}> $positions Placed movable event index => [session, slot]
     */
    public function idleSessions(array $positions): int
    {
        $count = 0;
        foreach ($this->idleSessionsByParticipant($positions) as $sessions) {
            $count += count($sessions);
        }

        return $count;
    }

    /**
     * The placed events that state a current position and are not at it,
     * ascending by index.
     *
     * @param array<int, array{int, int}> $positions Placed movable event index => [session, slot]
     *
     * @return list<int>
     */
    public function moved(array $positions): array
    {
        $moved = [];
        foreach ($this->current as $eventIndex => $position) {
            if (isset($positions[$eventIndex]) && $positions[$eventIndex] !== $position) {
                $moved[] = $eventIndex;
            }
        }
        sort($moved);

        return $moved;
    }

    /**
     * The lowest and the highest of some indexes (of slots, or of
     * sessions).
     *
     * @param array<int> $indexes At least one
     *
     * @return array{int, int}
     */
    public static function span(array $indexes): array
    {
        $first = PHP_INT_MAX;
        $last = 0;
        foreach ($indexes as $index) {
            $first = min($first, $index);
            $last = max($last, $index);
        }

        return [$first, $last];
    }

    /**
     * What the objectives make of a schedule: one figure for each, in
     * their order, lower being better. Two schedules are compared on it
     * as PHP compares two lists of equal length, the first figure first.
     *
     * @param array<int, array{int, int}> $positions Placed movable event index => [session, slot]
     * @param list<RepackObjective> $objectives
     *
     * @return list<int>
     */
    public function score(array $positions, array $objectives): array
    {
        $score = [];
        foreach ($objectives as $objective) {
            $score[] = match ($objective) {
                RepackObjective::LeastChurn => count($this->moved($positions)),
                RepackObjective::FewestLoneEventSessions => count($this->loneEventSessions($positions)),
                RepackObjective::FewestIdleSessions => $this->idleSessions($positions),
                RepackObjective::FewestGapSlots => $this->gapSlots($positions),
                RepackObjective::FewestLoneParticipantSessions => $this->loneParticipantSessions($positions),
            };
        }

        return $score;
    }
}
