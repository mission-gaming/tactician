<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Scheduling;

use MissionGaming\Tactician\LegStrategies\LegStrategyInterface;
use MissionGaming\Tactician\RoleAssignment\RoleAssignmentInterface;
use MissionGaming\Tactician\RoleAssignment\RoleFallback;

/**
 * The bounds of the searches of one round robin generation attempt, what
 * the attempt has spent of them, and what stopped each of its searches.
 *
 * An attempt is one generation under one role assignment: the rotated
 * orders, the search of first-leg roles within a rule, and the
 * backtracking search, in that order (RoundRobinGenerationRun). Every
 * attempt has a ledger of its own, made when it starts, so nothing of one
 * attempt is read by the next unless it is handed over: the events spent,
 * and whether the schedule in hand came from a backtracking search.
 *
 * The failures that say what a search came to read the ledger, and say
 * that no schedule exists ("unsatisfiable") only when the ledger shows
 * that no bound stopped any part of the search
 * (describeBacktrackingFailure()).
 *
 * docs/design/backtracking-generation.md has the searches and their
 * bounds, and the section "One run, one ledger" why their state is held
 * here.
 *
 * @internal Not public API: the ledger RoundRobinGenerationRun keeps for
 *           RoundRobinScheduler.
 */
final class RoundRobinSearchLedger
{
    /**
     * Upper bound on rotated-ordering attempts when constraints reject the
     * pairings implied by a given participant order.
     */
    public const int MAX_GENERATION_ATTEMPTS = 25;

    /**
     * Events the searches of first-leg roles may put to the constraints in
     * one schedule() call without backtracking, over all the layouts
     * together: as many as a backtracking search has steps.
     */
    public const int ROLE_SEARCH_ATTEMPTS = BacktrackingRoundRobinGenerator::STEP_BUDGET;

    /**
     * Events the search for balanced roles may put to the constraints
     * under the default of the options (BalancedWherePossibleRoleAssignment)
     * once a schedule with the generator's roles is in hand, where the
     * constraints are not ones the search reasons about exactly
     * (ConstraintPurity::readsOwnEventsOnly()). It is checked before every
     * rotated order, so the last one tried can pass it by the events of
     * its first leg, and of later legs whose roles are a rule. The search
     * of the later legs whose roles are preferences
     * (RoundRobinGenerationRun::generateLaterLegsWithRoleSearch()) has what
     * is left of it as its attempt limit, as the searches of first-leg
     * roles have, and so does not pass it. A backtracking search has what
     * is left of the count as its step budget, and is made only where the
     * schedule in hand came from a backtracking search itself. Nothing else
     * is left out for it: within the bound the search is the one
     * BalancedRoleAssignment has when it is named, so a schedule it finds
     * is that one's. A search this stops is reported as
     * RoleFallback::BalancedRolesRejected.
     *
     * The events the balanced roles as given put to the constraints in
     * the first layout, before the schedule was in hand, count against it
     * where that layout is not laid out again
     * (RoundRobinGenerationRun::generateBalancedWherePossible()).
     *
     * A count and not a time: what it costs grows with the field, since a
     * constraint that reads a participant's events reads more of them.
     * docs/design/role-assignment.md has what was measured.
     */
    public const int ROLE_SEARCH_ATTEMPTS_WITH_A_SCHEDULE_IN_HAND = 4_000;

    /**
     * Whether the allowance stopped the attempt, or kept a part of it from
     * running.
     */
    private bool $cutShort = false;

    /**
     * Whether the last search for roles of the attempt (of the first leg
     * within a rule, or the backtracking search after it) stopped at one
     * of its own bounds.
     */
    private bool $stoppedAtABound = false;

    /**
     * Whether the attempt began a backtracking search.
     */
    private bool $backtrackingSearchRan = false;

    /**
     * How many layouts of the search of first-leg roles were left
     * unsearched because a constraint that reads no position rejects one of
     * their events. When that is all of them, the failure says so and does
     * not speak of a search.
     */
    private int $layoutsRejectedWhateverTheRoles = 0;

