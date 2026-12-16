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
 * Limits how far a participant's totals as first-named and as second-named
 * may drift apart.
 *
 * The first participant in an event has the first role, the second the
 * second.
 * The imbalance is evaluated on the running totals as the schedule is
 * generated, over every leg generated so far, so like all constraints it is
 * subject to the greedy generator: tight limits may reject orderings that a
 * completed schedule would balance out.
 *
 * Which limits RoundRobinScheduler satisfies with the roles as the role
 * assignment gives them depends on the role assignment, the legs and the
 * leg strategy, with a randomizer as without (measured for 2 to 30
 * participants and up to six legs):
 *
 * - The balanced roles, which `BalancedRoleAssignment` and the default
 *   (balanced where possible) start from: the running imbalance of
 *   a single leg never exceeds 1 in a field of even size and 2 in a field
 *   of odd size (the bye shifts one participant's parity), and that of any
 *   number of mirrored legs never exceeds 2: every even-numbered leg
 *   undoes the leg before it. Repeated legs keep 2 in a field of odd size;
 *   in a field of even size every leg adds the 1 of the first, so the
 *   limit has to be as large as the number of legs.
 * - The round-parity role assignment, the default up to 0.2.x: 3 in a
 *   field of even size and 4 in a field of odd size for a single leg and
 *   for any number of mirrored legs; repeated legs add the drift of the
 *   first with every leg (up to 6 and 8 after two legs).
 *
 * Below those figures the roles as given break the limit. The scheduler
 * then looks for others where a role is free to change: among the roles of
 * the first leg that the role assignment keeps, where it states a rule (the
 * balanced one does, so a balanced first leg that keeps the limit is found
 * where one exists in the layout, within the bounds of the search); among
 * the roles the shuffled leg strategy draws for later legs; and among all
 * roles of the first leg with `RoundRobinOptions(backtracking: true)`.
 * Where none is found the schedule fails; under the default, which is
 * balanced where possible, it fails only when the round-parity roles break
 * the limit as well, and otherwise has those roles and says so
 * (`RoleAssignment\RoleFallback`). This constraint counts over all
 * legs, so no roles keep a limit below the number of repeated legs in a
 * field of even size.
 *
 * @experimental
 */
final readonly class RoleBalanceConstraint implements ConstraintInterface
{
    /** What refuses an event of more than two participants, in the message of the refusal. */
    private const string COMPONENT = 'A role balance constraint';

    /**
     * @param int $maxImbalance The largest difference allowed between a participant's number of
     *                          events as first-named and as second-named
     * @param string $name The name the constraint is reported under
     *
     * @throws InvalidInputException When the allowed imbalance is below 1
     */
    public function __construct(
        private int $maxImbalance,
        private string $name = 'Role Balance Constraint'
    ) {
        if ($maxImbalance < 1) {
            throw new InvalidInputException('Max imbalance must be at least 1');
        }
    }

    /**
     * False when, with the candidate counted, either of its participants
     * has role totals further apart than the limit.
     *
     * The totals are taken over all the context's events of the
     * participant, in every leg, with participants matched by ID. Only
     * events of exactly two participants have these roles: a candidate of
     * more is refused, and so is such an event among the events of the
     * candidate's participants in the context that the verdict reads, not
     * left uncounted (through 1.x events are pairwise). The second
     * participant's events are not read when the first one's totals
     * already refuse the candidate.
     *
     * @throws InvalidConfigurationException When the candidate, or an event of one of its
     *                                       participants in the context that the verdict reads,
     *                                       has more than two participants (reason
     *                                       `NonPairwiseEvent`)
     */
    #[\Override]
    public function isSatisfied(Event $event, SchedulingContext $context): bool
    {
        $participants = $event->getParticipants();
        if (count($participants) !== 2) {
            throw PairwiseEvents::refusal($event, self::COMPONENT);
        }

        return $this->imbalanceAfterEvent($participants[0], true, $context) <= $this->maxImbalance
            && $this->imbalanceAfterEvent($participants[1], false, $context) <= $this->maxImbalance;
    }

    /**
     * The name given to the constructor, or the one byPosition() (or the
     * deprecated homeAway()) built.
     */
    #[\Override]
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * The same constraint under the name `First/second balance limit (N)`,
     * which states the limit in failure reports.
     *
     * @throws InvalidInputException When the allowed imbalance is below 1
     */
    public static function byPosition(int $maxImbalance): self
    {
        return new self($maxImbalance, "First/second balance limit ({$maxImbalance})");
    }

    /**
     * The same constraint under the name `Home/Away balance limit (N)`.
     *
     * @deprecated since 0.6.0, removed in 1.0.0. Home and away are one
     *             sport's words for the two positions of an event. Call
     *             `byPosition()` instead, which builds the same limit under
     *             the name `First/second balance limit (N)`.
     *
     * @throws InvalidInputException When the allowed imbalance is below 1
     */
    #[\Deprecated(message: 'home and away are one sport\'s words for the two positions; call byPosition() instead, which builds the same limit', since: '0.6.0')]
    public static function homeAway(int $maxImbalance): self
    {
        return new self($maxImbalance, "Home/Away balance limit ({$maxImbalance})");
    }

    /**
     * Calculate the participant's imbalance between the two roles,
     * including the new event.
     *
     * @throws InvalidConfigurationException When an event of the participant in the context has
     *                                       more than two participants
     */
    private function imbalanceAfterEvent(Participant $participant, bool $asFirst, SchedulingContext $context): int
    {
        $first = $asFirst ? 1 : 0;
        $second = $asFirst ? 0 : 1;

        foreach ($context->getEventsForParticipant($participant) as $existingEvent) {
            $existingParticipants = $existingEvent->getParticipants();
            if (count($existingParticipants) !== 2) {
                throw PairwiseEvents::refusal($existingEvent, self::COMPONENT);
            }

            if ($existingParticipants[0]->getId() === $participant->getId()) {
                ++$first;
            } else {
                ++$second;
            }
        }

        return abs($first - $second);
    }
}
