<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Stage;

/**
 * The kinds of finding a plan's integrity check reports
 * (StagePlan::validateIntegrity()), as values code can branch on.
 *
 * A kind says what is wrong with the schedule, not which plan found it:
 * `NonPairwiseEvent` comes from every plan of the library alike. The
 * violation's context (PlanViolation::getContext()) carries the values
 * involved, under the keys each case names.
 *
 * The backing strings are stable identifiers for logs and caller-side
 * dispatch. New cases may be added in any release, so a `match` over the
 * kind needs a `default` arm.
 *
 * @experimental
 */
enum PlanViolationKind: string
{
    /**
     * An event has more than two participants. Every plan of the library
     * is of a pairwise format, and through 1.x events are pairwise (events
     * of more participants are a goal for 2.0). Context: `event`,
     * `participants` (their IDs, in the event's order).
     */
    case NonPairwiseEvent = 'non_pairwise_event';

    /**
     * An event has no round number, or one outside the rounds of the stage.
     * Context: `event`, `round` (null for none).
     */
    case InvalidRoundNumber = 'invalid_round_number';

    /** An event names one participant twice. Context: `event`, `participant`. */
    case ParticipantListedTwice = 'participant_listed_twice';

    /** An event names a participant who is not an entrant of the stage. Context: `event`. */
    case ParticipantNotInStage = 'participant_not_in_stage';

    /** A participant is in two events of one round. Context: `participant`, `round`. */
    case ParticipantTwiceInRound = 'participant_twice_in_round';

    /**
     * A pairing appears again in a format whose pairings may not repeat.
     * Context: `participants` (the two IDs in key order), `count` (how many
     * times it has appeared so far, where the plan counts them).
     */
    case RepeatedPairing = 'repeated_pairing';

    /**
     * A pairing appears another number of times than the format requires.
     * Context: `participants` (the two IDs in key order), `actual`,
     * `expected`.
     */
    case PairingCountMismatch = 'pairing_count_mismatch';

    /**
     * A round has another number of participants in events than the format
     * requires. Context: `round`, `actual`, `expected`.
     */
    case IncompleteRound = 'incomplete_round';

    /**
     * A participant has another number of opponents from a pot than the pot
     * draw requires. Context: `participant`, `pot`, `actual`, `expected`.
     */
    case OpponentsFromPotMismatch = 'opponents_from_pot_mismatch';

    /**
     * A participant is not in each role equally often against a pot, where
     * the pot draw requires it. Context: `participant`, `pot`.
     */
    case UnequalRolesAgainstPot = 'unequal_roles_against_pot';

    /**
     * A participant's two role counts differ by more than one. Context:
     * `participant`, `difference`.
     */
    case RoleCountImbalance = 'role_count_imbalance';
}