    /**
     * Whether the backtracking search spent its step budget: the generator
     * says so when the search ends, and a role search that ran out of the
     * steps the generator gave it is the same fact, recorded when that
     * role search ends (recordLayoutRoleSearch()).
     */
    private bool $stepBudgetSpent = false;

    /**
     * The step budget of the backtracking search: the generator's, or less
     * where the allowance has less left (recordBacktrackingSearchBegun()).
     */
    private int $stepBudget = BacktrackingRoundRobinGenerator::STEP_BUDGET;

    /**
     * The events the search of first-leg roles within a rule may put to
     * the constraints: ROLE_SEARCH_ATTEMPTS, or less where the allowance
     * has less left (roleSearchAttempts()).
     */
    private int $roleSearchAttempts = self::ROLE_SEARCH_ATTEMPTS;

    /**
     * The events last handed to a search by roleSearchAttempts(), until
     * the search says what it left of them (leave()).
     */
    private ?int $handedToASearch = null;

    /**
     * Whether the failure of the search of first-leg roles within a rule
     * has been described: the count of layouts rejected whatever the
     * roles, which only that failure reads, is no longer taken.
     */
    private bool $firstLegRoleSearchDescribed = false;

    /**
     * Whether the failure of the backtracking search has been described,
     * which ends the attempt: nothing recorded after it is taken.
     */
    private bool $ended = false;

    /**
     * First legs whose roles the backtracking search went through; 0 when
     * the generator found none.
     */
    private int $layoutsSearched = 0;

    /**
     * First legs whose role search stopped at its limit of rejected roles.
     */
    private int $roleSearchesStopped = 0;

    /**
     * First legs whose role search stopped because the step budget was
     * spent.
     */
    private int $roleSearchesOutOfSteps = 0;

    /**
     * First legs for which roles were found that the role assignment would
     * change.
     */
    private int $roleSearchesRefused = 0;

    /**
     * @param int|null $allowance Events the attempt may put to the constraints, or null for the bounds
     *                            it always has. Set where the default of the options looks for
     *                            balanced roles with a schedule in hand
     * @param int $spent Events put to the constraints by the attempt, counting those an attempt
     *                   before it spent against the same allowance
     * @param bool $scheduleInHandWasSearchedFor Whether the schedule in hand came from a backtracking
     *                                           search and not from a rotated participant order
     */
    public function __construct(
        private readonly ?int $allowance = null,
        private int $spent = 0,
        private readonly bool $scheduleInHandWasSearchedFor = false
    ) {}

    /**
     * Whether the attempt is held to an allowance of events.
     */
    public function isBounded(): bool
    {
        return $this->allowance !== null;
    }

    /**
     * What is left of the allowance, or null where there is none. Below
     * zero where the attempt has spent more than it.
     */
    public function left(): ?int
    {
        return $this->allowance === null ? null : $this->allowance - $this->spent;
    }

    /**
     * Whether there is an allowance and nothing is left of it.
     */
    public function isSpent(): bool
    {
        return $this->allowance !== null && $this->spent >= $this->allowance;
    }

    /**
     * Count one event put to the constraints, or several.
     */
    public function spend(int $events = 1): void
    {
        if ($this->ended) {
            return;
        }

        $this->spent += $events;
    }

    /**
     * The events the search of first-leg roles within a rule may put to
     * the constraints: ROLE_SEARCH_ATTEMPTS, or what is left of the
     * allowance where that is less (zero or below when nothing is left).
     * They are handed to the search: what it spent of them is counted when
     * it says what it left (leave()), and its failure states them
     * (describeFirstLegRoleSearchFailure()).
     */
    public function roleSearchAttempts(): int
    {
        $left = $this->left();
        $attempts = $left === null ? self::ROLE_SEARCH_ATTEMPTS : min(self::ROLE_SEARCH_ATTEMPTS, $left);
        if (!$this->ended) {
            $this->roleSearchAttempts = $attempts;
            $this->handedToASearch = $attempts;
        }

        return $attempts;
    }

