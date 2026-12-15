<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Timeline;

use DateTimeImmutable;
use DateTimeZone;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationReason;
use MissionGaming\Tactician\Serialization\PlainData;
use Override;

/**
 * Forbids start times inside blackout windows.
 *
 * Windows are half-open instants [from, to): a start time exactly at a
 * window's end is allowed, one exactly at its start is not. Translating
 * policy into windows — international breaks, venue closures, holidays,
 * recurring patterns — is the application's job; the rule just judges
 * the assigned instants.
 *
 * @experimental
 */
final readonly class BlackoutRule implements TimelineRule
{
    /** @var array<array{from: DateTimeImmutable, to: DateTimeImmutable, label: string}> */
    private array $windows;

    /**
     * The bounds may be in any timezone; they are compared as instants.
     * The windows are taken in the order of the array and its keys are not
     * read: a window without a label is labelled `blackout N`, N being its
     * position in that order, counted from 1 (the second window is
     * `blackout 2` whether its key is 1, 7 or a string). The one place a key
     * appears is the context of the exception below, as `window`. Windows
     * may overlap; a start time inside two of them is reported once for each.
     *
     * @param array<array{from: DateTimeImmutable, to: DateTimeImmutable, label?: string}> $windows
     *
     * @throws InvalidConfigurationException When there is no window, or a window does not end
     *                                       after it starts
     */
    public function __construct(array $windows)
    {
        if ($windows === []) {
            throw new InvalidConfigurationException(
                'A blackout rule needs at least one window',
                [],
                reason: InvalidConfigurationReason::EmptyList
            );
        }

        $normalized = [];
        foreach ($windows as $index => $window) {
            if ($window['from'] >= $window['to']) {
                throw new InvalidConfigurationException(
                    'Blackout windows must end after they start',
                    [
                        'window' => $index,
                        'from' => $window['from']->format(DATE_ATOM),
                        'to' => $window['to']->format(DATE_ATOM),
                    ],
                    reason: InvalidConfigurationReason::NonAdvancingTime
                );
            }

            $normalized[] = [
                'from' => $window['from']->setTimezone(new DateTimeZone('UTC')),
                'to' => $window['to']->setTimezone(new DateTimeZone('UTC')),
                'label' => $window['label'] ?? 'blackout ' . (count($normalized) + 1),
            ];
        }

        $this->windows = $normalized;
    }

    /**
     * Build from plain configuration data:
     * ['windows' => [['from' => '2026-11-09 00:00', 'to' => '2026-11-17 00:00',
     *                 'timezone' => 'Europe/London', 'label' => 'international break']]].
     *
     * Each window declares its timezone explicitly; a timezone or offset
     * written in `from` or `to` is rejected unless it names the declared
     * timezone as it was declared (with `UTC` declared, `Z` and `+00:00` are
     * rejected). `from` and `to` each state their date in full:
     * a relative string (`tomorrow`, `+1 week`), an empty one, a time of
     * day without a date or a date that does not exist is rejected. A date
     * without a time of day (`2026-11-09`) is midnight at the start of that
     * day. "Timeline Assignment" in the usage guide describes the rule.
     * `label` is optional. A key that is none of these is refused, in the
     * rule and in a window, so that a misspelt `label` is not silently
     * read as none.
     *
     * @param array<string, mixed> $config
     * @throws InvalidConfigurationException When the format version is not one this release reads
     *                                       (reason `UnsupportedFormatVersion`), a key is unknown
     *                                       (`UnknownOptionKey`), the
     *                                       windows are malformed, a window's timezone is an
     *                                       abbreviation (`TimezoneAbbreviation`), or a bound
     *                                       does not state an instant by itself
     */
    public static function fromArray(array $config): self
    {
        PlainData::checkOptions($config, ['windows'], 'a blackout rule');

        $windowsData = $config['windows'] ?? null;
        if (!is_array($windowsData) || $windowsData === []) {
            throw new InvalidConfigurationException(
                'Blackout configuration requires a non-empty windows list',
                ['windows' => $windowsData],
                reason: is_array($windowsData) ? InvalidConfigurationReason::EmptyList : InvalidConfigurationReason::WrongValueType
            );
        }

        $windows = [];
        foreach ($windowsData as $windowData) {
            if (!is_array($windowData)) {
                throw new InvalidConfigurationException(
                    'Each blackout window must be an array',
                    ['window' => $windowData],
                    reason: InvalidConfigurationReason::WrongValueType
                );
            }

            PlainData::checkOptions($windowData, ['from', 'to', 'timezone', 'label'], 'a blackout window');

            $timezone = $windowData['timezone'] ?? null;
            $window = [
                'from' => ZonedTime::parse($windowData['from'] ?? null, $timezone, 'from'),
                'to' => ZonedTime::parse($windowData['to'] ?? null, $timezone, 'to'),
            ];

            $label = $windowData['label'] ?? null;
            if ($label !== null) {
                if (!is_string($label)) {
                    throw new InvalidConfigurationException(
                        'Blackout window labels must be strings',
                        ['label' => $label],
                        reason: InvalidConfigurationReason::WrongValueType
                    );
                }
                $window['label'] = $label;
            }

            $windows[] = $window;
        }

        return new self($windows);
    }

    /**
     * Serialize back to plain configuration data that fromArray() reads,
     * windows in their given order. Every bound is written in UTC
     * (`2026-11-09 00:00:00`) with `timezone` set to `UTC`: the instants
     * are kept, the timezone they were declared in is not. A fraction of a
     * second is written after the seconds when the bound has one
     * (`2026-11-09 00:00:00.250000`). Every window has a label, the default
     * one where none was given. The first key is `format_version`, the
     * version of this form (1); a window is a part of the rule and carries
     * none.
     *
     * @return array{format_version: int, windows: array<int, array{from: string, to: string, timezone: string, label: string}>}
     */
    public function toArray(): array
    {
        return [
            PlainData::VERSION_KEY => PlainData::VERSION,
            'windows' => array_map(fn(array $window) => [
                'from' => ZonedTime::write($window['from']),
                'to' => ZonedTime::write($window['to']),
                'timezone' => 'UTC',
                'label' => $window['label'],
            ], $this->windows),
        ];
    }

    /**
     * `Blackout Windows (N)`, N being the number of windows.
     */
    #[Override]
    public function getName(): string
    {
        return 'Blackout Windows (' . count($this->windows) . ')';
    }

    /**
     * One description for each start time inside a window, in the order of the
     * scheduled events and, for one event, of the windows. A start time at a
     * window's start is inside it; one at its end is not. Times in the
     * descriptions are UTC.
     */
    #[Override]
    public function validate(ScheduledSchedule $scheduled): array
    {
        $violations = [];
        foreach ($scheduled->getScheduledEvents() as $scheduledEvent) {
            $startsAt = $scheduledEvent->getStartsAt();

            foreach ($this->windows as $window) {
                if ($startsAt >= $window['from'] && $startsAt < $window['to']) {
                    // Events carry at least two participants but may carry
                    // more (nothing forecloses N-participant events)
                    $labels = array_map(
                        fn($participant) => $participant->getLabel(),
                        $scheduledEvent->getEvent()->getParticipants()
                    );
                    $violations[] = sprintf(
                        '%s kicks off at %s, inside %s (%s to %s).',
                        implode(' vs ', $labels),
                        $startsAt->format('Y-m-d H:i \U\T\C'),
                        $window['label'],
                        $window['from']->format('Y-m-d H:i'),
                        $window['to']->format('Y-m-d H:i \U\T\C')
                    );
                }
            }
        }

        return $violations;
    }
}
