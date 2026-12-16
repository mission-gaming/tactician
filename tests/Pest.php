<?php

declare(strict_types=1);

// Before anything else: a process that runs tests has at least the memory
// the suite needs, whatever PHP is configured with. It raises a low limit
// and never lowers one (tests/Support/SuiteMemoryLimit.php says why it is
// done here and not in phpunit.xml).
MissionGaming\Tactician\Tests\Support\SuiteMemoryLimit::raise();

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "uses()" function to bind a different classes or traits.
|
*/

// uses(Tests\TestCase::class)->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', fn() => $this->toBe(1));

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\Scheduling\SchedulingContext;
use MissionGaming\Tactician\Stage\PlanViolation;
use MissionGaming\Tactician\Stage\RoundRobinPlan;
use MissionGaming\Tactician\Stage\SwissPlan;

/**
 * Build a scheduling context carrying a round-robin stage plan.
 *
 * @param array<Participant> $participants
 * @param array<Event> $events
 */
function roundRobinContext(
    array $participants,
    array $events = [],
    int $legs = 1,
    int $currentLeg = 1
): SchedulingContext {
    return new SchedulingContext(
        $participants,
        new RoundRobinPlan($participants, $legs),
        $events,
        $currentLeg
    );
}

/**
 * Build a scheduling context carrying a Swiss stage plan.
 *
 * @param array<Participant> $participants
 * @param array<Event> $events
 */
function swissContext(
    array $participants,
    array $events = [],
    ?int $rounds = null
): SchedulingContext {
    return new SchedulingContext(
        $participants,
        new SwissPlan($participants, $rounds),
        $events
    );
}

/**
 * The messages of a plan's integrity violations, in order: what
 * StagePlan::validateIntegrity() returned as strings before it returned
 * PlanViolation objects. A test of the wording compares these; a test of
 * what is wrong compares the kinds (PlanViolation::getKind()).
 *
 * @param array<PlanViolation|string> $violations
 * @return list<string>
 */
function planViolationMessages(array $violations): array
{
    return array_values(array_map(static fn(PlanViolation|string $violation): string => (string) $violation, $violations));
}
