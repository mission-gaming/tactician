<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\RoleAssignment;

use MissionGaming\Tactician\Constraints\ConstraintInterface;
use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\Scheduling\SchedulingContext;
use MissionGaming\Tactician\Stage\PairwiseEvents;
use Override;

/**
 * The rule `BalancedRoleAssignment` holds a leg of a round robin to, put as
 * a question about one event: may this event join the events of its leg
 * without making a balanced leg impossible?
 *
 * In a leg of a round robin a participant plays one event against every
 * other participant: one fewer than the field has participants. A leg is
 * balanced when each participant's two role counts are at most 1 apart,
 * which is the same as saying that it has neither role more often than half
 * its events, rounded up. So an event is refused exactly when it would give
 * one of its two participants a role once more than that. A leg in which no
 * event was refused is balanced when it is complete, and a balanced leg has
 * no event this rule refuses, in whatever order its events are put.
 *
 * The verdict reads the events of the candidate's own two participants in
 * the candidate's leg and nothing else, and the class keeps no state.
 *
 * @internal Not public API: `BalancedRoleAssignment::rule()` returns it for
 *           the round-robin scheduler's search of roles.
 */
final readonly class LegBalanceRule implements ConstraintInterface
{
    /** What refuses an event of more than two participants, in the message of the refusal. */
    private const string COMPONENT = 'The balanced role assignment\'s rule';

    /**
     * False when the candidate would name one of its participants first,
     * or second, more often in its leg than half the events of a leg
     * rounded up. Two roles are a reading of an event between two: a
     * candidate of more participants is refused, and so is such an event
     * among the events of the candidate's participants in the context that
     * the verdict reads, not left uncounted (through 1.x events are
     * pairwise). The second participant's events are not read when the
     * first one's count already refuses the candidate.
     *
     * @throws InvalidConfigurationException When the candidate, or an event of one of its
     *                                       participants in the context that the verdict reads,
     *                                       has more than two participants (reason
     *                                       `NonPairwiseEvent`)
     */
    #[Override]
    public function isSatisfied(Event $event, SchedulingContext $context): bool
    {
        $participants = $event->getParticipants();
        if (count($participants) !== 2) {
            throw PairwiseEvents::refusal($event, self::COMPONENT);
        }

        // Each participant plays n - 1 events in a leg, and half of that
        // rounded up is half of n rounded down
        $most = intdiv(count($context->getParticipants()), 2);
        $roundsPerLeg = $context->getPlan()->getRoundsPerLeg() ?? 0;
        $round = $event->getRound()?->getNumber();
        $leg = $roundsPerLeg > 0 && $round !== null ? intdiv($round - 1, $roundsPerLeg) : null;

        return $this->timesInRole($participants[0], 0, $leg, $roundsPerLeg, $context) < $most
            && $this->timesInRole($participants[1], 1, $leg, $roundsPerLeg, $context) < $most;
    }

    /**
     * Always 'Balanced roles in a leg'.
     */
    #[Override]
    public function getName(): string
    {
        return 'Balanced roles in a leg';
    }

    /**
     * How many of the context's events of the leg name the participant in
     * this position (0 for first-named). Every event counts when the leg is
     * not known.
     *
     * @throws InvalidConfigurationException When an event of the participant in the context has
     *                                       more than two participants
     */
    private function timesInRole(Participant $participant, int $position, ?int $leg, int $roundsPerLeg, SchedulingContext $context): int
    {
        $times = 0;
        foreach ($context->getEventsForParticipant($participant) as $existing) {
            $pair = $existing->getParticipants();
            if (count($pair) !== 2) {
                throw PairwiseEvents::refusal($existing, self::COMPONENT);
            }

            if ($pair[$position]->getId() !== $participant->getId()) {
                continue;
            }

            if ($leg !== null) {
                $round = $existing->getRound()?->getNumber();
                if ($round === null || intdiv($round - 1, $roundsPerLeg) !== $leg) {
                    continue;
                }
            }

            ++$times;
        }

        return $times;
    }
}
