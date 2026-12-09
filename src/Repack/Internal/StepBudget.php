<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Repack\Internal;

/**
 * The meter a search spends: a count of elementary steps, and the work
 * limit of every search it is handed to.
 *
 * A repack does not make meters itself: its effort (RepackEffort) makes
 * them, says which phase spends which, and answers whether any of them
 * stopped a search. A meter knows nothing of phases. Steps, not wall
 * clock: behaviour is reproducible.
 *
 * A step is not a fixed amount of work: one step of the last placement
 * step or of the search for fewer gap slots looks at every position, the
 * round layout (RoundColouring) runs on a meter whose steps never run
 * out, and the planner's search for the events two over-capacity
 * participants share (LoadPlanner::sharedDrops()) spends none. Those
 * searches count their own work (position checks, or nodes) against a
 * limit of their own, and the meter carries that limit: workLimit()
 * gives a search its whole limit when the caller's budget is
 * DEFAULT_STEPS or more, and the same share of it as the caller's budget
 * is of DEFAULT_STEPS when it is less. So the default budget and any
 * larger one give every such search exactly the work it has always had,
 * and a smaller one shortens all of them in proportion. limitsAreWhole()
 * says which of the two a budget is, for a search that does something
 * only where the limits are whole (the packer's exact search going part
 * by part). The order of the participants (StructuralOrder) has a work
 * limit too and is given no meter: see there for why.
 *
 * The meter also records whether it ever stopped a search
 * ({@see self::stoppedASearch()}), which the effort reads. Three ways a
 * search learns that it has to stop set the record: consume() refusing,
 * isExhausted() answering true, and the search reporting that it reached
 * a work limit this meter made smaller (stoppedAtWorkLimit()). Every
 * caller asks isExhausted() only while it still has something to search,
 * so a true answer is always a search cut short; a caller that wants to
 * know without recording anything asks hasStepsLeft(). A search that
 * reaches its whole work limit is not recorded: no larger budget lifts
 * that limit, so no larger budget would have taken the search further.
 *
 * @internal
 */
final class StepBudget
{
    /**
     * The caller's budget at and above which every work limit is whole:
     * the default of RepackOptions::$stepBudget, which the limits were
     * sized with (a test holds the two equal).
     */
    public const int DEFAULT_STEPS = 200_000;

    private int $remaining;

    /** How many steps this meter was made with, for a share given back (returnShare()) */
    private readonly int $steps;

    private bool $stoppedASearch = false;

    /**
     * @param int $steps How many steps there are to spend
     * @param int $callersBudget The RepackOptions::$stepBudget the work limits
     *                           follow (workLimit()). The effort passes it;
     *                           left out, every limit is whole, which is what
     *                           the unit tests of the searches want when they
     *                           hand a search a few steps
     * @param int|null $workLimit The work limit of every search handed this
     *                            meter, in place of the one workLimit() works
     *                            out: for the unit tests, to see a search stop
     *                            at a small one. The effort passes none
     */
    public function __construct(
        int $steps,
        private readonly int $callersBudget = self::DEFAULT_STEPS,
        private readonly ?int $workLimit = null
    ) {
        $this->remaining = $steps;
        $this->steps = $steps;
    }

    /**
     * Spend steps. Returns false once the budget is exhausted — callers
     * abandon their search and fall back to reporting what is left.
     */
    public function consume(int $steps = 1): bool
    {
        if ($this->remaining < $steps) {
            $this->remaining = 0;
            $this->stoppedASearch = true;

            return false;
        }

        $this->remaining -= $steps;

        return true;
    }

    /**
     * A meter of its own for one search: a share of the steps that are
     * left (one in $divisor of them, and never none while a step is
     * left), with the same work limits, so that a search that does not
     * end cannot take every step from the searches after it. Give it back
     * with returnShare() when the search is over. With a divisor of one it
     * is a copy of what is left, which the effort makes for a trial
     * (RepackEffort::trial()) and never gives back.
     */
    public function share(int $divisor): self
    {
        return new self(
            $this->remaining > 0 ? max(1, intdiv($this->remaining, $divisor)) : 0,
            $this->callersBudget,
            $this->workLimit
        );
    }

    /**
     * Take back a share: the steps it spent are spent here, and a search
     * it stopped is a search this meter stopped. The share knows how many
     * steps it was made with.
     */
    public function returnShare(self $share): void
    {
        $this->remaining -= $share->steps - $share->remaining;
        $this->stoppedASearch = $this->stoppedASearch || $share->stoppedASearch;
    }

    /** How many steps are left. */
    public function stepsLeft(): int
    {
        return $this->remaining;
    }

    /**
     * Whether no step is left. Asked by a search that would otherwise go
     * on, so a true answer is recorded as a search the budget stopped.
     */
    public function isExhausted(): bool
    {
        if ($this->remaining <= 0) {
            $this->stoppedASearch = true;

            return true;
        }

        return false;
    }

    /**
     * Whether a step is left, read without recording anything: for a
     * caller that wants to know before it does work it may not need, and
     * that has not yet reached a search the budget could stop. Deciding to
     * stop a search goes through isExhausted(), which records it.
     */
    public function hasStepsLeft(): bool
    {
        return $this->remaining > 0;
    }

    /**
     * The work a search may do on this meter, given the limit it has at
     * the default budget: all of it when the caller's budget is
     * DEFAULT_STEPS or more, and otherwise the share of it that the
     * caller's budget is of DEFAULT_STEPS, rounded down, and never less
     * than $atLeast. A budget of one step leaves next to nothing, and the
     * search then stops at its first look at the limit. A meter made with
     * a work limit of its own gives that one, whatever the search asks.
     *
     * @param int $whole The limit at the default budget; at most a few
     *                   million, so the product below is an integer
     * @param int $atLeast The least the search has however small the budget,
     *                     at most $whole (LeftoverRecolourer::workLimitAtLeast())
     */
    public function workLimit(int $whole, int $atLeast = 0): int
    {
        if ($this->workLimit !== null) {
            return $this->workLimit;
        }
        if ($this->callersBudget >= self::DEFAULT_STEPS) {
            return $whole;
        }

        return max(intdiv($whole * $this->callersBudget, self::DEFAULT_STEPS), $atLeast);
    }

    /**
     * Whether every work limit is whole under this budget: whether the
     * caller's budget is DEFAULT_STEPS or more. A search that makes a
     * choice the work limits were not measured with below the default
     * asks this first.
     */
    public function limitsAreWhole(): bool
    {
        return $this->callersBudget >= self::DEFAULT_STEPS;
    }

    /**
     * Told by a search that it stopped at its work limit while it still
     * had something to search. Recorded as a search the budget stopped
     * when the budget made that limit smaller than the whole one, because
     * a larger budget would then have let the search go on; at the whole
     * limit nothing is recorded, because no budget lifts it.
     */
    public function stoppedAtWorkLimit(): void
    {
        if ($this->callersBudget < self::DEFAULT_STEPS) {
            $this->stoppedASearch = true;
        }
    }

    /**
     * Whether the meter has stopped a search at any point: a step was
     * refused, a search asked whether to go on and was told no, or a
     * search reached a work limit this meter had made smaller. Spending
     * the last step on a search that then finishes without asking for
     * another does not count, and neither does a search that reaches its
     * whole work limit.
     */
    public function stoppedASearch(): bool
    {
        return $this->stoppedASearch;
    }
}
