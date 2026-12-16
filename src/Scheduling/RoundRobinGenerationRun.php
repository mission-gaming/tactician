<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Scheduling;

use MissionGaming\Tactician\Constraints\ConsecutiveRoleConstraint;
use MissionGaming\Tactician\Constraints\ConstraintInterface;
use MissionGaming\Tactician\Constraints\ConstraintSet;
use MissionGaming\Tactician\Constraints\RoleBalanceConstraint;
use MissionGaming\Tactician\Diagnostics\DiagnosticReport;
use MissionGaming\Tactician\Diagnostics\SchedulingDiagnostics;
use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\DTO\Round;
use MissionGaming\Tactician\DTO\Schedule;
use MissionGaming\Tactician\Exceptions\IncompleteScheduleException;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationReason;
use MissionGaming\Tactician\Exceptions\InvariantViolationException;
use MissionGaming\Tactician\LegStrategies\LegPlanContribution;
use MissionGaming\Tactician\LegStrategies\LegStrategyInterface;
use MissionGaming\Tactician\LegStrategies\ShuffledLegStrategy;
use MissionGaming\Tactician\RoleAssignment\BalancedWherePossibleRoleAssignment;
use MissionGaming\Tactician\RoleAssignment\RoleAssignmentContext;
use MissionGaming\Tactician\RoleAssignment\RoleAssignmentInterface;
use MissionGaming\Tactician\RoleAssignment\RoleFallback;
use MissionGaming\Tactician\RoleAssignment\RoundParityRoleAssignment;
use MissionGaming\Tactician\Stage\PairKey;
use MissionGaming\Tactician\Stage\PairwiseEvents;
use MissionGaming\Tactician\Stage\RoundRobinPlan;
use MissionGaming\Tactician\Validation\ConstraintViolation;
use MissionGaming\Tactician\Validation\ConstraintViolationCollector;
use Random\Randomizer;

/**
 * One generation of a round-robin schedule: what one RoundRobinScheduler::
 * schedule() call does between the plan and the schedule.
 *
 * The scheduler makes one run for every call and keeps nothing of it but
 * the violations it recorded (getViolationCollector() of the scheduler is
 * that call's). The run holds the fixed inputs of the call (the
 * constraints, the randomizer, the participants, the options, the plan and
 * the leg strategy's contribution to it), the shuffles the randomizer gives
 * the call, and what one layout leaves for the next step of it to read.
 *
 * A run makes one or more attempts, each a generation under one role
 * assignment (generateWithRoleAssignment()): one under a role assignment
 * that is named, and up to three under the default, which is balanced
 * where possible (generateBalancedWherePossible()). Every attempt has a
 * ledger of its own (RoundRobinSearchLedger), which holds its allowance of
 * events, what it spent, and what stopped each of its searches, and the
 * failures of the searches say what they came to from it. What an attempt
 * hands to the next (the events spent and whether the schedule in hand
 * came from a backtracking search) is handed over when the next one's
 * ledger is made.
 *
 * RoundRobinScheduler has the contract; docs/design/backtracking-generation.md
 * the searches and their bounds.
 *
 * @internal Not public API: the generation RoundRobinScheduler runs.
 */
final class RoundRobinGenerationRun
{
    /** @var array<int, string> Participant IDs receiving a bye, keyed by round number */
    private array $roundByes = [];

    /**
     * The shuffles the randomizer has given this schedule() call, each as
     * the order it puts the positions of a list in. Kept so that a second
     * run of generation in the call reads the shuffles the first one read
     * (shuffled()).
     *
     * @var array<int, list<int>>
     */
    private array $draws = [];

    /**
     * The index in $draws of the shuffle the next layout is laid out from.
     */
    private int $drawCursor = 0;

    /**
     * True while the default of the options generates with balanced roles:
     * a failure there is followed by the roles the generator proposes and
     * never reaches the caller. So no failure is analysed, and a rotated
     * order stops at the first event the constraints reject.
     */
    private bool $failureIsNeverShown = false;

    /**
     * The ledger of the attempt under way: its allowance of events, what it
     * has spent, and what stopped its searches. Every attempt starts with a
     * ledger of its own (generateWithRoleAssignment()).
     */
    private RoundRobinSearchLedger $ledger;

    /**
     * True while generating a rotation attempt whose failure the retry loop
     * will discard, under constraints that cannot tell whether they were
     * asked (ConstraintPurity): such an attempt's exception is never seen by
     * a caller, so analyzeFailure() does not build the report it would carry.
     */
    private bool $failureWillBeDiscarded = false;

    /**
     * What the last analysis that was not built would have been built from:
     * the participants and the events of the attempt. A failure that is
     * followed by a search of roles is analysed only when the search fails
     * too, and then from this.
     *
     * @var array{array<Participant>, array<Event>}|null
     */
    private ?array $unanalysedFailure = null;

    /**
     * Whether the rotations of the attempt under way are followed, when they
     * all fail, by a search of the roles of the first leg: the role
     * assignment states a rule. The failures of the rotations then leave
     * what they say about the first leg to the failure of that search.
     */
    private bool $aRoleSearchFollows = false;

    /**
     * Whether the first event the constraints rejected in the rotation
     * being generated was rejected by a constraint that reads no position
     * of an event (aConstraintThatIgnoresRolesRejects()); null until an
     * event is rejected. Every event before the first rejected one is in
     * place, so such a rejection is one that no choice of roles lifts: the
     * layout has no roles to search for.
     */
    private ?bool $firstRejectionIgnoresRoles = null;

    /**
     * The rotations of this schedule() call, by their number, whose layout
     * a search of roles need not be made for (see
     * $firstRejectionIgnoresRoles).
     *
     * @var array<int, true>
     */
    private array $rotationsWithoutRoles = [];

    /**
     * The rotations, by their number, that the round-parity run of the
     * default need not lay out: the balanced run of the same schedule()
     * call found that a constraint which reads no position rejects an
     * event in that layout whatever the roles ($rotationsWithoutRoles of
     * that run). Empty outside that run.
     *
     * @var array<int, true>
     */
    private array $rotationsThatFailWhateverTheRoles = [];

    /**
     * Whether the round-parity run of the default, under constraints that
     * read the events of a candidate's own participants only
     * (ConstraintPurity::readsOwnEventsOnly()), builds no failure analysis
     * for a rotated order it goes on from. The failure it reports is that of
     * the last order, analysed once, as under RoundParityRoleAssignment.
     */
    private bool $rotatedOrdersAreAnalysedOnce = false;

    /**
     * How many pairings of the leg being generated the leg strategy
     * returned no event for. Counted so that a leg left short by its
     * strategy is not reported as one left short by constraints.
     */
    private int $pairingsWithoutEvent = 0;

    /**
     * The first leg of the layout being generated, as the circle method
     * laid it out and before any role assignment: the rounds of seatings,
     * the bye seating included. Every later leg of the layout is derived
     * from it, so that a leg laid out from a shuffled field is followed by
     * legs of the same pairings in the same rounds.
     *
     * @var list<list<array{0: Participant|null, 1: Participant|null}>>
     */
    private array $firstLegLayout = [];

    /**
     * The constraint rejections recorded for the layout the run is on, or
     * for the failure it ends with.
     */
    private ConstraintViolationCollector $violationCollector;

    /**
     * Whether the leg strategy states the roles of the later legs as
     * preferences (LegPlanContribution::$rolesArePreferences).
     */
    private readonly bool $rolesArePreferences;

    /**
     * @param array<Participant> $participants As given to schedule(), validated
     * @param RoundRobinPlan $plan The plan of the call, built from $contribution
     * @param LegPlanContribution $contribution What the leg strategy of the options contributed to the plan
     */
    public function __construct(
        private readonly ?ConstraintSet $constraints,
        private readonly ?Randomizer $randomizer,
        private readonly array $participants,
        private readonly RoundRobinOptions $options,
        private readonly RoundRobinPlan $plan,
        private readonly LegPlanContribution $contribution
    ) {
        $this->rolesArePreferences = $contribution->rolesArePreferences;
        $this->violationCollector = new ConstraintViolationCollector();
        $this->ledger = new RoundRobinSearchLedger();
    }

    /**
     * Generate the events of the call, under the role assignment of the
     * options.
     *
     * @return array{array<Event>, array<int, string>, RoleFallback|null} The events, the ID of the
     *                                                                       participant sitting out by
     *                                                                       round number in round order,
     *                                                                       and why the roles are not
     *                                                                       balanced under the default
     * @throws IncompleteScheduleException As RoundRobinScheduler::schedule() states
     * @throws InvalidConfigurationException When the leg strategy reports the configuration
     *                                       unsatisfiable when asked for its plan again, or the role
     *                                       assignment changes more than roles
     */
    public function generate(): array
    {
        $roleAssignment = $this->options->roleAssignment;
        $fallback = null;

        if ($roleAssignment instanceof BalancedWherePossibleRoleAssignment) {
            [$allEvents, $fallback] = $this->generateBalancedWherePossible($roleAssignment);
        } else {
            $allEvents = $this->generateWithRoleAssignment($this->options->strategy, $roleAssignment, new RoundRobinSearchLedger());
        }
        ksort($this->roundByes);

        return [$allEvents, $this->roundByes, $fallback];
    }

    /**
     * The constraint rejections the run recorded: those of the failure it
     * ended with, or those left of the layout its schedule came from.
     */
    public function violationCollector(): ConstraintViolationCollector
    {
        return $this->violationCollector;
    }

    /**
     * Record a constraint violation for the layout under way.
     */
    private function recordViolation(ConstraintViolation $violation): void
    {
        $this->violationCollector->recordViolation($violation);
    }

    /**
     * Start the violations again: those recorded so far stay with the
     * failures that carry them.
     */
    private function clearViolations(): void
    {
        $this->violationCollector = new ConstraintViolationCollector();
    }

    /**
     * Generate the events under one role assignment, held to it: the
     * rotated orders with the roles it gives, then, where it states a rule,
     * the roles of the first leg searched within that rule in the same
     * layouts, then the backtracking search where that is asked for.
     *
     * This is one attempt, and $ledger is its own: it holds the allowance
     * of the attempt and what it spent, and records what stopped each of
     * its searches. The caller reads it afterwards.
     *
     * @param LegStrategyInterface $strategy The leg strategy of the options, or a clone of it
     * @param array{failure: IncompleteScheduleException, drawCursor: int, withoutRoles: bool}|null $firstLayoutAlreadyTried
     *        The first rotated order where it was laid out before, to the same end: its failure,
     *        the cursor of the shuffles after it, and whether a constraint that reads no position
     *        rejected its first rejected event. The rotated orders then begin at the second
     * @return array<Event>
     * @throws IncompleteScheduleException When none of them completes the schedule
     * @throws InvalidConfigurationException When the role assignment changes more than roles
     */
    private function generateWithRoleAssignment(
        LegStrategyInterface $strategy,
        RoleAssignmentInterface $roleAssignment,
        RoundRobinSearchLedger $ledger,
        ?array $firstLayoutAlreadyTried = null
    ): array {
        $this->ledger = $ledger;
        $rule = $this->constraints instanceof ConstraintSet ? $roleAssignment->rule() : null;

        try {
            return $this->generateScheduleWithRetries(
                $strategy,
                $roleAssignment,
                $rule instanceof ConstraintInterface,
                RoundRobinSearchLedger::MAX_GENERATION_ATTEMPTS,
                $firstLayoutAlreadyTried['failure'] ?? null,
                $firstLayoutAlreadyTried['withoutRoles'] ?? false
            );
        } catch (IncompleteScheduleException $greedyFailure) {
            // The roles the role assignment gave were rejected in every
            // layout. Where it states a rule, other roles within that rule
            // are looked for in the same layouts before anything else is.
            $failure = $greedyFailure;

            if ($rule instanceof ConstraintInterface) {
                try {
                    return $this->generateWithRolesSearched($strategy, $roleAssignment, $rule, $greedyFailure);
                } catch (IncompleteScheduleException $roleFailure) {
                    $failure = $roleFailure;
                }
            }

            if (!$this->options->backtracking) {
                throw $failure;
            }

            $stepBudget = BacktrackingRoundRobinGenerator::STEP_BUDGET;
            $left = $ledger->left();
            if ($left !== null) {
                // A schedule is in hand. Where a rotated order gave it, no
                // backtracking search is made for balanced roles: the
                // schedule needed none. Where a backtracking search gave
                // it, another is made for a balanced first leg, with what
                // is left of the events that may still be put to the
                // constraints as its step budget.
                $stepBudget = min($stepBudget, $left);
                if ($stepBudget <= 0 || !$ledger->scheduleInHandWasSearchedFor()) {
                    $ledger->cutShort();

                    throw $failure;
                }
            }

            $ledger->recordBacktrackingSearchBegun($stepBudget);

            return $this->generateWithBacktracking($strategy, $failure, $roleAssignment, $rule, $stepBudget);
        }
    }

