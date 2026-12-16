<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Quality;

use MissionGaming\Tactician\DTO\Schedule;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;

/**
 * A graded measure of schedule quality.
 *
 * Constraints are hard filters — a schedule satisfies them or fails
 * generation. Metrics measure the graded properties two valid schedules
 * can still differ on: role balance, alternation, appearance rhythm,
 * repeat spacing. One convention for all of them: **lower is better and
 * zero is ideal** — metrics measure defects, so weighted composition
 * needs no per-metric direction flags.
 *
 * @experimental
 */
interface QualityMetric
{
    /**
     * Human-readable metric name. The scorer's report is keyed by it, so it
     * must differ from the name of every other metric of the same scorer,
     * which refuses a duplicate.
     */
    public function getName(): string;

    /**
     * Measure the schedule's defect on this dimension.
     *
     * The same schedule must always measure the same: ScheduleScorer's
     * score() and report() each measure the schedule, and the optimizer
     * calls both for the schedule it returns.
     *
     * A metric that reads pairs or roles refuses an event of more than two
     * participants, as the library's do, and does not leave it out of the
     * measure: through 1.x events are pairwise.
     *
     * @return float Non-negative and finite; zero is ideal. ScheduleScorer
     *               refuses a measurement of NAN or INF
     *
     * @throws InvalidConfigurationException When the metric reads pairs or roles and an event of
     *                                       the schedule has more than two participants (reason
     *                                       `NonPairwiseEvent`)
     */
    public function measure(Schedule $schedule): float;
}
