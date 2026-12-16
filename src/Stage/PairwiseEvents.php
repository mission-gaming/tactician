<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Stage;

use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\DTO\Result;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationReason;

/**
 * The one refusal of an event with more than two participants.
 *
 * Through 1.x the library generates, records, ranks and repacks pairwise
 * events only (docs/adr/0003-multi-participant-events-are-a-2-0-goal.md).
 * `DTO\Event` accepts two or more participants all the same, so that the
 * type does not change again when events of more arrive. A component that
 * is pairwise by nature and throws refuses such an event here, with the
 * reason `NonPairwiseEvent`, so that every refusal carries the same reason
 * and the same context; one that reports instead of throwing (a plan's
 * integrity check) reports it as a `PlanViolationKind::NonPairwiseEvent`.
 *
 * @internal Not public API: the pairwise components share it, and its
 *           methods carry no compatibility guarantee.
 */
final class PairwiseEvents
{
    /**
     * Refuse the event unless it has two participants.
     *
     * @param string $component What refuses, as the subject of a sentence: 'The standings
     *                          calculator', 'A Swiss engine'
     *
     * @throws InvalidConfigurationException When the event has more than two participants
     *                                       (reason `NonPairwiseEvent`)
     */
    public static function require(Event $event, string $component): void
    {
        if (count($event->getParticipants()) !== 2) {
            throw self::refusal($event, $component);
        }
    }

    /**
     * Refuse the first result, in the order given, whose event has more
     * than two participants.
     *
     * @param array<Result> $results
     * @param string $component What refuses, as the subject of a sentence
     *
     * @throws InvalidConfigurationException When a result's event has more than two participants
     *                                       (reason `NonPairwiseEvent`)
     */
    public static function requireOfResults(array $results, string $component): void
    {
        foreach ($results as $result) {
            self::require($result->getEvent(), $component);
        }
    }

    /**
     * Refuse a stage state that holds an event with more than two
     * participants: in a recorded round, or as the event of a result. The
     * first such event refused is the first in round order, then in the
     * order of the results.
     *
     * @param string $component What refuses, as the subject of a sentence
     *
     * @throws InvalidConfigurationException When the state holds an event with more than two
     *                                       participants (reason `NonPairwiseEvent`)
     */
    public static function requireOfState(StageState $state, string $component): void
    {
        foreach ($state->getRoundsPlayed() as $pairing) {
            foreach ($pairing->getEvents() as $event) {
                self::require($event, $component);
            }
        }

        self::requireOfResults($state->getResults(), $component);
    }

    /**
     * The integrity violation that reports the event, for a plan's
     * integrity check: kind `NonPairwiseEvent`, with the event's position
     * in the schedule, counted from 1, under `event` and the IDs of its
     * participants under `participants`.
     *
     * @param int $eventNumber The event's position in the schedule, counted from 1
     * @param string $format The format of the plan, as it is named in a sentence: 'round
     *                       robin', 'Swiss'
     */
    public static function violation(int $eventNumber, Event $event, string $format): PlanViolation
    {
        $participants = self::idsOf($event);

        return new PlanViolation(
            PlanViolationKind::NonPairwiseEvent,
            sprintf(
                'Event %d has %d participants; %s events must have exactly 2 participants.',
                $eventNumber,
                count($participants),
                $format
            ),
            ['event' => $eventNumber, 'participants' => $participants]
        );
    }

    /**
     * The exception that refuses the event: reason `NonPairwiseEvent`, with
     * the IDs of its participants under `participants` and its round
     * number, or null, under `round`.
     *
     * @param string $component What refuses, as the subject of a sentence
     */
    public static function refusal(Event $event, string $component): InvalidConfigurationException
    {
        return self::refusalOf($event->getParticipants(), $event->getRound()?->getNumber(), $component);
    }

    /**
     * The exception that refuses an event of the given participants before
     * there is one: what refusal() gives for the event they would make.
     *
     * @param array<Participant> $participants The participants of the event, in role order
     * @param int|null $round The round the event would be played in; null for none
     * @param string $component What refuses, as the subject of a sentence
     */
    public static function refusalOf(array $participants, ?int $round, string $component): InvalidConfigurationException
    {
        $ids = array_values(array_map(static fn(Participant $participant): string => $participant->getId(), $participants));

        return new InvalidConfigurationException(
            sprintf(
                '%s reads events of two participants, and %s holds %d (%s). Through 1.x events are pairwise;'
                    . ' events of more participants are a goal for 2.0',
                $component,
                $round === null ? 'an event with no round' : "an event of round {$round}",
                count($ids),
                implode(', ', $ids)
            ),
            ['participants' => $ids, 'round' => $round],
            reason: InvalidConfigurationReason::NonPairwiseEvent
        );
    }

    /**
     * @return list<string>
     */
    private static function idsOf(Event $event): array
    {
        return array_map(
            static fn(Participant $participant): string => $participant->getId(),
            $event->getParticipants()
        );
    }
}