    /**
     * Generate the events under the default of the options
     * (BalancedWherePossibleRoleAssignment): with balanced roles where a
     * schedule with them is found, and otherwise with the roles the
     * generator proposes, as RoundParityRoleAssignment gives them.
     *
     * The order of the attempts depends on what the search of roles can
     * know about the constraints (ConstraintPurity::readsOwnEventsOnly()).
     *
     * Constraints it reasons about exactly (the library's own classes in a
     * ConstraintSet, or none):
     *
     * 1. Everything BalancedRoleAssignment does when it is named: the
     *    balanced roles as given in every rotated order, the roles of the
     *    first leg searched within the balance in those layouts, and the
     *    backtracking search where it is asked for. A schedule found here
     *    is returned, and is the one BalancedRoleAssignment gives.
     * 2. Everything RoundParityRoleAssignment does when it is named. A
     *    schedule found here is returned with the reason step 1 ended on;
     *    a failure here is the failure of the call. One thing is left out
     *    that changes neither: a rotated order that step 1 found to fail
     *    for who meets whom and when, whatever the roles, is not laid out
     *    again, unless it is the last one, whose failure is reported.
     *    Under a leg strategy that draws nothing is left out: a layout
     *    takes draws for its later legs, and the layouts after one that
     *    was passed over would have other draws than they have under
     *    RoundParityRoleAssignment.
     *
     * Any other constraints (a closure, a metadata rule, a class of the
     * caller's). The search goes back one event at a time for these, and
     * can spend its whole allowance without a result, so the roles the
     * generator proposes are tried before it:
     *
     * 1. The balanced roles as given, in the first layout only. A schedule
     *    is returned.
     * 2. Everything RoundParityRoleAssignment does when it is named. Its
     *    schedule, or its failure, is kept.
     * 3. Everything BalancedRoleAssignment does when it is named, from the
     *    first layout again. With no schedule in hand it has the bounds it
     *    always has. With one in hand it is held to 4,000 events put to the
     *    constraints (RoundRobinSearchLedger::ROLE_SEARCH_ATTEMPTS_WITH_A_SCHEDULE_IN_HAND),
     *    the search of later legs whose roles are preferences included, of
     *    which a backtracking search has what is left as its step budget,
     *    and is made only where the schedule in hand came from a
     *    backtracking search too. The first layout is the one of step 1,
     *    and it is not laid out again where it would end as it did there:
     *    under a leg strategy that draws nothing, or a ShuffledLegStrategy
     *    built from a seed, whose draws for that layout are kept while
     *    step 2 draws from a clone. Its failure and the events it put to
     *    the constraints then stand for it, and step 3 begins at the second
     *    rotated order, with the shuffle and the draws that order has under
     *    BalancedRoleAssignment, named. Where the first layout spent more
     *    than the 4,000, step 3 therefore asks nothing. Nothing else is
     *    left out, so what the
     *    search does within the bound is what it does under
     *    BalancedRoleAssignment: a rule that fixes roles is solved, and a
     *    limit on what a participant did before is searched for one event
     *    at a time as far as the bound goes. A schedule found here is
     *    returned, and is the one BalancedRoleAssignment gives.
     * 4. The schedule of step 2 with the reason step 3 ended on, or the
     *    failure of step 2.
     *
     * So the call fails only where RoundParityRoleAssignment fails, with
     * its failure. No failure of the balanced attempts reaches the caller,
     * so none is analysed, and a rotated order is left at the first event
     * the constraints reject.
     *
     * Every step is an attempt with a ledger of its own. Step 3 is handed
     * what it needs of the two before it when its ledger is made: the
     * events step 1 put to the constraints in a first layout it does not
     * lay out again, and whether the schedule of step 2 came from a
     * backtracking search.
     *
     * Every run starts where a call starts: the shuffles of a randomizer
     * are those the call drew first (shuffled()), and a leg strategy that
     * draws is asked for its plan again, which starts the draws of a seed
     * again. One that holds a randomizer of its own cannot be started
     * again, and draws on; nor can a class of the caller's be cloned, so
     * under either the first layout is laid out again in step 3. Step 3,
     * where it goes on from the first layout of step 1, goes on from where
     * that layout left the shuffles and the draws.
     *
     * @return array{array<Event>, RoleFallback|null} The events, and why their roles are not balanced
     * @throws IncompleteScheduleException When the roles the generator proposes do not complete the schedule
     *                                     either: the failure RoundParityRoleAssignment gives
     * @throws InvalidConfigurationException When the leg strategy reports the configuration unsatisfiable
     *                                       when asked for its plan again
     */
    private function generateBalancedWherePossible(BalancedWherePossibleRoleAssignment $balanced): array
    {
        $strategy = $this->options->strategy;
        $contribution = $this->contribution;
        $roundParity = new RoundParityRoleAssignment();

        if (ConstraintPurity::readsOwnEventsOnly($this->constraints)) {
            $this->failureIsNeverShown = true;
            $balancedRun = new RoundRobinSearchLedger();
            try {
                return [$this->generateWithRoleAssignment($strategy, $balanced, $balancedRun), null];
            } catch (IncompleteScheduleException) {
                $reason = $balancedRun->stoppedAtABound() ? RoleFallback::SearchStoppedAtBound : RoleFallback::NoBalancedRoles;
            } finally {
                $this->failureIsNeverShown = false;
            }

            $this->startOver($strategy);
            // A rotated order in which a constraint that reads no position
            // rejected the first event to be rejected fails with any roles:
            // the round-parity run has the same layouts, and is spared them.
            // Not under a leg strategy that draws: a layout that is not laid
            // out takes no draws for its later legs, and the layouts after
            // it would then have other draws than RoundParityRoleAssignment
            // gives them, named.
            $this->rotationsThatFailWhateverTheRoles = $contribution->requiresRandomization ? [] : $this->rotationsWithoutRoles;
            // The constraints read the events of a candidate's own participants
            // and nothing else, so a rotated order that is gone on from is not
            // analysed here either, as it is not while the balanced roles are
            // searched: the failure of the call carries the one analysis
            $this->rotatedOrdersAreAnalysedOnce = true;

            try {
                return [$this->generateWithRoleAssignment($strategy, $roundParity, new RoundRobinSearchLedger()), $reason];
            } finally {
                $this->rotationsThatFailWhateverTheRoles = [];
                $this->rotatedOrdersAreAnalysedOnce = false;
            }
        }

        // Whether the draws of the leg strategy in the first layout can be
        // kept for step 3 while step 2 draws from the start: a strategy
        // that draws nothing, or a ShuffledLegStrategy built from a seed,
        // whose clone draws from the seed again (one that holds a
        // randomizer shares it with its clone)
        $firstLayoutCanBeKept = !$contribution->requiresRandomization
            || ($strategy instanceof ShuffledLegStrategy && $strategy->seed !== null);
        $firstLayout = null;
        $firstLayoutSpent = 0;
        $this->failureIsNeverShown = true;
        $this->ledger = new RoundRobinSearchLedger();
        try {
            return [$this->generateScheduleWithRetries($strategy, $balanced, true, 1), null];
        } catch (IncompleteScheduleException $exception) {
            // The roles the generator proposes are tried next
            if ($firstLayoutCanBeKept) {
                $firstLayout = [
                    'failure' => $exception,
                    'drawCursor' => $this->drawCursor,
                    'withoutRoles' => isset($this->rotationsWithoutRoles[0]),
                ];
                $firstLayoutSpent = $this->ledger->spent();
            }
        } finally {
            $this->failureIsNeverShown = false;
        }

        // Step 2 draws what RoundParityRoleAssignment, named, draws. Where
        // the first layout is kept for step 3, a strategy that draws is
        // left where that layout left it, and step 2 draws from a clone
        $roundParityStrategy = $firstLayout !== null && $contribution->requiresRandomization ? clone $strategy : $strategy;
        $this->startOver($roundParityStrategy);
        $inHand = null;
        $byesInHand = [];
        $roundParityFailure = null;
        $roundParityRun = new RoundRobinSearchLedger();
        try {
            $inHand = $this->generateWithRoleAssignment($roundParityStrategy, $roundParity, $roundParityRun);
            $byesInHand = $this->roundByes;
        } catch (IncompleteScheduleException $exception) {
            $roundParityFailure = $exception;
        }

        $this->failureIsNeverShown = true;
        $allowance = $inHand === null ? null : RoundRobinSearchLedger::ROLE_SEARCH_ATTEMPTS_WITH_A_SCHEDULE_IN_HAND;
        if ($firstLayout === null) {
            $this->startOver($strategy);
        } else {
            // The first rotated order of step 3 is the layout step 1 laid
            // out, and would end as it did: it is not laid out again. What
            // it put to the constraints counts against the allowance, as it
            // would if it were, and step 3 goes on from the second rotated
            // order with the shuffles and the draws that order has under
            // BalancedRoleAssignment, named.
            $this->drawCursor = $firstLayout['drawCursor'];
        }
        $balancedRun = new RoundRobinSearchLedger($allowance, $firstLayoutSpent, $roundParityRun->backtrackingSearchRan());
        try {
            return [$this->generateWithRoleAssignment($strategy, $balanced, $balancedRun, $firstLayout), null];
        } catch (IncompleteScheduleException) {
            $reason = $balancedRun->fallbackReason();
        } finally {
            $this->failureIsNeverShown = false;
        }

        if ($roundParityFailure instanceof IncompleteScheduleException) {
            // The failure of the call, with the rejections recorded on the
            // way to it and not those of the balanced attempts since
            $this->violationCollector = $roundParityFailure->getViolationCollector();

            throw $roundParityFailure;
        }

        // $inHand is a schedule here: the attempt returned one or threw.
        // The violations of the balanced attempts since would be stale
        // diagnostics on it.
        $this->roundByes = $byesInHand;
        $this->clearViolations();

        return [$inHand ?? [], $reason];
    }

    /**
     * Put what a run of generation reads back to where a schedule() call
     * starts, so that the run gives what a call with its role assignment
     * named gives: the shuffles of a randomizer are read from the first one
     * the call drew, and a leg strategy that draws is asked for its plan
     * again (a ShuffledLegStrategy built from a seed starts its draws again
     * there). The plan of the call stands.
     *
     * @param LegStrategyInterface $strategy The leg strategy of the run: the one of the options, or a clone of it
     * @throws InvalidConfigurationException When the leg strategy now reports the configuration unsatisfiable
     */
    private function startOver(LegStrategyInterface $strategy): void
    {
        $this->drawCursor = 0;

        if ($this->contribution->requiresRandomization) {
            self::legContribution($this->constraints, $this->participants, $this->options->legs, $strategy);
        }
    }

