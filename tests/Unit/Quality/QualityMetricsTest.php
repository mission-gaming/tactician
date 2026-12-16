<?php

declare(strict_types=1);

use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\DTO\Round;
use MissionGaming\Tactician\DTO\Schedule;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationReason;
use MissionGaming\Tactician\Quality\PairingSpacingMetric;
use MissionGaming\Tactician\Quality\RestSpreadMetric;
use MissionGaming\Tactician\Quality\RoleBalanceMetric;
use MissionGaming\Tactician\Quality\RoleStreakMetric;
use MissionGaming\Tactician\Scheduling\RoundRobinOptions;
use MissionGaming\Tactician\Scheduling\RoundRobinScheduler;
use PHPUnit\Framework\Assert;

/**
 * @return array<Participant>
 */
function qualityField(int $count): array
{
    $participants = [];
    for ($i = 1; $i <= $count; ++$i) {
        $participants[] = new Participant("q{$i}", "Player {$i}", $i);
    }

    return $participants;
}

describe('RoleBalanceMetric', function (): void {
    it('is zero for perfectly balanced roles and counts imbalance otherwise', function (): void {
        [$a, $b] = qualityField(2);

        $balanced = new Schedule([
            new Event([$a, $b], new Round(1)),
            new Event([$b, $a], new Round(2)),
        ]);
        expect(new RoleBalanceMetric()->measure($balanced))->toBe(0.0);

        // Both appearances first for A, second for B: imbalance 2 each
        $lopsided = new Schedule([
            new Event([$a, $b], new Round(1)),
            new Event([$a, $b], new Round(2)),
        ]);
        expect(new RoleBalanceMetric()->measure($lopsided))->toBe(2.0);
    });

    it('refuses non-pairwise events and is zero for empty schedules', function (): void {
        [$a, $b, $c] = qualityField(3);

        expect(new RoleBalanceMetric()->measure(new Schedule([])))->toBe(0.0);
        expect(fn() => new RoleBalanceMetric()->measure(new Schedule([
            new Event([$a, $b, $c], new Round(1)),
        ])))->toThrow(InvalidConfigurationException::class, 'The role balance metric reads events of two participants');
    });
});

describe('RoleStreakMetric', function (): void {
    it('is zero for strict alternation and measures excess streaks', function (): void {
        [$a, $b, $c, $d] = qualityField(4);

        $alternating = new Schedule([
            new Event([$a, $b], new Round(1)),
            new Event([$b, $a], new Round(2)),
            new Event([$a, $b], new Round(3)),
        ]);
        expect(new RoleStreakMetric()->measure($alternating))->toBe(0.0);

        // A first three times in a row: streak 3, excess 2 (same for B)
        $streaky = new Schedule([
            new Event([$a, $b], new Round(1)),
            new Event([$a, $b], new Round(2)),
            new Event([$a, $b], new Round(3)),
        ]);
        expect(new RoleStreakMetric()->measure($streaky))->toBe(2.0);
    });
});

describe('metric edges', function (): void {
    // A role or a pairing is a reading of an event between two. The metrics
    // that read them refuse an event of more, wherever it is in the
    // schedule, rather than leave it out of the measure (ADR 0003); the
    // rest spread reads rounds played and measures an event of any size.
    it('names every metric and refuses what it cannot judge', function (): void {
        [$a, $b, $c] = qualityField(3);
        $nonPairwise = new Schedule([
            new Event([$a, $b], new Round(1)),
            new Event([$b, $a], new Round(2)),
            new Event([$a, $b, $c], new Round(3)),
        ]);
        $roundless = new Schedule([new Event([$a, $b, $c])]);

        foreach ([new RoleStreakMetric(), new PairingSpacingMetric(), new RoleBalanceMetric()] as $metric) {
            foreach ([$nonPairwise, $roundless] as $schedule) {
                try {
                    $metric->measure($schedule);
                    Assert::fail($metric->getName() . ' measured an event of three participants');
                } catch (InvalidConfigurationException $refusal) {
                    expect($refusal->getReason())->toBe(InvalidConfigurationReason::NonPairwiseEvent)
                        ->and($refusal->getContext()['participants'])->toBe(['q1', 'q2', 'q3']);
                }
            }
        }
        expect(new RestSpreadMetric()->measure($nonPairwise))->toBe(0.0);

        expect(new RestSpreadMetric()->getName())->toBe('Rest Spread');
        expect(new RestSpreadMetric()->measure(new Schedule([])))->toBe(0.0);
    });
});

