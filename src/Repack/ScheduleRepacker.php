<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Repack;

use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\Exceptions\RepackViolationsException;
use MissionGaming\Tactician\Repack\Internal\Candidate;
use MissionGaming\Tactician\Repack\Internal\CandidateChooser;
use MissionGaming\Tactician\Repack\Internal\GapSearch;
use MissionGaming\Tactician\Repack\Internal\IndexedRequest;
use MissionGaming\Tactician\Repack\Internal\LeftoverRecolourer;
use MissionGaming\Tactician\Repack\Internal\LoadPlan;
use MissionGaming\Tactician\Repack\Internal\LoadPlanner;
use MissionGaming\Tactician\Repack\Internal\ObjectivePolish;
use MissionGaming\Tactician\Repack\Internal\PlacementMetrics;
use MissionGaming\Tactician\Repack\Internal\Producer;
use MissionGaming\Tactician\Repack\Internal\Producers;
use MissionGaming\Tactician\Repack\Internal\Ranking;
use MissionGaming\Tactician\Repack\Internal\RepackAuditor;
use MissionGaming\Tactician\Repack\Internal\RepackEffort;
use MissionGaming\Tactician\Repack\Internal\RepackProblem;
use MissionGaming\Tactician\Repack\Internal\RoundColouring;
use MissionGaming\Tactician\Repack\Internal\SessionPacker;
use MissionGaming\Tactician\Repack\Internal\StepBudget;

/**
 * Repairs an existing schedule onto a session grid.
 *
 * Given events that already exist — some pinned in place — every movable
 * event is assigned a (session, slot) position such that no participant
 * is ever in two events at once and each participant's events within a
 * session run back to back where possible. Generation invents events;
 * repacking never does — the events, their participant pairs, and their
 * identities are fixed inputs, and the only free variable is where each
 * lands.
 *
 * The events are first split into rounds (sets of events that can share
 * a slot), laid on the grid's positions around the pins, and taken in
 * that order from then on. Three phases follow, per the constraint
 * hierarchy: per-session loads are decided first (capacity- and
 * pin-aware, weighted between consolidation and early fill), each session
 * is then packed against its contiguity targets by exact search, and a
 * bounded greedy-plus-repair fallback covers what exact search cannot
 * reach. When an event is still unplaced after that, a last placement
 * step moves placed events to make room for it, across sessions: placing
 * an event comes before contiguity, whose breaks are reported. Contiguity
 * in turn comes before the two weights: where the rounds as they were
 * laid out place more events than the planned schedule, or as many with
 * fewer gap slots, they are returned in its place, and a schedule that
 * still has a gap is searched for a placement of as many events with
 * fewer gap slots. Where that still places fewer events than the ceiling
 * no placement can pass, or leaves a gap, the events are planned and
 * packed once more in the order of their participants, on the steps the
 * budgets have left, and that third schedule is returned when it places
 * more events, or as many with fewer gap slots: no single order of the
 * events is the best one for every request, and the number of events
 * placed comes first. Where the result still leaves an event unplaced or
 * a gap and pins close a position to every event (they fill it, or every
 * event has a participant pinned there), the rounds are laid out once
 * more on the positions an event can take only, and that fourth schedule
 * is returned on the same terms. With no objective acting, that layout
 * is made first, and where it places every event with no gap and no late
 * start, which no schedule can better, it is returned and none of the
 * others is made. A result with late starts and nothing else to gain is
 * offered the fourth schedule as well: where no objective acts, late
 * starts break the ties of the later schedules, and where one does, the
 * fourth is handed to the objectives' polish, which takes it where it
 * then ranks better. Where fewer events are still placed than the ceiling,
 * they are planned once more in a fixed scrambled order, a fifth
 * schedule returned on the same terms. Below the default budget those two
 * are made on a work limit of their own (what the two budgets have left,
 * which they do not spend), and with an objective ranked ahead of gap
 * slots they are returned only where they place more events, so that no
 * outcome is worse for them (#244). Properness — no participant twice at one position,
 * pins immovable — is never traded; contiguity is satisfied or reported,
 * never silently relaxed.
 *
 * Deterministic: same input, same output, independent of input list
 * order. Independent of the ids as well, as far as that can be: the
 * participants and events are taken in an order made from the request
 * (how many events each participant has, where it is pinned, whom it
 * plays), and an id decides only between events of the same two
 * participants and between participants the request does not tell apart.
 * So a request that differs from another only in its ids gets the same
 * number of events at every position, the same unplaced counts and the
 * same violations but for the names in them; and the same schedule,
 * participant for participant, up to a symmetry of the request, whenever
 * the id only ever decided between participants that such a symmetry
 * exchanges (see Internal\StructuralOrder for when it can decide between
 * two that are not alike). With no objective, or without
 * RepackObjective::LeastChurn, the order does not read current positions,
 * so which of such participants takes which place follows the ids, and
 * the count of moved events with it. With LeastChurn the current
 * positions decide that before an id does, and between events of the
 * same two participants: under the same condition the outcome is then
 * the same, figure for figure, whatever the ids, the moved events
 * included, and the id decides only between participants and events
 * whose current positions are alike as well. Pure: no clock reads, no
 * I/O, no persistence.
 * Bounded: every search spends from the options' step budget (the steps
 * after the packing from a budget of their own of the same size) or has
 * a limit of its own, which is fixed at the default budget and above and
 * the budget's share of that below it, so that a smaller budget shortens
 * every search; the order of the participants alone has a limit no
 * budget changes. The outcome says whether a budget stopped a search
 * (RepackOutcome::isBudgetExhausted()).
 *
 * A shape-only grid is repacked exactly as the instant-based grid of the
 * same shape is: positions are all the algorithm reads. The assignments
 * then carry no start time. A grid of unbounded capacity is repacked with no
 * limit on the events sharing a slot other than that no participant is in
 * two of them; it never produces a CapacityExceeded for the grid as a
 * whole, and still produces one for a participant with more events than
 * free positions, which no capacity changes.
 *
 * Objectives are opt-in (RepackOptions::$objectives). With none, a
 * request is repacked as described above, and the current positions its
 * events may state are read for one thing only: the outcome's list of
 * moved events. With any, the schedule described above is made first and
 * is the one no other may be worse than on events placed, then on gap
 * slots. With LeastChurn it is made in the order the current positions
 * help to decide, which is the order without them up to a symmetry of
 * the request wherever the ids decide only between participants such a
 * symmetry exchanges (above): the same schedule, then, with the
 * participants a symmetry exchanges in other places. For the fewest moved events, further schedules are then made
 * with the events that can stay at their current positions held there
 * and the others placed around them; where one places fewer events or
 * leaves more gap slots, the held events may move again along the paths
 * of the last placement step and in the search for fewer gap slots, and
 * the ones that had to do with what is still worse are let go for the
 * next attempt, of which there are three at most. Single events are then
 * moved where that serves an objective and costs nothing that ranks
 * before it. The schedule returned is the best of them by events placed,
 * gap slots and the objectives in their order, and the first one on a
 * tie. All of that spends what the two budgets have left.
 *
 * Where the options name an objective ahead of gap slots (by naming
 * RepackObjective::FewestGapSlots after it), the schedule made first is
 * the one of the request with no objective, made as without one but that
 * late starts break none of its ties and, below the default budget, the
 * fourth and the fifth schedule are kept only where they place more
 * events, and it is the one no other may be worse than on events placed. Every
 * choice after it, inside the making of each further schedule as well,
 * is made on events placed and then on the figures in the order the
 * options rank them, and the search for fewer gap slots is kept only
 * where it costs nothing that ranks before gap slots. Where the lone
 * participant-sessions, the lone-event sessions or the idle sessions rank
 * ahead of gap slots, the events are also placed again on the first
 * sessions of the grid with their slots cut to as many as the events
 * need, spread evenly over the fewest sessions that hold them and up to
 * two more; for the fewest moved events ahead of gap slots, the schedules
 * made around the events held in place are held to events placed and to
 * the figures before LeastChurn only, so no event is moved to close a
 * gap. Where any choice made for the schedule made first was not the one
 * the repack with no objective makes, that repack is made as well, on an
 * effort of its own (as much again as the budget bounds), and returned
 * where it ranks better on events placed and then the options' order:
 * the outcome never ranks below the same request with no objective, at
 * any budget, and a search the budget stopped in that repack is reported.
 * It is made in the repacker's order of the events, so with LeastChurn
 * and current positions it is that repack up to a symmetry of the
 * request, whose moved events follow the ids: the outcome then ranks no
 * lower on what the options rank before LeastChurn, and stays the same
 * whatever the ids.
 *
 * Every outcome carries the figures a caller ranks outcomes by: unplaced
 * events, gap slots, lone-event sessions, lone participant-sessions, idle
 * sessions and moved events.
 *
 * Infeasibility is an outcome, not an exception: the returned
 * RepackOutcome carries the schedule plus every compromise as structured
 * data, and the caller decides what is fatal
 * (RepackOptions(throwOnViolations: true) opts into throwing).
 *
 * @api
 */
