<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Repack\Internal;

/**
 * Everything one repack may spend, and the one answer to whether it was
 * cut short: the step budget's protocol in one place.
 *
 * A repack makes one effort from RepackOptions::$stepBudget (of()) and
 * hands each phase the meter (StepBudget) it spends:
 *
 * - planning(): the load planning and the packing of every session, which
 *   it bounds together. The exact search of one session takes a share of
 *   it (StepBudget::share()), so that one session cannot spend it all.
 * - afterPacking(): a second pool of the same size for the steps after
 *   the packing, the last placement step (LeftoverRecolourer), the search
 *   for fewer gap slots (GapSearch) and the polish (ObjectivePolish), so
 *   that they run even when the phases before them spent the first.
 * - layout(): the round layout's allowance (RoundColouring), steps that
 *   never run out. It spends nothing from the two pools; its search is
 *   bounded by its work limit alone.
 *
 * Every meter carries the caller's budget, so every search handed one
 * reads from it the work limit that budget gives (StepBudget::workLimit()).
 *
 * trial() is the effort of the fourth and the fifth schedule, which the
 * repacker makes only where the first ones leave something to gain. At
 * the default budget and above it is this effort, and they spend from the
 * two pools like everything else. Below it the trial runs apart: on
 * copies of what the two pools have left and an allowance of its own for
 * the layout, so that the steps it spends are not spent here, and a
 * schedule not kept leaves everything after it as it would be without it
 * (decision 77 of the design note). A search a trial stopped is a search
 * this effort stopped, whether or not its schedule is kept, since a
 * larger budget could have let the search end and the schedule be kept;
 * and what the searches of a trial apart turned down counts only where
 * one of its schedules is kept (turnedDownCounts()).
 *
 * So at the default budget and above an effort spends at most twice the
 * budget, and below it up to four times: each pool, and once more a copy
 * of what each had left. stopped() is true when any meter of the effort,
 * or of a trial, stopped a search. A repack with an objective ranked ahead
 * of gap slots can make a second effort, for the repack with no objective
 * (decision 104 of the design note), and reports a stop of either
 * (RepackOutcome::isBudgetExhausted()).
 *
 * @internal
 */
final class RepackEffort
{
    /** @var list<self> The trials that ran apart, whose stops are this effort's */
    private array $trials = [];

    private function __construct(
        private readonly StepBudget $planning,
        private readonly StepBudget $afterPacking,
        private readonly StepBudget $layout,
        private readonly int $callersBudget,
        private readonly bool $apart
    ) {}

    /**
     * The effort of a repack with the step budget given: two pools of
     * that many steps, and a layout allowance whose steps never run out.
     *
     * @param int $stepBudget RepackOptions::$stepBudget; every work limit follows it
     */
    public static function of(int $stepBudget): self
    {
        return new self(
            new StepBudget($stepBudget, $stepBudget),
            new StepBudget($stepBudget, $stepBudget),
            new StepBudget(PHP_INT_MAX, $stepBudget),
            $stepBudget,
            false
        );
    }

    /** The meter of the load planning and the packing, and of the planner's search for shared events */
    public function planning(): StepBudget
    {
        return $this->planning;
    }

    /** The meter of the steps after the packing: the last placement step, the search for fewer gap slots, the polish */
    public function afterPacking(): StepBudget
    {
        return $this->afterPacking;
    }

    /** The meter of the round layout: steps that never run out, and the work limits of the caller's budget */
    public function layout(): StepBudget
    {
        return $this->layout;
    }

    /**
     * The effort of work whose result may not be kept: this one at the
     * default budget and above, and below it one apart from this one, on
     * copies of what the two pools have left and with an allowance of its
     * own for the layout, whose stops count here and whose steps do not.
     */
    public function trial(): self
    {
        if ($this->planning->limitsAreWhole()) {
            return $this;
        }

        $trial = new self(
            $this->planning->share(1),
            $this->afterPacking->share(1),
            new StepBudget(PHP_INT_MAX, $this->callersBudget),
            $this->callersBudget,
            true
        );
        $this->trials[] = $trial;

        return $trial;
    }

    /**
     * Whether this is a trial apart from the effort it was made from: below
     * the default budget. Its schedules are then kept, where an objective
     * ranks ahead of gap slots, only where they place more events
     * (CandidateChooser::takes()).
     */
    public function runsApart(): bool
    {
        return $this->apart;
    }

    /**
     * Whether what the searches of this effort turned down counts: always,
     * but for a trial apart, where it counts only when one of its
     * schedules is kept. A schedule not kept leaves the repack as it would
     * be without it, the schedules its search turned down included.
     *
     * @param bool $keptOne Whether a schedule made on this effort was kept
     */
    public function turnedDownCounts(bool $keptOne): bool
    {
        return !$this->apart || $keptOne;
    }

    /**
     * Whether a search of the repack was cut short by the budget: a meter
     * of this effort, or of a trial made from it, stopped one.
     */
    public function stopped(): bool
    {
        if (
            $this->planning->stoppedASearch()
            || $this->afterPacking->stoppedASearch()
            || $this->layout->stoppedASearch()
        ) {
            return true;
        }

        return array_any($this->trials, static fn(self $trial): bool => $trial->stopped());
    }
}
