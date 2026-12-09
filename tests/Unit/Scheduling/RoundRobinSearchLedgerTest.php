<?php

declare(strict_types=1);

use MissionGaming\Tactician\LegStrategies\MirroredLegStrategy;
use MissionGaming\Tactician\RoleAssignment\BalancedRoleAssignment;
use MissionGaming\Tactician\RoleAssignment\RoleFallback;
use MissionGaming\Tactician\RoleAssignment\RoundParityRoleAssignment;
use MissionGaming\Tactician\Scheduling\RoundRobinSearchLedger;

/**
 * A ledger of a backtracking search that returned no schedule, recorded as
 * the generation records one: the role search of each first leg, then the
 * end of the search.
 *
 * @param int $stopped Role searches stopped at their limit of rejected roles
 * @param int $outOfSteps Role searches stopped because the step budget was spent
 * @param int $refused First legs with roles the role assignment would change
 * @param int $exhausted First legs whose role search went through every choice
 */
function ledgerOfABacktrackingSearch(bool $stepBudgetSpent, int $stopped, int $outOfSteps, int $refused, int $exhausted, bool $generatorFoundNoLeg = false): RoundRobinSearchLedger
{
    $ledger = new RoundRobinSearchLedger();
    for ($i = 0; $i < $stopped; ++$i) {
        $ledger->recordLayoutRoleSearch(true, false);
    }
    for ($i = 0; $i < $outOfSteps; ++$i) {
        $ledger->recordLayoutRoleSearch(true, true);
    }
    for ($i = 0; $i < $refused; ++$i) {
        $ledger->recordRolesRefused();
    }
    for ($i = 0; $i < $exhausted; ++$i) {
        $ledger->recordLayoutRoleSearch(false, false);
    }
    $layouts = $stopped + $outOfSteps + $refused + $exhausted;
    $ledger->recordBacktrackingSearchEnd($stepBudgetSpent, $generatorFoundNoLeg ? 0 : $layouts);

    return $ledger;
}