    /**
     * Count what a search spent by what it left of the events it was
     * handed: those of roleSearchAttempts(), or, where none were handed
     * from there, all that was left of the allowance. Nothing is counted
     * without an allowance.
     */
    public function leave(int $left): void
    {
        $handed = $this->handedToASearch ?? $this->left();
        $this->handedToASearch = null;
        if ($this->allowance === null || $handed === null || $this->ended) {
            return;
        }

        $this->spent += $handed - $left;
    }

    public function spent(): int
    {
        return $this->spent;
    }

    public function scheduleInHandWasSearchedFor(): bool
    {
        return $this->scheduleInHandWasSearchedFor;
    }

    /**
     * Record that the allowance stopped the attempt, or kept a part of it
     * from running.
     */
    public function cutShort(): void
    {
        if ($this->ended) {
            return;
        }

        $this->cutShort = true;
    }

    public function wasCutShort(): bool
    {
        return $this->cutShort;
    }

    /**
     * Record how the last search for roles ended: whether one of its own
     * bounds stopped it.
     */
    public function recordSearchEnd(bool $stoppedAtABound): void
    {
        if ($this->ended) {
            return;
        }

        $this->stoppedAtABound = $stoppedAtABound;
    }

    public function stoppedAtABound(): bool
    {
        return $this->stoppedAtABound;
    }

    /**
     * Record that the attempt began a backtracking search, and the step
     * budget the search has.
     */
    public function recordBacktrackingSearchBegun(int $stepBudget = BacktrackingRoundRobinGenerator::STEP_BUDGET): void
    {
        if ($this->ended) {
            return;
        }

        $this->backtrackingSearchRan = true;
        $this->stepBudget = $stepBudget;
    }

    public function backtrackingSearchRan(): bool
    {
        return $this->backtrackingSearchRan;
    }

    /**
     * Record a layout of the search of first-leg roles within a rule that
     * a constraint which reads no position rejects whatever the roles. Not
     * taken once the failure of that search has been described: a
     * backtracking search after it searches roles within the rule as well,
     * and nothing reads its count.
     */
    public function recordLayoutRejectedWhateverTheRoles(): void
    {
        if ($this->firstLegRoleSearchDescribed || $this->ended) {
            return;
        }

        ++$this->layoutsRejectedWhateverTheRoles;
    }

    public function layoutsRejectedWhateverTheRoles(): int
    {
        return $this->layoutsRejectedWhateverTheRoles;
    }

    /**
     * Record how the role search of one first leg of a backtracking search
     * ended without roles: stopped at its limit of rejected roles, or out
     * of the steps the generator had left, or neither (every choice of
     * roles was tried).
     */
    public function recordLayoutRoleSearch(bool $stoppedByABound, bool $outOfSteps): void
    {
        if ($this->ended) {
            return;
        }

        if ($stoppedByABound && !$outOfSteps) {
            ++$this->roleSearchesStopped;
        }
        if ($outOfSteps) {
            // The steps the generator gave the role search are spent, and
            // with them its step budget
            ++$this->roleSearchesOutOfSteps;
            $this->stepBudgetSpent = true;
        }
    }

    /**
     * Record a first leg of a backtracking search for which roles were
     * found that the role assignment would change.
     */
    public function recordRolesRefused(): void
    {
        if ($this->ended) {
            return;
        }

        ++$this->roleSearchesRefused;
    }

    /**
     * Record how a backtracking search that returned no schedule ended. A
     * role search out of steps has recorded the step budget spent already
     * (recordLayoutRoleSearch()), and the generator says the same of it.
     *
     * @param bool $stepBudgetSpent Whether the generator spent its step budget
     * @param int $layoutsSearched First legs whose roles were searched; 0 when the generator found none
     */
    public function recordBacktrackingSearchEnd(bool $stepBudgetSpent, int $layoutsSearched): void
    {
        if ($this->ended) {
            return;
        }

        $this->stepBudgetSpent = $this->stepBudgetSpent || $stepBudgetSpent;
        $this->layoutsSearched = $layoutsSearched;
    }

    /**
     * Whether a bound stopped some part of the backtracking search: its
     * step budget, or the limit of rejected roles of a role search. A role
     * search out of steps is a step budget spent.
     */
    public function backtrackingStoppedShort(): bool
    {
        return $this->stepBudgetSpent || $this->roleSearchesStopped > 0;
    }

