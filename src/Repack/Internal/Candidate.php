<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Repack\Internal;

/**
 * A schedule of the movable events of a repack, as one producer made it,
 * for the CandidateChooser to rank against another.
 *
 * The positions and the events left out are indexes into the events of
 * the problem the producer worked on; the chooser compares two
 * candidates only of one problem, and never reads an id. What happens to
 * a candidate's unplaced events (their reasons, the capacity violations
 * of its plan) stays with the producer: the chooser needs only how many
 * there are, and whether there are none.
 *
 * @internal
 */
final readonly class Candidate
{
    /**
     * @param array<int, array{int, int}> $positions Placed event index => [session, slot]
     * @param list<int> $left The events with no position, in the order the producer gives them
     * @param Producer $madeBy How the schedule was made
     */
    public function __construct(
        public array $positions,
        public array $left,
        public Producer $madeBy
    ) {}

    /**
     * Whether every event of the candidate has a position.
     */
    public function placesEveryEvent(): bool
    {
        return $this->left === [];
    }
}