describe('RestSpreadMetric', function (): void {
    it('is zero for regular rhythms and measures irregular gaps', function (): void {
        [$a, $b, $c] = qualityField(3);

        // A plays rounds 1, 2, 3: gaps [1, 1], variance 0
        $regular = new Schedule([
            new Event([$a, $b], new Round(1)),
            new Event([$a, $c], new Round(2)),
            new Event([$a, $b], new Round(3)),
        ]);
        expect(new RestSpreadMetric()->measure($regular))->toBe(0.0);

        // A plays rounds 1, 2, 5: gaps [1, 3], mean 2, variance 1 -
        // averaged over the three appearing participants (B and C have
        // fewer than two gaps and contribute nothing)
        $irregular = new Schedule([
            new Event([$a, $b], new Round(1)),
            new Event([$a, $c], new Round(2)),
            new Event([$a, $b], new Round(5)),
        ]);
        expect(new RestSpreadMetric()->measure($irregular))->toEqualWithDelta(1 / 3, 1e-9);
    });
});

describe('PairingSpacingMetric', function (): void {
    it('is zero for evenly spaced repeats and for single meetings', function (): void {
        [$a, $b, $c, $d] = qualityField(4);

        // Mirrored two-leg round robin: every pair meets rounds r and r+3,
        // gap 3 = ideal 6/2 exactly
        $schedule = new RoundRobinScheduler()->schedule(
            qualityField(4),
            new RoundRobinOptions(legs: 2)
        );
        expect(new PairingSpacingMetric()->measure($schedule))->toBe(0.0);

        // Single meetings have no spacing to judge
        $single = new Schedule([new Event([$a, $b], new Round(1))]);
        expect(new PairingSpacingMetric()->measure($single))->toBe(0.0);
    });

    it('measures bunched repeats', function (): void {
        [$a, $b] = qualityField(2);

        // Two meetings in rounds 1 and 2 of a 6-round schedule: gap 1,
        // ideal 3, deviation 2
        $schedule = new Schedule([
            new Event([$a, $b], new Round(1)),
            new Event([$b, $a], new Round(2)),
            new Event([$a, $b], new Round(6)), // third meeting fixes maxRound
        ]);
        // Meetings at 1, 2, 6: ideal gap 2; gaps [1, 4] -> deviations [1, 2] -> mean 1.5
        expect(new PairingSpacingMetric()->measure($schedule))->toBe(1.5);
    });

    // Round numbers are continuous across legs and stages, so a schedule
    // need not start at round 1. The schedule's length is the rounds it
    // spans, not its highest round number.
    it('measures a schedule the same whatever number its first round carries', function (): void {
        $fromRoundOne = new RoundRobinScheduler()->schedule(
            qualityField(4),
            new RoundRobinOptions(legs: 2)
        );
        [$a, $b, $c] = qualityField(3);
        $metric = new PairingSpacingMetric();

        foreach ([0, 1, 10, 37, 1000] as $offset) {
            // The mirrored two-leg round robin is evenly spaced: rounds
            // 11 to 16 are as even as rounds 1 to 6
            $renumbered = new Schedule(array_map(
                static fn(Event $event): Event => new Event(
                    $event->getParticipants(),
                    new Round(($event->getRound()?->getNumber() ?? 0) + $offset)
                ),
                $fromRoundOne->getEvents()
            ));
            expect($metric->measure($renumbered))->toBe(0.0);

            // A and B meet in rounds 1, 2 and 6, A and C in rounds 3 and 4.
            // Six rounds: ideal gaps 2 and 3; gaps [1, 4] and [1];
            // deviations 1 + 2 + 2 = 5 over 3 gaps
            $bunched = new Schedule([
                new Event([$a, $b], new Round(1 + $offset)),
                new Event([$a, $b], new Round(2 + $offset)),
                new Event([$a, $c], new Round(3 + $offset)),
                new Event([$a, $c], new Round(4 + $offset)),
                new Event([$a, $b], new Round(6 + $offset)),
            ]);
            expect($metric->measure($bunched))->toEqualWithDelta(5 / 3, 1e-12);
        }
    });

    it('counts the rounds between the lowest and the highest, a round with no event among them', function (): void {
        [$a, $b] = qualityField(2);
        $metric = new PairingSpacingMetric();

        // Rounds 5 and 9 and nothing between: five rounds spanned, ideal
        // gap 2.5, gap 4
        $gapped = new Schedule([new Event([$a, $b], new Round(5)), new Event([$b, $a], new Round(9))]);
        expect($metric->measure($gapped))->toBe(1.5);

        // The same two meetings with the rounds between them played by
        // others measure the same: the span is what counts, not how many
        // rounds have an event
        [, , $c, $d] = qualityField(4);
        $filled = new Schedule([
            ...$gapped->getEvents(),
            new Event([$c, $d], new Round(6)),
            new Event([$c, $d], new Round(7)),
            new Event([$c, $d], new Round(8)),
        ]);
        // A and B: gap 4 against 2.5. C and D: three meetings, ideal 5/3, gaps 1 and 1
        expect($metric->measure($filled))->toEqualWithDelta((1.5 + 2 / 3 + 2 / 3) / 3, 1e-12);
    });

    it('is zero for no events, for events with no round, and measures two meetings in one round', function (): void {
        [$a, $b] = qualityField(2);
        $metric = new PairingSpacingMetric();

        expect($metric->measure(new Schedule([])))->toBe(0.0)
            ->and($metric->measure(new Schedule([new Event([$a, $b]), new Event([$b, $a])])))->toBe(0.0);

        // One round spanned, wherever it is: ideal gap 0.5, gap 0
        foreach ([1, 7, 400] as $round) {
            $twice = new Schedule([new Event([$a, $b], new Round($round)), new Event([$b, $a], new Round($round))]);
            expect($metric->measure($twice))->toBe(0.5);
        }
    });
});

