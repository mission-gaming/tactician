<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Constraints;

use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;

/**
 * The role extractor of the factories of ConsecutiveRoleConstraint: the
 * participant's position in the event's participant list, found by its ID,
 * either as that index (position()) or as one of two labels, the first for
 * the first-named participant and the second for any other: `first` and
 * `second` (byPosition()), or `home` and `away` (the deprecated
 * homeAway(), which keeps the labels it always had). False for an event
 * that does not hold the participant.
 *
 * It is a class of its own, and not a closure, so that a constraint built
 * by a factory can be told apart from one given a callable of the caller's
 * (ConsecutiveRoleConstraint::extractsRolesByPosition()): this one keeps no
 * state and reads nothing but its two arguments.
 *
 * @internal Not public API.
 */
final readonly class PositionRole
{
    /**
     * @param array{string, string}|null $labels The role of the first-named participant and
     *                                           that of any other, or null for the index itself
     */
    public function __construct(private ?array $labels) {}

    public function __invoke(Event $event, Participant $participant): int|string|false
    {
        $position = false;
        foreach (array_values($event->getParticipants()) as $index => $eventParticipant) {
            if ($eventParticipant->getId() === $participant->getId()) {
                $position = $index;

                break;
            }
        }

        if ($this->labels === null) {
            return $position;
        }

        return $position === 0 ? $this->labels[0] : $this->labels[1];
    }
}
