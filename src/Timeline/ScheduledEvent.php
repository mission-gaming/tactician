<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Timeline;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\Exceptions\InvalidInputException;
use MissionGaming\Tactician\Serialization\PlainData;

/**
 * An event decorated with its assigned start time.
 *
 * Decoration, not mutation: the wrapped event is untouched, so pairing
 * logic and schedule serialization stay unaware of times and
 * re-assignment is cheap. Start times are always UTC — display-timezone
 * policy stays application-side.
 *
 * @experimental
 */
final readonly class ScheduledEvent
{
    /**
     * The version of the form toArray() writes. Version 2 writes the start
     * time under `starts_at`; version 1, which the releases before 0.6.0 wrote, has it
     * under `kickoff`.
     */
    private const int FORMAT_VERSION = 2;

    private DateTimeImmutable $startsAt;

    /**
     * @param Event $event The wrapped, unmodified event
     * @param DateTimeImmutable $kickoff The assigned start time; normalized to
     *                                   UTC on construction, so the class
     *                                   invariant holds whatever zone the
     *                                   caller supplied. The parameter keeps
     *                                   the name it had before 0.6.0, so
     *                                   that a call with named arguments
     *                                   still works
     * @param string|null $resource The named resource hosting the event
     *                              (a venue, a table, a server...); null when
     *                              the timeline declares no resources
     */
    public function __construct(
        private Event $event,
        DateTimeImmutable $kickoff,
        private ?string $resource = null
    ) {
        $this->startsAt = $kickoff->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * The wrapped event, as it was given.
     */
    public function getEvent(): Event
    {
        return $this->event;
    }

    /**
     * The assigned start time, in UTC.
     */
    public function getStartsAt(): DateTimeImmutable
    {
        return $this->startsAt;
    }

    /**
     * The assigned start time, in UTC.
     *
     * @deprecated since 0.6.0, removed in 1.0.0. The name is one sport's
     *             word for the start of an event. Call `getStartsAt()`
     *             instead, which returns the same instant.
     */
    #[\Deprecated(message: 'the name is one sport\'s word for a start time; call getStartsAt() instead, which returns the same instant', since: '0.6.0')]
    public function getKickoff(): DateTimeImmutable
    {
        return $this->startsAt;
    }

    /**
     * The named resource hosting the event, or null when the timeline
     * declares no resources.
     */
    public function getResource(): ?string
    {
        return $this->resource;
    }

    /**
     * Convert to a serializable array; the start time under `starts_at`, as
     * an ISO 8601 UTC string to the second (`2026-08-01T18:00:00Z`), with
     * the fraction of a second after the seconds when the start time has
     * one (`2026-08-01T18:00:00.250000Z`), so that fromArray() reads back
     * the instant the event holds; the event in its own array form
     * (participants by ID). The first key is `format_version`, the version
     * of this form (2; version 1, which the releases before 0.6.0 wrote, has the start
     * time under `kickoff`); the event is written without one.
     *
     * @return array{format_version: int, event: array{participants: array<string>, round: array{number: int, metadata: array<string, mixed>}|null, metadata: array<string, mixed>}, starts_at: string, resource: string|null}
     */
    public function toArray(): array
    {
        $event = $this->event->toArray();
        unset($event[PlainData::VERSION_KEY]);

        return [
            PlainData::VERSION_KEY => self::FORMAT_VERSION,
            'event' => $event,
            'starts_at' => ZonedTime::writeUtc($this->startsAt),
            'resource' => $this->resource,
        ];
    }

    /**
     * Recreate a scheduled event from its array representation
     * (toArray()). The participants are not in that form, only their IDs,
     * so the caller supplies them.
     *
     * Both versions of the form are read: version 2 (`event`, `starts_at`
     * and `resource`) and version 1 (`event`, `kickoff` and `resource`),
     * which is what an array without `format_version` is.
     *
     * @param array<string, mixed> $data
     * @param array<string, Participant> $participantsById Registry resolving participant IDs
     *
     * @throws InvalidInputException When the format version is not one this release reads,
     *                               a key is unknown (`event`, `starts_at` and `resource` are
     *                               the keys of version 2, `event`, `kickoff` and `resource`
     *                               those of version 1), fields are malformed or a participant
     *                               ID is unknown, or the start time does not state an instant
     *                               by itself (the form `toArray()` writes does; `now`,
     *                               `tomorrow`, an empty string, a time of day without a date
     *                               or a date that does not exist does not). A start time
     *                               without a zone is read as UTC, and one without a time of
     *                               day as midnight
     */
    public static function fromArray(array $data, array $participantsById): self
    {
        // The keys depend on the version; a version this release does not
        // read is refused by the check before any key is looked at
        $stated = $data[PlainData::VERSION_KEY] ?? 1;
        $startKey = is_int($stated) && $stated >= 2 ? 'starts_at' : 'kickoff';

        PlainData::checkFields($data, ['event', $startKey, 'resource'], 'scheduled event data', self::FORMAT_VERSION);

        $eventData = $data['event'] ?? null;
        if (!is_array($eventData)) {
            throw new InvalidInputException('Scheduled event data requires an event array');
        }
        /** @var array<string, mixed> $eventData */
        $event = Event::fromArray($eventData, $participantsById);

        $startValue = $data[$startKey] ?? null;
        if (!is_string($startValue)) {
            throw new InvalidInputException("Scheduled event data requires a {$startKey} string");
        }

        // A start time is an instant. A string that is relative to the
        // current time, or leaves a part of the date out, is never handed to
        // PHP, which would answer from the clock. A string PHP cannot parse
        // is handed over, for PHP's error.
        $statesInstant = DateTimeString::statesAnInstant($startValue);
        $startsAt = null;
        $previous = null;
        if ($statesInstant || DateTimeString::isMalformed($startValue)) {
            try {
                $startsAt = new DateTimeImmutable($startValue, new DateTimeZone('UTC'));
            } catch (Exception $exception) {
                $previous = $exception;
            }
        }

        if (!$statesInstant || $startsAt === null) {
            throw new InvalidInputException("Scheduled event {$startKey} is not parseable", 0, $previous);
        }

        $resource = $data['resource'] ?? null;
        if ($resource !== null && (!is_string($resource) || $resource === '')) {
            throw new InvalidInputException('Scheduled event resource must be a non-empty string or null');
        }

        return new self($event, $startsAt, $resource);
    }
}
