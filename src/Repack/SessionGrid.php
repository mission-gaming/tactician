<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Repack;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationReason;
use MissionGaming\Tactician\Exceptions\UnavailableValueException;
use MissionGaming\Tactician\Serialization\PlainData;
use MissionGaming\Tactician\Timeline\IntervalArithmetic;
use MissionGaming\Tactician\Timeline\TimelineDefinition;
use MissionGaming\Tactician\Timeline\ZonedTime;

/**
 * The declarative slot model a repack assigns events onto.
 *
 * Where TimelineDefinition expresses a regular cadence (start + N
 * intervals), a session grid is an explicit ordered list of session start
 * instants — real repack grids are irregular, and the last session
 * routinely runs deeper than the rest, so the slot count is overridable
 * per session. Each (session, slot) pair is one assignable position; a
 * slot hosts up to capacityPerSlot concurrent events.
 *
 * Time convention matches the timeline family: session starts are
 * declared in an explicit timezone, the slot interval is added in that
 * zone, and emitted start times are UTC. Every session start is an instant
 * the caller states, so a 20:15 session is at 20:15 whatever daylight
 * saving does between sessions. Within a session, a slot interval written
 * in hours, minutes or seconds (`PT25M`, `PT1H`) is elapsed time: the
 * slots of a session that runs across a daylight-saving change stay that
 * far apart, and their local times move by the hour the clocks moved. A
 * slot interval written in days or longer (`P1D`) keeps the local time of
 * day instead, except that a slot in the hour the clocks skip is moved an
 * hour later; the slots after it are not, because every slot is computed
 * from its session's start and none from the slot before it. A slot at a
 * local time that occurs twice, where the clocks go back, is at the first
 * of the two. All of this
 * is said of an interval built from an ISO 8601 duration
 * (`new DateInterval('PT1H')`, or `slot_interval` in plain data): PHP adds
 * an interval made by `DateInterval::createFromDateString()` or by `diff()`
 * as local time, whatever its parts, and the first of those two is added
 * one slot at a time, having no multiple.
 *
 * Sessions do not overlap: the slots of a session are at rising instants
 * and the last of them is before the start of the next session, so the
 * positions of a grid are at distinct instants in grid order. A grid whose
 * sessions run into one another, or whose slot interval puts two slots of
 * a session at one instant (one that PHP adds as local time can, where the
 * clocks skip an hour), is rejected when it is built.
 *
 * A grid comes in two forms. An instant-based grid (the constructor given
 * session starts, or fromArray() given `sessions`) knows when every
 * position is. A shape-only grid ({@see self::shapeOnly()}, or fromArray()
 * given `session_count`) knows only which positions exist: how many
 * sessions, how many slots each, and the capacity. It is for a caller that
 * keeps its own times (local wall-clock times, say) and needs the repack
 * for positions alone. Everything about positions works the same on both
 * forms. The accessors that return a time (getSessionStart(),
 * getSlotInterval(), getSlotTime(), and positionOf() given an instant)
 * throw an UnavailableValueException on a shape-only grid: a shape-only
 * grid never invents an instant. hasInstants() says which form a grid is,
 * and code that may be given either asks it first.
 *
 * The capacity of a slot is a positive integer or null. Null is unbounded:
 * a slot hosts any number of concurrent events, and the only limit left is
 * that no participant is in two of them. The default is 1. Null is the way
 * to say "no limit": a very large integer is not, because the planner adds
 * the capacity up over the slots, and one above
 * {@see self::MAX_CAPACITY_PER_SLOT} is refused.
 *
 * A grid has at most {@see self::MAX_POSITIONS} positions, so that building
 * one costs time and memory in proportion to a count with a stated limit:
 * the number of sessions, a slot count and the sum of the slot counts are
 * each refused above it (reason `ValueOutOfRange`), before anything of that
 * size is allocated or visited.
 *
 * The grid owns the mechanism only: which positions exist. Which events
 * are movable, and policy about times, stay application-side. Events that
 * fall outside the grid entirely cannot collide with it and are the
 * caller's to filter — collision is exact (session, slot) identity, by
 * design; there is no fuzzy time-overlap detection.
 *
 * @api
 */
