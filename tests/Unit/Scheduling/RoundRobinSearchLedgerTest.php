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

    // A role search that ran out of the steps the generator gave it is a
    // step budget spent, and the generator says so too: the ledger records
    // it as one fact, when the role search ends
    it('records a role search out of steps as the step budget spent', function (): void {
        $outOfSteps = new RoundRobinSearchLedger();
        $outOfSteps->recordLayoutRoleSearch(true, true);
        expect($outOfSteps->backtrackingStoppedShort())->toBeTrue();
        $outOfSteps->recordBacktrackingSearchEnd(true, 1);
        $message = $outOfSteps->describeBacktrackingFailure(new MirroredLegStrategy(), new RoundParityRoleAssignment(), false);
        expect($message)->toStartWith('Backtracking search exhausted its step budget (200000 pairing attempts)')
            ->and($message)->not->toContain('is unsatisfiable');

        // The generator's word for it stands where no role search ran out
        $stoppedAtItsLimit = new RoundRobinSearchLedger();
        $stoppedAtItsLimit->recordLayoutRoleSearch(true, false);
        $stoppedAtItsLimit->recordBacktrackingSearchEnd(true, 1);
        expect($stoppedAtItsLimit->backtrackingStoppedShort())->toBeTrue();

        $nothing = new RoundRobinSearchLedger();
        $nothing->recordLayoutRoleSearch(false, false);
        $nothing->recordBacktrackingSearchEnd(false, 1);
        expect($nothing->backtrackingStoppedShort())->toBeFalse();
    });

    // Under the allowance of a schedule in hand the searches have fewer
    // events than their own bounds, and a failure states those
    it('states the bound in force in the failure of a search', function (): void {
        $unbounded = new RoundRobinSearchLedger();
        expect($unbounded->roleSearchAttempts())->toBe(RoundRobinSearchLedger::ROLE_SEARCH_ATTEMPTS);
        $unbounded->recordSearchEnd(true);
        expect($unbounded->describeFirstLegRoleSearchFailure(4, new BalancedRoleAssignment()))
            ->toContain('or 200000 events put to the constraints, over all the layouts');

        $inHand = new RoundRobinSearchLedger(RoundRobinSearchLedger::ROLE_SEARCH_ATTEMPTS_WITH_A_SCHEDULE_IN_HAND, 1_000);
        expect($inHand->roleSearchAttempts())->toBe(3_000);
        $inHand->recordSearchEnd(true);
        $message = $inHand->describeFirstLegRoleSearchFailure(4, new BalancedRoleAssignment());
        expect($message)->toContain('or 3000 events put to the constraints, over all the layouts')
            ->and($message)->not->toContain('200000');

        $spent = new RoundRobinSearchLedger(4_000, 4_500);
        expect($spent->roleSearchAttempts())->toBe(-500);

        $backtracking = new RoundRobinSearchLedger(4_000, 1_500, true);
        $backtracking->recordBacktrackingSearchBegun(2_500);
        expect($backtracking->backtrackingSearchRan())->toBeTrue();
        $backtracking->recordBacktrackingSearchEnd(true, 0);
        $message = $backtracking->describeBacktrackingFailure(new MirroredLegStrategy(), new BalancedRoleAssignment(), true);
        expect($message)->toStartWith('Backtracking search exhausted its step budget (2500 pairing attempts)')
            ->and($message)->not->toContain('200000');

        $searched = new RoundRobinSearchLedger(4_000, 1_500, true);
        $searched->recordBacktrackingSearchBegun(2_500);
        $searched->recordLayoutRoleSearch(true, true);
        $searched->recordLayoutRoleSearch(false, false);
        $searched->recordBacktrackingSearchEnd(true, 2);
        expect($searched->describeBacktrackingFailure(new MirroredLegStrategy(), new BalancedRoleAssignment(), true))
            ->toStartWith('Backtracking search exhausted its step budget (2500 pairing attempts) without finding a complete schedule. It tried 2 round decompositions');
    });

    it('takes nothing recorded after the failure that reads it is described', function (): void {
        // The count of layouts rejected whatever the roles is read by the
        // failure of the search of first-leg roles only
        $firstLeg = new RoundRobinSearchLedger(4_000);
        $firstLeg->recordLayoutRejectedWhateverTheRoles();
        $firstLeg->describeFirstLegRoleSearchFailure(2, new BalancedRoleAssignment());
        $firstLeg->recordLayoutRejectedWhateverTheRoles();
        expect($firstLeg->layoutsRejectedWhateverTheRoles())->toBe(1);
        // What decides the reason of a fall-back is still taken after it
        $firstLeg->cutShort();
        expect($firstLeg->wasCutShort())->toBeTrue()
            ->and($firstLeg->fallbackReason())->toBe(RoleFallback::BalancedRolesRejected);

        // The failure of the backtracking search ends the attempt
        $ended = new RoundRobinSearchLedger(4_000, 0, true);
        $ended->recordBacktrackingSearchBegun(4_000);
        $ended->recordBacktrackingSearchEnd(false, 1);
        $before = $ended->describeBacktrackingFailure(new MirroredLegStrategy(), new RoundParityRoleAssignment(), false);
        $ended->cutShort();
        $ended->recordSearchEnd(true);
        $ended->spend(10);
        $ended->recordLayoutRoleSearch(true, true);
        $ended->recordLayoutRoleSearch(true, false);
        $ended->recordRolesRefused();
        $ended->recordLayoutRejectedWhateverTheRoles();
        $ended->recordBacktrackingSearchEnd(true, 5);
        $ended->recordBacktrackingSearchBegun(1);
        $ended->roleSearchAttempts();
        $ended->leave(0);

        expect($ended->wasCutShort())->toBeFalse()
            ->and($ended->stoppedAtABound())->toBeFalse()
            ->and($ended->spent())->toBe(0)
            ->and($ended->layoutsRejectedWhateverTheRoles())->toBe(0)
            ->and($ended->backtrackingStoppedShort())->toBeFalse()
            ->and($ended->fallbackReason())->toBe(RoleFallback::NoBalancedRoles)
            ->and($ended->describeBacktrackingFailure(new MirroredLegStrategy(), new RoundParityRoleAssignment(), false))->toBe($before);
    });

    // What a search spent is what it left of the events it was handed, and
    // not the allowance less what it left: the two differ where the search
    // was handed less than what was left of the allowance
    it('counts the events a search spent from what it was handed', function (): void {
        $large = new RoundRobinSearchLedger(RoundRobinSearchLedger::ROLE_SEARCH_ATTEMPTS * 2, 1_000);
        expect($large->roleSearchAttempts())->toBe(RoundRobinSearchLedger::ROLE_SEARCH_ATTEMPTS);
        $large->leave(RoundRobinSearchLedger::ROLE_SEARCH_ATTEMPTS - 700);
        expect($large->spent())->toBe(1_700)
            ->and($large->left())->toBe((RoundRobinSearchLedger::ROLE_SEARCH_ATTEMPTS * 2) - 1_700);

        // Under the allowance of a schedule in hand the search is handed
        // all that is left, and the two agree
        $inHand = new RoundRobinSearchLedger(4_000, 1_000);
        $handed = $inHand->roleSearchAttempts();
        $inHand->leave($handed - 2_500);
        expect($inHand->spent())->toBe(3_500)
            ->and($inHand->left())->toBe(500);

        // Without an allowance there is nothing to count against
        $unbounded = new RoundRobinSearchLedger();
        $unbounded->roleSearchAttempts();
        $unbounded->leave(5);
        expect($unbounded->spent())->toBe(0);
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
