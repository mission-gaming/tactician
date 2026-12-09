<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Scheduling;

use MissionGaming\Tactician\Constraints\ConstraintSet;
use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\DTO\Round;
use MissionGaming\Tactician\DTO\Schedule;
use MissionGaming\Tactician\Exceptions\IncompleteScheduleException;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationReason;
use MissionGaming\Tactician\LegStrategies\LegPlanContribution;
use MissionGaming\Tactician\LegStrategies\ShuffledLegStrategy;
use MissionGaming\Tactician\RoleAssignment\BalancedWherePossibleRoleAssignment;
use MissionGaming\Tactician\RoleAssignment\RoleAssignmentInterface;
use MissionGaming\Tactician\RoleAssignment\RoleFallback;
use MissionGaming\Tactician\RoleAssignment\RoundParityRoleAssignment;
use MissionGaming\Tactician\Stage\RoundRobinPlan;
use MissionGaming\Tactician\Validation\ValidatesScheduleCompleteness;
use Override;
use Random\Randomizer;

/**
 * Generates a complete round-robin schedule up front: every participant
 * meets every other participant once per leg, under the given constraints.
 *
 * The first leg is laid out with the circle method from the order of the
 * participant list, and each later leg is the same layout with its events
 * derived by the leg strategy. Constraints are hard filters on that
 * layout: an event one of them rejects is left out, no other pairing is
 * tried in its place, and a leg that is short of an event is a failure.
 * With constraints, a failed layout is tried again from the participant
 * list rotated one place further each time, up to as many layouts as
 * there are participants and never more than 25. RoundRobinOptions(backtracking:
 * true) then searches the round decompositions that no rotation reaches,
 * within a fixed number of pairing attempts.
 *
 * Roles are searched in three places, and nowhere else:
 *
 * - The roles of the later legs, when the leg strategy states them as
 *   preferences (ShuffledLegStrategy does; mirrored and repeated legs are
 *   rules). An event the constraints reject is given the other role, and
 *   when they reject both, earlier events of the later legs are given
 *   theirs, until every event is accepted or every choice was tried. This
 *   runs in every layout, without backtracking being asked for, and costs
 *   nothing where no event is rejected. It is bounded at
 *   LegRoleSearch::REJECTION_LIMIT rejected roles for each layout.
 * - The roles of the first leg, within the rule the role assignment
 *   states (RoleAssignmentInterface::rule()), where it states one: the
 *   two balanced role assignments do (the strict one and the default,
 *   which is balanced where possible), and round parity does not. When
 *   every layout has failed with the roles the role assignment
 *   gave it, the layouts are gone through again, and in each the scheduler
 *   looks for other roles of the first leg that the role assignment keeps
 *   and the constraints accept in every leg: first by fixing the seatings
 *   the constraints rejected and asking the role assignment for roles
 *   around them, then by a search of the roles within the rule. A
 *   schedule found this way has the pairings and rounds of the circle
 *   method and a first leg that is the role assignment's own: a balanced
 *   one, for those two. The searches of all the layouts together are
 *   bounded at LegRoleSearch::REJECTION_LIMIT rejected roles and at as
 *   many events put to the constraints as a backtracking search has steps.
 *   Without a rule the first leg has the roles the role assignment
 *   decided, whatever the later legs make of them.
 * - The roles of the first leg of every layout a backtracking search
 *   finds, with RoundRobinOptions(backtracking: true). The search holds
 *   the pairings and rounds of each first leg it finds and searches the
 *   roles of all legs together, under the limit of rejected roles for each
 *   layout and the step budget of the search: within the rule of the role
 *   assignment where it states one, and otherwise freely, returning a leg
 *   only when the role assignment keeps it. Without a rule it does so for
 *   the circle layout too, once.
 *
 * A failure says which of these happened: that every choice was tried, or
 * that a bound stopped a search, and what was not searched at all. Only
 * an exhausted backtracking search calls a configuration unsatisfiable.
 *
 * The default of the options (BalancedWherePossibleRoleAssignment) does
 * not fail where balanced roles are not found. It then generates the
 * schedule with the roles the generator proposes, exactly as under
 * RoundParityRoleAssignment, and marks it: the metadata of the schedule
 * says why its roles are not balanced (RoleFallback). So a call under the
 * default fails only where RoundParityRoleAssignment fails, and with its
 * failure. Under constraints the search of roles cannot reason about
 * exactly (anything but the library's own classes in a ConstraintSet) the
 * roles the generator proposes are tried before that search, and with
 * their schedule in hand the search is held to 4,000 events put to the
 * constraints, so that the fall-back does not wait for a search that can
 * take seconds; RoundRobinGenerationRun::generateBalancedWherePossible()
 * has the order of the attempts. BalancedRoleAssignment, named, is the
 * strict choice: balanced roles within the bounds above, or a failure.
 *
 * Without a Randomizer the output is a function of the input: the same
 * participants in the same order, options and constraints give the same
 * schedule, as long as the leg strategy holds no randomizer (a
 * ShuffledLegStrategy built from a seed does not: its draws start again
 * from the seed on every call) and the constraints answer from the event
 * and the context alone. With one, the participant list is shuffled before the first
 * leg is laid out (and before a backtracking search), so:
 *
 * - the schedule is repeatable only from a randomizer seeded the same; the
 *   scheduler draws from it on every call, so one scheduler asked twice
 *   gives two different schedules;
 * - every leg follows from the shuffled order. The first leg is its circle
 *   layout, and each later leg has the pairings of the first leg in the
 *   same rounds of the leg, in the roles the leg strategy derives from the
 *   first leg's, as in a schedule without a randomizer. (Up to 0.2.x the
 *   later legs were laid out from the list as given, so that a pairing
 *   could fall in another round of its leg, have the same roles in two
 *   mirrored legs, and be played in the last round of one leg and the
 *   first round of the next.)
 *
 * @api
 */