final readonly class SessionGrid
{
    /**
     * What plain data carries as `capacity_per_slot` for an unbounded
     * capacity. It is a string, and not null, because fromArray() has always
     * read a null there as "not given" and applied the default of 1.
     */
    public const string UNBOUNDED = 'unbounded';

    /**
     * The most positions a grid can have: the slot counts of its sessions
     * added up, overrides applied. 200,000 are a slot every five minutes,
     * day and night, for a leap year (105,408 positions) with room to
     * spare: nearly two years. An instant-based grid keeps the instant of
     * every position and checks each against the one before it, which takes
     * about 0.4 KB a position: some 80 MB and a quarter to half a second at
     * the limit. A repack holds more for each position than the grid does,
     * some 1.2 KB with instants and 0.8 KB without, so a repack of a grid of
     * 100,000 positions or more needs a memory limit above PHP's default of
     * 128 MB. Every session has a slot, so this is also the most sessions a
     * grid can have and the most slots one session can have.
     */
    public const int MAX_POSITIONS = 200_000;

    /**
     * The largest capacity per slot that is a number: a million million.
     * The repacker adds the capacity up over the positions of the grid, and
     * this many times {@see self::MAX_POSITIONS} is an integer PHP holds
     * with room to spare, where the largest integer times two is not. The
     * limit is far above any number of events and above the numbers written
     * to mean "no limit" (2,147,483,647, say), which keep working; the way
     * to say it is a capacity of null ({@see self::UNBOUNDED} in plain
     * data).
     */
    public const int MAX_CAPACITY_PER_SLOT = 1_000_000_000_000;

    /**
     * The keys fromArray() reads, of an instant-based grid and of a
     * shape-only one together.
     */
    private const array KEYS = [
        'sessions',
        'timezone',
        'slot_interval',
        'session_count',
        'slots_per_session',
        'slots_per_session_overrides',
        'capacity_per_slot',
    ];

    /** @var array<int, DateTimeImmutable> Re-indexed 0..N-1; empty on a shape-only grid */
    private array $sessionStarts;

    /** Null on a shape-only grid */
    private ?DateInterval $slotInterval;

    /** @var array<int, int> Slot count per session index, overrides applied */
    private array $slotCounts;

    /**
     * @var array<int, int> The ordinal of slot 0 of each session, by session index, and
     *                      after the last session the position count: the running totals
     *                      of the slot counts, kept so that ordinalOf(), positionOf() and
     *                      getPositionCount() add nothing up when called. Strictly rising,
     *                      because every session has a slot. Derived from the slot counts
     *                      alone, so two grids with the same counts have the same totals
     */
    private array $sessionOffsets;

    /**
     * @var array<int, array<int, DateTimeImmutable>> The instant of every position, by session and
     *                                                slot, in the declared timezone; empty on a
     *                                                shape-only grid
     */
    private array $slotTimes;

    /**
     * Build an instant-based grid from its session starts.
     *
     * Call this with session starts and a slot interval, and nothing else
     * in their place. The types of the first two parameters are wider than
     * that only because a readonly class has one constructor:
     * {@see self::shapeOnly()} reaches the shape-only form through it, by
     * passing a session count and a null interval. Do not pass those
     * directly; call shapeOnly(). A count with an interval, or session
     * starts without one, is rejected.
     *
     * @param array<DateTimeImmutable>|int $sessionStarts Session start instants, strictly
     *                                                    ascending and all in the same
     *                                                    declared timezone; the first is
     *                                                    session 0, whatever the array's
     *                                                    keys. Or, for a shape-only grid,
     *                                                    the number of sessions
     * @param DateInterval|null $slotInterval Time between consecutive slots within a
     *                                        session; null for a shape-only grid, and
     *                                        only for one
     * @param int $slotsPerSession Default slot count for every session, from 1 to
     *                             MAX_POSITIONS
     * @param array<int, int> $slotsPerSessionOverrides 0-based session index => slot count,
     *                                                  for sessions deeper or shallower
     *                                                  than the default
     * @param int|null $capacityPerSlot How many events may share one slot, from 1 to
     *                                  MAX_CAPACITY_PER_SLOT; null for unbounded
     *
     * @throws InvalidConfigurationException When there are more sessions than MAX_POSITIONS, a
     *                                       slot count or the sum of the slot counts is above
     *                                       MAX_POSITIONS, or the capacity is above
     *                                       MAX_CAPACITY_PER_SLOT (all `ValueOutOfRange`);
     *                                       when there is no session, a start is not a
     *                                       DateTimeImmutable, is in another timezone than
     *                                       the first or is not after the one before it,
     *                                       the slot interval is missing or does not move
     *                                       time forward, a session count is given with a
     *                                       slot interval, a slot count is not an integer
     *                                       of 1 or more, the capacity is below 1, an
     *                                       override names a session the grid does not have,
     *                                       a slot of a session is not after the slot before
     *                                       it, the last slot of a session is at or after
     *                                       the start of the next session, or a slot is too
     *                                       far from its session's start to be computed
     */
    public function __construct(
        array|int $sessionStarts,
        ?DateInterval $slotInterval,
        private int $slotsPerSession = 1,
        array $slotsPerSessionOverrides = [],
        private ?int $capacityPerSlot = 1
    ) {
        if (is_int($sessionStarts)) {
            if ($sessionStarts < 1) {
                throw new InvalidConfigurationException(
                    'A session grid needs at least 1 session',
                    ['session_count' => $sessionStarts],
                    reason: InvalidConfigurationReason::ValueOutOfRange
                );
            }

            if ($slotInterval instanceof DateInterval) {
                throw new InvalidConfigurationException(
                    'A shape-only grid has no slot interval',
                    [
                        'session_count' => $sessionStarts,
                        'slot_interval' => TimelineDefinition::formatInterval($slotInterval),
                    ],
                    reason: InvalidConfigurationReason::IncompatibleOptions
                );
            }

            $sessionCount = $sessionStarts;
            $sessionStarts = [];
        } else {
            if ($sessionStarts === []) {
                throw new InvalidConfigurationException(
                    'A session grid needs at least 1 session',
                    ['session_starts' => []],
                    reason: InvalidConfigurationReason::EmptyList
                );
            }

            if (!$slotInterval instanceof DateInterval) {
                throw new InvalidConfigurationException(
                    'A grid with session starts needs a slot interval',
                    ['slot_interval' => null],
                    reason: InvalidConfigurationReason::IncompatibleOptions
                );
            }

            $sessionCount = count($sessionStarts);
        }

        // Before anything is allocated or visited for each session
        self::refuseTooManySessions($sessionCount);

        $starts = [];
        $previous = null;
        $timezone = null;
        foreach (array_values($sessionStarts) as $index => $start) {
            if (!$start instanceof DateTimeImmutable) {
                throw new InvalidConfigurationException(
                    'Every session start must be a DateTimeImmutable',
                    ['index' => $index, 'given' => get_debug_type($start)],
                    reason: InvalidConfigurationReason::WrongValueType
                );
            }

            $timezone ??= $start->getTimezone()->getName();
            if ($start->getTimezone()->getName() !== $timezone) {
                throw new InvalidConfigurationException(
                    'Every session start must share one declared timezone',
                    [
                        'index' => $index,
                        'timezone' => $start->getTimezone()->getName(),
                        'expected' => $timezone,
                    ],
                    reason: InvalidConfigurationReason::TimezoneMismatch
                );
            }

            if ($previous !== null && $start <= $previous) {
                throw new InvalidConfigurationException(
                    'Session starts must be strictly ascending',
                    ['index' => $index, 'start' => $start->format('Y-m-d H:i:s')],
                    reason: InvalidConfigurationReason::NonAdvancingTime
                );
            }

            $starts[$index] = $start;
            $previous = $start;
        }

        if ($slotsPerSession < 1) {
            throw new InvalidConfigurationException(
                'A session needs at least 1 slot',
                ['slots_per_session' => $slotsPerSession],
                reason: InvalidConfigurationReason::ValueOutOfRange
            );
        }

        if ($slotsPerSession > self::MAX_POSITIONS) {
            throw new InvalidConfigurationException(
                'A session grid has at most ' . self::MAX_POSITIONS . ' positions, and so a session at most that many slots',
                ['slots_per_session' => $slotsPerSession, 'limit' => self::MAX_POSITIONS],
                reason: InvalidConfigurationReason::ValueOutOfRange
            );
        }

        if ($slotInterval instanceof DateInterval && IntervalArithmetic::advance($starts[0], $slotInterval, 1) <= $starts[0]) {
            throw new InvalidConfigurationException(
                'The slot interval must move time forward',
                ['slot_interval' => TimelineDefinition::formatInterval($slotInterval)],
                reason: InvalidConfigurationReason::NonAdvancingTime
            );
        }

        if ($capacityPerSlot !== null && $capacityPerSlot < 1) {
            throw new InvalidConfigurationException(
                'A slot needs capacity for at least 1 event',
                ['capacity_per_slot' => $capacityPerSlot],
                reason: InvalidConfigurationReason::ValueOutOfRange
            );
        }

        if ($capacityPerSlot !== null && $capacityPerSlot > self::MAX_CAPACITY_PER_SLOT) {
            throw new InvalidConfigurationException(
                'A slot has a capacity of at most ' . self::MAX_CAPACITY_PER_SLOT . ' events, or an unbounded one (null)',
                ['capacity_per_slot' => $capacityPerSlot, 'limit' => self::MAX_CAPACITY_PER_SLOT],
                reason: InvalidConfigurationReason::ValueOutOfRange
            );
        }

        $slotCounts = array_fill(0, $sessionCount, $slotsPerSession);
        foreach ($slotsPerSessionOverrides as $session => $slots) {
            if (!is_int($session) || !isset($slotCounts[$session])) {
                throw new InvalidConfigurationException(
                    'Slot count overrides must target existing session indexes',
                    ['session' => $session, 'sessions' => $sessionCount],
                    reason: InvalidConfigurationReason::PositionOutOfRange
                );
            }

            if (!is_int($slots)) {
                throw new InvalidConfigurationException(
                    'A slot count override must be an integer',
                    ['session' => $session, 'slots' => $slots],
                    reason: InvalidConfigurationReason::WrongValueType
                );
            }

            if ($slots < 1) {
                throw new InvalidConfigurationException(
                    'An overridden session still needs at least 1 slot',
                    ['session' => $session, 'slots' => $slots],
                    reason: InvalidConfigurationReason::ValueOutOfRange
                );
            }

            if ($slots > self::MAX_POSITIONS) {
                throw new InvalidConfigurationException(
                    'A session grid has at most ' . self::MAX_POSITIONS . ' positions, and so a session at most that many slots',
                    ['session' => $session, 'slots' => $slots, 'limit' => self::MAX_POSITIONS],
                    reason: InvalidConfigurationReason::ValueOutOfRange
                );
            }

            $slotCounts[$session] = $slots;
        }

        // Each count is at most the limit and there are at most the limit
        // of them, so the sum is an integer. Checked before a slot time is
        // computed: an instant-based grid keeps one for every position
        $positions = array_sum($slotCounts);
        if ($positions > self::MAX_POSITIONS) {
            throw new InvalidConfigurationException(
                'A session grid has at most ' . self::MAX_POSITIONS . ' positions',
                ['positions' => $positions, 'sessions' => $sessionCount, 'limit' => self::MAX_POSITIONS],
                reason: InvalidConfigurationReason::ValueOutOfRange
            );
        }

        // Two positions at one instant, or out of grid order, are what the
        // repacker cannot see: it would hold a participant in both and
        // report no double booking. So every slot is after the one before it, and a
        // session's last slot is before the next session starts
        $slotTimes = [];
        if ($slotInterval instanceof DateInterval) {
            foreach ($starts as $session => $start) {
                $lastSlot = $start;
                $slotTimes[$session] = [$start];
                foreach (IntervalArithmetic::series($start, $slotInterval, $slotCounts[$session]) as $slot => $time) {
                    if ($slot === 0) {
                        continue;
                    }

                    if ($time <= $lastSlot) {
                        throw new InvalidConfigurationException(
                            "The slots of session {$session} must be at rising times: slot {$slot} is at "
                                . $time->format('Y-m-d H:i:s') . ' and the slot before it at ' . $lastSlot->format('Y-m-d H:i:s'),
                            [
                                'session' => $session,
                                'slot' => $slot,
                                'slot_interval' => TimelineDefinition::formatInterval($slotInterval),
                                'slot_time' => $time->format('Y-m-d H:i:s'),
                                'previous_slot_time' => $lastSlot->format('Y-m-d H:i:s'),
                            ],
                            reason: InvalidConfigurationReason::OverlappingTime
                        );
                    }
                    $slotTimes[$session][$slot] = $time;
                    $lastSlot = $time;
                }

                $next = $starts[$session + 1] ?? null;
                if ($next !== null && $slotCounts[$session] > 1 && $lastSlot >= $next) {
                    throw new InvalidConfigurationException(
                        "Session {$session} must end before session " . ($session + 1) . ' starts: its last slot is at '
                            . $lastSlot->format('Y-m-d H:i:s') . ' and the next session starts at ' . $next->format('Y-m-d H:i:s'),
                        [
                            'session' => $session,
                            'slots' => $slotCounts[$session],
                            'slot_interval' => TimelineDefinition::formatInterval($slotInterval),
                            'last_slot' => $lastSlot->format('Y-m-d H:i:s'),
                            'next_session_start' => $next->format('Y-m-d H:i:s'),
                        ],
                        reason: InvalidConfigurationReason::OverlappingTime
                    );
                }
            }
        }

        $this->sessionStarts = $starts;
        $this->slotInterval = $slotInterval;
        $this->slotCounts = $slotCounts;
        $this->slotTimes = $slotTimes;

        $offsets = [];
        $total = 0;
        foreach ($slotCounts as $slots) {
            $offsets[] = $total;
            $total += $slots;
        }
        $offsets[] = $total;
        $this->sessionOffsets = $offsets;
    }

    /**
     * Build a shape-only grid: the positions and nothing about when they
     * are.
     *
     * For a caller that has no UTC instants to give, because it keeps its
     * times in another form, and needs positions back. The repacker treats
     * the grid exactly as it treats an instant-based grid of the same
     * shape, so the same request gets the same (session, slot) for every
     * event; the assignments carry no start time
     * ({@see SlotAssignment::hasStartsAt()}).
     *
     * @param int $sessions How many sessions the grid has, from 1 to MAX_POSITIONS
     * @param int $slotsPerSession Default slot count for every session, from 1 to
     *                             MAX_POSITIONS
     * @param array<int, int> $slotsPerSessionOverrides Session index => slot count
     * @param int|null $capacityPerSlot How many events may share one slot, from 1 to
     *                                  MAX_CAPACITY_PER_SLOT; null for unbounded
     *
     * @throws InvalidConfigurationException When the shape is invalid: a count below 1, an
     *                                       override for a session the grid does not have, or
     *                                       a count, the sum of the slot counts or the
     *                                       capacity above its limit (`ValueOutOfRange`)
     */
    public static function shapeOnly(
        int $sessions,
        int $slotsPerSession = 1,
        array $slotsPerSessionOverrides = [],
        ?int $capacityPerSlot = 1
    ): self {
        return new self($sessions, null, $slotsPerSession, $slotsPerSessionOverrides, $capacityPerSlot);
    }

    /**
     * Build from plain configuration data:
     * ['sessions' => ['2026-08-12 20:15', '2026-08-19 20:15'],
     *  'timezone' => 'Europe/London', 'slot_interval' => 'PT25M',
     *  'slots_per_session' => 4, 'slots_per_session_overrides' => [1 => 6],
     *  'capacity_per_slot' => 7].
     *
     * The timezone is required and authoritative for every session start,
     * same convention as the timeline family. Each session start states its
     * date in full, as the start of a timeline does:
     * a relative string (`tomorrow`, `+1 week`), an empty one, a time of
     * day without a date or a date that does not exist is rejected, and a
     * date without a time of day is midnight. A timezone or offset written
     * in a session start is rejected unless it names the declared timezone
     * as it was declared (with `UTC` declared, `Z` and `+00:00` are
     * rejected). "Timeline Assignment" in the usage guide describes the rule.
     *
     * A shape-only grid is the same data with `session_count` in place of
     * `sessions`, `timezone` and `slot_interval`:
     * ['session_count' => 2, 'slots_per_session' => 4]. It is read that way
     * only when there is no `sessions` key at all; with `sessions` present
     * the grid is instant-based and `session_count` is not read. A
     * shape-only grid that also gives `timezone` or `slot_interval` is
     * rejected.
     *
     * `capacity_per_slot` is a positive integer, at most
     * {@see self::MAX_CAPACITY_PER_SLOT}, or the string
     * {@see self::UNBOUNDED}; left out, or null, it is 1.
     *
     * The counts are integers with a stated limit, and one above it is
     * refused with the reason `ValueOutOfRange` before the grid is built:
     * `session_count` (or the number of `sessions`), `slots_per_session`,
     * each slot count of `slots_per_session_overrides` and the positions
     * they add up to are each at most {@see self::MAX_POSITIONS}.
     *
     * A key that is none of those named above is refused, so that a
     * misspelt `slots_per_session` is not silently read as 1.
     *
     * @param array<string, mixed> $config
     *
     * @throws InvalidConfigurationException When the format version is not one this release reads
     *                                       (reason `UnsupportedFormatVersion`), a key is unknown
     *                                       (`UnknownOptionKey`), a
     *                                       value is missing or malformed, the timezone is an
     *                                       abbreviation (`TimezoneAbbreviation`), or a session
     *                                       start does not state an instant by itself
     */
    public static function fromArray(array $config): self
    {
        PlainData::checkOptions($config, self::KEYS, 'a session grid');

        if (!array_key_exists('sessions', $config) && array_key_exists('session_count', $config)) {
            $sessionCount = $config['session_count'];
            if (!is_int($sessionCount)) {
                throw new InvalidConfigurationException(
                    'session_count must be an integer',
                    ['session_count' => $sessionCount],
                    reason: InvalidConfigurationReason::WrongValueType
                );
            }

            foreach (['timezone', 'slot_interval'] as $key) {
                if (array_key_exists($key, $config)) {
                    throw new InvalidConfigurationException(
                        'A shape-only grid declares no timezone and no slot interval',
                        ['key' => $key, 'session_count' => $sessionCount],
                        reason: InvalidConfigurationReason::IncompatibleOptions
                    );
                }
            }

            [$slotsPerSession, $overrides, $capacityPerSlot] = self::shapeFromArray($config);

            return new self($sessionCount, null, $slotsPerSession, $overrides, $capacityPerSlot);
        }

        $sessions = $config['sessions'] ?? null;
        if (!is_array($sessions) || $sessions === []) {
            throw new InvalidConfigurationException(
                'sessions must be a non-empty list of datetime strings',
                ['sessions' => $sessions],
                reason: is_array($sessions) ? InvalidConfigurationReason::EmptyList : InvalidConfigurationReason::WrongValueType
            );
        }

        // Before a start is read: each is parsed and kept, and the list is
        // as long as the caller made it
        self::refuseTooManySessions(count($sessions));

        $starts = [];
        foreach (array_values($sessions) as $index => $session) {
            $starts[] = ZonedTime::parse($session, $config['timezone'] ?? null, "sessions[{$index}]");
        }

        [$slotsPerSession, $overrides, $capacityPerSlot] = self::shapeFromArray($config);

        return new self(
            $starts,
            TimelineDefinition::parseInterval($config['slot_interval'] ?? null, 'slot_interval'),
            $slotsPerSession,
            $overrides,
            $capacityPerSlot
        );
    }

    /**
     * @throws InvalidConfigurationException When there are more sessions than MAX_POSITIONS
     */
    private static function refuseTooManySessions(int $sessionCount): void
    {
        if ($sessionCount > self::MAX_POSITIONS) {
            throw new InvalidConfigurationException(
                'A session grid has at most ' . self::MAX_POSITIONS . ' positions, and so at most that many sessions',
                ['session_count' => $sessionCount, 'limit' => self::MAX_POSITIONS],
                reason: InvalidConfigurationReason::ValueOutOfRange
            );
        }
    }

    /**
     * The values both forms of plain data share.
     *
     * @param array<string, mixed> $config
     *
     * @return array{int, array<int, int>, int|null} Slots per session, overrides, capacity per slot
     *
     * @throws InvalidConfigurationException When a value is malformed
     */
    private static function shapeFromArray(array $config): array
    {
        $slotsPerSession = $config['slots_per_session'] ?? 1;
        if (!is_int($slotsPerSession)) {
            throw new InvalidConfigurationException(
                'slots_per_session must be an integer',
                ['slots_per_session' => $slotsPerSession],
                reason: InvalidConfigurationReason::WrongValueType
            );
        }

        $overrides = $config['slots_per_session_overrides'] ?? [];
        if (!is_array($overrides)) {
            throw new InvalidConfigurationException(
                'slots_per_session_overrides must map session indexes to slot counts',
                ['slots_per_session_overrides' => $overrides],
                reason: InvalidConfigurationReason::WrongValueType
            );
        }

        $capacityPerSlot = $config['capacity_per_slot'] ?? 1;
        if ($capacityPerSlot === self::UNBOUNDED) {
            $capacityPerSlot = null;
        } elseif (!is_int($capacityPerSlot)) {
            throw new InvalidConfigurationException(
                'capacity_per_slot must be an integer',
                ['capacity_per_slot' => $capacityPerSlot],
                reason: InvalidConfigurationReason::WrongValueType
            );
        }

        /** @var array<int, int> $overrides Key and value types are validated by the constructor */
        return [$slotsPerSession, $overrides, $capacityPerSlot];
    }

    /**
     * Serialize back to the plain-data form fromArray() accepts.
     *
     * An instant-based grid with a finite capacity serializes exactly as
     * it always has: its session starts as local times in the declared
     * timezone, with the timezone's name beside them (a fraction of a
     * second is written after the seconds where a start has one, and not
     * otherwise). A
     * shape-only grid has `session_count` and none of `sessions`,
     * `timezone` and `slot_interval`. An unbounded capacity is the string
     * {@see self::UNBOUNDED}. `slots_per_session_overrides` lists the
     * sessions whose slot count is not the default, and is left out when
     * there is none. The first key of both forms is `format_version`, the
     * version of the form (1).
     *
     * The slot interval is written by TimelineDefinition::writeInterval(),
     * which refuses one that would not read back as the same interval (any
     * interval made by `DateInterval::createFromDateString()`, from
     * `25 minutes` for example: build it as `new DateInterval('PT25M')`).
     * The grid itself works with such an interval; it has no plain-data
     * form.
     *
     * @return array{format_version: int, sessions: array<string>, timezone: string, slot_interval: string, slots_per_session: int, slots_per_session_overrides?: array<int, int>, capacity_per_slot: int|string}|array{format_version: int, session_count: int, slots_per_session: int, slots_per_session_overrides?: array<int, int>, capacity_per_slot: int|string}
     *
     * The timezone is written as the session starts hold it: a region
     * identifier or an offset. Starts held in a timezone abbreviation
     * (`new DateTimeZone('BST')`) are refused, because fromArray() refuses
     * an abbreviation (ZonedTime::writeTimezone()).
     *
     * @throws InvalidConfigurationException When the slot interval has no ISO 8601 duration that
     *                                       reads back as the same interval, or the session
     *                                       starts are in a timezone abbreviation (both
     *                                       `NotSerializable`)
     */
    public function toArray(): array
    {
        $overrides = [];
        foreach ($this->slotCounts as $session => $slots) {
            if ($slots !== $this->slotsPerSession) {
                $overrides[$session] = $slots;
            }
        }

        if ($this->slotInterval instanceof DateInterval) {
            $data = [
                PlainData::VERSION_KEY => PlainData::VERSION,
                'sessions' => array_map(
                    ZonedTime::write(...),
                    $this->sessionStarts
                ),
                'timezone' => ZonedTime::writeTimezone($this->sessionStarts[0], 'timezone'),
                'slot_interval' => TimelineDefinition::writeInterval($this->slotInterval, 'slot_interval'),
                'slots_per_session' => $this->slotsPerSession,
                'capacity_per_slot' => $this->capacityPerSlot ?? self::UNBOUNDED,
            ];
        } else {
            $data = [
                PlainData::VERSION_KEY => PlainData::VERSION,
                'session_count' => count($this->slotCounts),
                'slots_per_session' => $this->slotsPerSession,
                'capacity_per_slot' => $this->capacityPerSlot ?? self::UNBOUNDED,
            ];
        }

        if ($overrides !== []) {
            $data['slots_per_session_overrides'] = $overrides;
        }

        return $data;
    }

    /**
     * How many sessions the grid has; at least 1. Sessions are numbered
     * from 0 to this minus 1.
     */
    public function getSessionCount(): int
    {
        return count($this->slotCounts);
    }

    /**
     * Whether the grid knows when its positions are. False for a
     * shape-only grid, on which every accessor that returns a time throws.
     */
    public function hasInstants(): bool
    {
        return $this->slotInterval instanceof DateInterval;
    }

    /**
     * The start of a session, which is the time of its slot 0, in the
     * timezone it was declared in (not normalized to UTC; getSlotTime()
     * is).
     *
     * @param int $session 0-based session index
     *
     * @throws InvalidConfigurationException When the session is out of range
     * @throws UnavailableValueException When the grid is shape-only (unchecked: ask
     *                                   hasInstants() first)
     */
    public function getSessionStart(int $session): DateTimeImmutable
    {
        $this->requireInstants('a session start');

        if (!isset($this->sessionStarts[$session])) {
            throw new InvalidConfigurationException(
                'Session index is out of range for this grid',
                ['session' => $session, 'sessions' => $this->getSessionCount()],
                reason: InvalidConfigurationReason::PositionOutOfRange
            );
        }

        return $this->sessionStarts[$session];
    }

    /**
     * How many slots one session has, overrides applied.
     *
     * @param int $session 0-based session index
     *
     * @throws InvalidConfigurationException When the session is out of range
     */
    public function getSlotCount(int $session): int
    {
        if (!isset($this->slotCounts[$session])) {
            throw new InvalidConfigurationException(
                'Session index is out of range for this grid',
                ['session' => $session, 'sessions' => $this->getSessionCount()],
                reason: InvalidConfigurationReason::PositionOutOfRange
            );
        }

        return $this->slotCounts[$session];
    }

    /**
     * The time between consecutive slots within a session, as given; the
     * same for every session.
     *
     * @throws UnavailableValueException When the grid is shape-only (unchecked: ask
     *                                   hasInstants() first)
     */
    public function getSlotInterval(): DateInterval
    {
        return $this->requireInstants('a slot interval');
    }

    /**
     * How many events may share one slot, as a number.
     *
     * A grid of unbounded capacity has no such number, and this throws
     * rather than return a stand-in that arithmetic would then use. Code
     * that may be given either kind of grid reads
     * {@see self::getCapacityLimit()}, or asks hasUnboundedCapacity()
     * first.
     *
     * @throws UnavailableValueException When the capacity is unbounded (unchecked)
     */
    public function getCapacityPerSlot(): int
    {
        if ($this->capacityPerSlot === null) {
            throw new UnavailableValueException(
                'The capacity of this grid is unbounded, so it has no capacity per slot as a number. '
                . 'Check hasUnboundedCapacity() first, or read getCapacityLimit(), which returns null for it.'
            );
        }

        return $this->capacityPerSlot;
    }

    /**
     * How many events may share one slot, or null when the capacity is
     * unbounded.
     */
    public function getCapacityLimit(): ?int
    {
        return $this->capacityPerSlot;
    }

    /**
     * Whether a slot hosts any number of concurrent events.
     */
    public function hasUnboundedCapacity(): bool
    {
        return $this->capacityPerSlot === null;
    }

    /**
     * Total assignable (session, slot) positions across the grid: the sum
     * of the sessions' slot counts. The capacity per slot is not part of
     * it; a position holds up to that many events.
     */
    public function getPositionCount(): int
    {
        return $this->sessionOffsets[count($this->slotCounts)];
    }

    /**
     * Whether a (session, slot) pair addresses a position on this grid.
     * Both indexes are 0-based; an index out of range is false, never an
     * exception.
     */
    public function hasPosition(int $session, int $slot): bool
    {
        return isset($this->slotCounts[$session]) && $slot >= 0 && $slot < $this->slotCounts[$session];
    }

    /**
     * The ordinal of a position: its 0-based index when the positions are
     * counted in grid order, session by session and slot by slot within a
     * session. Session 0 slot 0 is 0; the last position is
     * getPositionCount() - 1.
     *
     * It takes the same time whatever the size of the grid: the grid keeps
     * the ordinal of each session's first slot from when it was built.
     *
     * @param int $session 0-based session index
     * @param int $slot 0-based slot index within the session
     *
     * @throws InvalidConfigurationException When the position is not on the grid
     */
    public function ordinalOf(int $session, int $slot): int
    {
        if (!$this->hasPosition($session, $slot)) {
            throw self::positionNotOnGrid($session, $slot, $this->slotCounts);
        }

        return $this->sessionOffsets[$session] + $slot;
    }

    /**
     * The position at an ordinal or at an instant: the reverse of
     * ordinalOf() and of getSlotTime().
     *
     * Given an integer, it is the position with that ordinal. Given an
     * instant, it is the position whose slot time is that instant; the
     * comparison is of the instants, so the timezone the argument is
     * written in does not matter. No two positions share an instant: a
     * grid in which two would is rejected when it is built.
     *
     * Each call is a binary search, so a loop over every position of a grid
     * costs time in proportion to the positions and not to their square:
     * given an ordinal, over the sessions (the ordinal of each session's
     * first slot is kept from when the grid was built); given an instant,
     * over the session starts and then over the slots of the one session
     * the instant can be in, since the positions are at rising instants in
     * grid order.
     *
     * @param DateTimeImmutable|int $at A position's ordinal, or a slot's instant
     *
     * @return array{session: int, slot: int}|null Null when no position has that
     *                                             ordinal or that instant
     *
     * @throws UnavailableValueException When given an instant and the grid is
     *                                   shape-only (unchecked: ask hasInstants()
     *                                   first)
     */
    public function positionOf(DateTimeImmutable|int $at): ?array
    {
        if (is_int($at)) {
            if ($at < 0 || $at >= $this->getPositionCount()) {
                return null;
            }

            // The offsets after the last session hold the position count,
            // which is above the ordinal, so the session found is a real one
            $session = self::lastAtOrBefore($this->sessionOffsets, $at);

            return ['session' => $session, 'slot' => $at - $this->sessionOffsets[$session]];
        }

        $this->requireInstants('the position of an instant');

        // Every slot of a session is before the start of the next, so the
        // only session the instant can be in is the last one to start at or
        // before it; within it the slots are at rising instants
        $session = self::lastAtOrBefore($this->sessionStarts, $at);
        if ($session < 0) {
            return null;
        }

        $slot = self::lastAtOrBefore($this->slotTimes[$session], $at);
        if (($this->slotTimes[$session][$slot] <=> $at) !== 0) {
            return null;
        }

        return ['session' => $session, 'slot' => $slot];
    }

    /**
     * The index of the last value at or before the one given, by binary
     * search, or -1 when every value is after it.
     *
     * @template T of int|DateTimeImmutable
     *
     * @param array<int, T> $ascending Values in strictly rising order, keyed 0 to count - 1;
     *                                 not empty
     * @param T $value
     */
    private static function lastAtOrBefore(array $ascending, int|DateTimeImmutable $value): int
    {
        $low = -1;
        $high = count($ascending) - 1;
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            if ($ascending[$middle] <= $value) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return $low;
    }

    /**
     * The start time of one slot, in UTC.
     *
     * The session's start plus the slot interval once for each slot before
     * this one, added to the start as one step in the grid's declared
     * timezone; the result is normalized to UTC, matching the timeline
     * family's convention. An
     * interval of hours, minutes or seconds is elapsed time, so the slots
     * of a session that runs across a daylight-saving change stay that far
     * apart; one of days or longer keeps the local time of day (see the
     * class description).
     *
     * @param int $session 0-based session index
     * @param int $slot 0-based slot index within the session
     *
     * @throws InvalidConfigurationException When the position is not on the grid
     * @throws UnavailableValueException When the grid is shape-only (unchecked: ask
     *                                   hasInstants() first)
     */
    public function getSlotTime(int $session, int $slot): DateTimeImmutable
    {
        $this->requireInstants('a slot time');

        if (!$this->hasPosition($session, $slot)) {
            throw self::positionNotOnGrid($session, $slot, $this->slotCounts);
        }

        return $this->slotTimes[$session][$slot]->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * The slot interval, which every time the grid can state is built
     * from.
     *
     * @param string $asked What the caller asked for, for the message
     *
     * @throws UnavailableValueException When the grid is shape-only
     */
    private function requireInstants(string $asked): DateInterval
    {
        if (!$this->slotInterval instanceof DateInterval) {
            throw new UnavailableValueException(
                "A shape-only grid has no instants, so it cannot give {$asked}. Check hasInstants() before asking for a time."
            );
        }

        return $this->slotInterval;
    }

    /**
     * @param array<int, int> $slotCounts Slot count per session index
     */
    private static function positionNotOnGrid(int $session, int $slot, array $slotCounts): InvalidConfigurationException
    {
        return new InvalidConfigurationException(
            'The position is not on this grid',
            [
                'session' => $session,
                'slot' => $slot,
                'sessions' => count($slotCounts),
                'slots_in_session' => $slotCounts[$session] ?? null,
            ],
            reason: InvalidConfigurationReason::PositionOutOfRange
        );
    }
}