    /**
     * Why a schedule of the default of the options has roles that are not
     * balanced, after the attempt with balanced roles failed.
     */
    public function fallbackReason(): RoleFallback
    {
        return match (true) {
            $this->cutShort => RoleFallback::BalancedRolesRejected,
            $this->stoppedAtABound => RoleFallback::SearchStoppedAtBound,
            default => RoleFallback::NoBalancedRoles,
        };
    }

    /**
     * What the search of first-leg roles within a rule came to, after the
     * failure of the rotated orders with the roles the role assignment
     * gave them: that a constraint rejects every layout whatever the roles,
     * that a bound stopped the search, or that no choice of roles has a
     * schedule.
     *
     * The bound it states is the one in force: the events the search was
     * handed (roleSearchAttempts()), fewer than ROLE_SEARCH_ATTEMPTS where
     * an allowance had less left. Once the failure is described, the count
     * of layouts rejected whatever the roles is no longer taken.
     *
     * @param int $layouts The layouts the search went through
     */
    public function describeFirstLegRoleSearchFailure(int $layouts, RoleAssignmentInterface $roleAssignment): string
    {
        $this->firstLegRoleSearchDescribed = true;

        return $this->layoutsRejectedWhateverTheRoles === $layouts
            ? sprintf(
                'No choice of roles for the first leg changes that: in %s the constraints reject an event for who meets whom and when, whichever participant is first-named. The pairings and their rounds were not searched: RoundRobinOptions(backtracking: true) searches them.',
                $layouts === 1 ? 'the one layout tried' : "each of the {$layouts} layouts tried"
            )
            : ($this->stoppedAtABound
            ? sprintf(
                'The roles of the first leg were then searched within what %s keeps, and the search stopped at a bound (%d rejected roles, or %d events put to the constraints, over all the layouts). Roles that satisfy the constraints may exist beyond it; the pairings and their rounds were not searched, and RoundRobinOptions(backtracking: true) searches them. Roles that %s does not keep were not searched either: RoundRobinOptions(backtracking: true, roleAssignment: new RoundParityRoleAssignment()) searches every choice of roles.',
                get_debug_type($roleAssignment),
                LegRoleSearch::REJECTION_LIMIT,
                $this->roleSearchAttempts,
                get_debug_type($roleAssignment)
            )
            : sprintf(
                'The roles of the first leg were then searched within what %s keeps, in %s, and no choice of them has a schedule the constraints accept. The pairings and their rounds were not searched: RoundRobinOptions(backtracking: true) searches them. Roles that %s does not keep were not searched either: RoundRobinOptions(backtracking: true, roleAssignment: new RoundParityRoleAssignment()) searches every choice of roles.',
                get_debug_type($roleAssignment),
                $layouts === 1 ? 'the one layout tried' : "each of the {$layouts} layouts tried",
                get_debug_type($roleAssignment)
            ));
    }