final class RoundRobinScheduler implements SchedulerInterface
{
    use ValidatesScheduleCompleteness;

    /**
     * @param ConstraintSet|null $constraints Asked about every event before it is added, with a
     *                                        context of the events generated so far; null for
     *                                        no constraints, which cannot fail on a pairing
     * @param Randomizer|null $randomizer Shuffles the participant list before the first leg is
     *                                    laid out, and every later leg derives from that first
     *                                    leg; null for the list order as given. It is
     *                                    not passed on: a leg strategy that draws has a seed
     *                                    or a randomizer of its own
     */
    public function __construct(
        private ?ConstraintSet $constraints = null,
        private ?Randomizer $randomizer = null
    ) {
        $this->initializeValidation();
    }

    /**
     * Generate the round-robin schedule: every pair of participants meets
     * exactly once in every leg, and no participant has two events in a
     * round.
     *
     * The events are in round order. Round numbers are 1-based and
     * continuous across legs: with n participants a leg has n - 1 rounds
     * (n when n is odd), and leg 2 starts at the round after leg 1's last.
     * In a field of odd size one participant sits out each round; the
     * schedule's 'byes' metadata maps the round number to that
     * participant's ID. The other metadata keys are 'algorithm',
     * 'participant_count', 'legs', 'rounds_per_leg', 'total_rounds' and
     * 'expected_event_count', and on a schedule of the default role
     * assignment whose roles are not balanced, 'role_fallback'
     * (RoleFallback::METADATA_KEY): the reason, as the backing string of a
     * RoleFallback case. No other schedule has that key.
     * The schedule's entrants (Schedule::getEntrants()) are the participants
     * as given, in their order.
     *
     * All or nothing: the schedule is checked against the plan before it is
     * returned, and a failure never returns the events that were generated.
     * After a failure, the exception carries the diagnostics of the last
     * layout tried.
     *
     * @param array<Participant> $participants At least 2, with unique IDs. Their order decides the
     *                                         layout: position, not the seed attribute
     * @param SchedulerOptions|null $options RoundRobinOptions, or null for a single mirrored leg
     *                                       with roles that are balanced where possible
     *
     * @throws InvalidConfigurationException When the options are not RoundRobinOptions, there are
     *                                       fewer than 2 participants, two share an ID, the leg
     *                                       strategy reports the configuration unsatisfiable, or
     *                                       the role assignment returns anything but the seatings
     *                                       it was given with roles changed
     * @throws IncompleteScheduleException When the constraints leave a leg short of an event in
     *                                     every layout tried, or accept no roles for the later
     *                                     legs of a strategy of preferences within the bound of
     *                                     the role search, and, where the role assignment states
     *                                     a rule, no other roles it keeps for the first leg are
     *                                     found in those layouts within the bounds of that
     *                                     search; and, with backtracking on, the search finds no
     *                                     first leg whose roles and later legs the constraints
     *                                     accept, within its step budget, or the constraints
     *                                     reject the roles a role assignment without a rule gives
     *                                     a first leg it found; when the leg strategy returns no
     *                                     event for a pairing; or when the finished schedule
     *                                     fails the plan's integrity checks. Under the default
     *                                     role assignment, only when all of that is so for the
     *                                     roles the generator proposes: the failure is the one
     *                                     RoundParityRoleAssignment gives
     */
    #[Override]
    public function schedule(
        array $participants,
        ?SchedulerOptions $options = null
    ): Schedule {
        $options = $this->resolveOptions($options);
        $this->validateInputs($participants);

        // Build the plan first: the strategy contributes its facts, an
        // unsatisfiable configuration fails here with diagnostics, and
        // generation, validation, and diagnostics all read shape facts
        // from the resulting plan.
        $contribution = RoundRobinGenerationRun::legContribution($this->constraints, $participants, $options->legs, $options->strategy);
        $plan = $this->buildPlan($participants, $options->legs, $contribution);

        // Generate complete schedule using integrated approach, retrying with
        // rotated participant orderings when constraints reject the pairings
        // implied by a particular circle-method order. When the rotations are
        // exhausted and backtracking is enabled, search the decompositions the
        // circle method cannot reach before failing loudly. The run is this
        // call's alone: nothing of it is kept but the violations it recorded.
        $run = new RoundRobinGenerationRun($this->constraints, $this->randomizer, $participants, $options, $plan, $contribution);
        try {
            [$allEvents, $byes, $fallback] = $run->generate();
        } finally {
            $this->violationCollector = $run->violationCollector();
        }

        $metadata = [
            'algorithm' => $plan->getAlgorithm(),
            'participant_count' => count($participants),
            'legs' => $plan->getLegs(),
            'rounds_per_leg' => $plan->getRoundsPerLeg(),
            'total_rounds' => $plan->getTotalRounds(),
            'expected_event_count' => $plan->getExpectedEventCount(),
            'byes' => $byes,
        ];
        if ($fallback instanceof RoleFallback) {
            // Written only for a schedule that fell back, so that one with
            // balanced roles is the schedule it is without this key
            $metadata[RoleFallback::METADATA_KEY] = $fallback->value;
        }

        $schedule = new Schedule($allEvents, $metadata, array_values($participants));

        // Validate schedule completeness with all-or-nothing guarantee
        $this->validateGeneratedSchedule($schedule, $participants, $plan);

        return $schedule;
    }

