<?php

declare(strict_types=1);

use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\DTO\Round;
use MissionGaming\Tactician\DTO\Schedule;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationReason;
use MissionGaming\Tactician\Repack\SessionGrid;
use MissionGaming\Tactician\Tests\Support\CountLimitCorpus;
use MissionGaming\Tactician\Timeline\IntervalArithmetic;
use MissionGaming\Tactician\Timeline\ScheduledEvent;
use MissionGaming\Tactician\Timeline\TimelineAssigner;
use MissionGaming\Tactician\Timeline\TimelineDefinition;
use PHPUnit\Framework\Assert;

/*
 * A count in timeline or session-grid configuration is an integer the
 * caller gives, and building the object must not cost time or memory in
 * proportion to it unless it has a stated limit. Each count has one, and a
 * value above it is refused (`ValueOutOfRange`) before anything of that
 * size is visited or allocated.
 *
 * The tests in this process use values just over a limit, which are cheap
 * even where a limit is not applied. The very large values, which loop
 * without end or exhaust memory where a limit is not applied, run in a
 * process of their own under a time limit and a memory limit.
 */

/**
 * The exception a configuration is refused with, or null when it is
 * accepted.
 *
 * @param Closure(): mixed $build
 */
function countLimitRefusal(Closure $build): ?InvalidConfigurationException
{
    try {
        $build();
    } catch (InvalidConfigurationException $exception) {
        return $exception;
    }

    return null;
}

/**
 * An interval made from a relative date string, which PHP adds one step at
 * a time.
 *
 * @throws DateMalformedIntervalStringException When PHP does not read the string
 * @throws PHPUnit\Framework\AssertionFailedError When PHP reads it as no interval
 * @throws PHPUnit\Framework\Exception
 */
function countLimitRelativeInterval(string $dateString): DateInterval
{
    $interval = DateInterval::createFromDateString($dateString);
    Assert::assertInstanceOf(DateInterval::class, $interval);

    return $interval;
}

/**
 * The verdicts CountLimitCorpus prints in a PHP process of its own, which
 * PHP stops after the given seconds of work or megabytes of memory.
 *
 * @return array{verdicts: array<string, string>, errors: string, exitCode: int}
 *
 * @throws PHPUnit\Framework\AssertionFailedError When the process cannot be started
 * @throws PHPUnit\Framework\Exception
 * @throws JsonException When the process prints a line that is not JSON
 */
function countLimitVerdictsInChildProcess(int $seconds, int $megabytes): array
{
    $root = dirname(__DIR__, 2);
    $code = 'require ' . var_export($root . '/vendor/autoload.php', true) . ';'
        . '\\' . CountLimitCorpus::class . '::printVerdicts();';

    $process = proc_open(
        [
            PHP_BINARY,
            '-d', 'error_reporting=-1',
            '-d', 'display_errors=stderr',
            '-d', "max_execution_time={$seconds}",
            '-d', "memory_limit={$megabytes}M",
            '-r', $code,
        ],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root
    );
    Assert::assertIsResource($process, 'Could not start PHP for the child process');

    $output = (string) stream_get_contents($pipes[1]);
    $errors = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    $verdicts = [];
    foreach (array_filter(explode("\n", $output), static fn(string $line): bool => $line !== '') as $line) {
        $decoded = json_decode($line, true, 4, JSON_THROW_ON_ERROR);
        Assert::assertIsArray($decoded);
        Assert::assertIsString($decoded[0] ?? null);
        Assert::assertIsString($decoded[1] ?? null);
        $verdicts[$decoded[0]] = $decoded[1];
    }

    return ['verdicts' => $verdicts, 'errors' => $errors, 'exitCode' => $exitCode];
}

