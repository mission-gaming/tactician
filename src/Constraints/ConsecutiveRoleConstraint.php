<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Constraints;

use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\Exceptions\InvalidInputException;
use MissionGaming\Tactician\Scheduling\SchedulingContext;
use MissionGaming\Tactician\Stage\PairwiseEvents;

/**
 * Prevents participants from having too many consecutive events in the same role.
 *
 * A streak is counted over a participant's own events in round order, the
 * candidate included, across legs. A round the participant does not play in
 * (a bye) neither counts towards a streak nor ends one. An event without a
 * round is ordered as round 0.
 *
 * @experimental
 */
final readonly class ConsecutiveRoleConstraint implements ConstraintInterface
{
    /**
     * @param int $maxConsecutive The longest run of one role a participant may have
     * @param mixed $roleExtractor A `callable(Event, Participant): mixed` that names the role the
     *                             participant has in the event. Two roles are the same when they
     *                             are identical (`===`). It is called for the candidate and for
     *                             every earlier event of the participant, on every question
     * @param string $name The name the constraint is reported under
     *
     * @throws InvalidInputException When the limit is below 1 or the role extractor is not callable
     */
    public function __construct(
        private int $maxConsecutive,
        private mixed $roleExtractor,
        private string $name = 'Consecutive Role Constraint'
    ) {
        if ($maxConsecutive < 1) {
            throw new InvalidInputException('Max consecutive must be at least 1');
        }
        if (!is_callable($roleExtractor)) {
            throw new InvalidInputException('Role extractor must be callable');
        }
    }

    /**
     * False when, with the candidate added, some participant of it has more
     * than the allowed number of consecutive events in one role.
     *
     * The whole history of each participant is read, not only the events
     * next to the candidate: a participant whose events in the context
     * already hold a longer streak has every further event rejected.
     *
     * The two roles of byPosition() (and of the deprecated homeAway()) are a
     * reading of an event between two: built by either factory, the
     * constraint refuses a candidate of more participants, and such an
     * event among the events of the candidate's participants in the context
     * that the verdict reads, rather than read everyone but the first-named
     * as `second` (through 1.x events are pairwise). A later participant's
     * events are not read when an earlier one's streak already refuses the
     * candidate. position() has a role for every position and reads an
     * event of any size; an extractor of yours reads what it reads.
     *
     * @throws InvalidConfigurationException When the constraint was built by byPosition() or
     *                                       homeAway() and the candidate, or an event of one of
     *                                       its participants in the context that the verdict
     *                                       reads, has more than two participants (reason
     *                                       `NonPairwiseEvent`)
     */
    #[\Override]
    public function isSatisfied(Event $event, SchedulingContext $context): bool
    {
        return array_all($event->getParticipants(), fn($participant) => $this->validateParticipantRoleHistory($participant, $event, $context));
    }

    /**
     * The name given to the constructor, or the one a factory method built.
     */
    #[\Override]
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Whether the role extractor is the one byPosition(), position() and
     * the deprecated homeAway() give,
     * which reads the participant's position in the event and nothing else,
     * and keeps no state. False for a constraint given a callable of the
     * caller's, whatever the callable does.
     *
     * @internal For ConstraintPurity; not part of the public API.
     */
    public function extractsRolesByPosition(): bool
    {
        return $this->roleExtractor instanceof PositionRole;
    }

    /**
     * Validate that adding this event won't create too many consecutive roles for the participant.
     *
     * @throws InvalidConfigurationException When the roles are two labels and an event read
     *                                       has more than two participants
     */
    private function validateParticipantRoleHistory(Participant $participant, Event $newEvent, SchedulingContext $context): bool
    {
        $participantEvents = $context->getEventsForParticipant($participant);

        // Add the new event to get the full sequence. The context keeps the
        // keys of the events it was given, which may be strings, and the
        // streak is read by list position: the list is renumbered here, as
        // the sort renumbers it when it runs.
        $allEvents = array_values($participantEvents);
        $allEvents[] = $newEvent;

        if ($this->roleExtractor instanceof PositionRole && $this->roleExtractor->readsTwoRoles()) {
            foreach ($allEvents as $event) {
                PairwiseEvents::require($event, 'A consecutive role constraint of two roles');
            }
        }

        // Sort by round number, stably. The events nearly always come in
        // round order already, the candidate last, and a stable sort leaves
        // such a list as it is: it is sorted only when it is not. Sorting
        // on every question was a fifth of a Swiss stage under a role
        // streak limit.
        $inRoundOrder = true;
        $previousRound = PHP_INT_MIN;
        foreach ($allEvents as $event) {
            $round = $event->getRound()?->getNumber() ?? 0;
            if ($round < $previousRound) {
                $inRoundOrder = false;
                break;
            }
            $previousRound = $round;
        }
        if (!$inRoundOrder) {
            usort($allEvents, function (Event $a, Event $b) {
                $roundA = $a->getRound()?->getNumber() ?? 0;
                $roundB = $b->getRound()?->getNumber() ?? 0;

                return $roundA <=> $roundB;
            });
        }

        // The constructor rejects an extractor that is not callable; the
        // property stays `mixed` so that the constructor accepts what it
        // always has.
        $roleExtractor = $this->roleExtractor;
        assert(is_callable($roleExtractor));

        // Extract roles for this participant
        $roles = array_map(fn(Event $event) => $roleExtractor($event, $participant), $allEvents);

        return !$this->hasConsecutiveRoles($roles, $this->maxConsecutive);
    }

    /**
     * Check if there are more than maxConsecutive same roles in a row.
     *
     * @param array<mixed> $roles
     */
    private function hasConsecutiveRoles(array $roles, int $maxConsecutive): bool
    {
        if ($roles === []) {
            // Not reached: the list always holds the role of the event
            // being checked
            return false;
        }

        $consecutiveCount = 1;
        $previousRole = $roles[0];

        for ($i = 1; $i < count($roles); ++$i) {
            if ($roles[$i] === $previousRole) {
                ++$consecutiveCount;
                if ($consecutiveCount > $maxConsecutive) {
                    return true;
                }
            } else {
                $consecutiveCount = 1;
                $previousRole = $roles[$i];
            }
        }

        return false;
    }

    /**
     * A limit on consecutive events as the first-named participant (the
     * role `first`) or as any other (the role `second`), named
     * `First/second consecutive limit (N)`.
     *
     * The participant is found in each event by its ID, so a copy of a
     * participant (one rebuilt with `Participant::fromArray()`, for
     * example) has the roles of the original.
     *
     * @throws InvalidInputException When the limit is below 1
     */
    public static function byPosition(int $maxConsecutive): self
    {
        return new self(
            $maxConsecutive,
            new PositionRole(['first', 'second']),
            "First/second consecutive limit ({$maxConsecutive})"
        );
    }

    /**
     * The limit byPosition() builds, under the name `Home/Away consecutive
     * limit (N)`, with the roles `home` and `away`.
     *
     * @deprecated since 0.6.0, removed in 1.0.0. Home and away are one
     *             sport's words for the two positions of an event. Call
     *             `byPosition()` instead, which limits the same streaks
     *             under the name `First/second consecutive limit (N)`.
     *
     * @throws InvalidInputException When the limit is below 1
     */
    #[\Deprecated(message: 'home and away are one sport\'s words for the two positions; call byPosition() instead, which limits the same streaks', since: '0.6.0')]
    public static function homeAway(int $maxConsecutive): self
    {
        return new self(
            $maxConsecutive,
            new PositionRole(['home', 'away']),
            "Home/Away consecutive limit ({$maxConsecutive})"
        );
    }

    /**
     * A limit on consecutive events in the same position of the event's
     * participant list (0 for the first-named), named `Position consecutive
     * limit (N)`. For events of two participants it is the same rule as
     * {@see self::byPosition()}; with more, each position is a role of its
     * own.
     *
     * The participant is found by its ID, as in byPosition().
     *
     * @throws InvalidInputException When the limit is below 1
     */
    public static function position(int $maxConsecutive): self
    {
        return new self(
            $maxConsecutive,
            new PositionRole(null),
            "Position consecutive limit ({$maxConsecutive})"
        );
    }
}
