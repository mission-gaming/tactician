<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Scheduling;

use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;

/**
 * The contexts a LegRoleSearch puts its events to the constraints with:
 * the context of each slot along the search's current path, kept so that
 * the memory of a search grows with its events and not with their square.
 *
 * The context of a slot is a function of the slots and of the events placed
 * before it: the events of the start context, then the first k placed
 * events, where k is the slot's index when the context holds the slot's own
 * round, and the index of the first slot of the slot's run of one round
 * when it holds the earlier rounds only; and the start context's leg moved
 * on once for every change of leg from the first slot to this one. That is
 * what building the contexts one slot at a time gives, and so a context
 * built from any earlier one in a single step holds the same events, in the
 * same order under the same keys, and the same leg.
 *
 * Every context holds its own list of the events before it, so keeping one
 * for every slot costs memory in the square of the events. What is kept
 * instead is a bounded number:
 *
 * - one checkpoint for each of CHECKPOINTS equal parts of the placed
 *   events: the first context kept whose count of placed events falls in
 *   that part. The start context is the checkpoint of the first part;
 * - the RECENT contexts made last that are not checkpoints, so that going
 *   back a short way, which is what most going back is, finds its context
 *   kept.
 *
 * A context that was not kept is built again from the latest one kept
 * before it, in one step: a copy of that context's event list with the
 * placed events between the two appended, whose lookup maps take over the
 * kept context's and add those events only. A context is the same whether
 * it was kept or built again, so the search asks the constraints and the
 * strategy the same questions and gets the same answers.
 *
 * @internal Not public API: the state of one LegRoleSearch::search() call.
 */
final class LegRoleSearchContexts
{
    /**
     * How many parts the placed events are divided into, each with a
     * checkpoint.
     */
    public const int CHECKPOINTS = 4;

    /**
     * How many of the contexts made last are kept besides the checkpoints.
     */
    public const int RECENT = 4;

    /**
     * For each slot, how many placed events its context holds beyond the
     * start context's.
     *
     * @var list<int>
     */
    private readonly array $placedBefore;

    /**
     * For each slot, how many times the leg changes from the first slot to
     * it.
     *
     * @var list<int>
     */
    private readonly array $legChanges;

    /**
     * How many placed events one part of a checkpoint spans.
     */
    private readonly int $span;

    /**
     * Slot index => the context of that slot, in ascending order of slot:
     * every context kept, none for a slot after the search's current one.
     *
     * @var array<int, SchedulingContext>
     */
    private array $kept;

    /**
     * Part => the slot of its checkpoint, in ascending order of both.
     *
     * @var array<int, int>
     */
    private array $checkpoints = [0 => 0];

    /**
     * The slots of the recent contexts kept, in ascending order.
     *
     * @var list<int>
     */
    private array $recent = [];

    /**
     * @param SchedulingContext $start The context of the first slot
     * @param list<array{leg: int, round: int, pairing: array<Participant>, event?: Event, source?: int, fixed?: bool}> $slots
     * @param bool $contextHoldsOwnRound Whether the context of a slot holds the events placed before it
     *                                   in its own round, or the earlier rounds only
     */
    public function __construct(private readonly SchedulingContext $start, array $slots, bool $contextHoldsOwnRound)
    {
        $placedBefore = [];
        $legChanges = [];
        foreach ($slots as $index => $slot) {
            if ($index === 0) {
                $placedBefore[] = 0;
                $legChanges[] = 0;
                continue;
            }

            $previous = $slots[$index - 1];
            $placedBefore[] = $contextHoldsOwnRound || $slot['round'] !== $previous['round']
                ? $index
                : $placedBefore[$index - 1];
            $legChanges[] = $legChanges[$index - 1] + ($slot['leg'] === $previous['leg'] ? 0 : 1);
        }

        $this->placedBefore = $placedBefore;
        $this->legChanges = $legChanges;
        $this->span = intdiv($placedBefore === [] ? 0 : $placedBefore[array_key_last($placedBefore)], self::CHECKPOINTS) + 1;
        $this->kept = [0 => $this->start];
    }

    /**
     * The context of the slot at $index, for the events placed before it.
     *
     * Asked only for the search's current slot, after every slot after it
     * has been dropped (goBackTo()), so the latest context kept is the
     * latest one at or before it.
     *
     * @param array<int, Event> $placed The events placed so far, by slot; every slot before $index has one
     */
    public function at(int $index, array $placed): SchedulingContext
    {
        // The start context is never dropped: going back goes to a slot
        // at 0 or after
        $from = array_key_last($this->kept) ?? 0;
        $kept = $this->kept[$from] ?? $this->start;
        if ($from === $index) {
            return $kept;
        }

        $context = $kept;

        $first = $this->placedBefore[$from];
        $last = $this->placedBefore[$index];
        if ($last > $first) {
            $events = [];
            for ($position = $first; $position < $last; ++$position) {
                $events[] = $placed[$position];
            }
            $context = $context->withEvents($events);
        }

        for ($leg = $this->legChanges[$from]; $leg < $this->legChanges[$index]; ++$leg) {
            $context = $context->withNextLeg();
        }

        if ($context !== $kept) {
            $this->keep($index, $context);
        }

        return $context;
    }

    /**
     * Drop the contexts of every slot after $index: the search has gone
     * back to it, and the events placed from it on will change.
     */
    public function goBackTo(int $index): void
    {
        while (($last = array_key_last($this->kept)) !== null && $last > $index) {
            unset($this->kept[$last]);
        }

        while ($this->recent !== [] && $this->recent[array_key_last($this->recent)] > $index) {
            array_pop($this->recent);
        }

        while (($part = array_key_last($this->checkpoints)) !== null && $this->checkpoints[$part] > $index) {
            unset($this->checkpoints[$part]);
        }
    }

    /**
     * How many contexts are kept: at most CHECKPOINTS checkpoints, the
     * start context among them, and RECENT more, whatever the number of
     * slots.
     */
    public function keptCount(): int
    {
        return count($this->kept);
    }

    private function keep(int $index, SchedulingContext $context): void
    {
        $this->kept[$index] = $context;

        $part = intdiv($this->placedBefore[$index], $this->span);
        if (!isset($this->checkpoints[$part])) {
            $this->checkpoints[$part] = $index;

            return;
        }

        $this->recent[] = $index;
        if (count($this->recent) > self::RECENT) {
            unset($this->kept[array_shift($this->recent)]);
        }
    }
}