// The metrics read roles by index (#147). An event built from an array that
// is not a list holds its participants as one, so the first value given is
// first-named: string keys no longer leave index 0 undefined, and integer
// keys out of order no longer swap the roles.
describe('the metrics that read roles', function (): void {
    it('read an event built from an array that is not a list in the order given', function (array $keys): void {
        [$a, $b, $c] = qualityField(3);
        $keyed = static fn(Participant $first, Participant $second): array => array_combine($keys, [$first, $second]);

        $asLists = new Schedule([
            new Event([$a, $b], new Round(1)),
            new Event([$a, $c], new Round(2)),
            new Event([$a, $b], new Round(3)),
        ]);
        $asKeyed = new Schedule([
            new Event($keyed($a, $b), new Round(1)),
            new Event($keyed($a, $c), new Round(2)),
            new Event($keyed($a, $b), new Round(3)),
        ]);

        foreach ([new RoleBalanceMetric(), new RoleStreakMetric(), new PairingSpacingMetric()] as $metric) {
            expect($metric->measure($asKeyed))->toBe($metric->measure($asLists));
        }
        // A is first-named three times, B second-named twice, C once: (3 + 2 + 1) / 3
        expect(new RoleBalanceMetric()->measure($asKeyed))->toBe(2.0);
    })->with([
        'string keys' => [['home', 'away']],
        'sparse integer keys' => [[3, 7]],
        'integer keys out of order' => [[1, 0]],
    ]);
});