describe('RoundRobinSearchLedger', function (): void {
    // The rule of docs/design/backtracking-generation.md ("Bounds"):
    // "unsatisfiable" is said only by a backtracking search that went
    // through every round decomposition and every role without a bound
    // stopping any part of it. Every combination of what can stop a search
    // is put to the description, under both kinds of role assignment.
    it('says a backtracking failure is unsatisfiable only when nothing stopped the search short', function (): void {
        $cases = 0;
        foreach ([false, true] as $stepBudgetSpent) {
            foreach ([0, 1, 2] as $stopped) {
                foreach ([0, 1] as $outOfSteps) {
                    foreach ([0, 1] as $refused) {
                        foreach ([0, 1, 3] as $exhausted) {
                            foreach ([false, true] as $generatorFoundNoLeg) {
                                if ($generatorFoundNoLeg && $stopped + $outOfSteps + $refused + $exhausted > 0 && !$stepBudgetSpent) {
                                    // Not a search there can be: the circle layout is
                                    // searched after a generator that found no first leg
                                    // only when the generator spent its budget
                                    continue;
                                }
                                foreach ([new BalancedRoleAssignment(), new RoundParityRoleAssignment()] as $roleAssignment) {
                                    $ledger = ledgerOfABacktrackingSearch($stepBudgetSpent, $stopped, $outOfSteps, $refused, $exhausted, $generatorFoundNoLeg);
                                    $message = $ledger->describeBacktrackingFailure(
                                        new MirroredLegStrategy(),
                                        $roleAssignment,
                                        $roleAssignment instanceof BalancedRoleAssignment
                                    );
                                    $saysUnsatisfiable = str_contains($message, 'is unsatisfiable');
                                    $stoppedShort = $stepBudgetSpent || $stopped > 0 || $outOfSteps > 0;
                                    $case = json_encode(compact('stepBudgetSpent', 'stopped', 'outOfSteps', 'refused', 'exhausted', 'generatorFoundNoLeg')) . ': ' . $message;

                                    expect($ledger->backtrackingStoppedShort())->toBe($stoppedShort, $case);
                                    if ($saysUnsatisfiable) {
                                        expect($stoppedShort)->toBeFalse($case);
                                    }
                                    if (!$stoppedShort && ($refused === 0 || $generatorFoundNoLeg)) {
                                        expect($saysUnsatisfiable)->toBeTrue($case);
                                    }
                                    if ($stoppedShort) {
                                        // What stopped it is said instead
                                        expect($message)->toMatch('/step budget|stopped at (a|its) bound/', $case);
                                    }
                                    ++$cases;
                                }
                            }
                        }
                    }
                }
            }
        }

        expect($cases)->toBeGreaterThan(100);
    });

    it('never calls a first-leg role search without backtracking unsatisfiable, and says when a bound stopped it', function (): void {
        foreach ([1, 4] as $layouts) {
            foreach ([0, 1, $layouts] as $rejectedWhateverTheRoles) {
                foreach ([false, true] as $stoppedAtABound) {
                    $ledger = new RoundRobinSearchLedger();
                    for ($i = 0; $i < $rejectedWhateverTheRoles; ++$i) {
                        $ledger->recordLayoutRejectedWhateverTheRoles();
                    }
                    $ledger->recordSearchEnd($stoppedAtABound);
                    $message = $ledger->describeFirstLegRoleSearchFailure($layouts, new BalancedRoleAssignment());

                    expect($message)->not->toContain('unsatisfiable');
                    if ($rejectedWhateverTheRoles === $layouts) {
                        expect($message)->toStartWith('No choice of roles for the first leg changes that');
                    } elseif ($stoppedAtABound) {
                        expect($message)->toContain('the search stopped at a bound');
                    } else {
                        expect($message)->toContain('no choice of them has a schedule the constraints accept');
                    }
                }
            }
        }
    });

    it('holds an attempt to its allowance and counts what it spent', function (): void {
        $unbounded = new RoundRobinSearchLedger();
        $unbounded->spend(1_000_000);

        expect($unbounded->isBounded())->toBeFalse()
            ->and($unbounded->left())->toBeNull()
            ->and($unbounded->isSpent())->toBeFalse()
            ->and($unbounded->spent())->toBe(1_000_000);

        // An attempt handed what an attempt before it spent
        $bounded = new RoundRobinSearchLedger(4_000, 3_000, true);
        expect($bounded->left())->toBe(1_000)
            ->and($bounded->scheduleInHandWasSearchedFor())->toBeTrue()
            ->and($bounded->isSpent())->toBeFalse();

        $bounded->spend(999);
        expect($bounded->isSpent())->toBeFalse();
        $bounded->spend();
        expect($bounded->isSpent())->toBeTrue()
            ->and($bounded->left())->toBe(0);

        // A search that left 600 of the allowance spent the rest
        $bounded->leave(600);
        expect($bounded->spent())->toBe(3_400)
            ->and($bounded->left())->toBe(600);
    });

    it('gives the reason of a fall-back from what stopped the balanced attempt', function (): void {
        $nothing = new RoundRobinSearchLedger();
        expect($nothing->fallbackReason())->toBe(RoleFallback::NoBalancedRoles);

        $atABound = new RoundRobinSearchLedger();
        $atABound->recordSearchEnd(true);
        expect($atABound->fallbackReason())->toBe(RoleFallback::SearchStoppedAtBound);

        // The allowance of a schedule in hand comes first: it is what
        // stopped the attempt
        $cutShort = new RoundRobinSearchLedger(4_000);
        $cutShort->recordSearchEnd(true);
        $cutShort->cutShort();
        expect($cutShort->fallbackReason())->toBe(RoleFallback::BalancedRolesRejected);
    });

    it('starts every attempt with nothing recorded', function (): void {
        $ledger = new RoundRobinSearchLedger();

        expect($ledger->wasCutShort())->toBeFalse()
            ->and($ledger->stoppedAtABound())->toBeFalse()
            ->and($ledger->backtrackingSearchRan())->toBeFalse()
            ->and($ledger->backtrackingStoppedShort())->toBeFalse()
            ->and($ledger->layoutsRejectedWhateverTheRoles())->toBe(0)
            ->and($ledger->scheduleInHandWasSearchedFor())->toBeFalse()
            ->and($ledger->spent())->toBe(0);
    });
});