describe('The limits on the counts of a timeline and of a session grid', function (): void {
    it('are these numbers', function (): void {
        // Changing one changes which configuration loads
        expect(TimelineDefinition::MAX_SLOTS_PER_ROUND)->toBe(10_000)
            ->and(SessionGrid::MAX_POSITIONS)->toBe(200_000)
            ->and(SessionGrid::MAX_CAPACITY_PER_SLOT)->toBe(1_000_000_000_000)
            ->and(IntervalArithmetic::MAX_RELATIVE_STEPS)->toBe(100_000);
    });

    it('refuse a count one over the limit, and say which and what the limit is', function (Closure $build, string $message, array $context): void {
        $refusal = countLimitRefusal($build);

        Assert::assertNotNull($refusal, 'A count over its limit was accepted.');
        expect($refusal->getReason())->toBe(InvalidConfigurationReason::ValueOutOfRange)
            ->and($refusal->getMessage())->toBe("Invalid scheduler configuration: {$message}")
            ->and($refusal->getContext())->toBe($context);
    })->with([
        'slots per round, from plain data' => [
            fn() => TimelineDefinition::fromArray([
                'start' => '2026-08-01 18:00', 'timezone' => 'Europe/London', 'round_interval' => 'P1000Y',
                'slots_per_round' => 10_001, 'slot_interval' => 'PT1S',
            ]),
            'A round has at most 10000 slots',
            ['slots_per_round' => 10_001, 'limit' => 10_000],
        ],
        'slots per round, from the constructor' => [
            fn() => new TimelineDefinition(
                new DateTimeImmutable('2026-08-01 18:00', new DateTimeZone('UTC')),
                new DateInterval('P1000Y'),
                10_001,
                new DateInterval('PT1S')
            ),
            'A round has at most 10000 slots',
            ['slots_per_round' => 10_001, 'limit' => 10_000],
        ],
        // The count is refused for itself, before what else is wrong with it
        'slots per round with no slot interval' => [
            fn() => TimelineDefinition::fromArray([
                'start' => '2026-08-01 18:00', 'timezone' => 'Europe/London', 'round_interval' => 'P7D', 'slots_per_round' => 10_001,
            ]),
            'A round has at most 10000 slots',
            ['slots_per_round' => 10_001, 'limit' => 10_000],
        ],
        'the sessions of a shape-only grid' => [
            fn() => SessionGrid::fromArray(['session_count' => 200_001]),
            'A session grid has at most 200000 positions, and so at most that many sessions',
            ['session_count' => 200_001, 'limit' => 200_000],
        ],
        'the sessions of shapeOnly()' => [
            fn() => SessionGrid::shapeOnly(200_001),
            'A session grid has at most 200000 positions, and so at most that many sessions',
            ['session_count' => 200_001, 'limit' => 200_000],
        ],
        'the slots of every session' => [
            fn() => SessionGrid::fromArray(['session_count' => 1, 'slots_per_session' => 200_001]),
            'A session grid has at most 200000 positions, and so a session at most that many slots',
            ['slots_per_session' => 200_001, 'limit' => 200_000],
        ],
        'the slots of every session of a grid with instants' => [
            fn() => SessionGrid::fromArray([
                'sessions' => ['2026-08-12 20:00'], 'timezone' => 'Europe/London', 'slot_interval' => 'PT1S', 'slots_per_session' => 200_001,
            ]),
            'A session grid has at most 200000 positions, and so a session at most that many slots',
            ['slots_per_session' => 200_001, 'limit' => 200_000],
        ],
        'the slots of one session, by an override' => [
            fn() => SessionGrid::fromArray(['session_count' => 3, 'slots_per_session_overrides' => [2 => 200_001]]),
            'A session grid has at most 200000 positions, and so a session at most that many slots',
            ['session' => 2, 'slots' => 200_001, 'limit' => 200_000],
        ],
        'the positions, where every count is within the limit' => [
            fn() => SessionGrid::fromArray(['session_count' => 1000, 'slots_per_session' => 200, 'slots_per_session_overrides' => [7 => 201]]),
            'A session grid has at most 200000 positions',
            ['positions' => 200_001, 'sessions' => 1000, 'limit' => 200_000],
        ],
        // The sum is refused before a slot time is computed, as on a shape-only grid
        'the positions of a grid with instants, where every count is within the limit' => [
            fn() => SessionGrid::fromArray([
                'sessions' => ['2026-08-12 20:00', '2026-08-19 20:00'], 'timezone' => 'Europe/London', 'slot_interval' => 'PT1S',
                'slots_per_session' => 100_001,
            ]),
            'A session grid has at most 200000 positions',
            ['positions' => 200_002, 'sessions' => 2, 'limit' => 200_000],
        ],
        // The list is refused for its length before a start is read: not one of these is a date
        'the session starts of plain data, before any is read' => [
            fn() => SessionGrid::fromArray([
                'sessions' => array_fill(0, 200_001, 'not a date'), 'timezone' => 'Europe/London', 'slot_interval' => 'PT1M',
            ]),
            'A session grid has at most 200000 positions, and so at most that many sessions',
            ['session_count' => 200_001, 'limit' => 200_000],
        ],
        // Amounts of time in a string are shown as the string and not as the duration
        // they would be (`P7D`), which is what the refusal asks the caller to write
        'the steps of an interval made from amounts of time in a string' => [
            fn() => new TimelineDefinition(
                new DateTimeImmutable('2026-08-01 18:00', new DateTimeZone('UTC')),
                countLimitRelativeInterval('1 week')
            )->getSlotTime(100_002),
            '100001 steps of an interval made from a relative date string are more than the 100000 that are added one at a time; '
                . 'write the interval as an ISO 8601 duration',
            ['steps' => 100_001, 'interval' => '1 week', 'limit' => 100_000],
        ],
        'the capacity of a slot' => [
            fn() => SessionGrid::fromArray(['session_count' => 2, 'capacity_per_slot' => 1_000_000_000_001]),
            'A slot has a capacity of at most 1000000000000 events, or an unbounded one (null)',
            ['capacity_per_slot' => 1_000_000_000_001, 'limit' => 1_000_000_000_000],
        ],
        'the steps of an interval made from a relative date string' => [
            fn() => new TimelineDefinition(
                new DateTimeImmutable('2026-08-01 18:00', new DateTimeZone('UTC')),
                countLimitRelativeInterval('next weekday')
            )->getSlotTime(100_002),
            '100001 steps of an interval made from a relative date string are more than the 100000 that are added one at a time; '
                . 'write the interval as an ISO 8601 duration',
            ['steps' => 100_001, 'interval' => 'next weekday', 'limit' => 100_000],
        ],
    ]);

    it('accept a count at the limit', function (): void {
        $timeline = TimelineDefinition::fromArray([
            'start' => '2026-08-01 18:00', 'timezone' => 'UTC', 'round_interval' => 'P1D',
            'slots_per_round' => 10_000, 'slot_interval' => 'PT1S',
        ]);
        $grid = SessionGrid::fromArray(['session_count' => 1000, 'slots_per_session' => 200, 'capacity_per_slot' => 1_000_000_000_000]);

        expect($timeline->getSlotTime(1, 9_999)->format('Y-m-d H:i:s'))->toBe('2026-08-01 20:46:39')
            ->and($grid->getPositionCount())->toBe(200_000)
            ->and($grid->positionOf(199_999))->toBe(['session' => 999, 'slot' => 199])
            ->and($grid->getCapacityPerSlot())->toBe(1_000_000_000_000)
            ->and(SessionGrid::fromArray($grid->toArray())->getPositionCount())->toBe(200_000);
    });

    it('accept a slot every five minutes, day and night, for a leap year', function (): void {
        // Issue #175: the limit was 100,000 and refused this grid. It runs
        // across both clock changes of 2028 in London, where five minutes
        // are elapsed time and the slots stay five minutes apart
        $grid = SessionGrid::fromArray([
            'sessions' => ['2028-01-01 00:00'], 'timezone' => 'Europe/London', 'slot_interval' => 'PT5M',
            'slots_per_session' => 366 * 288,
        ]);

        expect($grid->getPositionCount())->toBe(105_408)
            ->and($grid->getSlotTime(0, 105_407)->format('Y-m-d H:i'))->toBe('2028-12-31 23:55');
    });

    it('assign a round of the most slots a round can have', function (): void {
        // Every slot a round declares is visited for each round assigned,
        // so the limit on the slots is what an assignment costs
        $timeline = TimelineDefinition::fromArray([
            'start' => '2026-08-01 18:00', 'timezone' => 'UTC', 'round_interval' => 'P1D',
            'slots_per_round' => 10_000, 'slot_interval' => 'PT1S',
        ]);
        $a = new Participant('a', 'A');
        $b = new Participant('b', 'B');
        $c = new Participant('c', 'C');
        $d = new Participant('d', 'D');
        $schedule = new Schedule([
            new Event([$a, $b], new Round(1)), new Event([$c, $d], new Round(1)), new Event([$a, $c], new Round(2)),
        ]);

        $kickoffs = array_map(
            static fn(ScheduledEvent $scheduledEvent): string => $scheduledEvent->getStartsAt()->format('Y-m-d H:i:s'),
            new TimelineAssigner()->assign($schedule, $timeline)->getScheduledEvents()
        );

        // Round 1 ends at 20:46:39, its 10,000th slot, before round 2 starts
        expect($kickoffs)->toBe(['2026-08-01 18:00:00', '2026-08-01 18:00:01', '2026-08-02 18:00:00']);
    });

    it('leave a round number without a limit of its own where the interval is a duration', function (): void {
        // Multiplied out, so round a million costs what round two costs;
        // what bounds it is the range of PHP's timestamps. The date is the
        // one 0.2.3 reached by adding a week 999,999 times
        $timeline = new TimelineDefinition(new DateTimeImmutable('2026-08-01 18:00', new DateTimeZone('Europe/London')), new DateInterval('P7D'));

        expect($timeline->getSlotTime(1_000_000)->setTimezone(new DateTimeZone('Europe/London'))->format('Y-m-d H:i'))->toBe('21191-11-30 18:00');
    });

    it('refuse a slot count override that is not an integer for its type, not for its size', function (mixed $slots): void {
        $refusal = countLimitRefusal(fn() => SessionGrid::fromArray(['session_count' => 2, 'slots_per_session_overrides' => [1 => $slots]]));

        Assert::assertNotNull($refusal, 'An override that is not an integer was accepted.');
        expect($refusal->getReason())->toBe(InvalidConfigurationReason::WrongValueType)
            ->and($refusal->getMessage())->toBe('Invalid scheduler configuration: A slot count override must be an integer')
            ->and($refusal->getContext())->toBe(['session' => 1, 'slots' => $slots]);
    })->with([
        'a numeric string' => ['3'],
        'a float' => [3.0],
        'a float with a fraction' => [3.5],
        'true' => [true],
        'null' => [null],
        'a list' => [[3]],
    ]);

    it('refuse the very large counts at once, in a process that is stopped if it does not answer', function (): void {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is disabled, so the cases cannot be run under a time limit.');
        }

        // The whole corpus takes a few seconds; one count that is visited
        // and not refused takes hours, or all the memory there is. The
        // memory is what a repack of the largest grid takes, some 250 MB
        $result = countLimitVerdictsInChildProcess(seconds: 20, megabytes: 512);
        $expected = CountLimitCorpus::expected();

        $unanswered = array_values(array_diff(array_keys($expected), array_keys($result['verdicts'])));
        Assert::assertSame(
            [],
            array_slice($unanswered, 0, 1),
            'The process was stopped while it worked on this case: ' . trim($result['errors'])
        );
        Assert::assertSame('', $result['errors'], 'The child process wrote to its error stream');
        Assert::assertSame(0, $result['exitCode']);

        expect($result['verdicts'])->toBe($expected)
            ->and(count($expected))->toBe(53);
    });
});