    /**
     * The message of a backtracking search that returned no schedule. It
     * says "unsatisfiable" only when the whole search space was tried and
     * no bound stopped any part of the search (backtrackingStoppedShort()),
     * and that the constraints reject the later legs of a first leg
     * whatever its roles only of a first leg whose roles it went through.
     * The step budget it states is the one in force
     * (recordBacktrackingSearchBegun()). It ends the attempt: nothing
     * recorded after it is taken.
     *
     * @param bool $withinRule Whether the roles searched were those within the rule of the role assignment
     */
    public function describeBacktrackingFailure(
        LegStrategyInterface $strategy,
        RoleAssignmentInterface $roleAssignment,
        bool $withinRule
    ): string {
        $layoutsTried = $this->layoutsSearched;
        $roleSearchesStopped = $this->roleSearchesStopped;
        $roleSearchesOutOfSteps = $this->roleSearchesOutOfSteps;
        $roleSearchesRefused = $this->roleSearchesRefused;
        $budgetWasSpent = $this->stepBudgetSpent;
        $stepBudget = $this->stepBudget;
        $this->ended = true;

        if ($layoutsTried === 0) {
            return $this->backtrackingStoppedShort()
                ? 'Backtracking search exhausted its step budget ('
                    . $stepBudget
                    . ' pairing attempts) without finding a complete schedule. The configuration may be unsatisfiable or may need a different participant order.'
                : 'Backtracking search exhausted the search space: no round decomposition of the first leg satisfies the constraints, so the configuration is unsatisfiable.';
        }

        // Under a rule of the role assignment the roles searched are the
        // ones it keeps, and the first leg is among what was searched
        $roles = $withinRule
            ? sprintf('whatever roles %s keeps for the first leg', get_debug_type($roleAssignment))
            : 'whatever the roles of the first leg';
        $rejected = $withinRule
            ? sprintf('the constraints reject the first leg, or the later legs that %s derives from it,', get_debug_type($strategy))
            : sprintf('the constraints reject the later legs that %s derives', get_debug_type($strategy));
        $found = ($withinRule ? 'in ' : 'from ') . ($layoutsTried === 1
            ? 'the one round decomposition of the first leg it tried, '
            : "each of the {$layoutsTried} round decompositions of the first leg it tried, ") . $roles;

        $stoppedAtABound = $roleSearchesStopped + $roleSearchesOutOfSteps;
        $shown = $layoutsTried - $stoppedAtABound - $roleSearchesRefused;

        if ($budgetWasSpent && $shown < $layoutsTried) {
            // The search went through every choice of roles for $shown of
            // the first legs only. Of the others it says what stopped it,
            // and not that no roles exist.
            $outcomes = [];
            if ($shown > 0) {
                $outcomes[] = $withinRule
                    ? sprintf('for %d %s %s', $shown, $rejected, $roles)
                    : sprintf('for %d %s, %s', $shown, $rejected, $roles);
            }
            if ($stoppedAtABound > 0) {
                $outcomes[] = sprintf('for %d the search for roles stopped at a bound (%d rejected roles, or the step budget)', $stoppedAtABound, LegRoleSearch::REJECTION_LIMIT);
            }
            if ($roleSearchesRefused > 0) {
                $outcomes[] = sprintf('for %d roles exist that satisfy the constraints in every leg, and %s would change them', $roleSearchesRefused, get_debug_type($roleAssignment));
            }

            return sprintf(
                'Backtracking search exhausted its step budget (%d pairing attempts) without finding a complete schedule. It tried %s of the first leg%s: %s. The configuration may be unsatisfiable, or roles beyond a bound or a first leg beyond the budget may have later legs the constraints accept.',
                $stepBudget,
                $layoutsTried === 1 ? '1 round decomposition' : "{$layoutsTried} round decompositions",
                $shown === 0 ? ', and for none of them did it get through every choice of roles' : '',
                implode('; ', $outcomes)
            );
        }

        if ($budgetWasSpent) {
            return sprintf(
                'Backtracking search exhausted its step budget (%d pairing attempts) without finding a complete schedule: %s %s. The configuration may be unsatisfiable, or a first leg beyond the budget may have later legs the constraints accept.',
                $stepBudget,
                $rejected,
                $found
            );
        }

        if ($roleSearchesStopped > 0) {
            return sprintf(
                'Backtracking search tried every round decomposition of the first leg without finding a complete schedule, but for %d of the %d it tried the search for roles stopped at its bound of %d rejected roles. Roles that satisfy the constraints may exist beyond that bound.',
                $roleSearchesStopped,
                $layoutsTried,
                LegRoleSearch::REJECTION_LIMIT
            );
        }

        if ($roleSearchesRefused > 0) {
            return sprintf(
                'Backtracking search tried every round decomposition of the first leg without finding a complete schedule that %s keeps: for %d of the %d it tried, roles exist that satisfy the constraints in every leg, and the role assignment would change them. Use the round-parity role assignment, or one that honours the constraints.',
                get_debug_type($roleAssignment),
                $roleSearchesRefused,
                $layoutsTried
            );
        }

        return sprintf(
            'Backtracking search exhausted the search space: %s %s, so the configuration is unsatisfiable with this leg strategy%s.',
            $rejected,
            $found,
            $withinRule ? ' and this role assignment' : ''
        );
    }
}