    /**
     * Build the round-robin stage plan for the given configuration,
     * including the configured strategy's contribution facts: the rounds,
     * legs and events schedule() would produce, with nothing generated and
     * no constraint asked about an event.
     *
     * @param array<Participant> $participants
     * @param SchedulerOptions|null $options RoundRobinOptions, or null for a single mirrored leg
     * @throws InvalidConfigurationException When the options are not RoundRobinOptions, there are
     *                                       fewer than 2 participants, two share an ID, or the
     *                                       leg strategy reports the configuration unsatisfiable
     */
    #[Override]
    public function getPlan(
        array $participants,
        ?SchedulerOptions $options = null
    ): RoundRobinPlan {
        $options = $this->resolveOptions($options);
        $this->validateInputs($participants);

        return $this->buildPlan(
            $participants,
            $options->legs,
            RoundRobinGenerationRun::legContribution($this->constraints, $participants, $options->legs, $options->strategy)
        );
    }

    /**
     * Default and type-check the options: this scheduler accepts only
     * RoundRobinOptions.
     *
     * @throws InvalidConfigurationException When another algorithm's options are passed
     */
    private function resolveOptions(?SchedulerOptions $options): RoundRobinOptions
    {
        if ($options === null) {
            return new RoundRobinOptions();
        }

        if (!$options instanceof RoundRobinOptions) {
            throw new InvalidConfigurationException(
                'Round-robin scheduling requires RoundRobinOptions',
                ['options' => $options::class],
                reason: InvalidConfigurationReason::UnsupportedOptions,
                requirements: InvalidConfigurationException::ROUND_ROBIN_REQUIREMENTS
            );
        }

        return $options;
    }

    /**
     * Build the plan from the leg strategy's contribution.
     *
     * @param array<Participant> $participants
     * @throws InvalidConfigurationException
     */
    private function buildPlan(
        array $participants,
        int $legs,
        LegPlanContribution $contribution
    ): RoundRobinPlan {
        return new RoundRobinPlan(
            $participants,
            $legs,
            $contribution->rolesMirrorAcrossLegs,
            $contribution->requiresRandomization,
            $contribution->warnings
        );
    }

    /**
     * Validate the participant list (leg validation lives on the options).
     *
     * @param array<Participant> $participants
     * @throws InvalidConfigurationException
     */
    private function validateInputs(array $participants): void
    {
        if (count($participants) < 2) {
            throw new InvalidConfigurationException(
                'Round-robin scheduling requires at least 2 participants',
                ['participant_count' => count($participants), 'minimum_required' => 2],
                reason: InvalidConfigurationReason::TooFewParticipants,
                requirements: InvalidConfigurationException::ROUND_ROBIN_REQUIREMENTS
            );
        }

        // Check for duplicate participant IDs
        $ids = array_map(fn(Participant $p) => $p->getId(), $participants);
        if (count($ids) !== count(array_unique($ids))) {
            throw new InvalidConfigurationException(
                'All participants must have unique IDs',
                ['participant_count' => count($participants), 'unique_ids' => count(array_unique($ids))],
                reason: InvalidConfigurationReason::DuplicateParticipantIds,
                requirements: InvalidConfigurationException::ROUND_ROBIN_REQUIREMENTS
            );
        }
    }
}