    /**
     * Ask the leg strategy for its contribution to the plan, failing
     * loudly when it reports the configuration unsatisfiable.
     *
     * @param array<Participant> $participants
     * @throws InvalidConfigurationException
     */
    public static function legContribution(
        ?ConstraintSet $constraints,
        array $participants,
        int $legs,
        LegStrategyInterface $strategy
    ): LegPlanContribution {
        $contribution = $strategy->planLegs(
            $participants,
            $legs,
            $constraints ?? ConstraintSet::create()->build()
        );

        if ($contribution->unsatisfiableReasons !== []) {
            throw new InvalidConfigurationException(
                'Leg strategy cannot satisfy the requested configuration: '
                    . implode(' | ', $contribution->unsatisfiableReasons),
                [
                    'strategy' => $strategy::class,
                    'unsatisfiable_reasons' => $contribution->unsatisfiableReasons,
                    'warnings' => $contribution->warnings,
                ],
                reason: InvalidConfigurationReason::UnsatisfiableLegStrategy,
                requirements: InvalidConfigurationException::ROUND_ROBIN_REQUIREMENTS
            );
        }

        return $contribution;
    }

    /**
     * Generate the schedule, retrying with rotated participant orderings when
     * constraints reject the pairings implied by a particular order.
     *
     * The circle method fixes which pairings share a round purely by list
     * order, so a constraint can reject one ordering while another ordering
     * yields a complete schedule (e.g. seed protection failing only because
     * two seeds happen to meet in an early round). Attempts are deterministic
     * rotations of the input order and bounded, so genuinely unsatisfiable
     * configurations still fail with the diagnostics of the last attempt.
     * The failure analysis probes every missing pairing in every round and
     * costs far more than the attempt itself, so it is built once, for the
     * attempt whose exception is thrown, and not for the ones discarded here.
     *
     * That holds for a constraint set ConstraintPurity knows. The analysis
     * asks the constraints about pairings the attempt never tried, so a
     * constraint of the caller's that keeps state, or that throws for a
     * pairing it cannot judge, answers the next attempt differently once it
     * has been through an analysis. For such a set every attempt is still
     * analysed, as it always was, and the result is what it always was.
     *
     * Where a search of roles follows the last attempt (the role assignment
     * states a rule), that attempt's failure is not what the caller sees
     * either, unless the search fails too. For a set whose constraints read
     * the events of a candidate's own participants and nothing else
     * (ConstraintPurity::readsOwnEventsOnly(), which adds the role limit
     * that holds a role extractor to the sets above), no attempt is then
     * analysed here: what the last one would have been analysed from is
     * kept (analysisOfTheLastAttempt()), and the analysis is built once, if
     * the search fails. The limits on roles are the constraints such a
     * search is for, and an analysis of every rotated order of a league
     * costs seconds that a schedule the search finds should not pay.
     *
     * @param bool $aRoleSearchFollows Whether a failure here is followed by a search of first-leg roles
     * @param IncompleteScheduleException|null $failureOfTheFirstOrder The failure of the first rotated order where it
     *                                                                 was laid out before, to the same end: the
     *                                                                 rotated orders then begin at the second
     * @param bool $firstOrderWithoutRoles Whether a constraint that reads no position rejected the first rejected
     *                                     event of that order
     * @return array<Event>
     * @throws IncompleteScheduleException When no ordering produces a complete schedule
     * @throws InvalidConfigurationException When the role assignment changes more than roles
     */
    private function generateScheduleWithRetries(
        LegStrategyInterface $strategy,
        RoleAssignmentInterface $roleAssignment,
        bool $aRoleSearchFollows,
        int $attemptLimit = RoundRobinSearchLedger::MAX_GENERATION_ATTEMPTS,
        ?IncompleteScheduleException $failureOfTheFirstOrder = null,
        bool $firstOrderWithoutRoles = false
    ): array {
        $participants = array_values($this->participants);
        $maxAttempts = $this->constraints === null
            ? 1
            : min(count($participants), RoundRobinSearchLedger::MAX_GENERATION_ATTEMPTS, $attemptLimit);

        $discardedFailuresNeedNoAnalysis = ConstraintPurity::isKnown($this->constraints) || $this->rotatedOrdersAreAnalysedOnce;
        $analysisWaitsForTheSearch = $aRoleSearchFollows && ConstraintPurity::readsOwnEventsOnly($this->constraints);
        $this->unanalysedFailure = null;
        $this->aRoleSearchFollows = $aRoleSearchFollows;
        $this->rotationsWithoutRoles = [];
        $lastFailure = null;
        $firstAttempt = 0;

        if ($failureOfTheFirstOrder instanceof IncompleteScheduleException) {
            // The first rotated order was laid out before, to the same
            // end: its failure stands for it here
            $lastFailure = $failureOfTheFirstOrder;
            if ($firstOrderWithoutRoles) {
                $this->rotationsWithoutRoles[0] = true;
            }
            $firstAttempt = 1;
        }

        for ($attempt = $firstAttempt; $attempt < $maxAttempts; ++$attempt) {
            if ($lastFailure instanceof IncompleteScheduleException && $this->ledger->isSpent()) {
                // A schedule is in hand, and the events that may still be
                // put to the constraints for balanced roles are spent
                $this->ledger->cutShort();

                throw $lastFailure;
            }

            if (isset($this->rotationsThatFailWhateverTheRoles[$attempt]) && $attempt < $maxAttempts - 1) {
                // The balanced run of the default showed that this layout
                // fails for who meets whom and when. It is not laid out
                // again, unless it is the last: the failure of the last
                // rotated order is the failure of the call. Its shuffle is
                // passed over, so that the next layout has its own.
                if ($this->randomizer instanceof Randomizer) {
                    ++$this->drawCursor;
                }

                continue;
            }

            $ordered = $attempt === 0
                ? $participants
                : [...array_slice($participants, $attempt), ...array_slice($participants, 0, $attempt)];

            // Reset diagnostics so a successful retry does not report stale
            // violations, and a failure reports only the final attempt.
            $this->clearViolations();
            $this->failureWillBeDiscarded = $analysisWaitsForTheSearch
                || ($discardedFailuresNeedNoAnalysis && $attempt < $maxAttempts - 1);
            $this->firstRejectionIgnoresRoles = $aRoleSearchFollows ? null : false;

            try {
                return $this->generateIntegratedSchedule($ordered, $strategy, $roleAssignment);
            } catch (IncompleteScheduleException $exception) {
                if ($this->theFirstRejectionIgnoredRoles()) {
                    $this->rotationsWithoutRoles[$attempt] = true;
                }
                $lastFailure = $exception;
                if ($attempt === $maxAttempts - 1) {
                    throw $exception;
                }
            } finally {
                $this->failureWillBeDiscarded = false;
            }
        }

        // Not reached: there is at least one attempt, and the last one
        // returns or rethrows (where the first rotated order is taken as
        // tried there are two or more: constraints and two participants)
        throw new InvariantViolationException('Schedule generation loop must return or throw');
    }

    /**
     * Generate the schedule after every layout failed with the roles the
     * role assignment gave it, for a role assignment that states a rule:
     * the same layouts again, one rotated participant order after the
     * other, each with the roles of its first leg searched within that
     * rule (searchRolesWithinRule()).
     *
     * The pairings and their rounds stay those of the circle method. One
     * allowance of rejected roles (LegRoleSearch::REJECTION_LIMIT) serves
     * the searches of all the layouts together, so that a schedule that
     * cannot be completed pays for one search at most, and not for one in
     * every layout.
     *
     * With a randomizer every layout is laid out from a new shuffle, as
     * the layouts of the attempts before were.
     *
     * What the search came to is recorded in the ledger of the attempt,
     * and the failure says it from there.
     *
     * @return list<Event>
     * @throws IncompleteScheduleException When no layout has roles within the rule that the constraints
     *                                     accept, or the search stopped at its bound
     * @throws InvalidConfigurationException When the role assignment changes more than roles
     */
    private function generateWithRolesSearched(
        LegStrategyInterface $strategy,
        RoleAssignmentInterface $roleAssignment,
        ConstraintInterface $rule,
        IncompleteScheduleException $greedyFailure
    ): array {
        $plan = $this->plan;
        $ledger = $this->ledger;
        $participants = array_values($this->participants);
        $layouts = min(count($participants), RoundRobinSearchLedger::MAX_GENERATION_ATTEMPTS);
        $roundsPerLeg = $plan->getRoundsPerLeg();
        $legs = $plan->getLegs();
        // Where a schedule is in hand, the search has what is left of the
        // events that may still be put to the constraints, if that is less
        $allowance = ['rejections' => LegRoleSearch::REJECTION_LIMIT, 'attempts' => $ledger->roleSearchAttempts()];
        if ($allowance['attempts'] <= 0) {
            $ledger->cutShort();

            throw $greedyFailure;
        }
        $stoppedAtABound = false;

        for ($attempt = 0; $attempt < $layouts; ++$attempt) {
            if (!$this->randomizer instanceof Randomizer && isset($this->rotationsWithoutRoles[$attempt])) {
                // The same layout as the rotation of that number, which
                // failed for who meets whom and when: no roles change that.
                // With a randomizer the layout is a new shuffle, and is
                // looked at for itself.
                $ledger->recordLayoutRejectedWhateverTheRoles();
                continue;
            }

            $ordered = $attempt === 0
                ? $participants
                : [...array_slice($participants, $attempt), ...array_slice($participants, 0, $attempt)];

            $seats = $ordered;
            if (count($seats) % 2 !== 0) {
                $seats[] = null; // null represents "bye"
            }
            if ($this->randomizer instanceof Randomizer) {
                $seats = $this->shuffleParticipants($seats);
            }
            $layout = $this->circleLayout($seats);

            $outcome = $this->searchRolesWithinRule(
                $layout,
                $ordered,
                $strategy,
                $roleAssignment,
                $rule,
                false,
                PHP_INT_MAX,
                $allowance
            );

            if ($outcome['events'] !== null) {
                $this->roundByes = [];
                foreach ($layout as $index => $seatings) {
                    foreach ($seatings as [$first, $second]) {
                        $sittingOut = $first === null ? $second : ($second === null ? $first : null);
                        if ($sittingOut === null) {
                            continue;
                        }
                        for ($leg = 1; $leg <= $legs; ++$leg) {
                            $this->roundByes[(($leg - 1) * $roundsPerLeg) + $index + 1] = $sittingOut->getId();
                        }
                    }
                }

                // The schedule is complete: the violations of the attempts
                // before it would be stale diagnostics.
                $this->clearViolations();

                return $outcome['events'];
            }

            if ($outcome['slot'] !== null) {
                // The leg strategy returned no event for a pairing: other
                // roles do not give it one, and the failure that says so
                // is the one already at hand.
                throw new IncompleteScheduleException(
                    $greedyFailure->getExpectedEventCount(),
                    $greedyFailure->getActualEventCount(),
                    $this->violationCollector,
                    $plan,
                    $participants,
                    $greedyFailure->getMessage(),
                    0,
                    $greedyFailure->getPrevious(),
                    $greedyFailure->getAnalysis() ?? $this->analysisOfTheLastAttempt()
                );
            }

            $stoppedAtABound = $stoppedAtABound || $outcome['stopped'];
        }

        $ledger->recordSearchEnd($stoppedAtABound);
        if ($ledger->isBounded()) {
            $ledger->leave($allowance['attempts']);
            if ($stoppedAtABound) {
                $ledger->cutShort();
            }
        }

        // The message is the one of the last layout with the roles the role
        // assignment gave it, followed by what the search of roles came to.
        // The violations in the collector are those of that layout, and
        // they name the constraint that rejected its roles.
        throw new IncompleteScheduleException(
            $plan->getExpectedEventCount(),
            $greedyFailure->getActualEventCount(),
            $this->violationCollector,
            $plan,
            $participants,
            $greedyFailure->getMessage() . ' ' . $ledger->describeFirstLegRoleSearchFailure($layouts, $roleAssignment),
            0,
            $greedyFailure,
            $greedyFailure->getAnalysis() ?? $this->analysisOfTheLastAttempt()
        );
    }

