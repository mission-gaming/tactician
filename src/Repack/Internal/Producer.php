<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Repack\Internal;

/**
 * The steps of a repack that make a schedule of the events, each of which
 * hands what it makes to the CandidateChooser as a Candidate: what a
 * candidate says about how it was made, and what Producers switches off.
 *
 * Every producer but Planned only offers a schedule against the one in
 * hand, so a repack with any of them switched off still returns a
 * schedule; Planned is the schedule every other one is offered against
 * and is always made.
 *
 * @internal
 */
enum Producer
{
    /** The planned schedule: sessions by the weights, then slots. Always made */
    case Planned;

    /** The rounds as they were laid out on the grid, positions full of pins included */
    case RoundLayout;

    /** The search for a placement of as many events with fewer gap slots */
    case GapSearch;

    /** The events planned once more in the order of their participants (the third schedule) */
    case ParticipantOrder;

    /** The rounds laid out once more on the positions with room only (the fourth schedule) */
    case FreePositionLayout;

    /** The events planned once more in a fixed scrambled order (the fifth schedule) */
    case ScrambledOrder;

    /** The events laid out again with their slots spread over fewer or more sessions */
    case Reshaped;

    /** The events placed around the ones held at their current positions (LeastChurn) */
    case HeldInPlace;

    /** Single events moved where that serves an objective (ObjectivePolish) */
    case Polish;

    /**
     * The repack with no objective, made on an effort of its own, where an
     * objective ranks ahead of gap slots: returned where it ranks better
     * than what the objectives made.
     */
    case WithoutObjective;
}
