<?php

declare(strict_types=1);

use MissionGaming\Tactician\Constraints\ConstraintSet;
use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationReason;
use MissionGaming\Tactician\Exceptions\InvalidInputException;
use MissionGaming\Tactician\LegStrategies\LegPlanContribution;
use MissionGaming\Tactician\LegStrategies\LegStrategyInterface;
use MissionGaming\Tactician\LegStrategies\MirroredLegStrategy;
use MissionGaming\Tactician\LegStrategies\RepeatedLegStrategy;
use MissionGaming\Tactician\LegStrategies\ShuffledLegStrategy;
use PHPUnit\Framework\Assert;

/**
 * @return array<Participant>
 */
function contributionParticipants(int $count): array
{
    $participants = [];
    for ($i = 1; $i <= $count; ++$i) {
        $participants[] = new Participant("p{$i}", "Player {$i}");
    }

    return $participants;
}

/**
 * @return array<string, LegStrategyInterface>
 *
 * @throws InvalidConfigurationException Never: the shuffled strategy is given a seed
 */
function allLegStrategies(): array
{
    return [
        'mirrored' => new MirroredLegStrategy(),
        'repeated' => new RepeatedLegStrategy(),
        'shuffled' => new ShuffledLegStrategy(seed: 1),
    ];
}

describe('LegPlanContribution', function (): void {
    it('defaults to satisfiable with no warnings', function (): void {
        $contribution = new LegPlanContribution(
            rolesMirrorAcrossLegs: true,
            requiresRandomization: false
        );

        expect($contribution->rolesMirrorAcrossLegs)->toBeTrue();
        expect($contribution->requiresRandomization)->toBeFalse();
        expect($contribution->unsatisfiableReasons)->toBe([]);
        expect($contribution->warnings)->toBe([]);
    });

    it('carries unsatisfiable reasons and warnings', function (): void {
        $contribution = new LegPlanContribution(
            rolesMirrorAcrossLegs: false,
            requiresRandomization: false,
            unsatisfiableReasons: ['impossible configuration'],
            warnings: ['a warning']
        );

        expect($contribution->unsatisfiableReasons)->toBe(['impossible configuration']);
        expect($contribution->warnings)->toBe(['a warning']);
    });
});

describe('LegStrategy plan contributions', function (): void {
    // Strategies contribute facts only — never schedule shape. The
    // rounds-per-leg and event-count arithmetic that used to drift between
    // strategies and the generator now lives solely in RoundRobinPlan.
    it('declares role mirroring only for the mirrored strategy', function (): void {
        $constraints = ConstraintSet::create()->build();
        $participants = contributionParticipants(4);

        $expectations = [
            'mirrored' => ['mirrors' => true, 'randomizes' => false],
            'repeated' => ['mirrors' => false, 'randomizes' => false],
            'shuffled' => ['mirrors' => false, 'randomizes' => true],
        ];

        foreach (allLegStrategies() as $name => $strategy) {
            $contribution = $strategy->planLegs($participants, 2, $constraints);

            expect($contribution->rolesMirrorAcrossLegs)
                ->toBe($expectations[$name]['mirrors'], "{$name}: role mirroring");
            expect($contribution->requiresRandomization)
                ->toBe($expectations[$name]['randomizes'], "{$name}: randomization");
            expect($contribution->unsatisfiableReasons)->toBe([], "{$name}: satisfiable");
        }
    });
});

describe('LegStrategy event generation edges', function (): void {
    // A leg strategy decides the roles of a pairing. Given three
    // participants it refuses them (ADR 0003): before, it returned no
    // event, and the leg was short without saying why.
    it('refuses a non-pairwise group and keeps first-leg order', function (): void {
        $participants = contributionParticipants(3);
        $context = roundRobinContext($participants, [], legs: 2);

        foreach (allLegStrategies() as $name => $strategy) {
            try {
                $strategy->generateEventForLeg($participants, 2, 4, $context);
                Assert::fail("{$name}: three participants per event were not refused");
            } catch (InvalidConfigurationException $refusal) {
                expect($refusal->getReason())->toBe(InvalidConfigurationReason::NonPairwiseEvent, $name)
                    ->and($refusal->getContext())->toBe(['participants' => ['p1', 'p2', 'p3'], 'round' => 4], $name);
            }
        }

        // Shuffled keeps the original order in leg 1 - randomization only
        // varies later legs
        $pair = [$participants[0], $participants[1]];
        $shuffled = new ShuffledLegStrategy(seed: 1);
        expect($shuffled->generateEventForLeg($pair, 1, 1, $context)->getParticipants())->toBe($pair);
    });

    // Of one participant no event can be made. Each strategy says so
    // itself, in every leg, rather than read a second participant that is
    // not there (a warning and an error in a reversed leg)
    it('refuses fewer than two participants in every leg', function (): void {
        $participants = contributionParticipants(2);
        $context = roundRobinContext($participants, [], legs: 2);

        foreach (allLegStrategies() as $strategy) {
            foreach ([1, 2] as $leg) {
                expect(fn() => $strategy->generateEventForLeg([$participants[0]], $leg, $leg, $context))
                    ->toThrow(InvalidInputException::class, 'two participants, and was given 1');
            }
        }
    });
});