    /**
     * Search the roles of one layout within the rule the role assignment
     * states, in three steps. Each ends the search when it finds a
     * schedule.
     *
     * 1. The role assignment is asked, and its roles are put to the
     *    constraints in order, the legs after the first as the leg strategy
     *    derives them. Where an event is rejected by a constraint that may
     *    read anything (a closure, a metadata rule, a class of the
     *    caller's), the first-leg seating it comes from is reversed and
     *    fixed, and the role assignment is asked again, with the fixed
     *    seatings in its context (RoleAssignmentContext), for roles that
     *    keep them. This goes on until the constraints accept every event,
     *    or a seating is rejected both ways round, or the role assignment
     *    gives a leg that reverses a fixed seating or that it would not
     *    itself keep. It is exact, and costs one pass over the events for
     *    each seating fixed, where such a constraint fixes the roles of
     *    single pairings whatever else is played: the usual reason to write
     *    one about roles. A rejection by a constraint the library knows to
     *    read the roles a participant had before (the two role constraints)
     *    is not a fixed seating, and ends this step. The events of every
     *    pass count against the caller's allowance of events, so a
     *    constraint that fixes seatings by the hundred in every layout ends
     *    at the bound too: a pass that the allowance stops ends the search
     *    of the layout, and says that a bound stopped it.
     * 2. Where seatings were fixed: the roles of the first leg are searched
     *    (LegRoleSearch) from the roles the role assignment gave last, with
     *    the fixed seatings held and every other event free to be reversed,
     *    each choice held to the rule.
     * 3. The roles of the first leg are searched from the roles the role
     *    assignment gave first, with every event free. This is the step
     *    that shows that no roles exist, when it ends without a bound
     *    stopping it.
     *
     * All three steps are bounded: by the attempts allowed here and the
     * events left of the caller's allowance, and the two searches by the
     * rejected roles left of it as well.
     *
     * @param list<list<array{0: Participant|null, 1: Participant|null}>> $proposal The first leg as laid out, with
     *                                                                              the roles proposed for it
     * @param array<Participant> $field The field in the order the layout was made from
     * @param int $attemptLimit Events that may be put to the constraints, replays included
     * @param array{rejections: int, attempts: int} $allowance The rejected roles that the two searches may
     *                                                         still spend, and the events that the three
     *                                                         steps may still put to the constraints;
     *                                                         lowered by what they spend
     * @return array{
     *     events: list<Event>|null,
     *     steps: int,
     *     stopped: bool,
     *     slot: array{leg: int, round: int, pairing: array<Participant>, event?: Event, source?: int, fixed?: bool}|null,
     *     furthestEvents: list<Event>,
     *     furthestRejections: list<array{Event, SchedulingContext}>
     * } The events of every leg, or null; the events put to the constraints; whether a bound stopped a
     *   search; the slot the leg strategy returned no event for; and where the last search was furthest on
     * @throws InvalidConfigurationException When the role assignment changes more than roles
     */
    private function searchRolesWithinRule(
        array $proposal,
        array $field,
        LegStrategyInterface $strategy,
        RoleAssignmentInterface $roleAssignment,
        ConstraintInterface $rule,
        bool $contextHoldsOwnRound,
        int $attemptLimit,
        array &$allowance
    ): array {
        $plan = $this->plan;
        $rolesArePreferences = $this->rolesArePreferences;
        $legs = $plan->getLegs();
        $roundsPerLeg = $plan->getRoundsPerLeg();
        $eventsPerLeg = $plan->getEventsPerLeg();
        $start = new SchedulingContext($field, $plan, [], 1);
        $steps = 0;

        $firstRoles = $this->assignedRoles($roleAssignment, $proposal, new RoleAssignmentContext(1, $legs));
        $rounds = $firstRoles;
        /** @var array<string, array{0: int, 1: int}> $fixed */
        $fixed = [];
        $replay = new LegRoleSearch($this->constraints, $strategy, $rolesArePreferences, $contextHoldsOwnRound);

        // One pass for each seating fixed, and a seating is fixed once
        for ($pass = 0; $pass <= $eventsPerLeg; ++$pass) {
            [$legOneEvents, $positions] = $this->eventsOfSeatings($rounds);
            $events = $replay->search(
                $start,
                $this->slotsOfSearchedSchedule($legOneEvents, $legs, $roundsPerLeg, true),
                min($attemptLimit - $steps, $allowance['attempts']),
                LegRoleSearch::REJECTION_LIMIT
            );
            $steps += $replay->attempts();
            $allowance['attempts'] -= $replay->attempts();

            if ($events !== null || $replay->slotWithoutEvent() !== null || $replay->wasStoppedByABound()) {
                return $this->roleSearchResult($events, $replay, $steps);
            }

            $rejected = $replay->furthestSlot();
            if ($rejected !== null && $this->aConstraintThatIgnoresRolesRejects($replay->furthestRejections())) {
                // Rejected for who meets whom and when, which no choice of
                // roles changes in this layout: there is nothing to search
                $this->ledger->recordLayoutRejectedWhateverTheRoles();

                return $this->roleSearchResult(null, $replay, $steps);
            }
            if ($rejected === null || ($rejected >= $eventsPerLeg && $rolesArePreferences)) {
                // The later legs of a strategy of preferences were searched
                // and have no roles: no single seating of the first leg is
                // what the constraints rejected.
                break;
            }
            if ($this->aConstraintOnOwnEventsRejects($replay->furthestRejections())) {
                // The verdict turns on the roles the two participants had
                // before, which is a matter for a search
                break;
            }

            [$round, $position] = $positions[$rejected % $eventsPerLeg];
            $key = $round . ':' . $position;
            if (isset($fixed[$key])) {
                // Rejected both ways round
                break;
            }

            $reversed = $this->withSeatingReversed($rounds, $round, $position);
            $withThisOne = $fixed + [$key => [$round, $position]];
            $answer = $this->assignedRoles($roleAssignment, $reversed, new RoleAssignmentContext(1, $legs, array_values($withThisOne)));

            foreach ($withThisOne as [$fixedRound, $fixedPosition]) {
                if ($answer[$fixedRound][$fixedPosition] !== $reversed[$fixedRound][$fixedPosition]) {
                    break 2;
                }
            }
            if ($this->assignedRoles($roleAssignment, $answer, new RoleAssignmentContext(1, $legs)) !== $answer) {
                // Not a leg the role assignment keeps: the fixed seatings
                // leave it none, or it does not read them
                break;
            }

            $fixed = $withThisOne;
            $rounds = $answer;
        }

        $search = new LegRoleSearch(
            $this->constraints,
            $strategy,
            $rolesArePreferences,
            $contextHoldsOwnRound,
            $rule,
            fn(array $legOne): bool => $this->roleAssignmentKeeps($roleAssignment, $legOne, $legs)
        );
        $last = $replay;
        $stopped = false;

        foreach ([[$rounds, $fixed], [$firstRoles, []]] as $step => [$searchedRounds, $held]) {
            if ($step === 0 && $held === []) {
                // Nothing was fixed: the one search is the free one
                continue;
            }
            if ($allowance['rejections'] <= 0 || $allowance['attempts'] <= 0 || $attemptLimit - $steps <= 0) {
                // Nothing is left of an allowance: the search is not made
                $stopped = true;
                break;
            }

            [$legOneEvents, $positions] = $this->eventsOfSeatings($searchedRounds);
            $heldSlots = [];
            foreach ($positions as $slot => [$round, $position]) {
                if (isset($held[$round . ':' . $position])) {
                    $heldSlots[$slot] = true;
                }
            }

            $events = $search->search(
                $start,
                $this->slotsOfSearchedSchedule($legOneEvents, $legs, $roundsPerLeg, $heldSlots),
                min($attemptLimit - $steps, $allowance['attempts']),
                $allowance['rejections']
            );
            $steps += $search->attempts();
            $allowance['rejections'] -= $search->rejections();
            $allowance['attempts'] -= $search->attempts();
            $last = $search;

            if ($events !== null || $search->slotWithoutEvent() !== null) {
                return $this->roleSearchResult($events, $search, $steps);
            }
            $stopped = $stopped || $search->wasStoppedByABound();
        }

        return ['stopped' => $stopped] + $this->roleSearchResult(null, $last, $steps);
    }