final readonly class ScheduleRepacker
{
    /**
     * Assign every movable event of the request a position, or say why
     * not.
     *
     * Every movable event is in the outcome's assignments or in its
     * unplaced list, never both and never neither; pinned events are in
     * neither. No two assigned or pinned events that share a participant
     * are at one position, and no position holds more events than the
     * grid's capacity. The assignments and the unplaced list are in
     * ascending byte order of event id; the violations are ordered by
     * kind. The same request gives the same outcome, whatever order its
     * two lists are in. The request is not changed and nothing is kept
     * between calls.
     *
     * An event the planner gave to one session can end in another: what
     * a session's packing leaves over, and what the planner could give to
     * no session, is put at the first position, in grid order, that has
     * room and both participants free. When an event is still unplaced
     * after that, the last placement step moves placed events along
     * alternating paths, and exchanges one placed event for one unplaced
     * event where that lets a further one in, until no move places one
     * more; it is offered the events dropped for an over-capacity
     * participant too. A move that does not place one more event is taken
     * back, so an outcome with nothing unplaced never reaches this step.
     * An event still unplaced has the reason NoSlotAvailable only when no
     * position has room with both its participants free.
     *
     * The schedule returned is the planned one, or the rounds as they
     * were laid out when those place more events or as many with fewer
     * gap slots; either is then searched for a placement of as many
     * events with fewer gap slots, when it has a gap. Which event of an
     * over-capacity participant is the one left out can change in that
     * search, and the reasons are then given again as above. When the
     * result places fewer events than a bound on what any placement can
     * hold, or has a gap, a third schedule is planned from the events in
     * the order of their participants, with the steps the two budgets
     * have left, and takes its place if it places more events, or as
     * many with fewer gap slots. When the result then still leaves an
     * event unplaced or has a gap, and pins close a position of the grid
     * to every event, the rounds are laid out again on the positions an
     * event can take only (the first layout counts the closed ones among
     * its rounds, which leaves a season with its first rounds pinned in
     * order too few), searched for fewer gap slots where they are already
     * better or, where the result has a gap and gap slots rank ahead of
     * every objective, as good on events placed and gap slots, and take its
     * place on the same terms. Where the result then still places fewer events than
     * that bound, the events are planned once more in a fixed order
     * scrambled from the order of the rounds, and that takes its place on
     * the same terms.
     *
     * @throws RepackViolationsException Only when the options opted into
     *                                   throwOnViolations and the outcome
     *                                   is not clean
     * @throws \MissionGaming\Tactician\Exceptions\InvalidConfigurationException
     *         Never in practice: the repacker only addresses positions the
     *         request already validated against the grid
     */
    public function repack(RepackRequest $request): RepackOutcome
    {
        return $this->repackWith($request, Producers::all());
    }

    /**
     * repack() with some of its producers switched off, for a test to see
     * what the others make without them. repack() runs every one.
     *
     * @throws RepackViolationsException As repack()
     * @throws \MissionGaming\Tactician\Exceptions\InvalidConfigurationException As repack()
     */
    private function repackWith(RepackRequest $request, Producers $producers): RepackOutcome
    {
        $grid = $request->getGrid();
        $options = $request->getOptions();

        // The request in dense integer indexes, in an order made from what
        // it says about each participant and event (IndexedRequest), and
        // the ids for the way back
        $indexed = IndexedRequest::of($request);
        $problem = $indexed->problem;
        $pairs = $problem->pairwise();
        $current = $problem->current;
        $ids = $indexed->eventIds;

        // What the repack may spend: a pool for the planning and the
        // packing, one of the same size for the steps after them, so that a
        // run whose earlier searches spent the first still gets its last
        // placement step, and the round layout's allowance (RepackEffort)
        $effort = RepackEffort::of($options->stepBudget);

        // What the outcome reports of a schedule, and the order in which
        // its figures rank it: gap slots first, then the objectives, unless
        // the options name an objective ahead of gap slots
        $metrics = new PlacementMetrics($problem);
        $ranking = new Ranking($metrics, $options->objectives);
        $gapSlotsFirst = $ranking->gapSlotsFirst();
        // With gap slots first, the objectives after them are what the
        // searches break their ties by, as they always were
        $objectives = $ranking->afterGapSlots();
        // The fewest moved events with no event that says where it is ask
        // for nothing: every event counts as staying
        $acting = $current === []
            ? array_values(array_filter($objectives, static fn(RepackObjective $objective): bool => $objective !== RepackObjective::LeastChurn))
            : $objectives;
        $score = !$gapSlotsFirst || $acting === []
            ? null
            : static fn(array $positions): array => $metrics->score($positions, $objectives);
        // Where no objective acts, the schedule of the request is the
        // outcome, and late starts break its ties
        $lateStartsBreakTies = $gapSlotsFirst && $acting === [];

        // The schedule of the request as it stands. With no objective it is
        // the outcome; with one, it is the schedule no other may be worse
        // than on events placed, and, while gap slots rank first, on gap
        // slots. With an objective ahead of gap slots it is made exactly as
        // with no objective at all
        [$positions, $unplaced, $capacityViolations, , $floorTurnedDown, $madeBy, $floorIsWithoutObjective] = $this->solve(
            array_keys($pairs),
            $problem,
            $indexed,
            $options,
            $effort,
            $producers,
            $score,
            null,
            true,
            true,
            $gapSlotsFirst,
            $lateStartsBreakTies
        );

        if ($score !== null || !$gapSlotsFirst) {
            // Every choice from here on is made on events placed and then
            // the ranking. Where gap slots rank first the search for fewer
            // gap slots is taken as it always was; where an objective ranks
            // ahead of them, what it finds has to win on the ranking
            $chooser = CandidateChooser::onRanking(
                static fn(array $schedule): array => $ranking->key($schedule),
                !$gapSlotsFirst
            );
            // Schedules of every event that a choice turned down on the way
            // and that the polish may still make better than the one kept:
            // from the schedule of the request, the rounds laid on the
            // positions with room where it had late starts alone
            foreach ($floorTurnedDown as $schedule) {
                $chooser->setAside($schedule);
            }

            // Where an objective about the shape of the sessions ranks ahead
            // of gap slots, the events are laid out again on the sessions
            // with their slots spread over fewer or more of them
            if (
                $producers->runs(Producer::Reshaped)
                && (
                    $ranking->ranksAheadOfGapSlots(RepackObjective::FewestLoneParticipantSessions)
                    || $ranking->ranksAheadOfGapSlots(RepackObjective::FewestLoneEventSessions)
                    || $ranking->ranksAheadOfGapSlots(RepackObjective::FewestIdleSessions)
                )
            ) {
                [$positions, $unplaced, $capacityViolations, $madeBy] = $this->reshaped(
                    $positions,
                    $unplaced,
                    $capacityViolations,
                    $madeBy,
                    $chooser,
                    $ranking,
                    $indexed,
                    $options,
                    $effort,
                    $producers
                );
            }

            if (
                $producers->runs(Producer::HeldInPlace)
                && $current !== []
                && in_array(RepackObjective::LeastChurn, $options->objectives, true)
            ) {
                [$positions, $unplaced, $capacityViolations, $madeBy] = $this->keepingCurrentPositions(
                    $positions,
                    $unplaced,
                    $capacityViolations,
                    $madeBy,
                    $chooser,
                    $metrics,
                    $ranking,
                    $indexed,
                    $options,
                    $effort,
                    $producers
                );
            }

            // And single events are moved where that serves an objective
            // and costs nothing that outranks it. A schedule turned down on
            // the way is polished too, with what the budget has left, and
            // taken where it then ranks better: the choice that turned it
            // down was made before the polish
            if ($producers->runs(Producer::Polish)) {
                $indexById = array_flip($ids);
                $polish = new ObjectivePolish($ranking, $problem, $effort->afterPacking());
                [$polished, $fromAside] = $chooser->afterPolish(
                    new Candidate(
                        $positions,
                        array_map(static fn(UnplacedEvent $event): int => $indexById[$event->getEventId()], $unplaced),
                        $madeBy
                    ),
                    static fn(array $schedule, array $left): array => $polish->improve($schedule, $left)
                );
                $positions = $polished->positions;
                if ($fromAside) {
                    $unplaced = [];
                    $capacityViolations = [];
                }
            }
        }

        // Where an objective ranks ahead of gap slots, the outcome ranks no
        // lower on the list's order than the repack with no objective, at
        // every budget: that repack is made on an effort of its own, as the
        // same request with no objective is, and returned where it ranks
        // better on events placed and then the list's order. The floor
        // above is made as with no objective but for its ties and, below
        // the default budget, the fourth and fifth schedules, and the steps
        // after it can lose what the repack with no objective keeps
        // (decision 104 of the design note). It is made in the repacker's
        // order of the events, which with LeastChurn the current positions
        // help to decide, so that the outcome stays the same whatever the
        // ids. A search the budget stops in it is one the outcome reports,
        // since a larger budget could make that repack the better one. It is
        // not made where the floor made every choice as it makes them, since
        // it is then the floor, which nothing returned ranks below, nor where
        // the outcome leaves nothing out and every figure at zero, since
        // nothing can rank better
        $withoutObjective = null;
        if (
            !$gapSlotsFirst
            && !$floorIsWithoutObjective
            && $producers->runs(Producer::WithoutObjective)
            && ($unplaced !== [] || array_sum($ranking->key($positions)) > 0)
        ) {
            $withoutObjective = RepackEffort::of($options->stepBudget);
            [$alonePositions, $aloneUnplaced, $aloneViolations] = $this->solve(
                array_keys($pairs),
                $problem,
                $indexed,
                $options,
                $withoutObjective,
                $producers,
                null,
                null,
                true,
                true,
                true,
                true
            );
            if (
                [count($aloneUnplaced), ...$ranking->key($alonePositions)]
                < [count($unplaced), ...$ranking->key($positions)]
            ) {
                $positions = $alonePositions;
                $unplaced = $aloneUnplaced;
                $capacityViolations = $aloneViolations;
            }
        }

        usort(
            $unplaced,
            static fn(UnplacedEvent $x, UnplacedEvent $y): int => strcmp($x->getEventId(), $y->getEventId())
        );

        // The audit reports what is true of the returned schedule
        $violations = new RepackAuditor()->audit(
            $positions,
            $pairs,
            $indexed->pins,
            $ids,
            $indexed->participants,
            $indexed->participantIndexes
        );
        foreach ($unplaced as $unplacedEvent) {
            $violations[] = new EventUnplaced(
                $unplacedEvent->getEventId(),
                $unplacedEvent->getReason(),
                $unplacedEvent->getParticipant()
            );
        }
        // The planner reports the over-capacity participants by shortfall
        // and then by index; the outcome lists them by shortfall and then
        // by id, the grid's own violation after them
        usort($capacityViolations, static function (RepackViolation $x, RepackViolation $y): int {
            if (!$x instanceof CapacityExceeded || !$y instanceof CapacityExceeded) {
                return 0;
            }
            $px = $x->getParticipant();
            $py = $y->getParticipant();
            if ($px === null || $py === null) {
                return ($px === null) <=> ($py === null);
            }

            $byShortfall = $y->getShortfall() <=> $x->getShortfall();

            return $byShortfall !== 0 ? $byShortfall : strcmp($px->getId(), $py->getId());
        });
        foreach ($capacityViolations as $violation) {
            $violations[] = $violation;
        }

        $kindOrder = array_flip(array_map(
            static fn(ViolationKind $kind): string => $kind->value,
            ViolationKind::cases()
        ));
        usort(
            $violations,
            static fn(RepackViolation $x, RepackViolation $y): int => $kindOrder[$x->getKind()->value] <=> $kindOrder[$y->getKind()->value]
        );

        $assignments = [];
        foreach ($positions as $eventIndex => [$session, $slot]) {
            $assignments[] = new SlotAssignment(
                $ids[$eventIndex],
                $session,
                $slot,
                $grid->hasInstants() ? $grid->getSlotTime($session, $slot) : null
            );
        }
        usort(
            $assignments,
            static fn(SlotAssignment $x, SlotAssignment $y): int => strcmp($x->getEventId(), $y->getEventId())
        );

        $movedIds = [];
        foreach ($metrics->moved($positions) as $eventIndex) {
            $movedIds[] = $ids[$eventIndex];
        }
        usort($movedIds, strcmp(...));

        $outcome = new RepackOutcome(
            $assignments,
            $unplaced,
            $violations,
            $effort->stopped() || ($withoutObjective?->stopped() ?? false),
            $metrics->loneEventSessions($positions),
            $metrics->idleSessions($positions),
            $movedIds,
            $metrics->loneParticipantSessions($positions)
        );

        if ($options->throwOnViolations && !$outcome->isClean()) {
            throw new RepackViolationsException($outcome);
        }

        return $outcome;
    }

    /**
     * How many schedules are made around the events that stay where they
     * are, at most, when the fewest moved events are asked for: the first
     * keeps every event that can stay, and each one after it lets go of
     * the events that had to do with what the one before it did worse.
     */
    private const int KEEP_ATTEMPTS = 3;

    /**
     * The order the fifth schedule of solve() plans the events in: each
     * event's place in the order of the rounds times this prime (the one
     * nearest 2^32 over the golden ratio), modulo the largest prime below
     * 2^32, ascending. A fixed, scrambled order that spreads the events of
     * one round over the whole list; any such order would do, and this one
     * is fixed so that the output is. Below the modulus the map is one to
     * one, and the product stays an integer for every place below
     * 3,474,701,543 (PHP_INT_MAX over this number), far more events than
     * a request can hold.
     */
    private const int SCRAMBLE_FACTOR = 2_654_435_761;

    /** The prime of SCRAMBLE_FACTOR */
    private const int SCRAMBLE_MODULUS = 4_294_967_291;

    /**
     * The schedule with the fewest moved events that is found, for a
     * request whose options ask for them: never one that places fewer
     * events than the schedule given, or as many with more gap slots.
     *
     * Every event that can stay at its current position is held there, as
     * a pinned event is, and the other events are placed around them by
     * the same steps as any request (solve()). Which events can stay is
     * decided by taking them in the repacker's order of events: an event
     * stays when its position is on the grid, has room left, and holds no
     * other event, pinned or staying, of either of its participants.
     *
     * Where that schedule places fewer events than the one given, the
     * last placement step is run on it with the staying events free to
     * move again, until it places as many: an alternating path moves a
     * few events and leaves the rest where they are. Where it then has
     * more gap slots than the one given, the search for fewer gap slots
     * is run on it in the same way; it changes the events around a gap
     * first.
     *
     * Where it is still worse on one of the two, the staying events that
     * had to do with it are let go (those a participant with a gap has in
     * the session of the gap, or, when that lets go of nothing, every
     * event of that session; and every event of the participants of an
     * unplaced event, when more events are unplaced than in the schedule
     * given), and the rest are held for another attempt; KEEP_ATTEMPTS
     * bounds how often. The attempts stop at the first that is no worse
     * than the schedule given on those two figures, because one that
     * holds fewer events can only move more. Of all the schedules made,
     * the given one included, the best by events placed, then gap slots,
     * then the objectives in their order is returned, and the given one
     * on a tie.
     *
     * The attempts spend what the two budgets have left and have none of
     * their own. A participant never has more events staying than it has
     * positions free, so the capacity figures of an attempt are those of
     * the request once the staying events are added back to the demand
     * and to the capacity it was planned with.
     *
     * Every choice between the schedules is made by the chooser given; a
     * schedule it turns down on the way that places every event is kept
     * aside with it, for the polish to try as well.
     *
     * @param array<int, array{int, int}> $positions The schedule to improve on
     * @param list<UnplacedEvent> $unplaced Its unplaced events
     * @param array<RepackViolation> $capacityViolations Its capacity violations
     * @param Producer $madeBy How it was made
     * @param CandidateChooser $chooser On the ranking of the request
     *
     * @return array{array<int, array{int, int}>, list<UnplacedEvent>, array<RepackViolation>, Producer}
     *         The positions, the unplaced events, the capacity violations of the schedule chosen, and
     *         how it was made
     */
    private function keepingCurrentPositions(
        array $positions,
        array $unplaced,
        array $capacityViolations,
        Producer $madeBy,
        CandidateChooser $chooser,
        PlacementMetrics $metrics,
        Ranking $ranking,
        IndexedRequest $indexed,
        RepackOptions $options,
        RepackEffort $effort,
        Producers $producers
    ): array {
        $problem = $indexed->problem;
        $pairs = $problem->pairwise();
        $pinSlots = $problem->pinSlots;
        $slotCounts = $problem->slotCounts;
        $capacityPerSlot = $problem->capacityPerSlot;
        $ids = $indexed->eventIds;
        $indexById = array_flip($ids);

        // What a schedule made around the held events must not be worse on
        // than the schedule given: the figures ranked ahead of the fewest
        // moved events that the repacker searches for, which are gap slots
        // and whatever ranks ahead of them. The objectives after gap slots
        // only break ties, here as everywhere
        $searched = [...$ranking->aheadOf(RepackObjective::FewestGapSlots), RepackObjective::FewestGapSlots];
        $ahead = array_values(array_filter(
            $ranking->aheadOf(RepackObjective::LeastChurn),
            static fn(RepackObjective $figure): bool => in_array($figure, $searched, true)
        ));
        $gapSlotsAhead = in_array(RepackObjective::FewestGapSlots, $ahead, true);
        $gapSlotsFirst = $ranking->gapSlotsFirst();
        $objectives = $ranking->afterGapSlots();
        // The schedule given is held to those figures, and the search for
        // fewer gap slots is kept on them only where it wins, where
        // something ranks ahead of gap slots
        $onAhead = CandidateChooser::onRanking(
            static fn(array $schedule): array => $ranking->keyOf($schedule, $ahead),
            !$gapSlotsFirst
        );

        // Which events can stay, taken in the repacker's order of events,
        // which is the order of their indexes
        /** @var array<int, array{int, int}> $kept Event => the position it stays at */
        $kept = [];
        $taken = $problem->pinCounts;
        $busy = [];
        foreach ($problem->current as $eventIndex => [$session, $slot]) {
            if ($slot >= ($slotCounts[$session] ?? 0) || ($taken[$session][$slot] ?? 0) >= $capacityPerSlot) {
                continue;
            }
            foreach ($pairs[$eventIndex] as $pid) {
                if (isset($busy[$session][$slot][$pid]) || in_array($slot, $pinSlots[$session][$pid] ?? [], true)) {
                    continue 2;
                }
            }
            $kept[$eventIndex] = [$session, $slot];
            $taken[$session][$slot] = ($taken[$session][$slot] ?? 0) + 1;
            foreach ($pairs[$eventIndex] as $pid) {
                $busy[$session][$slot][$pid] = true;
            }
        }

        $leftOfGiven = array_map(static fn(UnplacedEvent $event): int => $indexById[$event->getEventId()], $unplaced);
        $given = new Candidate($positions, $leftOfGiven, $madeBy);
        $held = $given;

        for ($attempt = 0; $attempt < self::KEEP_ATTEMPTS && $kept !== []; ++$attempt) {
            // The staying events are held as pinned events are, and the
            // others are placed around them
            $keptOf = [];
            foreach (array_keys($kept) as $eventIndex) {
                foreach ($pairs[$eventIndex] as $pid) {
                    $keptOf[$pid] = ($keptOf[$pid] ?? 0) + 1;
                }
            }

            [$placed, $left, $violations, $shortfalls, $others] = $this->solve(
                array_values(array_diff(array_keys($pairs), array_keys($kept))),
                $problem->holding($kept),
                $indexed,
                $options,
                $effort,
                $producers,
                $gapSlotsFirst ? static fn(array $around): array => $metrics->score($around + $kept, $objectives) : null,
                $gapSlotsFirst ? null : static fn(array $around): array => $ranking->key($around + $kept)
            );
            $placed += $kept;
            ksort($placed);
            foreach ($others as $other) {
                $chooser->setAside(new Candidate($other->positions + $kept, [], $other->madeBy));
            }

            $leftOut = array_map(static fn(UnplacedEvent $event): int => $indexById[$event->getEventId()], $left);
            sort($leftOut);
            $leftBefore = $leftOut;

            // More events left out than in the schedule given: the staying
            // events may move again to let them in, along as short a path
            // as the last placement step finds
            if (count($leftOut) > count($given->left)) {
                $leftOut = new LeftoverRecolourer($effort->afterPacking())->place($problem, $placed, $leftOut, count($given->left));
                ksort($placed);
            }
            $made = new Candidate($placed, $leftOut, Producer::HeldInPlace);

            // As many placed and more gap slots, where gap slots rank ahead
            // of the moved events: the events around the gaps may move
            // again to close them. Where something ranks ahead of gap slots
            // too, that is kept only when it is no worse on any of them
            if (
                $gapSlotsAhead
                && $producers->runs(Producer::GapSearch)
                && count($leftOut) <= count($given->left)
                && $onAhead->prefers($given, $made)
            ) {
                $trial = $placed;
                $trialLeft = new GapSearch($effort->afterPacking())->improve($problem, $trial, $leftOut);
                ksort($trial);
                [$made, $turnedDown] = $onAhead->afterSearch(
                    $made,
                    new Candidate($trial, $trialLeft, Producer::GapSearch)
                );
                $chooser->setAside($turnedDown);
                $placed = $made->positions;
                $leftOut = $made->left;
            }

            if ($leftOut !== $leftBefore) {
                // Other events are unplaced now, so their reasons are given
                // again
                $left = $this->label($leftOut, [], $shortfalls, $problem, $ids, $indexed->participants, $effort->planning(), true);
            }

            if ($chooser->prefers($made, $held)) {
                $held = $made;
                $positions = $placed;
                $unplaced = $left;
                $capacityViolations = [];
                foreach ($violations as $violation) {
                    if ($violation instanceof CapacityExceeded) {
                        $participant = $violation->getParticipant();
                        $staying = $participant instanceof Participant
                            ? $keptOf[$indexed->participantIndexes[$participant->getId()]] ?? 0
                            : count($kept);
                        $violation = new CapacityExceeded(
                            $participant,
                            $violation->getDemand() + $staying,
                            $violation->getCapacity() + $staying
                        );
                    }
                    $capacityViolations[] = $violation;
                }
            }
            // No worse than the schedule given on the figures ahead
            if (!$onAhead->prefers($given, $made)) {
                break;
            }

            // Let go of the events this attempt went wrong around: those of
            // a participant in a session where it has a gap or a lone
            // event, where those rank ahead of the moved events
            $withGap = $gapSlotsAhead ? $metrics->gaps($placed) : [];
            if (in_array(RepackObjective::FewestLoneParticipantSessions, $ahead, true)) {
                foreach ($metrics->loneParticipantSessionsByParticipant($placed) as $pid => $bySession) {
                    foreach (array_keys($bySession) as $session) {
                        $withGap[$pid][$session] = ($withGap[$pid][$session] ?? 0) + 1;
                    }
                }
            }
            $short = [];
            if (count($leftOut) > count($given->left)) {
                foreach ($leftOut as $eventIndex) {
                    foreach ($pairs[$eventIndex] as $pid) {
                        $short[$pid] = true;
                    }
                }
            }
            $still = [];
            foreach ($kept as $eventIndex => $position) {
                foreach ($pairs[$eventIndex] as $pid) {
                    if (isset($short[$pid]) || isset($withGap[$pid][$position[0]])) {
                        continue 2;
                    }
                }
                $still[$eventIndex] = $position;
            }
            if (count($still) === count($kept)) {
                // Nothing of theirs is staying there: every event of the
                // sessions with a gap, then
                $sessions = [];
                foreach ($withGap as $bySession) {
                    $sessions += $bySession;
                }
                if (in_array(RepackObjective::FewestLoneEventSessions, $ahead, true)) {
                    foreach ($metrics->loneEventSessions($placed) as $session) {
                        $sessions[$session] = 1;
                    }
                }
                $still = array_filter($kept, static fn(array $position): bool => !isset($sessions[$position[0]]));
                if (count($still) === count($kept)) {
                    break;
                }
            }
            $kept = $still;
        }

        return [$positions, $unplaced, $capacityViolations, $held->madeBy];
    }

    /**
     * How many more sessions than the fewest that hold the rounds a
     * reshaped layout is tried on, at most.
     */
    private const int RESHAPE_SPAN = 2;

    /**
     * The best schedule found by laying the events out again on the
     * sessions with their slots spread over fewer or more of them, for a
     * request whose options rank the shape of the sessions (lone
     * participant-sessions, lone-event sessions, idle sessions) ahead of
     * gap slots: never one that places fewer events than the schedule
     * given, or as many and is worse by the ranking.
     *
     * The repacker fills the sessions from the first on, so a round robin
     * whose rounds do not divide into the sessions ends with a session of
     * a single round, in which every participant has one event; and on a
     * grid with more sessions than it needs it spreads the events with
     * idle sessions between them. Here the events are laid out as rounds
     * once, the number of slots the rounds take outside the sessions with
     * a pinned event is counted, and the events are then placed again by
     * the steps of any request (solve()) on the first K sessions of the
     * grid, for the fewest K that hold those slots and up to RESHAPE_SPAN
     * more, in two shapes each: every one of the K sessions with all its
     * slots, and the slots the rounds take spread evenly over the sessions
     * with no pinned event (the earlier sessions taking one more where
     * they do not divide). A session with a pinned event keeps all its
     * slots, and no session up to the last one with a pinned event is
     * left out. A schedule made on such a grid is one of the full grid:
     * it only leaves positions unused.
     *
     * The reshaped schedules spend what the two budgets have left. Nothing
     * is tried for a request that leaves an event unplaced, because the
     * capacity figures of a schedule made on fewer positions are not those
     * of the request; and a reshaped schedule is taken only when it places
     * every event.
     *
     * Every choice between the schedules is made by the chooser given; the
     * other schedule the search for fewer gap slots had in hand when it
     * made its choice is kept aside with it, where every event is placed
     * in both.
     *
     * @param array<int, array{int, int}> $positions The schedule to improve on
     * @param list<UnplacedEvent> $unplaced Its unplaced events
     * @param array<RepackViolation> $capacityViolations Its capacity violations
     * @param Producer $madeBy How it was made
     * @param CandidateChooser $chooser On the ranking of the request
     *
     * @return array{array<int, array{int, int}>, list<UnplacedEvent>, array<RepackViolation>, Producer}
     *         The positions, the unplaced events, the capacity violations of the schedule chosen, and
     *         how it was made
     */
    private function reshaped(
        array $positions,
        array $unplaced,
        array $capacityViolations,
        Producer $madeBy,
        CandidateChooser $chooser,
        Ranking $ranking,
        IndexedRequest $indexed,
        RepackOptions $options,
        RepackEffort $effort,
        Producers $producers
    ): array {
        $problem = $indexed->problem;
        $pairs = $problem->pairwise();
        $slotCounts = $problem->slotCounts;
        if ($unplaced !== [] || $capacityViolations !== [] || $pairs === []) {
            return [$positions, $unplaced, $capacityViolations, $madeBy];
        }

        $pinnedSessions = [];
        foreach ($problem->pinCounts as $session => $bySlot) {
            if (array_sum($bySlot) > 0) {
                $pinnedSessions[$session] = true;
            }
        }
        $lastPinned = $pinnedSessions === [] ? -1 : max(array_keys($pinnedSessions));

        // The fewest slots the events can take: as many as the busiest
        // participant has movable events, since it plays once a slot. A
        // complete round robin of an odd number needs one more, and so can
        // other requests, so that is tried where the fewest place nothing
        $load = [];
        foreach ($pairs as $pair) {
            foreach ($pair as $pid) {
                $load[$pid] = ($load[$pid] ?? 0) + 1;
            }
        }
        // and as many as the events need when a slot holds at most one
        // event for every two participants, and no more than its capacity
        $perSlot = max(1, min($problem->capacityPerSlot, intdiv(count($load), 2)));
        $least = max(max($load), intdiv(count($pairs) + $perSlot - 1, $perSlot));

        // The schedule given places every event, as every reshaped one
        // taken does
        $held = new Candidate($positions, [], $madeBy);
        $bestShape = null;
        $tried = [$slotCounts];
        foreach ([$least, $least + 1] as $needed) {
            $placedAll = false;
            foreach ($this->shapes($needed, $slotCounts, $pinnedSessions, $lastPinned) as $shape) {
                if (in_array($shape, $tried, true)) {
                    continue;
                }
                $tried[] = $shape;
                $onShape = $problem->withSlotCounts($shape);

                [$placed, $left, $violations] = $this->solve(
                    array_keys($pairs),
                    $onShape,
                    $indexed,
                    $options,
                    $effort,
                    $producers,
                    null,
                    static fn(array $schedule): array => $ranking->key($schedule),
                    false
                );
                if ($left !== [] || $violations !== []) {
                    continue;
                }
                $placedAll = true;

                $candidate = new Candidate($placed, [], Producer::Reshaped);
                if ($chooser->prefers($candidate, $held)) {
                    $held = $candidate;
                    $bestShape = $onShape;
                }
                if ($chooser->cannotBeBeaten($held)) {
                    break 2;
                }
            }
            if ($placedAll) {
                break;
            }
        }

        // The search for fewer gap slots is run once, on the reshaped
        // schedule chosen, on the grid it was made on: it is the part of
        // making a schedule that costs the most where a gap cannot be
        // avoided, and it decides nothing about the shape of the sessions
        $positions = $held->positions;
        if (
            $bestShape !== null
            && $producers->runs(Producer::GapSearch)
            && $ranking->metrics()->gapSlots($positions) > 0
        ) {
            [$held, $turnedDown] = $this->fewerGapSlots($bestShape, $held, $effort, $chooser);
            $chooser->setAside($turnedDown);
            $positions = $held->positions;
            ksort($positions);
        }

        return [$positions, $unplaced, $capacityViolations, $held->madeBy];
    }

    /**
     * The grids a reshaped layout is tried on for a number of slots: the
     * first K sessions of the grid, for the fewest K whose sessions with
     * no pinned event have that many slots and up to RESHAPE_SPAN more,
     * with those slots spread evenly over the sessions with no pinned
     * event (the earlier sessions taking one more where they do not
     * divide, and a session with fewer slots than its share passing the
     * rest on to the sessions after it, then before it). A session with a
     * pinned event keeps all its slots, and no session up to the last one
     * with a pinned event is left out. A spread that gives a session fewer
     * than two slots is not tried: every participant in such a session
     * would have one event there.
     *
     * @param array<int, int> $slotCounts
     * @param array<int, true> $pinnedSessions
     *
     * @return list<array<int, int>> Session => slot count, for the sessions kept
     */
    private function shapes(int $needed, array $slotCounts, array $pinnedSessions, int $lastPinned): array
    {
        $shapes = [];
        $fewest = null;
        for ($kept = max(1, $lastPinned + 1); $kept <= count($slotCounts); ++$kept) {
            $free = [];
            $room = 0;
            for ($session = 0; $session < $kept; ++$session) {
                if (!isset($pinnedSessions[$session])) {
                    $free[] = $session;
                    $room += $slotCounts[$session];
                }
            }
            if ($room < $needed) {
                continue;
            }
            $fewest ??= $kept;
            if ($kept > $fewest + self::RESHAPE_SPAN) {
                break;
            }
            if ($free === [] || (count($free) > 1 && intdiv($needed, count($free)) < 2)) {
                continue;
            }

            $shape = array_slice($slotCounts, 0, $kept, true);
            $share = intdiv($needed, count($free));
            $extra = $needed % count($free);
            $owed = 0;
            foreach ($free as $at => $session) {
                $want = $share + ($at < $extra ? 1 : 0) + $owed;
                $shape[$session] = min($want, $slotCounts[$session]);
                $owed = $want - $shape[$session];
            }
            foreach (array_reverse($free) as $session) {
                $take = min($owed, $slotCounts[$session] - $shape[$session]);
                $shape[$session] += $take;
                $owed -= $take;
            }
            $shapes[] = $shape;
        }

        return $shapes;
    }

    /**
     * A schedule of some of the movable events around what is held in
     * place: the steps of a repack from the laying out of the rounds to
     * the reasons of the events left unplaced.
     *
     * A repack with no objective calls this once, with every movable
     * event and the pinned events. The fewest moved events call it again
     * with the events that do not stay where they are, and the staying
     * ones among what is held.
     *
     * Each step that makes a schedule (a Producer) hands it to one
     * CandidateChooser as a Candidate, and the chooser decides whether it
     * takes the place of the schedule in hand and what is kept aside for
     * the polish. The objectives, when a score is given, decide there only
     * where nothing that outranks them is at stake: between the planned
     * schedule and the rounds as they were laid out when both place as
     * many events and neither has a gap, and between the schedule so far
     * and the third, the fourth or the fifth one when both place as many
     * events with as many gap slots. Either way the schedule returned places as many events, with
     * as many gap slots, as it would with no score.
     *
     * @param list<int> $subset The events to place, as indexes into the events of $problem, ascending
     * @param RepackProblem $problem Every movable event, in the repacker's order of events (by its
     *                               two participants, then by id), on the grid to place them on,
     *                               with what is held in place as its pins
     * @param IndexedRequest $indexed The request, for the ids and the participants
     * @param RepackEffort $effort What the repack may spend, and the record of what stopped a search
     * @param Producers $producers The producers run: every one, but in a test
     * @param (\Closure(array<int, array{int, int}>): list<int>)|null $score What the objectives make
     *        of a schedule of the subset, given as positions by event index, to break the ties of
     *        events placed and gap slots by; null with no objective, or with one ahead of gap slots
     * @param (\Closure(array<int, array{int, int}>): list<int>)|null $ranked Every figure of a
     *        schedule of the subset, given as above, in the order of the ranking, for a ranking with
     *        an objective ahead of gap slots: every choice is then made on events placed and then on
     *        these; null otherwise
     * @param bool $searchGaps Whether the search for fewer gap slots is run on the schedules made
     *                         here; the reshaped layouts run it once, on the one chosen
     * @param bool $floor Whether this is the schedule of the whole request that every outcome is
     *                    made from and held to: only it is offered the fourth schedule (the rounds
     *                    laid on the positions with room) and the fifth (the events planned in a
     *                    scrambled order), not the schedules of the objectives made after it, whose
     *                    later choices could then turn out worse
     * @param bool $gapSlotsFirst Whether no objective ranks ahead of gap slots, for the floor:
     *                            where one does, below the default budget the fourth and the
     *                            fifth schedule are kept only where they place more events
     * @param bool $lateStartsBreakTies Whether late starts break the ties of everything else between
     *                                  the schedules made here, for the floor of a request whose
     *                                  outcome it is: no objective acts after it
     *
     * @return array{array<int, array{int, int}>, list<UnplacedEvent>, array<RepackViolation>, array<int, int>, list<Candidate>, Producer, bool}
     *         The positions by index into the events of $problem (ascending), the events of the subset with none and
     *         their reasons, the planner's capacity violations, the shortfall of every
     *         over-capacity participant by its index, the schedules of every event of the
     *         subset turned down for the polish: with $ranked, those a search for fewer gap slots
     *         had in hand and its choice by the ranking turned down; for the floor of a request with
     *         an objective ahead of gap slots, the schedule of the first choice that the repack with
     *         no objective takes on its late starts; and, for the floor without
     *         $lateStartsBreakTies, the rounds laid on the positions with room where the schedule
     *         had late starts alone or where they leave nothing to gain (by index into the events
     *         of $problem, ascending), how the schedule returned was made, and, for the floor of a
     *         request with an objective ahead of gap slots, whether every choice made was the one
     *         the repack with no objective makes, so that the schedule returned is that repack's
     *         (false for every other call)
     */
    private function solve(
        array $subset,
        RepackProblem $problem,
        IndexedRequest $indexed,
        RepackOptions $options,
        RepackEffort $effort,
        Producers $producers,
        ?\Closure $score,
        ?\Closure $ranked,
        bool $searchGaps = true,
        bool $floor = false,
        bool $gapSlotsFirst = true,
        bool $lateStartsBreakTies = false
    ): array {
        $ids = $indexed->eventIds;
        $participants = $indexed->participants;

        // The events of the subset, still in the repacker's order
        [$ofSubset] = $problem->withEvents($subset);

        // Where the pins close a position to every event, as the first
        // rounds of a season pinned in order do, the rounds are laid on the
        // positions an event can take first. Where that places every event
        // with no gap and no late start, no schedule ranks better with no
        // objective (CandidateChooser::cannotBeBeaten()). So where no
        // objective acts after this schedule, it is returned and nothing
        // else is made: the planned schedule, whose packing spent the whole
        // first budget on such seasons and gained nothing, is never made.
        // Where one acts, the steps of the objectives start from the
        // schedule chosen below, as before, and this one is kept aside for
        // their polish, which takes it where it then ranks better: an
        // outcome with an objective is then never worse by its ranking than
        // the outcome without one (decision 96 of the design note).
        // Otherwise it is the fourth schedule below, laid once
        /** @var array<int, array{int, int}>|null $laidOnRoom By index into the events of $ofSubset */
        $laidOnRoom = null;
        $keepLaidAside = false;
        if (
            $floor
            && $producers->runs(Producer::FreePositionLayout)
            && $problem->closesAPosition()
        ) {
            // On the layout's allowance, whose work limit is the trial's
            // (RepackEffort::trial()): the same layout as the fourth
            // schedule's, and a search it stops is one the effort stopped
            $laidOnRoom = RoundColouring::of($ofSubset, $effort->layout(), true);
            $onRoom = new PlacementMetrics($ofSubset);
            $firstChooser = CandidateChooser::gapSlotsFirst($onRoom->gapSlots(...), null, $onRoom->lateStarts(...));
            $laid = new Candidate(
                $laidOnRoom,
                array_values(array_diff(array_keys($ofSubset->events), array_keys($laidOnRoom))),
                Producer::FreePositionLayout
            );
            if ($firstChooser->cannotBeBeaten($laid)) {
                if ($lateStartsBreakTies) {
                    $positions = [];
                    foreach ($laidOnRoom as $at => $position) {
                        $positions[$subset[$at]] = $position;
                    }
                    ksort($positions);

                    return [$positions, [], [], [], [], Producer::FreePositionLayout, false];
                }
                $keepLaidAside = true;
            }
        }

        // Then by round, so that the planner fills sessions with whole
        // rounds (RoundColouring). An event the rounds could not hold
        // comes after every round
        /** @var array<int, int> $firstPlaceOf Session => the place in grid order of its first slot */
        $firstPlaceOf = [];
        $positionCount = 0;
        foreach ($problem->slotCounts as $session => $slotCount) {
            $firstPlaceOf[$session] = $positionCount;
            $positionCount += $slotCount;
        }
        // The layout's search spends no step of the two pools below. It
        // has a work limit of its own, and the caller's budget decides how
        // much of that limit it gets: all of it at the default and above
        $roundPositions = RoundColouring::of($ofSubset, $effort->layout());
        $roundOf = [];
        foreach (array_keys($ofSubset->events) as $at) {
            $roundOf[$at] = isset($roundPositions[$at])
                ? $firstPlaceOf[$roundPositions[$at][0]] + $roundPositions[$at][1]
                : $positionCount;
        }
        $byRound = array_keys($ofSubset->events);
        usort($byRound, static fn(int $x, int $y): int => [$roundOf[$x], $x] <=> [$roundOf[$y], $y]);

        // The events in that order are the problem everything below works
        // on, and an event's index from here on is its place in it
        [$inRounds] = $ofSubset->withEvents($byRound);
        $edges = $inRounds->pairwise();
        // The gap slots and the late starts of a schedule of these events
        $figures = new PlacementMetrics($inRounds);
        /** @var array<string> $eventIds */
        $eventIds = [];
        /** @var array<int, array{int, int}> $roundLayout Event index => the position of its round */
        $roundLayout = [];
        /** @var list<int> $indexOf Event index here => its index into $ids */
        $indexOf = [];
        foreach ($byRound as $eventIndex => $at) {
            if (isset($roundPositions[$at])) {
                $roundLayout[$eventIndex] = $roundPositions[$at];
            }
            $indexOf[] = $subset[$at];
            $eventIds[] = $ids[$subset[$at]];
        }

        // A schedule by index into $ids, which is how the caller, and so
        // the score, has it
        $asGiven = static function (array $schedule) use ($indexOf): array {
            $keyed = [];
            foreach ($schedule as $eventIndex => $position) {
                $keyed[$indexOf[$eventIndex]] = $position;
            }
            ksort($keyed);

            return $keyed;
        };
        // Where an objective ranks ahead of gap slots, every choice below is
        // made on the number of events placed and then on the ranking.
        // Elsewhere on events placed, gap slots and then the objectives, and
        // where the schedule of the request is the outcome (no objective
        // acts after it), late starts break the ties of everything else.
        // Elsewhere the steps of the objectives start from the schedule
        // chosen here, and one chosen for fewer late starts can lead them to
        // an outcome worse by its own ranking (decision 76 of the design
        // note). The chooser counts on schedules of the events in the order
        // of the rounds; the score and the ranking count on schedules by
        // index into $ids
        $chooser = $ranked instanceof \Closure
            ? CandidateChooser::onRanking(static fn(array $schedule): array => $ranked($asGiven($schedule)))
            : CandidateChooser::gapSlotsFirst(
                static fn(array $schedule): int => $figures->gapSlots($schedule),
                $score instanceof \Closure ? static fn(array $schedule): array => $score($asGiven($schedule)) : null,
                $lateStartsBreakTies ? $figures->lateStarts(...) : null
            );
        // For the floor of a request with an objective ahead of gap slots,
        // the chooser of the repack with no objective, which breaks the
        // ties of gap slots by late starts. Where that repack would make
        // every choice below as this one makes it, the schedule returned is
        // the one it returns, made on the same steps, and the repacker need
        // not make it again (decision 104 of the design note). Where the
        // rounds laid on the positions with room leave nothing to gain, it
        // returned them above
        $withoutObjective = $floor && !$gapSlotsFirst
            ? CandidateChooser::gapSlotsFirst(
                static fn(array $schedule): int => $figures->gapSlots($schedule),
                null,
                $figures->lateStarts(...)
            )
            : null;
        $asWithoutObjective = $withoutObjective instanceof CandidateChooser && !$keepLaidAside;
        $searchesGaps = $searchGaps && $producers->runs(Producer::GapSearch);
        if ($keepLaidAside && $laidOnRoom !== null) {
            $inRoundOrder = array_flip($byRound);
            $aside = [];
            foreach ($laidOnRoom as $at => $position) {
                $aside[$inRoundOrder[$at]] = $position;
            }
            $chooser->setAside(new Candidate($aside, [], Producer::FreePositionLayout));
        }

        // The planned schedule: sessions by the weights, then slots
        [$plannedPositions, $plannedLeft, $dropped, $plan, $ceiling] = $this->planned(
            $inRounds,
            $eventIds,
            $participants,
            $options,
            $effort
        );
        $held = new Candidate($plannedPositions, $plannedLeft, Producer::Planned);

        // Contiguity comes ahead of the weights the sessions were chosen
        // by. The rounds are a schedule themselves, made with no regard to
        // the weights: where they place more events than the planned
        // schedule, or as many with fewer gap slots, they are the schedule,
        // and a tie is broken as every later choice breaks it but only
        // where neither has a gap: the search for fewer gap slots starts
        // from the schedule chosen here (CandidateChooser::opening())
        if ($producers->runs(Producer::RoundLayout)) {
            $rounds = new Candidate(
                $roundLayout,
                array_values(array_diff(array_keys($edges), array_keys($roundLayout))),
                Producer::RoundLayout
            );
            $planned = $held;
            $held = $chooser->opening($planned, $rounds);
            // Where an objective ranks ahead of gap slots, this is the floor
            // of the request, made as with no objective but for the late
            // starts, which do not break its ties: the objectives' steps
            // start from it (decision 76). Where the repack with no
            // objective would have taken the other schedule on its late
            // starts (two schedules with no gap), that one is kept aside for
            // the polish, where it places every event, which takes it
            // where it then ranks better, so that the outcome is not worse
            // by its own ranking than the repack with no objective
            // (decision 102 of the design note)
            if ($withoutObjective instanceof CandidateChooser) {
                // The schedule held here takes the rounds only where they
                // are better on events placed or gap slots, so that late
                // starts can only have chosen the rounds
                $theirs = $withoutObjective->opening($planned, $rounds);
                if ($held === $planned && $theirs === $rounds) {
                    $chooser->setAside($rounds);
                }
                $asWithoutObjective = $asWithoutObjective && $theirs === $held;
            }
        }

        // And where the schedule still has a gap, look for a placement of
        // as many events that has fewer gap slots. It spends from the
        // second pool, and a schedule with no gap never reaches it. Where
        // something ranks ahead of gap slots, what it finds is kept only
        // when it is better by the ranking
        if ($searchesGaps) {
            [$held, $turnedDown] = $this->fewerGapSlots($inRounds, $held, $effort, $chooser);
            $chooser->setAside($turnedDown);
        }

        // Both schedules so far come from the events taken round by round.
        // Where that still leaves something to gain (fewer events placed
        // than the ceiling no placement can pass, or a gap), the events
        // are planned once more in the order of their participants, which
        // drops other events of an over-capacity participant and fills the
        // sessions another way. It is a third schedule, made on what the
        // two budgets have left, and it is returned only when the chooser
        // takes it over the schedule in hand. The order is the structural
        // one, so it depends on the ids no more than the rounds
        $byParticipants = array_flip($byRound);
        ksort($byParticipants);
        $byParticipants = array_values($byParticipants);
        if (
            $producers->runs(Producer::ParticipantOrder)
            && (
                ($ceiling !== null && count($held->positions) < $ceiling)
                || $figures->gapSlots($held->positions) > 0
                || $chooser->ranksAboveZero($held)
            )
            && $byParticipants !== array_keys($byParticipants)
        ) {
            [$otherPositions, $otherLeft, $otherDropped, $otherPlan] = $this->plannedInOrder(
                $byParticipants,
                $inRounds,
                $eventIds,
                $participants,
                $options,
                $effort
            );
            $third = new Candidate($otherPositions, $otherLeft, Producer::ParticipantOrder);

            // What its search turns down is kept aside for the polish
            // whether or not the third schedule is then kept, unlike the
            // fourth and fifth schedules' below the default budget: it is
            // made on the pools at every budget, and the polish can make
            // that schedule the best (decision 103 of the design note)
            if ($searchesGaps && count($otherLeft) <= count($held->left)) {
                [$third, $turnedDown] = $this->fewerGapSlots($inRounds, $third, $effort, $chooser);
                $chooser->setAside($turnedDown);
            }
            $takesThird = $chooser->takes($third, $held);
            $asWithoutObjective = $asWithoutObjective && $withoutObjective?->takes($third, $held) === $takesThird;
            if ($takesThird) {
                $held = $third;
                $dropped = $otherDropped;
                $plan = $otherPlan;
            }
        }

        // The rounds laid out once more, on the positions an event can
        // take only (RoundColouring). Where the first rounds are pinned in
        // order, the positions they close are the first ones, and the
        // layout above counts them among its rounds, so it has too few to
        // hold the events. It is a fourth schedule, made only where the
        // schedule so far leaves an event unplaced, a gap or a late start
        // and the pins close a position (elsewhere the two layouts are the
        // same; a late start counts since the exact search packs the
        // planned schedule without a gap where the greedy packing did not,
        // and the rounds laid here have fewer late starts), on the layout's
        // work limit (laid already, where it was tried first above) and on
        // what the second pool has left. The search for fewer gap slots
        // runs on it where it is already better before the search, or,
        // where gap slots rank ahead of every objective, where the schedule
        // in hand has a gap and it is as good on events placed and gap
        // slots: what breaks that tie (late starts with no objective, the
        // objectives' score with one) must not decide whether the gap is
        // searched, or a repack with an objective can keep a gap slot the
        // repack without one closes (decision 100 of the design note). An
        // objective ranked ahead of gap slots is not promised that, so it
        // does not pay for the search. It is returned only where the
        // chooser takes it
        //
        // The two are made on a trial of the effort (RepackEffort::trial()):
        // below the default budget it runs apart from the pools, so that a
        // schedule made and not kept leaves the steps after it as they
        // would be without it (#244). And where an objective ranks ahead of
        // gap slots, there they are kept only where they place more
        // events: one kept for fewer gap slots with as many placed hands
        // the objectives' steps (the reshaped layouts, the polish) another
        // schedule to start from, and on shortened work limits they can
        // get it less far than the one in hand (decision 77 of the design
        // note). At the default budget and above the trial is the effort
        // itself, and they are kept on the ranking, as before
        $trial = $effort->trial();
        $onlyMorePlaced = $trial->runsApart() && !$gapSlotsFirst;
        $extraTurnedDown = null;
        $extraKept = false;
        $free = null;
        if (
            $floor
            && $producers->runs(Producer::FreePositionLayout)
            && (
                $held->left !== []
                || $figures->gapSlots($held->positions) > 0
                || $figures->lateStarts($held->positions) > 0
            )
            && $problem->closesAPosition()
        ) {
            $localIndexOf = array_flip($byRound);
            $freeLayout = [];
            foreach ($laidOnRoom ?? RoundColouring::of($ofSubset, $trial->layout(), true) as $at => $position) {
                $freeLayout[$localIndexOf[$at]] = $position;
            }
            ksort($freeLayout);
            $free = new Candidate(
                $freeLayout,
                array_values(array_diff(array_keys($edges), array_keys($freeLayout))),
                Producer::FreePositionLayout
            );
        }
        if ($free !== null && $chooser->onlyLateStartsToGain($held)) {
            // Laid for late starts alone, where objectives act after this:
            // it is not chosen here, since the steps of the objectives
            // start from the schedule chosen here and could end worse from
            // it, but handed to their polish as a schedule turned down,
            // which takes it where it then ranks better. The repack with no
            // objective, whose late starts break ties, could take it here
            $chooser->setAside($free);
            $asWithoutObjective = false;
        } elseif ($free !== null) {
            $heldGapSlots = $figures->gapSlots($held->positions);
            // Whether the search runs where gap slots rank ahead of every
            // objective and the schedule in hand has a gap (decision 100)
            $tiesOnGapSlots = $heldGapSlots > 0
                && count($free->left) <= count($held->left)
                && $figures->gapSlots($free->positions) <= $heldGapSlots;
            $searchesFree = $searchesGaps
                && ($chooser->prefers($free, $held) || ($gapSlotsFirst && $tiesOnGapSlots));
            $asWithoutObjective = $asWithoutObjective
                && $searchesFree === ($searchesGaps && ($withoutObjective?->prefers($free, $held) || $tiesOnGapSlots));
            if ($searchesFree) {
                [$free, $extraTurnedDown] = $this->fewerGapSlots($inRounds, $free, $trial, $chooser);
            }
            $takesFree = $chooser->takes($free, $held, $onlyMorePlaced);
            $asWithoutObjective = $asWithoutObjective && $withoutObjective?->takes($free, $held) === $takesFree;
            if ($takesFree) {
                $held = $free;
                $extraKept = true;
            }
        }

        // And where the schedule still places fewer events than the
        // ceiling of the last placement step, the events are planned once
        // more in an order scrambled from the order of the rounds (by
        // their place in it, times a large odd number, modulo a prime):
        // the last placement step, which places what the planner and the
        // packer left over, finds room from another start. It is the
        // fifth schedule, made on the same trial as the fourth, and it
        // is returned on the same terms as the fourth. The order is made
        // from the order of the rounds, so it depends on the ids no more
        // than they do (#162)
        if (
            $floor
            && $producers->runs(Producer::ScrambledOrder)
            && $ceiling !== null
            && count($held->positions) < $ceiling
        ) {
            $scrambled = array_keys($edges);
            usort(
                $scrambled,
                static fn(int $x, int $y): int => [($x * self::SCRAMBLE_FACTOR) % self::SCRAMBLE_MODULUS, $x]
                    <=> [($y * self::SCRAMBLE_FACTOR) % self::SCRAMBLE_MODULUS, $y]
            );
            [$otherPositions, $otherLeft, $otherDropped, $otherPlan] = $this->plannedInOrder(
                $scrambled,
                $inRounds,
                $eventIds,
                $participants,
                $options,
                $trial
            );
            $fifth = new Candidate($otherPositions, $otherLeft, Producer::ScrambledOrder);
            $takesFifth = $chooser->takes($fifth, $held, $onlyMorePlaced);
            $asWithoutObjective = $asWithoutObjective && $withoutObjective?->takes($fifth, $held) === $takesFifth;
            if ($takesFifth) {
                $held = $fifth;
                $dropped = $otherDropped;
                $plan = $otherPlan;
                $extraKept = true;
            }
        }

        // What the two schedules of a trial apart turned down counts only
        // where one of them is kept; a search they stopped is one the
        // effort stopped either way (RepackEffort)
        if ($trial->turnedDownCounts($extraKept)) {
            $chooser->setAside($extraTurnedDown);
        }

        return [
            $asGiven($held->positions),
            $this->label($held->left, $dropped, $plan->shortfalls, $inRounds, $eventIds, $participants, $effort->planning()),
            $plan->violations,
            $plan->shortfalls,
            array_map(
                static fn(Candidate $schedule): Candidate => new Candidate($asGiven($schedule->positions), [], $schedule->madeBy),
                $chooser->turnedDown()
            ),
            $held->madeBy,
            $asWithoutObjective,
        ];
    }

    /**
     * The search for a placement of as many events with fewer gap slots,
     * run on a candidate of solve() or of the reshaped layouts, and the
     * chooser's choice between the two (CandidateChooser::afterSearch()):
     * with gap slots first, what the search finds; with an objective ahead
     * of gap slots, what it finds only when it is better by the number of
     * events placed and then the ranking, since a search for fewer gap
     * slots can cost what ranks ahead of them.
     *
     * @return array{Candidate, Candidate|null} The candidate kept, and the other one where the
     *                                          chooser turned it down
     */
    private function fewerGapSlots(
        RepackProblem $problem,
        Candidate $candidate,
        RepackEffort $effort,
        CandidateChooser $chooser
    ): array {
        $positions = $candidate->positions;
        $left = new GapSearch($effort->afterPacking())->improve($problem, $positions, $candidate->left);

        return $chooser->afterSearch($candidate, new Candidate($positions, $left, Producer::GapSearch));
    }

    /**
     * The planned schedule of the events taken in another order: planned()
     * on the events listed in that order, with what it returns written
     * again by the indexes of the order of the rounds, which everything
     * else in solve() is written in.
     *
     * @param list<int> $order The events by their index in the order of the rounds, in the order
     *                         to plan them in
     * @param RepackProblem $problem The events in the order of the rounds
     * @param array<string> $eventIds
     * @param array<Participant> $participants
     *
     * @return array{array<int, array{int, int}>, list<int>, array<int, UnplacedEvent>, LoadPlan}
     *         The positions, the events with none (ascending), the over-capacity drops and the
     *         plan, by index in the order of the rounds
     */
    private function plannedInOrder(
        array $order,
        RepackProblem $problem,
        array $eventIds,
        array $participants,
        RepackOptions $options,
        RepackEffort $effort
    ): array {
        [$inOrder, $order] = $problem->withEvents($order);
        $otherIds = [];
        foreach ($order as $eventIndex) {
            $otherIds[] = $eventIds[$eventIndex];
        }
        [$otherPositions, $otherLeft, $otherDropped, $otherPlan] = $this->planned(
            $inOrder,
            $otherIds,
            $participants,
            $options,
            $effort
        );

        // Back to the indexes everything else is written in
        $positions = [];
        foreach ($otherPositions as $at => $position) {
            $positions[$order[$at]] = $position;
        }
        ksort($positions);
        $dropped = [];
        foreach ($otherDropped as $at => $drop) {
            $dropped[$order[$at]] = $drop;
        }
        $left = array_map(static fn(int $at): int => $order[$at], $otherLeft);
        sort($left);

        return [$positions, $left, $dropped, $otherPlan];
    }

    /**
     * The planned schedule of the events taken in the order given: the
     * session of every event by the weights, each session packed, what
     * that leaves over swept to the first free position, and the last
     * placement step for what is still unplaced.
     *
     * The planner and the packer take the events in index order, so the
     * order of the list is what this schedule depends on beside the
     * request itself.
     *
     * @param RepackProblem $problem The events in the order to take them in
     * @param array<string> $eventIds Event index => caller event id
     * @param array<Participant> $participants
     * @param RepackEffort $effort Its planning pool for the planning and the packing, the other
     *                            for the last placement step
     *
     * @return array{array<int, array{int, int}>, list<int>, array<int, UnplacedEvent>, LoadPlan, int|null}
     *         The positions by event index, the events with none (ascending), the planner's
     *         over-capacity drops by event index, the plan, and the ceiling of the last placement
     *         step (a number of placed events no placement exceeds), or null when every event
     *         was placed without it
     */
    private function planned(
        RepackProblem $problem,
        array $eventIds,
        array $participants,
        RepackOptions $options,
        RepackEffort $effort
    ): array {
        $edges = $problem->pairwise();
        $pinSlots = $problem->pinSlots;
        $pinCounts = $problem->pinCounts;
        $capacityPerSlot = $problem->capacityPerSlot;

        // Phase A: which session does every event play in?
        $plan = new LoadPlanner($options, $effort->planning())->plan(
            $edges,
            $pinSlots,
            $pinCounts,
            $problem->slotCounts,
            $capacityPerSlot,
            $eventIds,
            $participants
        );

        // Phases B and C: colour each session
        /** @var array<int, array{int, int}> $positions */
        $positions = [];
        $leftovers = [];
        $packer = new SessionPacker($effort->planning());
        // The plan lists events in ascending index order, so each session's
        // events come out in that order too.
        /** @var array<int, array<int, array{int, int}>> $edgesBySession */
        $edgesBySession = [];
        foreach ($plan->sessionByEvent as $eventIndex => $assignedSession) {
            $edgesBySession[$assignedSession][$eventIndex] = $edges[$eventIndex];
        }
        foreach ($problem->slotCounts as $session => $slotCount) {
            $packed = $packer->pack(
                $edgesBySession[$session] ?? [],
                $pinSlots[$session] ?? [],
                $pinCounts[$session] ?? [],
                $slotCount,
                $capacityPerSlot
            );
            foreach ($packed['assignments'] as $eventIndex => $slot) {
                $positions[$eventIndex] = [$session, $slot];
            }
            foreach ($packed['leftovers'] as $eventIndex) {
                $leftovers[] = $eventIndex;
            }
        }

        // Final sweep: any free position anywhere beats declaring an event
        // unplaced — "no slot available" must be literally true. Planner
        // rejections with that reason re-enter the sweep alongside packer
        // leftovers; deliberate over-capacity drops do not, because their
        // absence is what makes the CapacityExceeded arithmetic true.
        /** @var array<int, UnplacedEvent> $dropped Event index => its over-capacity drop */
        $dropped = [];
        $eventIndexById = array_flip($eventIds);
        foreach ($plan->unplaced as $planUnplaced) {
            if ($planUnplaced->getReason() === UnplacedReason::NoSlotAvailable) {
                $leftovers[] = $eventIndexById[$planUnplaced->getEventId()];
                continue;
            }
            $dropped[$eventIndexById[$planUnplaced->getEventId()]] = $planUnplaced;
        }
        sort($leftovers);
        $stillLeft = $this->sweep($leftovers, $problem, $positions);

        // Last resort, reached only when an event is still unplaced: move
        // placed events along alternating paths to open a position for
        // it. The over-capacity drops are offered too: a participant can
        // never hold more positions than it has free, so placing one only
        // changes which of its events is the one that does not fit.
        $ceiling = null;
        if ($stillLeft !== [] || $dropped !== []) {
            $recolourer = new LeftoverRecolourer($effort->afterPacking(), shortPathsAfter: true);
            $stillLeft = $recolourer->place(
                $problem,
                $positions,
                [...$stillLeft, ...array_keys($dropped)],
                $plan->leftOutAtLeast
            );
            $ceiling = $recolourer->lastCeiling();
        }

        return [$positions, $stillLeft, $dropped, $plan, $ceiling];
    }

    /**
     * The unplaced list: every event still without a position, with its
     * reason.
     *
     * While every over-capacity drop is still unplaced, the drops keep
     * the reasons the planner gave them and every other event has the
     * reason NoSlotAvailable. When the last placement step placed a
     * drop, the reasons are given again from the events still unplaced,
     * by the planner's rule: events between two over-capacity
     * participants first, as many as can count towards both shortfalls,
     * then for each participant still short (largest shortfall first) its
     * remaining events, the last in the repacker's order of events first,
     * until its shortfall is covered. A participant never holds more positions than it has free,
     * so it always has enough events still unplaced.
     *
     * @param list<int> $stillLeft Event indexes, ascending
     * @param array<int, UnplacedEvent> $dropped Event index => the planner's over-capacity drop
     * @param array<int, int> $shortfalls Over-capacity participant index => shortfall
     * @param RepackProblem $problem The events $stillLeft indexes into
     * @param array<string> $eventIds
     * @param array<Participant> $participants
     * @param StepBudget $budget The meter the planner's search for shared events follows here too
     * @param bool $again Give the reasons again by the planner's rule whatever the drops were:
     *                    for a schedule whose unplaced events are no longer the ones a plan left
     *
     * @return list<UnplacedEvent> In ascending event id order
     */
    private function label(
        array $stillLeft,
        array $dropped,
        array $shortfalls,
        RepackProblem $problem,
        array $eventIds,
        array $participants,
        StepBudget $budget,
        bool $again = false
    ): array {
        $edges = $problem->pairwise();
        $left = array_fill_keys($stillLeft, true);
        $dropsAllLeft = !$again && array_diff_key($dropped, $left) === [];

        /** @var array<int, int> $overCapacityFor Event index => the participant it is unplaced for */
        $overCapacityFor = [];
        if (!$dropsAllLeft) {
            $candidates = [];
            foreach ($stillLeft as $eventIndex) {
                $candidates[$eventIndex] = $edges[$eventIndex];
            }

            $need = $shortfalls;
            foreach (LoadPlanner::sharedDrops($candidates, $shortfalls, budget: $budget) as $eventIndex) {
                [$a, $b] = $edges[$eventIndex];
                $overCapacityFor[$eventIndex] = [$shortfalls[$b], $a] > [$shortfalls[$a], $b] ? $b : $a;
                --$need[$a];
                --$need[$b];
            }

            $short = array_keys($shortfalls);
            usort($short, static fn(int $x, int $y): int => [$shortfalls[$y], $x] <=> [$shortfalls[$x], $y]);
            foreach ($short as $pid) {
                foreach (array_reverse($stillLeft) as $eventIndex) {
                    if ($need[$pid] < 1) {
                        break;
                    }
                    [$a, $b] = $edges[$eventIndex];
                    if (isset($overCapacityFor[$eventIndex]) || ($a !== $pid && $b !== $pid)) {
                        continue;
                    }
                    $overCapacityFor[$eventIndex] = $pid;
                    $other = $a === $pid ? $b : $a;
                    --$need[$pid];
                    if (($need[$other] ?? 0) > 0) {
                        --$need[$other];
                    }
                }
            }
        }

        $unplaced = [];
        foreach ($stillLeft as $eventIndex) {
            if ($dropsAllLeft && isset($dropped[$eventIndex])) {
                $unplaced[] = $dropped[$eventIndex];
            } elseif (isset($overCapacityFor[$eventIndex])) {
                $unplaced[] = new UnplacedEvent(
                    $eventIds[$eventIndex],
                    UnplacedReason::ParticipantOverCapacity,
                    $participants[$overCapacityFor[$eventIndex]]
                );
            } else {
                $unplaced[] = new UnplacedEvent($eventIds[$eventIndex], UnplacedReason::NoSlotAvailable);
            }
        }

        return $unplaced;
    }

    /**
     * The final sweep: each event without a position, in the order given,
     * takes the earliest position in grid order with capacity left and
     * both participants free, and the ones no position holds are
     * returned.
     *
     * What every position holds is counted once and kept up to date as
     * events are placed. It was counted afresh for every event, which
     * made the sweep the slowest thing a repack with a small budget did:
     * such a repack leaves most events to it, and the work grew with the
     * events left over times the events placed.
     *
     * @param list<int> $leftovers Event indexes with no position, each once
     * @param array<int, array{int, int}> $positions Placed event index => [session, slot]; the events
     *                                               the sweep places are added
     *
     * @return list<int> The events no position holds, in the order given
     */
    private function sweep(
        array $leftovers,
        RepackProblem $problem,
        array &$positions
    ): array {
        if ($leftovers === []) {
            return [];
        }

        $edges = $problem->pairwise();
        $pinSlots = $problem->pinSlots;
        $pinCounts = $problem->pinCounts;
        $slotCounts = $problem->slotCounts;
        $capacityPerSlot = $problem->capacityPerSlot;

        /** @var array<int, array<int, int>> $occupancy Session => slot => movable events there */
        $occupancy = [];
        /** @var array<int, array<int, array<int, true>>> $busy Session => slot => participants of those events */
        $busy = [];
        foreach ($positions as $otherIndex => [$session, $slot]) {
            $occupancy[$session][$slot] = ($occupancy[$session][$slot] ?? 0) + 1;
            foreach ($edges[$otherIndex] as $pid) {
                $busy[$session][$slot][$pid] = true;
            }
        }

        $stillLeft = [];
        foreach ($leftovers as $eventIndex) {
            [$a, $b] = $edges[$eventIndex];
            foreach ($slotCounts as $session => $slotCount) {
                for ($slot = 0; $slot < $slotCount; ++$slot) {
                    $used = ($occupancy[$session][$slot] ?? 0) + ($pinCounts[$session][$slot] ?? 0);
                    if ($used >= $capacityPerSlot) {
                        continue;
                    }
                    if (isset($busy[$session][$slot][$a]) || isset($busy[$session][$slot][$b])) {
                        continue;
                    }
                    if (
                        in_array($slot, $pinSlots[$session][$a] ?? [], true)
                        || in_array($slot, $pinSlots[$session][$b] ?? [], true)
                    ) {
                        continue;
                    }

                    $positions[$eventIndex] = [$session, $slot];
                    $occupancy[$session][$slot] = ($occupancy[$session][$slot] ?? 0) + 1;
                    $busy[$session][$slot][$a] = true;
                    $busy[$session][$slot][$b] = true;
                    continue 3;
                }
            }
            $stillLeft[] = $eventIndex;
        }

        return $stillLeft;
    }
}
