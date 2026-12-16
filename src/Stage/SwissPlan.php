<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Stage;

use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\DTO\Schedule;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationReason;
use Override;

/**
 * Shape declaration for a Swiss stage.
 *
 * Swiss has rounds but no legs: pairings depend on results, so only the
 * round count and per-round event count are knowable up front. Pairwise
 * meeting counts are not — this plan is deliberately not a PairwisePlan.
 *
 * The round count is null for an open-ended Swiss stage driven round by
 * round without a configured length (the results-driven engine allows
 * this); whole-schedule generation always knows its rounds.
 *
 * @experimental
 */
final readonly class SwissPlan implements StagePlan
{
    /** @var array<Participant> */
    private array $participants;

    /**
     * @param array<Participant> $participants The field; IDs are not checked for uniqueness here
     * @param int|null $rounds Configured Swiss rounds, or null when the stage length is not fixed up front
     * @throws InvalidConfigurationException When rounds is below 1 (reason `InvalidRoundCount`) or
     *                                       there are fewer than 2 participants
     *                                       (`TooFewParticipants`)
     */
    public function __construct(
        array $participants,
        private ?int $rounds
    ) {
        if ($rounds !== null && $rounds < 1) {
            throw new InvalidConfigurationException(
                'Rounds must be a positive integer',
                ['rounds' => $rounds, 'minimum_required' => 1],
                reason: InvalidConfigurationReason::InvalidRoundCount
            );
        }

        if (count($participants) < 2) {
            throw new InvalidConfigurationException(
                'Swiss scheduling requires at least 2 participants',
                ['participant_count' => count($participants), 'minimum_required' => 2],
                reason: InvalidConfigurationReason::TooFewParticipants
            );
        }

        $this->participants = array_values($participants);
    }

    /**
     * Always 'swiss'.
     */
    #[Override]
    public function getAlgorithm(): string
    {
        return Algorithm::Swiss->value;
    }

    /**
     * The configured number of rounds; null for an open-ended stage,
     * whose length is not known up front.
     */
    #[Override]
    public function getTotalRounds(): ?int
    {
        return $this->rounds;
    }

    /**
     * Swiss has no legs concept; always null.
     */
    #[Override]
    public function getLegs(): ?int
    {
        return null;
    }

    /**
     * Swiss has no legs concept; always null.
     */
    #[Override]
    public function getRoundsPerLeg(): ?int
    {
        return null;
    }

    /**
     * Events in one round: half the field, rounded down (an odd field
     * gives one participant a bye).
     */
    public function getEventsPerRound(): int
    {
        return intdiv(count($this->participants), 2);
    }

    /**
     * Events per round × rounds, for the plan's whole field in every
     * round; null for an open-ended stage. A stage that loses
     * participants on the way can play fewer events than this.
     */
    #[Override]
    public function getExpectedEventCount(): ?int
    {
        if ($this->rounds === null) {
            return null;
        }

        return $this->getEventsPerRound() * $this->rounds;
    }

    /**
     * The field as a list, in the order given.
     *
     * @return array<Participant>
     */
    public function getParticipants(): array
    {
        return $this->participants;
    }

    /**
     * Checks that every event has exactly 2 different participants of
     * the field and a round number from 1 up (and no higher than the
     * configured rounds, when there are any); that no participant is in
     * two events of one round; and that no pairing repeats. With
     * configured rounds it also checks that every round has all of the
     * field in events, less the one bye of a field of odd size.
     *
     * It does not check that the pairings follow the standings: results
     * are not part of a schedule. For an open-ended stage nothing says
     * how many rounds there should be, so a missing round is not
     * reported.
     *
     * @return list<PlanViolation>
     */
    #[Override]
    public function validateIntegrity(Schedule $schedule): array
    {
        $violations = [];
        $participantIds = array_fill_keys(
            array_map(fn(Participant $participant) => $participant->getId(), $this->participants),
            true
        );
        $roundParticipantIds = [];
        $pairingCounts = [];

        foreach ($schedule->getEvents() as $index => $event) {
            $eventParticipants = $event->getParticipants();
            if (count($eventParticipants) !== 2) {
                $violations[] = PairwiseEvents::violation($index + 1, $event, 'Swiss');
                continue;
            }

            $roundNumber = $event->getRound()?->getNumber();
            if ($roundNumber === null || $roundNumber < 1 || ($this->rounds !== null && $roundNumber > $this->rounds)) {
                $violations[] = new PlanViolation(
                    PlanViolationKind::InvalidRoundNumber,
                    sprintf('Event %d has an invalid round number.', $index + 1),
                    ['event' => $index + 1, 'round' => $roundNumber]
                );
                continue;
            }

            $firstId = $eventParticipants[0]->getId();
            $secondId = $eventParticipants[1]->getId();

            if ($firstId === $secondId) {
                $violations[] = new PlanViolation(
                    PlanViolationKind::ParticipantListedTwice,
                    sprintf('Event %d contains participant %s twice.', $index + 1, $firstId),
                    ['event' => $index + 1, 'participant' => $firstId]
                );
                continue;
            }

            if (!isset($participantIds[$firstId]) || !isset($participantIds[$secondId])) {
                $violations[] = new PlanViolation(
                    PlanViolationKind::ParticipantNotInStage,
                    sprintf('Event %d contains a participant that is not in the tournament.', $index + 1),
                    ['event' => $index + 1]
                );
                continue;
            }

            foreach ([$firstId, $secondId] as $participantId) {
                if (isset($roundParticipantIds[$roundNumber][$participantId])) {
                    $violations[] = new PlanViolation(
                        PlanViolationKind::ParticipantTwiceInRound,
                        sprintf('Participant %s appears more than once in round %d.', $participantId, $roundNumber),
                        ['participant' => $participantId, 'round' => $roundNumber]
                    );
                }

                $roundParticipantIds[$roundNumber][$participantId] = true;
            }

            $pairingKey = $this->pairingKey($firstId, $secondId);
            $pairingCounts[$pairingKey] = ($pairingCounts[$pairingKey] ?? 0) + 1;
            if ($pairingCounts[$pairingKey] > 1) {
                $ordered = PairKey::order([$firstId, $secondId]);
                $violations[] = new PlanViolation(
                    PlanViolationKind::RepeatedPairing,
                    sprintf(
                        'Pairing %s appears %d time(s); Swiss pairings may not repeat.',
                        implode(' vs ', $ordered),
                        $pairingCounts[$pairingKey]
                    ),
                    ['participants' => $ordered, 'count' => $pairingCounts[$pairingKey]]
                );
            }
        }

        if ($this->rounds !== null) {
            $expectedSlots = $this->getEventsPerRound() * 2;
            for ($round = 1; $round <= $this->rounds; ++$round) {
                $actualParticipants = count($roundParticipantIds[$round] ?? []);
                if ($actualParticipants !== $expectedSlots) {
                    $violations[] = new PlanViolation(
                        PlanViolationKind::IncompleteRound,
                        sprintf(
                            'Round %d has %d scheduled participant slot(s), expected %d.',
                            $round,
                            $actualParticipants,
                            $expectedSlots
                        ),
                        ['round' => $round, 'actual' => $actualParticipants, 'expected' => $expectedSlots]
                    );
                }
            }
        }

        return $violations;
    }

    private function pairingKey(string $firstId, string $secondId): string
    {
        return PairKey::of($firstId, $secondId);
    }
}