    /**
     * Whether one of the rejected events is rejected by a constraint, taken
     * by itself, whose verdict can depend only on the events of the event's
     * own participants (ConstraintPurity::constraintReadsOwnEventsOnly()):
     * a rejection that other roles of earlier events may lift, as against
     * one that says something about this event's own role and nothing more
     * that the scheduler can know.
     *
     * @param list<array{Event, SchedulingContext}> $rejections
     */
    private function aConstraintOnOwnEventsRejects(array $rejections): bool
    {
        if (!$this->constraints instanceof ConstraintSet) {
            return false;
        }

        foreach ($rejections as [$event, $context]) {
            foreach ($this->constraints->getConstraints() as $constraint) {
                if (ConstraintPurity::constraintReadsOwnEventsOnly($constraint) && !$constraint->isSatisfied($event, $context)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether one of the rejected events is rejected by a constraint, taken
     * by itself, that reads no position of an event
     * (ConstraintPurity::constraintIgnoresRoles()). The events are those
     * of the slot a replay could get no further than, each with every
     * earlier event of the layout in its context: such a constraint rejects
     * the pairing in that round whatever the roles of any of them, so the
     * layout has no roles the constraints accept.
     *
     * @param list<array{Event, SchedulingContext}> $rejections
     */
    private function aConstraintThatIgnoresRolesRejects(array $rejections): bool
    {
        if (!$this->constraints instanceof ConstraintSet) {
            return false;
        }

        foreach ($rejections as [$event, $context]) {
            foreach ($this->constraints->getConstraints() as $constraint) {
                if (ConstraintPurity::constraintIgnoresRoles($constraint) && !$constraint->isSatisfied($event, $context)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the rotation just generated met its first rejection from a
     * constraint that reads no position ($firstRejectionIgnoresRoles, which
     * the generation of the rotation sets).
     */
    private function theFirstRejectionIgnoredRoles(): bool
    {
        return $this->firstRejectionIgnoresRoles === true;
    }

    /**
     * What a search of the roles of one layout came to, as
     * searchRolesWithinRule() returns it.
     *
     * @param list<Event>|null $events
     * @return array{
     *     events: list<Event>|null,
     *     steps: int,
     *     stopped: bool,
     *     slot: array{leg: int, round: int, pairing: array<Participant>, event?: Event, source?: int, fixed?: bool}|null,
     *     furthestEvents: list<Event>,
     *     furthestRejections: list<array{Event, SchedulingContext}>
     * }
     */
    private function roleSearchResult(?array $events, LegRoleSearch $search, int $steps): array
    {
        return [
            'events' => $events,
            'steps' => $steps,
            'stopped' => $search->wasStoppedByABound(),
            'slot' => $search->slotWithoutEvent(),
            'furthestEvents' => $search->furthestEvents(),
            'furthestRejections' => $search->furthestRejections(),
        ];
    }

    /**
     * The events of a leg given as rounds of seatings, in round order, and
     * for each event the round index and position of its seating. A bye
     * seating gives no event.
     *
     * @param list<list<array{0: Participant|null, 1: Participant|null}>> $rounds
     * @return array{list<Event>, list<array{0: int, 1: int}>}
     */
    private function eventsOfSeatings(array $rounds): array
    {
        $events = [];
        $positions = [];
        foreach ($rounds as $index => $seatings) {
            foreach ($seatings as $position => [$first, $second]) {
                if ($first === null || $second === null) {
                    continue;
                }

                $events[] = new Event([$first, $second], new Round($index + 1));
                $positions[] = [$index, $position];
            }
        }

        return [$events, $positions];
    }

    /**
     * The rounds with one seating reversed.
     *
     * @param list<list<array{0: Participant|null, 1: Participant|null}>> $rounds
     * @return list<list<array{0: Participant|null, 1: Participant|null}>>
     */
    private function withSeatingReversed(array $rounds, int $round, int $position): array
    {
        $reversed = [];
        foreach ($rounds as $index => $seatings) {
            $roundSeatings = [];
            foreach ($seatings as $seatingPosition => $seating) {
                $roundSeatings[] = $index === $round && $seatingPosition === $position
                    ? [$seating[1], $seating[0]]
                    : $seating;
            }
            $reversed[] = $roundSeatings;
        }

        return $reversed;
    }

    /**
     * Search for a schedule after the greedy rotations failed: leg 1 via
     * backtracking over round decompositions and roles, later legs derived
     * from leg 1's actual rounds through the leg strategy.
     *
     * The search crosses the boundary of the first leg
     * (docs/design/backtracking-generation.md). For every first leg the
     * generator finds, the roles are searched with the pairings and rounds
     * held (LegRoleSearch): those of the first leg, which every later leg
     * derives from, and those of the later legs where the leg strategy
     * states them as preferences. A first leg that no roles complete is a
     * dead end, and the generator goes on to the next round decomposition,
     * under the one step budget.
     *
     * The search chooses the roles of leg 1 itself, to satisfy the
     * constraints, and what becomes of them depends on the role assignment:
     *
     * - one that states a rule ($rule) has the roles of every first leg the
     *   generator finds searched within that rule (searchRolesWithinRule()),
     *   the first leg included, so a leg that is returned is one the role
     *   assignment keeps, and a first leg with no such roles is a dead end
     *   like any other;
     * - one that states none is asked about every leg the generator finds,
     *   and roles it changes are checked against the constraints again: a
     *   rejection there is a failure. A first leg whose roles the role
     *   search then changed is put to the role assignment too, and is
     *   returned only when the role assignment keeps it as it is.
     *
     * What stopped the search, and what stopped the role search of each
     * first leg, is recorded in the ledger of the attempt, and the failure
     * says it from there (RoundRobinSearchLedger::describeBacktrackingFailure()).
     *
     * @param int $stepBudget The steps of the search: its budget, or what is left of the events the
     *                        default of the options may still spend on balanced roles
     * @return array<Event>
     * @throws IncompleteScheduleException
     * @throws InvalidConfigurationException When the role assignment changes more than roles
     */
    private function generateWithBacktracking(
        LegStrategyInterface $strategy,
        IncompleteScheduleException $greedyFailure,
        RoleAssignmentInterface $roleAssignment,
        ?ConstraintInterface $rule,
        int $stepBudget = BacktrackingRoundRobinGenerator::STEP_BUDGET
    ): array {
        // The greedy final attempt's violations stay in the collector: if
        // the search also fails, callers still get constraint-level
        // diagnostics alongside the search-level message (the greedy
        // failure itself rides along as the previous exception).
        $this->roundByes = [];

        $participants = $this->participants;
        $plan = $this->plan;
        $ledger = $this->ledger;
        $field = $this->shuffled(array_values($participants));

        $roundsPerLeg = $plan->getRoundsPerLeg();
        $legs = $plan->getLegs();
        $roleSearch = new LegRoleSearch($this->constraints, $strategy, $this->rolesArePreferences, true);
        /** @var list<Event> $furthestGenerated */
        $furthestGenerated = [];
        /** @var list<array{Event, SchedulingContext}> $furthestRejections */
        $furthestRejections = [];

        // The roles of one layout: the first leg, each event free to be
        // reversed, and after it every later leg, each event derived from
        // the first-leg event of its pairing as the search then has it.
        $searchRoles = function (array $legOneEvents, int $stepsLeft) use (
            $roleAssignment,
            $field,
            $plan,
            $participants,
            $greedyFailure,
            $strategy,
            $roundsPerLeg,
            $legs,
            $roleSearch,
            $rule,
            $ledger,
            &$furthestGenerated,
            &$furthestRejections
        ): array {
            $legOneEvents = array_values($legOneEvents);

            if ($rule instanceof ConstraintInterface) {
                // The role assignment states a rule: the roles of this
                // layout are searched within it, the first leg included,
                // and a leg the search returns is one it keeps.
                $allowance = ['rejections' => LegRoleSearch::REJECTION_LIMIT, 'attempts' => $stepsLeft];
                $found = $this->searchRolesWithinRule(
                    $this->seatingsOf($this->eventsByRound($legOneEvents)),
                    $field,
                    $strategy,
                    $roleAssignment,
                    $rule,
                    true,
                    $stepsLeft,
                    $allowance
                );
                $steps = $found['steps'];

                if ($found['events'] !== null) {
                    return ['events' => $found['events'], 'steps' => $steps, 'stopped' => false];
                }

                $generated = $found['furthestEvents'];
                $slot = $found['slot'];
                $rejections = $found['furthestRejections'];
                $stoppedByABound = $found['stopped'];
            } else {
                $events = $roleSearch->search(
                    new SchedulingContext($field, $plan, [], 1),
                    $this->slotsOfSearchedSchedule($legOneEvents, $legs, $roundsPerLeg),
                    $stepsLeft,
                    LegRoleSearch::REJECTION_LIMIT
                );
                $steps = $roleSearch->attempts();

                if ($events !== null) {
                    // A first leg the role search changed is put to the role
                    // assignment as the leg it was made from was. One it would
                    // change again is not returned in its place.
                    $searchedLegOne = array_slice($events, 0, count($legOneEvents));
                    if ($searchedLegOne !== $legOneEvents && !$this->roleAssignmentKeeps($roleAssignment, $searchedLegOne, $legs)) {
                        $ledger->recordRolesRefused();

                        return ['events' => null, 'steps' => $steps, 'stopped' => false];
                    }

                    return ['events' => $events, 'steps' => $steps, 'stopped' => false];
                }

                $generated = $roleSearch->furthestEvents();
                $slot = $roleSearch->slotWithoutEvent();
                $rejections = $roleSearch->furthestRejections();
                $stoppedByABound = $roleSearch->wasStoppedByABound();
            }

            if ($slot !== null) {
                // No other first leg is tried: nothing says the strategy
                // would return an event for one, and a strategy that never
                // does would cost the whole budget to find out.
                throw new IncompleteScheduleException(
                    $plan->getExpectedEventCount(),
                    count($generated),
                    $this->violationCollector,
                    $plan,
                    $participants,
                    sprintf(
                        'Backtracking found a first leg, but %s returned no event for %s in round %d of leg %d.',
                        get_debug_type($strategy),
                        implode(' vs ', array_map(static fn(Participant $participant): string => $participant->getId(), $slot['pairing'])),
                        $slot['round'],
                        $slot['leg']
                    ),
                    0,
                    $greedyFailure,
                    $this->analyzeFailure($participants, $generated)
                );
            }

            if (count($generated) >= count($furthestGenerated)) {
                $furthestGenerated = $generated;
                $furthestRejections = $rejections;
            }

            $outOfSteps = $stoppedByABound && $steps >= $stepsLeft;
            $ledger->recordLayoutRoleSearch($stoppedByABound, $outOfSteps);

            return ['events' => null, 'steps' => $steps, 'stopped' => $outOfSteps];
        };

        // The layout the rotations started from, with its roles searched:
        // tried once, after the first leg the generator finds has failed
        // or when it finds none within its budget. A constraint on roles
        // seldom needs other pairings in a round, and the generator comes
        // to the roles of a large field's early rounds last.
        //
        // Where the role assignment states a rule and the field is not
        // shuffled, that search has been made already: it is the first of
        // the layouts whose roles were searched before this search began.
        $circleLayoutTried = $rule instanceof ConstraintInterface && !$this->randomizer instanceof Randomizer;
        /** @var array<string, true> $layoutsTried */
        $layoutsTried = [];
        /** @var array<int, string>|null $circleLayoutByes */
        $circleLayoutByes = null;
        $searchCircleLayout = function (int $stepsLeft) use (
            $field,
            $roleAssignment,
            $roundsPerLeg,
            $legs,
            $searchRoles,
            &$circleLayoutTried,
            &$circleLayoutByes,
            &$layoutsTried
        ): array {
            $circleLayoutTried = true;
            [$legOneEvents, $byes] = $this->circleLayoutLeg($field, $roleAssignment, $legs);

            $layout = $this->layoutKey($legOneEvents);
            if (isset($layoutsTried[$layout])) {
                return ['events' => null, 'steps' => 0, 'stopped' => false];
            }
            $layoutsTried[$layout] = true;

            $outcome = $searchRoles($legOneEvents, $stepsLeft);

            if ($outcome['events'] !== null) {
                $circleLayoutByes = [];
                foreach ($byes as $legRound => $participantId) {
                    for ($leg = 1; $leg <= $legs; ++$leg) {
                        $circleLayoutByes[(($leg - 1) * $roundsPerLeg) + $legRound] = $participantId;
                    }
                }
            }

            return $outcome;
        };

        $completion = function (array $legOneEvents, array $roundByes, int $stepsLeft) use (
            $roleAssignment,
            $field,
            $participants,
            $greedyFailure,
            $legs,
            $rule,
            $searchRoles,
            $searchCircleLayout,
            &$circleLayoutTried,
            &$layoutsTried
        ): array {
            // The generator reaches the same pairings in the same rounds
            // once for every choice of roles the constraints allow the
            // first leg. The role search has been through all of those for
            // a layout it has seen, so the layout is not searched twice.
            $layout = $this->layoutKey($legOneEvents);
            if (isset($layoutsTried[$layout])) {
                return ['events' => null, 'steps' => 0, 'stopped' => false];
            }
            $layoutsTried[$layout] = true;

            if (!$rule instanceof ConstraintInterface) {
                $legOneEvents = $this->reviseSearchedRoles($legOneEvents, $roleAssignment, $field, $participants, $greedyFailure);

                if ($legs === 1) {
                    return ['events' => $legOneEvents, 'steps' => 0, 'stopped' => false];
                }
            }

            $outcome = $searchRoles($legOneEvents, $stepsLeft);
            if ($outcome['events'] !== null || $outcome['stopped'] || $circleLayoutTried) {
                return $outcome;
            }

            $circleOutcome = $searchCircleLayout($stepsLeft - $outcome['steps']);

            return [
                'events' => $circleOutcome['events'],
                'steps' => $outcome['steps'] + $circleOutcome['steps'],
                'stopped' => $circleOutcome['stopped'],
            ];
        };

        $generator = new BacktrackingRoundRobinGenerator($this->constraints, $stepBudget);
        $allEvents = $generator->generateSchedule($field, $plan, $completion);
        $generatorFoundNoLeg = $layoutsTried === [];

        if ($allEvents === null && !$circleLayoutTried && $legs > 1 && $generator->wasBudgetExhausted()) {
            // The generator spent its budget before it found one first
            // leg. The roles of the circle layout are searched all the
            // same, with as many attempts again and within the rejection
            // limit of a role search.
            $allEvents = $searchCircleLayout($stepBudget)['events'];
        }

        if ($allEvents === null) {
            $ledger->recordBacktrackingSearchEnd($generator->wasBudgetExhausted(), $generatorFoundNoLeg ? 0 : count($layoutsTried));
            $ledger->recordSearchEnd($ledger->backtrackingStoppedShort());
            if ($ledger->stoppedAtABound() && $ledger->isBounded()) {
                $ledger->cutShort();
            }

            foreach ($furthestRejections as [$rejected, $rejectedContext]) {
                $this->recordConstraintViolation($rejected, $rejectedContext);
            }

            throw new IncompleteScheduleException(
                $plan->getExpectedEventCount(),
                count($furthestGenerated),
                $this->violationCollector,
                $plan,
                $participants,
                $ledger->describeBacktrackingFailure($strategy, $roleAssignment, $rule instanceof ConstraintInterface),
                0,
                $greedyFailure,
                $this->analyzeFailure($participants, $furthestGenerated)
            );
        }

        $this->roundByes = [];
        if ($circleLayoutByes !== null) {
            $this->roundByes = $circleLayoutByes;
        } else {
            foreach ($generator->getRoundByes() as $legRound => $participantId) {
                for ($leg = 1; $leg <= $legs; ++$leg) {
                    $this->roundByes[(($leg - 1) * $roundsPerLeg) + $legRound] = $participantId;
                }
            }
        }

        // The search succeeded: the greedy attempt's violations would be
        // stale diagnostics on a complete schedule.
        $this->clearViolations();

        return $allEvents;
    }

    /**
     * A key for who meets whom in which round of a leg, whatever the roles
     * and whatever the order of the events: two legs have the same key
     * exactly when they differ in nothing else.
     *
     * @param array<Event> $legEvents
     */
    private function layoutKey(array $legEvents): string
    {
        $meetings = [];
        foreach ($legEvents as $event) {
            $pair = $event->getParticipants();
            $pairKey = PairKey::of($pair[0]->getId(), $pair[1]->getId());
            // Length-prefixed, so that no two lists of keys read the same
            $meetings[] = ($event->getRound()?->getNumber() ?? 0) . ':' . strlen($pairKey) . ':' . $pairKey;
        }
        sort($meetings, SORT_STRING);

        return implode('', $meetings);
    }

    /**
     * The first leg as the circle method lays it out from the field in the
     * order given, with the roles the role assignment gives it and no
     * constraint asked.
     *
     * @param list<Participant> $field
     * @return array{list<Event>, array<int, string>} The events in round order, and the ID of the
     *                                                participant sitting out by round number
     * @throws InvalidConfigurationException When the role assignment changes more than roles
     */
    private function circleLayoutLeg(array $field, RoleAssignmentInterface $roleAssignment, int $legs): array
    {
        $participantList = $field;
        if (count($participantList) % 2 !== 0) {
            $participantList[] = null; // null represents "bye"
        }

        $events = [];
        $byes = [];
        foreach ($this->assignedRoles($roleAssignment, $this->circleLayout($participantList), new RoleAssignmentContext(1, $legs)) as $index => $seatings) {
            $round = $index + 1;
            foreach ($seatings as [$participant1, $participant2]) {
                if ($participant1 === null || $participant2 === null) {
                    $sittingOut = $participant1 ?? $participant2;
                    if ($sittingOut !== null) {
                        $byes[$round] = $sittingOut->getId();
                    }
                    continue;
                }

                $events[] = new Event([$participant1, $participant2], new Round($round));
            }
        }

        return [$events, $byes];
    }

    /**
     * The slots of a schedule whose first leg a backtracking search found:
     * the events of that leg, each free to be reversed, and after them one
     * slot in every later leg for each of them, in the same order.
     *
     * @param list<Event> $legOneEvents The leg's events in round order
     * @param array<int, true>|bool $fixed The events of the first leg that keep the roles they have: all of
     *                                     them, none, or those at these indexes
     * @return list<array{leg: int, round: int, pairing: array<Participant>, event?: Event, source?: int, fixed?: bool}>
     */
    private function slotsOfSearchedSchedule(array $legOneEvents, int $legs, int $roundsPerLeg, array|bool $fixed = false): array
    {
        $slots = [];
        for ($leg = 1; $leg <= $legs; ++$leg) {
            foreach ($legOneEvents as $source => $legOneEvent) {
                $slots[] = $this->slotOfSearchedSchedule(
                    $legOneEvent,
                    $source,
                    $leg,
                    $roundsPerLeg,
                    is_array($fixed) ? isset($fixed[$source]) : $fixed
                );
            }
        }

        return $slots;
    }

    /**
     * @return array{leg: int, round: int, pairing: array<Participant>, event?: Event, source?: int, fixed?: bool}
     */
    private function slotOfSearchedSchedule(Event $legOneEvent, int $source, int $leg, int $roundsPerLeg, bool $firstLegIsFixed): array
    {
        $slot = [
            'leg' => $leg,
            'round' => (($leg - 1) * $roundsPerLeg) + ($legOneEvent->getRound()?->getNumber() ?? 0),
            'pairing' => $legOneEvent->getParticipants(),
        ];

        if ($leg === 1) {
            $slot['event'] = $legOneEvent;
            if ($firstLegIsFixed) {
                $slot['fixed'] = true;
            }
        } else {
            $slot['source'] = $source;
        }

        return $slot;
    }

    /**
     * Build the deep failure analysis for a throw site: which constraint
     * blocks which missing pairing where, probed against the events that
     * were actually generated. Only meaningful with constraints
     * configured; unconstrained generation cannot fail on pairings.
     *
     * Null as well for a rotation attempt the retry loop goes on from, when
     * the constraints cannot tell (see generateScheduleWithRetries()): that
     * exception is caught and dropped, and nothing reads its report. What
     * it would have been built from is kept, for the one case in which it
     * is wanted after all (analysisOfTheLastAttempt()).
     *
     * @param array<Participant> $participants
     * @param array<Event> $partialEvents
     */
    private function analyzeFailure(array $participants, array $partialEvents): ?DiagnosticReport
    {
        if ($this->constraints === null || $this->failureIsNeverShown) {
            return null;
        }

        if ($this->failureWillBeDiscarded) {
            $this->unanalysedFailure = [$participants, $partialEvents];

            return null;
        }

        return new SchedulingDiagnostics()->analyzeSchedulingFailure(
            $participants,
            $this->constraints,
            $partialEvents,
            $this->plan
        );
    }

    /**
     * The failure analysis of the last attempt of the rotations, built now
     * where it was left unbuilt because a search of roles was to follow.
     * Null without constraints, and where no analysis was left unbuilt.
     */
    private function analysisOfTheLastAttempt(): ?DiagnosticReport
    {
        if ($this->constraints === null || $this->unanalysedFailure === null || $this->failureIsNeverShown) {
            return null;
        }

        [$participants, $partialEvents] = $this->unanalysedFailure;
        $this->unanalysedFailure = null;

        return new SchedulingDiagnostics()->analyzeSchedulingFailure($participants, $this->constraints, $partialEvents, $this->plan);
    }

    /**
     * Generate complete schedule using integrated multi-leg approach.
     *
     * @param array<Participant> $participants
     * @return array<Event>
     * @throws IncompleteScheduleException
     * @throws InvalidConfigurationException When the role assignment changes more than roles
     */
    private function generateIntegratedSchedule(
        array $participants,
        LegStrategyInterface $strategy,
        RoleAssignmentInterface $roleAssignment
    ): array {
        $plan = $this->plan;
        $allEvents = [];
        $this->roundByes = [];
        $legs = $plan->getLegs();
        $context = new SchedulingContext($participants, $plan, [], 1);

        $expectedEventsPerLeg = $plan->getEventsPerLeg();

        for ($leg = 1; $leg <= $legs; ++$leg) {
            // Roles that are preferences are searched over all the later
            // legs at once: an event of the last leg can need another role
            // for an event of the second. Without constraints nothing is
            // ever rejected, and the legs are generated one by one as
            // they always were.
            if ($leg === 2 && $this->rolesArePreferences && $this->constraints !== null) {
                return [
                    ...$allEvents,
                    ...$this->generateLaterLegsWithRoleSearch($participants, $strategy, $roleAssignment, $allEvents),
                ];
            }

            $this->pairingsWithoutEvent = 0;
            $legEvents = $this->generateLegWithFullContext($participants, $leg, $strategy, $context, $roleAssignment);

            // Check if we generated the expected number of events for this leg
            if (count($legEvents) < $expectedEventsPerLeg) {
                // A leg is short for one of two reasons, and the message
                // names the one that applies: the leg strategy returned no
                // event for a pairing, or a constraint rejected the event.
                $rejected = $expectedEventsPerLeg - count($legEvents) - $this->pairingsWithoutEvent;
                $cause = match (true) {
                    $this->pairingsWithoutEvent === 0 => 'Constraints may be preventing complete schedule generation.',
                    $rejected > 0 => "The leg strategy returned no event for {$this->pairingsWithoutEvent} of the pairings of the leg, and constraints rejected {$rejected} more.",
                    default => "The leg strategy returned no event for {$this->pairingsWithoutEvent} of the pairings of the leg.",
                };

                throw new IncompleteScheduleException(
                    $plan->getExpectedEventCount(),
                    count($allEvents) + count($legEvents),
                    $this->violationCollector,
                    $plan,
                    $participants,
                    "Failed to generate complete schedule for leg {$leg}. Generated " . count($legEvents) . " events, expected {$expectedEventsPerLeg}. {$cause}"
                        . ($leg > 1 ? $this->adviceOnRolesOfARule($strategy, $leg) : ''),
                    0,
                    null,
                    $this->analyzeFailure($participants, [...$allEvents, ...$legEvents])
                );
            }

            $allEvents = [...$allEvents, ...$legEvents];
            $context = new SchedulingContext($participants, $plan, $allEvents, $leg + 1);
        }

        return $allEvents;
    }

    /**
     * What to say, after the failure of a later leg whose roles are a rule
     * of the leg strategy, to a caller whose constraint on roles rejected
     * one of its events: the roles follow from the first leg, and the
     * option that searches those is `backtracking`. Empty when no
     * constraint this library knows to read roles rejected an event: a
     * closure or a class of the caller's says nothing about what it reads,
     * and other roles do not help a constraint that reads none.
     *
     * Read from the rejections already recorded for the attempt, which are
     * those of its later legs (a first leg that loses an event fails
     * before them), so no constraint is asked anything for it.
     *
     * Empty as well where a search of the roles of the first leg follows
     * the attempt (the role assignment states a rule): the failure that
     * reaches the caller then says what that search came to.
     */
    private function adviceOnRolesOfARule(LegStrategyInterface $strategy, int $leg): string
    {
        if ($this->aRoleSearchFollows) {
            return '';
        }

        foreach ($this->violationCollector->getViolations() as $violation) {
            $constraint = $violation->constraint;
            if (!$constraint instanceof ConsecutiveRoleConstraint && !$constraint instanceof RoleBalanceConstraint) {
                continue;
            }

            return sprintf(
                ' A constraint on roles (%s) rejected an event of leg %d in the roles %s gives it, which follow from the roles of leg 1 by a rule. The roles of leg 1 were not searched: RoundRobinOptions(backtracking: true) searches them.',
                $constraint->getName(),
                $leg,
                get_debug_type($strategy)
            );
        }

        return '';
    }

    /**
     * Generate every leg after the first for a leg strategy whose roles
     * are preferences, searching those roles where the constraints reject
     * them (LegRoleSearch). The legs are laid out as the first one
     * was, and the role assignment is asked about each.
     *
     * @param array<Participant> $participants
     * @param array<Event> $legOneEvents
     * @return list<Event> The events of legs 2 and up
     * @throws IncompleteScheduleException When no roles satisfy the constraints in this layout, the
     *                                     search stopped at its bound, or the strategy returned no event
     * @throws InvalidConfigurationException When the role assignment changes more than roles
     */
    private function generateLaterLegsWithRoleSearch(
        array $participants,
        LegStrategyInterface $strategy,
        RoleAssignmentInterface $roleAssignment,
        array $legOneEvents
    ): array {
        $plan = $this->plan;
        $ledger = $this->ledger;
        $layout = $this->firstLegLayout;
        $roundsPerLeg = $plan->getRoundsPerLeg();
        $legs = $plan->getLegs();

        $slots = [];
        for ($leg = 2; $leg <= $legs; ++$leg) {
            $roundOffset = ($leg - 1) * $roundsPerLeg;

            foreach ($this->assignedRoles($roleAssignment, $layout, new RoleAssignmentContext($leg, $legs)) as $index => $seatings) {
                $globalRound = $index + 1 + $roundOffset;

                foreach ($seatings as [$participant1, $participant2]) {
                    if ($participant1 === null || $participant2 === null) {
                        $sittingOut = $participant1 ?? $participant2;
                        if ($sittingOut !== null) {
                            $this->roundByes[$globalRound] = $sittingOut->getId();
                        }
                        continue;
                    }

                    $slots[] = ['leg' => $leg, 'round' => $globalRound, 'pairing' => [$participant1, $participant2]];
                }
            }
        }

        $search = new LegRoleSearch($this->constraints, $strategy, true, false);
        $events = $search->search(
            new SchedulingContext($participants, $plan, $legOneEvents, 2),
            $slots,
            // With a schedule in hand the search has what is left of the
            // events that may still be put to the constraints, as every
            // other search for balanced roles has
            $ledger->isBounded() ? max(0, $ledger->left() ?? 0) : PHP_INT_MAX,
            LegRoleSearch::REJECTION_LIMIT
        );
        $ledger->spend($search->attempts());

        if ($events !== null) {
            return $events;
        }

        if ($ledger->isBounded() && $search->wasStoppedByABound()) {
            // Within what is left of the allowance, which is far below the
            // rejection limit, a bound that stops the search is the
            // allowance
            $ledger->cutShort();
        }

        foreach ($search->furthestRejections() as [$rejected, $rejectedContext]) {
            $this->recordConstraintViolation($rejected, $rejectedContext);
        }
        $generated = [...$legOneEvents, ...$search->furthestEvents()];

        throw new IncompleteScheduleException(
            $plan->getExpectedEventCount(),
            count($generated),
            $this->violationCollector,
            $plan,
            $participants,
            $this->describeRoleSearchFailure($search, $strategy, $legs),
            0,
            null,
            $this->analyzeFailure($participants, $generated)
        );
    }

    /**
     * The message of a role search of the later legs that returned no
     * events: which of its three reasons it was, and what was and was not
     * searched. Where a search of the roles of the first leg follows the
     * attempt (the role assignment states a rule), it says of the first leg
     * only that its roles were the ones it had: the failure that reaches
     * the caller goes on to say what that search came to.
     */
    private function describeRoleSearchFailure(LegRoleSearch $search, LegStrategyInterface $strategy, int $legs): string
    {
        $range = $legs === 2 ? 'leg 2' : "legs 2 to {$legs}";
        $slot = $search->slotWithoutEvent();

        if ($slot !== null) {
            return sprintf(
                'Failed to generate complete schedule for leg %d: %s returned no event for %s in round %d.',
                $slot['leg'],
                get_debug_type($strategy),
                implode(' vs ', array_map(static fn(Participant $participant): string => $participant->getId(), $slot['pairing'])),
                $slot['round']
            );
        }

        if ($search->wasStoppedByABound()) {
            return sprintf(
                'Failed to generate complete schedule for %s: the search for roles the constraints accept stopped at its bound of %d rejected roles. Roles that satisfy the constraints may exist beyond it%s',
                $range,
                LegRoleSearch::REJECTION_LIMIT,
                $this->aRoleSearchFollows
                    ? ', with the roles leg 1 has in this layout.'
                    : '; the pairings, their rounds and the roles of leg 1 were not searched, and RoundRobinOptions(backtracking: true) searches them.'
            );
        }

        return sprintf(
            'Failed to generate complete schedule for %s: the constraints reject every choice of roles for the events of %s in this layout%s',
            $range,
            $range,
            $this->aRoleSearchFollows
                ? ', with the roles leg 1 has in it.'
                : '. The pairings, their rounds and the roles of leg 1 were not searched: RoundRobinOptions(backtracking: true) searches them.'
        );
    }

    /**
     * Generate events for a specific leg with full tournament context.
     *
     * It records as it goes: the byes of the leg's rounds, the constraint
     * rejections, and the number of pairings the leg strategy returned no
     * event for.
     *
     * @param array<Participant> $participants
     * @return array<Event>
     * @throws IncompleteScheduleException
     * @throws InvalidConfigurationException When the role assignment changes more than roles
     *
     * @phpstan-impure
     */
    private function generateLegWithFullContext(
        array $participants,
        int $leg,
        LegStrategyInterface $strategy,
        SchedulingContext $context,
        RoleAssignmentInterface $roleAssignment
    ): array {
        $plan = $this->plan;
        if ($leg === 1) {
            // For the first leg, use traditional round-robin generation but validate completeness
            $legEvents = $this->generateRoundRobinEvents($participants, $context, $roleAssignment);

            // Validate that we got the expected number of events for the first leg
            $expectedEventsPerLeg = $plan->getEventsPerLeg();
            if (count($legEvents) < $expectedEventsPerLeg) {
                throw new IncompleteScheduleException(
                    $plan->getExpectedEventCount(),
                    count($legEvents), // Events generated for first leg only
                    $this->violationCollector,
                    $plan,
                    $participants,
                    "Failed to generate complete schedule for leg {$leg}. Generated " . count($legEvents) . " events, expected {$expectedEventsPerLeg}. Constraints may be preventing complete schedule generation.",
                    0,
                    null,
                    $this->analyzeFailure($participants, $legEvents)
                );
            }

            return $legEvents;
        }

        // For subsequent legs, use the strategy to generate events
        $legEvents = [];
        $roundOffset = ($leg - 1) * $plan->getRoundsPerLeg();

        // The leg has the layout of the first leg, whatever order of the
        // field that was laid out from. The role assignment decides its
        // roles as it does for the first leg; the leg strategy then derives
        // this leg's roles from them.
        $rounds = $this->assignedRoles($roleAssignment, $this->firstLegLayout, new RoleAssignmentContext($leg, $plan->getLegs()));

        foreach ($rounds as $index => $seatings) {
            $globalRound = $index + 1 + $roundOffset;

            $roundEvents = [];
            foreach ($seatings as [$participant1, $participant2]) {
                // A seating with a "bye" (null) produces no event: record who sits out
                if ($participant1 === null || $participant2 === null) {
                    $sittingOut = $participant1 ?? $participant2;
                    if ($sittingOut !== null) {
                        $this->roundByes[$globalRound] = $sittingOut->getId();
                    }
                    continue;
                }

                $event = $strategy->generateEventForLeg([$participant1, $participant2], $leg, $globalRound, $context);

                if ($event === null) {
                    ++$this->pairingsWithoutEvent;
                }

                if ($event !== null) {
                    // A leg strategy of yours that answers with an event of
                    // more participants is refused, as the library's own
                    // strategies refuse to make one (ADR 0003)
                    PairwiseEvents::require($event, 'The round-robin scheduler');

                    // Check constraints with full tournament context (all previous events)
                    if ($this->shouldAddEventWithFullConstraints($event, $context)) {
                        $legEvents[] = $event;
                        $roundEvents[] = $event;
                    } else {
                        // If constraint fails, record violation for diagnostics
                        $this->recordConstraintViolation($event, $context);

                        if ($this->failureIsNeverShown) {
                            // The leg is short of an event, and nobody
                            // reads what else the constraints reject
                            return $legEvents;
                        }
                    }
                }
            }

            // Update context once per round (matching first-leg behaviour) rather
            // than per event, which would copy the full event list every event.
            if ($roundEvents !== []) {
                $context = $context->withEvents($roundEvents);
            }
        }

        return $legEvents;
    }

    /**
     * Lay one leg out with the circle method: seat i meets seat
     * (count - 1 - i), and after every round all seats but the first rotate.
     *
     * The roles proposed alternate with the (leg-local) round parity. Without
     * that the circle method keeps the fixed seat first-named all leg and
     * gives rotating participants same-role streaks of half the field size;
     * with it the running imbalance of a participant within the leg is
     * bounded at 3 (4 in a field of odd size). That is a bound for one leg:
     * over several legs the imbalances can add up, as they do under the
     * repeated leg strategy. The role assignment decides whether the
     * proposal stands.
     *
     * @param array<int, Participant|null> $participantList Participants in circle order, including any "bye" (null)
     * @return list<list<array{0: Participant|null, 1: Participant|null}>> Rounds of seatings, the bye seating included
     */
    private function circleLayout(array $participantList): array
    {
        $participantList = array_values($participantList);
        $seatCount = count($participantList);
        $pairingsPerRound = intdiv($seatCount, 2);
        $rounds = [];

        for ($round = 1; $round < $seatCount; ++$round) {
            $seatings = [];
            for ($pair = 0; $pair < $pairingsPerRound; ++$pair) {
                $participant1 = $participantList[$pair];
                $participant2 = $participantList[$seatCount - 1 - $pair];

                $seatings[] = $round % 2 === 0
                    ? [$participant2, $participant1]
                    : [$participant1, $participant2];
            }
            $rounds[] = $seatings;

            // Rotate participants for next round (keep first participant fixed)
            $this->rotateParticipants($participantList);
        }

        return $rounds;
    }

    /**
     * Ask the role assignment for the roles of one leg and check that it
     * changed nothing else: the same rounds, the same seatings in the same
     * order, each one as given or reversed.
     *
     * @param list<list<array{0: Participant|null, 1: Participant|null}>> $rounds
     * @return list<list<array{0: Participant|null, 1: Participant|null}>>
     * @throws InvalidConfigurationException When the answer differs in more than roles
     */
    private function assignedRoles(RoleAssignmentInterface $roleAssignment, array $rounds, RoleAssignmentContext $context): array
    {
        $assigned = $roleAssignment->assignRoles($rounds, $context);

        if (!$this->differsInRolesOnly($assigned, $rounds)) {
            throw new InvalidConfigurationException(
                'Role assignment must return the seatings it was given, each one unchanged or reversed',
                ['role_assignment' => $roleAssignment::class],
                reason: InvalidConfigurationReason::InvalidRoleAssignment,
                requirements: InvalidConfigurationException::ROUND_ROBIN_REQUIREMENTS
            );
        }

        return $assigned;
    }

    /**
     * Whether an answer is the rounds that were handed over with nothing but
     * roles changed. The answer comes from code outside the library, so
     * nothing about its shape is taken on trust: a round or a seating that
     * is not an array is a wrong answer, not a type error.
     *
     * @param list<list<array{0: Participant|null, 1: Participant|null}>> $rounds
     */
    private function differsInRolesOnly(mixed $answer, array $rounds): bool
    {
        if (!is_array($answer) || array_keys($answer) !== array_keys($rounds)) {
            return false;
        }

        foreach ($rounds as $index => $seatings) {
            $answeredSeatings = $answer[$index];
            if (!is_array($answeredSeatings) || array_keys($answeredSeatings) !== array_keys($seatings)) {
                return false;
            }

            foreach ($seatings as $position => $seating) {
                $answered = $answeredSeatings[$position];
                if ($answered !== $seating && $answered !== [$seating[1], $seating[0]]) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The events of one leg as a list of rounds, in the order given.
     *
     * @param array<Event> $legEvents The leg's events in round order
     * @return list<list<Event>>
     */
    private function eventsByRound(array $legEvents): array
    {
        $eventsByRound = [];
        foreach ($legEvents as $event) {
            $eventsByRound[$event->getRound()?->getNumber() ?? 0][] = $event;
        }

        return array_values($eventsByRound);
    }

    /**
     * The rounds of a leg as the seatings a role assignment is asked about.
     *
     * @param list<list<Event>> $eventsByRound
     * @return list<list<array{0: Participant|null, 1: Participant|null}>>
     */
    private function seatingsOf(array $eventsByRound): array
    {
        $rounds = [];
        foreach ($eventsByRound as $roundEvents) {
            $seatings = [];
            foreach ($roundEvents as $event) {
                $pair = $event->getParticipants();
                $seatings[] = [$pair[0], $pair[1]];
            }
            $rounds[] = $seatings;
        }

        return $rounds;
    }

    /**
     * Whether the role assignment, asked about this first leg, returns it
     * with every role as it is.
     *
     * @param array<Event> $legOneEvents The leg's events in round order
     * @throws InvalidConfigurationException When the role assignment changes more than roles
     */
    private function roleAssignmentKeeps(RoleAssignmentInterface $roleAssignment, array $legOneEvents, int $legs): bool
    {
        $rounds = $this->seatingsOf($this->eventsByRound($legOneEvents));

        return $this->assignedRoles($roleAssignment, $rounds, new RoleAssignmentContext(1, $legs)) === $rounds;
    }

    /**
     * Ask the role assignment about a first leg the backtracking search
     * found, and check the roles it changes against the constraints.
     *
     * The search chose its roles to satisfy the constraints, so a leg the
     * role assignment leaves alone needs no second check. A leg it changes
     * is replayed event by event; a rejected event fails loudly, because
     * keeping the search's roles instead would silently drop what the role
     * assignment promises.
     *
     * @param array<Event> $legOneEvents The leg's events in round order
     * @param array<Participant> $field The field in the order that seeded the search
     * @param array<Participant> $participants
     * @return array<Event>
     * @throws IncompleteScheduleException When the constraints reject a role the assignment changed
     * @throws InvalidConfigurationException When the role assignment changes more than roles
     */
    private function reviseSearchedRoles(
        array $legOneEvents,
        RoleAssignmentInterface $roleAssignment,
        array $field,
        array $participants,
        IncompleteScheduleException $greedyFailure
    ): array {
        $plan = $this->plan;
        $eventsByRound = $this->eventsByRound($legOneEvents);
        $assigned = $this->assignedRoles($roleAssignment, $this->seatingsOf($eventsByRound), new RoleAssignmentContext(1, $plan->getLegs()));

        $revised = [];
        $changed = false;
        foreach ($eventsByRound as $index => $roundEvents) {
            foreach ($roundEvents as $position => $event) {
                $pair = $event->getParticipants();
                if ($assigned[$index][$position][0] === $pair[0]) {
                    $revised[] = $event;
                    continue;
                }

                $revised[] = new Event([$pair[1], $pair[0]], $event->getRound(), $event->getMetadata());
                $changed = true;
            }
        }

        if (!$changed) {
            return $legOneEvents;
        }

        $accepted = [];
        foreach ($revised as $event) {
            $context = new SchedulingContext($field, $plan, $accepted, 1);

            if (!$this->shouldAddEventWithFullConstraints($event, $context)) {
                // The greedy attempt's violations are stale here: the search
                // succeeded, and this failure is about one event.
                $this->clearViolations();
                $this->recordConstraintViolation($event, $context);

                $pair = $event->getParticipants();

                throw new IncompleteScheduleException(
                    $plan->getExpectedEventCount(),
                    count($accepted),
                    $this->violationCollector,
                    $plan,
                    $participants,
                    sprintf(
                        'Backtracking found a first leg, but the constraints reject the roles that %s gives it: %s vs %s in round %d. The search chooses roles that satisfy the constraints and the role assignment changes them afterwards. Relax the role constraints or use the round-parity role assignment.',
                        $roleAssignment::class,
                        $pair[0]->getId(),
                        $pair[1]->getId(),
                        $event->getRound()?->getNumber() ?? 0
                    ),
                    0,
                    $greedyFailure,
                    $this->analyzeFailure($participants, $accepted)
                );
            }

            $accepted[] = $event;
        }

        return $revised;
    }

    /**
     * Generate all round-robin events using circle method.
     *
     * @param array<Participant> $participants
     * @return array<Event>
     * @throws InvalidConfigurationException When the role assignment changes more than roles
     */
    private function generateRoundRobinEvents(
        array $participants,
        SchedulingContext $baseContext,
        RoleAssignmentInterface $roleAssignment
    ): array {
        $participantList = array_values($participants);
        $events = [];

        // Handle odd number of participants by adding a "bye"
        if (count($participantList) % 2 !== 0) {
            $participantList[] = null; // null represents "bye"
        }

        // Randomize initial order if randomizer is provided
        if ($this->randomizer !== null) {
            $participantList = $this->shuffleParticipants($participantList);
        }

        // Lay the leg out with the circle method and let the role assignment
        // decide the roles before any constraint sees an event
        $this->firstLegLayout = $this->circleLayout($participantList);
        $rounds = $this->assignedRoles(
            $roleAssignment,
            $this->firstLegLayout,
            new RoleAssignmentContext($baseContext->getCurrentLeg(), $baseContext->getPlan()->getLegs() ?? 1)
        );

        foreach ($rounds as $index => $seatings) {
            $round = $index + 1;
            $context = new SchedulingContext(
                $participants,
                $baseContext->getPlan(),
                $events,
                $baseContext->getCurrentLeg(),
                $baseContext->getParticipantsPerEvent()
            );

            foreach ($seatings as [$participant1, $participant2]) {
                // Skip if one participant is "bye" (null), recording who sits out
                if ($participant1 === null || $participant2 === null) {
                    $sittingOut = $participant1 ?? $participant2;
                    if ($sittingOut !== null) {
                        $this->roundByes[$round] = $sittingOut->getId();
                    }
                    continue;
                }

                $roundObject = new Round($round);
                $event = new Event([$participant1, $participant2], $roundObject);

                // Check constraints if provided
                if ($this->constraints === null) {
                    $events[] = $event;
                } else {
                    $this->ledger->spend();
                    if ($this->constraints->isSatisfied($event, $context)) {
                        $events[] = $event;
                    } else {
                        $this->firstRejectionIgnoresRoles ??= $this->aConstraintThatIgnoresRolesRejects([[$event, $context]]);

                        // Record constraint violations for diagnostic reporting
                        foreach ($this->constraints->getConstraints() as $constraint) {
                            if (!$constraint->isSatisfied($event, $context)) {
                                $violation = new ConstraintViolation(
                                    $constraint,
                                    $event,
                                    sprintf(
                                        'Event %s vs %s rejected by constraint',
                                        $participant1->getId(),
                                        $participant2->getId()
                                    ),
                                    [$participant1, $participant2],
                                    $round
                                );
                                $this->recordViolation($violation);
                            }
                        }

                        if ($this->failureIsNeverShown) {
                            // The leg is short of an event, and nobody
                            // reads what else the constraints reject
                            return $events;
                        }
                    }
                }
            }
        }

        return $events;
    }

    /**
     * Check if an event should be added based on constraints with full tournament context.
     *
     * @param Event $event The event to validate
     * @param SchedulingContext $context Full tournament context
     *
     * @return bool True if the event should be added
     */
    private function shouldAddEventWithFullConstraints(Event $event, SchedulingContext $context): bool
    {
        if ($this->constraints === null) {
            return true;
        }

        $this->ledger->spend();

        return $this->constraints->isSatisfied($event, $context);
    }

    /**
     * Record a constraint violation for diagnostic purposes.
     *
     * @param Event $event The event that failed constraint validation
     * @param SchedulingContext $context The context when validation failed
     */
    private function recordConstraintViolation(Event $event, SchedulingContext $context): void
    {
        if ($this->constraints === null) {
            // Not reached: this is only called after a constraint has
            // rejected an event
            return;
        }

        $this->firstRejectionIgnoresRoles ??= $this->aConstraintThatIgnoresRolesRejects([[$event, $context]]);

        // Record violations for each failing constraint
        foreach ($this->constraints->getConstraints() as $constraint) {
            if (!$constraint->isSatisfied($event, $context)) {
                $participants = $event->getParticipants();
                $violation = new ConstraintViolation(
                    $constraint,
                    $event,
                    sprintf(
                        'Event %s vs %s rejected by constraint in leg %d',
                        $participants[0]->getId(),
                        $participants[1]->getId(),
                        $context->getCurrentLeg()
                    ),
                    $participants,
                    $event->getRound()?->getNumber() ?? 0
                );
                $this->recordViolation($violation);
            }
        }
    }

    /**
     * Shuffle participants using the provided randomizer.
     *
     * @param array<Participant|null> $participants
     * @return array<Participant|null>
     */
    private function shuffleParticipants(array $participants): array
    {
        // Keep the null/"bye" participant at the end if it exists
        $hasBye = end($participants) === null;
        if ($hasBye) {
            array_pop($participants);
        }

        $participants = $this->shuffled(array_values($participants));

        if ($hasBye) {
            $participants[] = null;
        }

        return $participants;
    }

    /**
     * The list in the order of the next shuffle of this schedule() call,
     * or as given without a randomizer.
     *
     * A shuffle is drawn from the randomizer once, as an order of
     * positions, and kept for the call ($draws): the first time a run of
     * generation comes to its n-th layout the randomizer is asked, and a
     * later run that starts over (startOver()) reads the same order for
     * its n-th layout. The randomizer moves on by the shuffles a call drew
     * and no further, however many runs read them. Randomizer::shuffleArray()
     * chooses positions and reads no value, so an order drawn for the
     * positions puts a list in the order a shuffle of the list itself
     * would have, drawn at the same point.
     *
     * @template T
     * @param list<T> $list
     * @return list<T>
     */
    private function shuffled(array $list): array
    {
        if (!$this->randomizer instanceof Randomizer) {
            return $list;
        }

        $count = count($list);
        // A run reads the orders one after the other, so the one that is
        // missing is the next to draw
        $this->draws[$this->drawCursor] ??= array_values($this->randomizer->shuffleArray(array_keys($list)));

        $order = $this->draws[$this->drawCursor];
        if (count($order) !== $count) {
            // Not reached: every shuffle of a call is of the whole field
            throw new InvariantViolationException('A shuffle of another size was kept for this layout');
        }
        ++$this->drawCursor;

        $shuffled = [];
        foreach ($order as $position) {
            $shuffled[] = $list[$position];
        }

        return $shuffled;
    }

    /**
     * Rotate participants for circle method (keep first fixed, rotate others).
     *
     * @param array<Participant|null> $participants
     */
    private function rotateParticipants(array &$participants): void
    {
        // Circle method: fix position 0, rotate positions 1 to n-1
        if (count($participants) <= 2) {
            return;
        }

        $temp = $participants[1];
        for ($i = 1; $i < count($participants) - 1; ++$i) {
            $participants[$i] = $participants[$i + 1];
        }
        $participants[count($participants) - 1] = $temp;
    }
}
