<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Repack;

use DateTimeImmutable;
use MissionGaming\Tactician\Exceptions\UnavailableValueException;
use MissionGaming\Tactician\Serialization\PlainData;
use MissionGaming\Tactician\Timeline\ZonedTime;

/**
 * One movable event's assigned position: (session, slot) on the grid,
 * decorated with the position's UTC start time.
 *
 * An assignment made on a shape-only grid has a position and no start
 * time: hasStartsAt() is false, getStartsAt() throws an
 * UnavailableValueException, and toArray() carries a null `starts_at`. The
 * grid has no instants, so the library states none.
 *
 * @api
 */
final readonly class SlotAssignment
{
    /**
     * The version of the form toArray() writes. Version 2 writes the start
     * time under `starts_at`; version 1, which the releases before 0.6.0
     * wrote, has it under `kickoff`.
     */
    private const int FORMAT_VERSION = 2;

    private ?DateTimeImmutable $startsAt;

    /**
     * @param string $eventId The movable event's caller-supplied id
     * @param int $session 0-based session index on the grid
     * @param int $slot 0-based slot index within the session
     * @param DateTimeImmutable|null $kickoff The position's start time; null when the
     *                                        grid is shape-only. The repacker gives it in
     *                                        UTC. Any timezone is accepted and the instant
     *                                        is what counts. The parameter keeps the name
     *                                        it had before 0.6.0, so that a call with
     *                                        named arguments still works
     */
    public function __construct(
        private string $eventId,
        private int $session,
        private int $slot,
        ?DateTimeImmutable $kickoff
    ) {
        $this->startsAt = $kickoff;
    }

    /**
     * The caller-supplied id of the movable event.
     */
    public function getEventId(): string
    {
        return $this->eventId;
    }

    /**
     * The 0-based index of the session the event was assigned to.
     */
    public function getSession(): int
    {
        return $this->session;
    }

    /**
     * The 0-based index of the slot the event was assigned to, within its
     * session.
     */
    public function getSlot(): int
    {
        return $this->slot;
    }

    /**
     * Whether the assignment carries a start time. False when the grid it
     * was made on is shape-only.
     */
    public function hasStartsAt(): bool
    {
        return $this->startsAt instanceof DateTimeImmutable;
    }

    /**
     * The position's start time, as the object the assignment was built
     * with: in UTC from the repacker, and in whatever timezone it was given
     * for an assignment built by hand. toArray() writes either in UTC.
     *
     * @throws UnavailableValueException When the assignment was made on a
     *                                   shape-only grid and so has no start
     *                                   time. It is unchecked: ask
     *                                   hasStartsAt() first where an
     *                                   assignment may come from such a grid
     */
    public function getStartsAt(): DateTimeImmutable
    {
        if (!$this->startsAt instanceof DateTimeImmutable) {
            throw new UnavailableValueException(sprintf(
                'The assignment of event "%s" has no start time: its grid is shape-only. Check hasStartsAt() before asking for one.',
                $this->eventId
            ));
        }

        return $this->startsAt;
    }

    /**
     * Whether the assignment carries a start time. False when the grid it
     * was made on is shape-only.
     *
     * @deprecated since 0.6.0, removed in 1.0.0. The name is one sport's
     *             word for the start of an event. Call `hasStartsAt()`
     *             instead, which answers the same.
     */
    #[\Deprecated(message: 'the name is one sport\'s word for a start time; call hasStartsAt() instead, which answers the same', since: '0.6.0')]
    public function hasKickoff(): bool
    {
        return $this->hasStartsAt();
    }

    /**
     * The position's start time, as getStartsAt() returns it.
     *
     * @deprecated since 0.6.0, removed in 1.0.0. The name is one sport's
     *             word for the start of an event. Call `getStartsAt()`
     *             instead, which returns the same instant and throws in the
     *             same case.
     *
     * @throws UnavailableValueException When the assignment was made on a
     *                                   shape-only grid and so has no start
     *                                   time
     */
    #[\Deprecated(message: 'the name is one sport\'s word for a start time; call getStartsAt() instead, which returns the same instant', since: '0.6.0')]
    public function getKickoff(): DateTimeImmutable
    {
        return $this->getStartsAt();
    }

    /**
     * Serialize to plain data; the start time under `starts_at`, as an
     * ISO 8601 UTC string to the second (`2026-08-12T19:15:00Z`), with the
     * fraction of a second after the seconds when the start time has one
     * (`2026-08-12T19:15:00.250000Z`, from a grid whose session starts on a
     * fraction), or null when there is none. A start time given in another
     * timezone is converted, so the string states the same instant: 20:15
     * in London in August is written `...T19:15:00Z`.
     * The first key is `format_version`, the version of this form (2;
     * version 1, which the releases before 0.6.0 wrote, has the start time
     * under `kickoff`); a repack outcome writes its records without it.
     *
     * @return array{format_version: int, event_id: string, session: int, slot: int, starts_at: string|null}
     */
    public function toArray(): array
    {
        return [
            PlainData::VERSION_KEY => self::FORMAT_VERSION,
            'event_id' => $this->eventId,
            'session' => $this->session,
            'slot' => $this->slot,
            'starts_at' => $this->startsAt instanceof DateTimeImmutable ? ZonedTime::writeUtc($this->startsAt) : null,
        ];
    }
}