describe('The slots of a round or a session, computed in one pass', function (): void {
    it('are the times the steps give one by one, for every kind of interval', function (): void {
        $utc = new DateTimeZone('UTC');
        $localHour = new DateTimeImmutable('2026-01-01 00:00', $utc)->diff(new DateTimeImmutable('2026-01-01 01:00', $utc));
        $fraction = new DateInterval('PT1S');
        $fraction->f = 0.29;

        $intervals = [
            new DateInterval('PT25M'), new DateInterval('PT1H'), new DateInterval('P1D'), new DateInterval('P1M'),
            new DateInterval('P1M7DT12H'), $localHour, $fraction,
            DateInterval::createFromDateString('25 minutes'), DateInterval::createFromDateString('1 month'),
            DateInterval::createFromDateString('next weekday'), DateInterval::createFromDateString('last day of next month'),
        ];
        $anchors = [
            new DateTimeImmutable('2026-01-31 19:00', new DateTimeZone('Europe/London')),
            new DateTimeImmutable('2026-03-28 23:30', new DateTimeZone('Europe/London')),
            new DateTimeImmutable('2026-10-24 23:30', new DateTimeZone('Europe/London')),
            new DateTimeImmutable('2011-12-28 10:00', new DateTimeZone('Pacific/Apia')),
            new DateTimeImmutable('2026-08-12 20:00:00.250000', $utc),
        ];

        $compared = 0;
        foreach ($intervals as $interval) {
            Assert::assertInstanceOf(DateInterval::class, $interval);
            foreach ($anchors as $anchor) {
                foreach ([0, 1, 2, 40] as $count) {
                    $series = iterator_to_array(IntervalArithmetic::series($anchor, $interval, $count));

                    expect(array_keys($series))->toBe($count === 0 ? [] : range(0, $count - 1));
                    foreach ($series as $step => $time) {
                        Assert::assertEquals(IntervalArithmetic::advance($anchor, $interval, $step), $time);
                        Assert::assertSame($anchor->getTimezone()->getName(), $time->getTimezone()->getName());
                        ++$compared;
                    }
                }
            }
        }

        expect($compared)->toBe(11 * 5 * 43);
    });

    it('are produced as they are asked for, and stop at the limit of steps for an interval made from a relative date string', function (): void {
        $anchor = new DateTimeImmutable('2026-08-12 20:00', new DateTimeZone('UTC'));

        // Asked for the largest count there is and read for three times,
        // each kind of interval gives three and computes no more
        foreach ([new DateInterval('PT1S'), countLimitRelativeInterval('1 second')] as $interval) {
            $read = [];
            foreach (IntervalArithmetic::series($anchor, $interval, PHP_INT_MAX) as $step => $time) {
                $read[$step] = $time->format('H:i:s');
                if ($step === 2) {
                    break;
                }
            }

            expect($read)->toBe(['20:00:00', '20:00:01', '20:00:02']);
        }

        // Read to the limit of steps and past it, the relative one is
        // refused at the step after the limit: the corpus run in a process
        // of its own has that case, because computing each step from the
        // anchor again, if the one pass were lost, would take hours
        expect(CountLimitCorpus::expected())
            ->toHaveKey('series: a relative second read to the limit of steps', 'loaded')
            ->toHaveKey('series: a relative second read one step past the limit', 'refused: ValueOutOfRange');
    });

    it('are, round by round, the times asked for one slot at a time', function (): void {
        $utc = new DateTimeZone('UTC');
        $localHour = new DateTimeImmutable('2026-01-01 00:00', $utc)->diff(new DateTimeImmutable('2026-01-01 01:00', $utc));

        // A slot interval of each kind, one definition of a single slot and
        // no slot interval, and rounds on either side of a clock change
        $timelines = [
            new TimelineDefinition(new DateTimeImmutable('2026-03-22 00:30', new DateTimeZone('Europe/London')), new DateInterval('P7D'), 3, $localHour),
            new TimelineDefinition(new DateTimeImmutable('2026-01-31 19:00', new DateTimeZone('Europe/London')), new DateInterval('P1M'), 4, new DateInterval('PT90M')),
            new TimelineDefinition(new DateTimeImmutable('2026-10-24 23:30', new DateTimeZone('Europe/London')), countLimitRelativeInterval('1 day'), 5, countLimitRelativeInterval('25 minutes')),
            new TimelineDefinition(new DateTimeImmutable('2011-12-28 10:00', new DateTimeZone('Pacific/Apia')), new DateInterval('P1D')),
            new TimelineDefinition(new DateTimeImmutable('2026-08-01 18:00', $utc), new DateInterval('P7D'), 1, new DateInterval('PT1H')),
        ];

        $compared = 0;
        foreach ($timelines as $timeline) {
            foreach ([1, 2, 3, 9, 40] as $round) {
                $lists = iterator_to_array($timeline->getRoundSlotTimes($round));

                expect(array_keys($lists))->toBe([$round])
                    ->and(array_keys($lists[$round]))->toBe(range(0, $timeline->getSlotsPerRound() - 1));
                foreach ($lists[$round] as $slot => $time) {
                    Assert::assertEquals($timeline->getSlotTime($round, $slot), $time);
                    Assert::assertSame('UTC', $time->getTimezone()->getName());
                    ++$compared;
                }
            }
        }

        expect($compared)->toBe((3 + 4 + 5 + 1 + 1) * 5);
    });

    it('are, for any rounds asked for together and in any order, the times asked for one slot at a time', function (): void {
        $london = new DateTimeZone('Europe/London');
        $randomizer = new Random\Randomizer(new Random\Engine\Xoshiro256StarStar(170));

        // Each kind of round interval, rounds across clock changes and month
        // ends: a relative interval is the one computed from the round
        // before, and the times must be the ones computed from the start
        $timelines = [
            new TimelineDefinition(new DateTimeImmutable('2026-01-31 19:00', $london), countLimitRelativeInterval('1 month'), 2, new DateInterval('PT1H')),
            new TimelineDefinition(new DateTimeImmutable('2026-03-27 01:30', $london), countLimitRelativeInterval('next weekday'), 3, countLimitRelativeInterval('25 minutes')),
            new TimelineDefinition(new DateTimeImmutable('2026-10-20 00:30', $london), countLimitRelativeInterval('1 day'), 1),
            new TimelineDefinition(new DateTimeImmutable('2026-01-31 19:00', $london), new DateInterval('P1M'), 2, new DateInterval('PT1H')),
            new TimelineDefinition(new DateTimeImmutable('2026-03-22 00:30', $london), new DateInterval('PT168H')),
        ];

        $sets = 0;
        foreach ($timelines as $timeline) {
            for ($sample = 0; $sample < 40; ++$sample) {
                // Rising with gaps, then shuffled, with a repeat now and then
                $rounds = [];
                foreach (range(1, 60) as $round) {
                    if ($randomizer->getInt(0, 3) === 0) {
                        $rounds[] = $round;
                    }
                }
                if ($sample % 2 === 1) {
                    $rounds = $randomizer->shuffleArray($rounds);
                }
                if ($sample % 5 === 4 && $rounds !== []) {
                    $rounds[] = $rounds[0];
                }

                $given = [];
                foreach ($timeline->getRoundSlotTimes(...$rounds) as $round => $slots) {
                    $given[] = $round;
                    $expected = array_map(
                        static fn(int $slot): DateTimeImmutable => $timeline->getSlotTime($round, $slot),
                        range(0, $timeline->getSlotsPerRound() - 1)
                    );
                    Assert::assertEquals($expected, $slots, "Round {$round}");
                }

                expect($given)->toBe($rounds);
                ++$sets;
            }
        }

        expect($sets)->toBe(200);
    });

    it('are nothing for no rounds, and the same times for a round given twice in a row', function (): void {
        $timeline = new TimelineDefinition(new DateTimeImmutable('2026-01-31 19:00', new DateTimeZone('Europe/London')), countLimitRelativeInterval('1 month'), 2, new DateInterval('PT1H'));

        expect(iterator_to_array($timeline->getRoundSlotTimes()))->toBe([]);

        $lists = [];
        foreach ($timeline->getRoundSlotTimes(4, 4, 5) as $round => $slots) {
            $lists[] = [$round, $slots];
        }

        expect(array_column($lists, 0))->toBe([4, 4, 5]);
        Assert::assertEquals([$timeline->getSlotTime(4, 0), $timeline->getSlotTime(4, 1)], $lists[0][1]);
        Assert::assertEquals($lists[0][1], $lists[1][1]);
        Assert::assertEquals([$timeline->getSlotTime(5, 0), $timeline->getSlotTime(5, 1)], $lists[2][1]);
    });

    it('give the assigner, for a schedule with gaps in its rounds under a relative interval, the kickoffs counted from the start', function (): void {
        $timeline = new TimelineDefinition(new DateTimeImmutable('2026-01-31 19:00', new DateTimeZone('Europe/London')), countLimitRelativeInterval('1 month'), 2, new DateInterval('PT1H'));
        $a = new Participant('a', 'A');
        $b = new Participant('b', 'B');
        $c = new Participant('c', 'C');
        $d = new Participant('d', 'D');

        // Rounds 2, 3, 7 and 12 held, two events in round 7: each round's
        // first slot is counted on from the round before it that the
        // schedule holds, and must be where getSlotTime() puts it
        $scheduled = new TimelineAssigner()->assign(new Schedule([
            new Event([$a, $b], new Round(2)),
            new Event([$a, $c], new Round(3)),
            new Event([$a, $d], new Round(7)),
            new Event([$b, $c], new Round(7)),
            new Event([$b, $d], new Round(12)),
        ]), $timeline);

        $kickoffs = array_map(
            static fn(ScheduledEvent $event): array => [$event->getEvent()->getRound()?->getNumber(), $event->getStartsAt()],
            $scheduled->getScheduledEvents()
        );
        Assert::assertEquals([
            [2, $timeline->getSlotTime(2, 0)],
            [3, $timeline->getSlotTime(3, 0)],
            [7, $timeline->getSlotTime(7, 0)],
            [7, $timeline->getSlotTime(7, 1)],
            [12, $timeline->getSlotTime(12, 0)],
        ], $kickoffs);
    });

    it('refuse a round number below 1 when the slots are asked for, and a round too far away when its slots are read', function (): void {
        $timeline = new TimelineDefinition(new DateTimeImmutable('2026-08-01 18:00', new DateTimeZone('UTC')), new DateInterval('P7D'), 2, new DateInterval('PT1H'));

        // The generator is never read: the call itself is what is refused
        expect(countLimitRefusal(fn() => $timeline->getRoundSlotTimes(0))?->getReason())->toBe(InvalidConfigurationReason::PositionOutOfRange)
            ->and(countLimitRefusal(fn() => $timeline->getRoundSlotTimes(2, -3))?->getReason())->toBe(InvalidConfigurationReason::PositionOutOfRange)
            ->and(countLimitRefusal(fn() => $timeline->getRoundSlotTimes(PHP_INT_MAX)))->toBeNull()
            ->and(countLimitRefusal(fn() => $timeline->getRoundSlotTimes(1)))->toBeNull();

        // Read, the round too far away is refused, and the rounds before it
        // are given first
        $read = [];
        $refusal = countLimitRefusal(function () use ($timeline, &$read): void {
            foreach ($timeline->getRoundSlotTimes(1, 2, PHP_INT_MAX) as $round => $slots) {
                $read[] = $round;
            }
        });

        expect($refusal?->getReason())->toBe(InvalidConfigurationReason::ValueOutOfRange)
            ->and($read)->toBe([1, 2]);
    });

    it('are computed for a whole schedule under a relative round interval in one pass', function (): void {
        // 20,000 rounds a relative week apart, computed each from the start
        // again, are two hundred million additions and take minutes: the
        // corpus, run in a process of its own under a time limit, has the
        // case
        expect(CountLimitCorpus::expected())
            ->toHaveKey('assign: a schedule of 20,000 rounds a relative week apart', 'loaded')
            ->toHaveKey('timeline: the slots of 100,001 rounds a relative week apart, read together', 'loaded')
            ->toHaveKey('timeline: the slots of rounds 1 and 100,002 a relative week apart, read together', 'refused: ValueOutOfRange');
    });

    it('are, for an interval made from a relative date string, each the one before plus the interval', function (): void {
        // Worked out here by adding, with no call to the arithmetic
        $london = new DateTimeZone('Europe/London');
        $start = new DateTimeImmutable('2026-03-28 20:00', $london);
        $interval = DateInterval::createFromDateString('25 minutes');
        Assert::assertInstanceOf(DateInterval::class, $interval);

        $timeline = new TimelineDefinition($start, new DateInterval('P7D'), 300, $interval);
        $grid = new SessionGrid([$start], $interval, 300);

        $expected = $start;
        foreach (range(0, 299) as $slot) {
            Assert::assertEquals($expected, $timeline->getSlotTime(1, $slot));
            Assert::assertEquals($expected, $grid->getSlotTime(0, $slot));
            $expected = $expected->add($interval);
        }

        // The round after is counted from its own first slot
        expect($timeline->getSlotTime(2, 1))->toEqual($start->add(new DateInterval('P7D'))->add($interval));
    });
});
