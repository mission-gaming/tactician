<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Repack\Internal;

/**
 * Splits the movable events into rounds before any session is chosen,
 * and so gives the order the planner takes them in.
 *
 * A round is a set of events that can share a slot: no two of them have
 * a participant in common, and there are no more of them than the slot
 * has room for. The rounds are laid on the grid's positions in grid
 * order, so a round also keeps clear of the pins of its position: no
 * event of it has a participant pinned there, and the pinned events
 * count towards the capacity. The answer is, for each event, the place
 * of its round's position in grid order.
 *
 * It decides an order and nothing else: which session an event plays
 * in is still the planner's choice by the weights, and its slot the
 * packer's. But events taken round by round fill a session with whole
 * rounds, in which a participant has an event in every slot it is free
 * at, where events taken participant by participant fill it with
 * everything a few participants have between them, which no slot order
 * can lay out without gaps. That is how contiguity is put ahead of the
 * consolidation weight: the planner scores sessions by the weights on an
 * order in which the session it prefers is one that packs.
 *
 * As few rounds as can be are wanted: no fewer than the most events any
 * participant has, and no fewer than the events over the capacity. Each
 * event first tries the positions of that many rounds, starting at the
 * one its two indexes add up to and going round from there, and then
 * the positions after them. On a complete round robin of an even number
 * of participants with no pins this alone gives the fewest rounds there
 * can be (it is the circle method). Where two participants have several
 * events between them, the rounds are taken as that many blocks and the
 * second of the events starts in the second block, so that a round
 * robin of several legs is one circle per leg. What that leaves over is
 * placed by the search the last placement step uses
 * (LeftoverRecolourer: direct moves, alternating paths, exchanges), and
 * an event it cannot place either comes after every round.
 *
 * The search spends no step of the two pools a repack has: it runs on
 * the layout's allowance (RepackEffort::layout()) and is bounded by its
 * own limit on position checks
 * (LeftoverRecolourer::workLimitFor()). At the default step budget and
 * at every larger one that limit is whole, so the rounds, and with them
 * the order of the events, are the same for all of them. Below the
 * default the search has the share of the limit that the budget is of
 * the default (StepBudget::workLimit()): this search was nearly all the
 * time a repack with a small budget took, and a budget that did not
 * shorten it bounded nothing. The rounds then depend on the budget, and
 * a search the smaller limit stopped is recorded by the meter given
 * here, which the effort reads into RepackOutcome::isBudgetExhausted().
 * With next to no budget the rounds are what the first pass and the
 * direct moves make of the events: still an order made from the request
 * alone.
 *
 * Asked to lay the rounds on the positions an event can take only, it
 * leaves out every position its pins close (RepackProblem::closedPositions():
 * those the pins fill, and those where every event has a participant
 * pinned; they hold no event of a round, so they are not counted among
 * the rounds either), and the rounds are that many of the other
 * positions, in grid order; what is left over is then searched for first
 * on the grid up to the last of them. Where the first rounds of a season
 * are pinned in order, the positions they close are the first positions
 * of the grid, and a layout that counts them among its rounds has too few
 * rounds to hold the events. The repacker asks for both (see
 * ScheduleRepacker::solve()): the order comes from the first, and the
 * second is a schedule it may keep where it is better, and the one it
 * tries first for a request with no objective. Where the pins close no
 * position the two are the same (RepackProblem::closesAPosition()).
 *
 * @internal
 */
final class RoundColouring
{
    /**
     * @param RepackProblem $problem Its events between the same two participants next to each other
     * @param StepBudget $budget The steps of the search (the effort's layout allowance, steps that do
     *                           not run out) and the share of its work limit; it records a search
     *                           that a smaller limit stopped
     * @param bool $onPositionsWithRoom Lay the rounds on the positions an event can take once the
     *                                  pins are counted, and on no position its pins close
     *
     * @return array<int, array{int, int}> Event index => [session, slot] of its round's position, in
     *                                     ascending event index order; an event the rounds could not
     *                                     hold has no entry
     *
     * @throws \MissionGaming\Tactician\Exceptions\InvalidInputException When an event of the problem
     *         has more than two participants
     */
    public static function of(
        RepackProblem $problem,
        StepBudget $budget,
        bool $onPositionsWithRoom = false
    ): array {
        $edges = $problem->pairwise();
        if ($edges === []) {
            return [];
        }

        $capacityPerSlot = $problem->capacityPerSlot;
        $positionList = $problem->positionList;
        $room = $problem->room;
        $taken = $problem->pinnedAt;
        $positionCount = count($positionList);

        $degree = [];
        $copy = [];
        $copies = [];
        foreach ($edges as $eventIndex => [$a, $b]) {
            $degree[$a] = ($degree[$a] ?? 0) + 1;
            $degree[$b] = ($degree[$b] ?? 0) + 1;
            $copy[$eventIndex] = $copies[$a][$b] ?? 0;
            $copies[$a][$b] = $copy[$eventIndex] + 1;
        }
        /** @var list<int> $usable The positions the rounds may be laid on, in grid order */
        $usable = [];
        $closed = $onPositionsWithRoom ? $problem->closedPositions() : [];
        foreach (array_keys($room) as $index) {
            if (!isset($closed[$index])) {
                $usable[] = $index;
            }
        }
        // Where pins fill every position, no event has a place at all
        if ($usable === []) {
            return [];
        }
        $rounds = min(
            count($usable),
            max(max($degree), intdiv(count($edges) + $capacityPerSlot - 1, $capacityPerSlot))
        );
        $block = intdiv($rounds + max($copy), max($copy) + 1);

        /** @var array<int, array{int, int}> $positions Event => [session, slot] */
        $positions = [];
        $left = [];
        foreach ($edges as $eventIndex => [$a, $b]) {
            $start = $copy[$eventIndex] * $block + ($a + $b) % $block;
            for ($turn = 0; $turn < $rounds; ++$turn) {
                $index = $usable[($start + $turn) % $rounds];
                if ($room[$index] > 0 && !isset($taken[$index][$a]) && !isset($taken[$index][$b])) {
                    $positions[$eventIndex] = $positionList[$index];
                    $taken[$index][$a] = true;
                    $taken[$index][$b] = true;
                    --$room[$index];
                    continue 2;
                }
            }
            $left[] = $eventIndex;
        }

        // What is left over is searched for first on those rounds alone,
        // so that an event goes to a later position only when the rounds
        // cannot be made to hold it, and then on the whole grid. The rounds
        // reach as far as the last position they are laid on
        $through = $usable[$rounds - 1] + 1;
        if ($left !== [] && $through < $positionCount) {
            $left = new LeftoverRecolourer($budget)->place(
                $problem->firstPositions($through),
                $positions,
                $left
            );
        }
        if ($left !== []) {
            new LeftoverRecolourer($budget)->place($problem, $positions, $left);
        }

        ksort($positions);

        return $positions;
    }
}
