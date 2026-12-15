<?php

declare(strict_types=1);

use MissionGaming\Tactician\Constraints\ConsecutiveRoleConstraint;
use MissionGaming\Tactician\Constraints\ConstraintSet;
use MissionGaming\Tactician\Constraints\RoleBalanceConstraint;
use MissionGaming\Tactician\Constraints\SeedProtectionConstraint;
use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\DTO\Result;
use MissionGaming\Tactician\DTO\Round;
use MissionGaming\Tactician\DTO\Schedule;
use MissionGaming\Tactician\Exceptions\IncompleteScheduleException;
use MissionGaming\Tactician\LegStrategies\LegPlanContribution;
use MissionGaming\Tactician\LegStrategies\LegStrategyInterface;
use MissionGaming\Tactician\LegStrategies\MirroredLegStrategy;
use MissionGaming\Tactician\LegStrategies\RepeatedLegStrategy;
use MissionGaming\Tactician\LegStrategies\ShuffledLegStrategy;
use MissionGaming\Tactician\RoleAssignment\BalancedRoleAssignment;
use MissionGaming\Tactician\RoleAssignment\RoleAssignmentInterface;
use MissionGaming\Tactician\RoleAssignment\RoundParityRoleAssignment;
use MissionGaming\Tactician\Scheduling\RoundRobinOptions;
use MissionGaming\Tactician\Scheduling\RoundRobinScheduler;
use MissionGaming\Tactician\Scheduling\SchedulingContext;
use MissionGaming\Tactician\Scheduling\SwissPairingEngine;
use MissionGaming\Tactician\Stage\StageState;
use MissionGaming\Tactician\Tests\Support\AwkwardIds;
use MissionGaming\Tactician\Tests\Support\RoleCounts;
use MissionGaming\Tactician\Tests\Support\RoundRobinAudit;
use Random\Engine\Mt19937;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * @return array<Participant>
 */
function completenessParticipants(int $count): array
{
    $participants = [];
    for ($i = 1; $i <= $count; ++$i) {
        $participants[] = new Participant("p{$i}", "Player {$i}");
    }

    return $participants;
}

/**
 * @throws UnexpectedValueException When the name is not one of the two built-in role assignments
 */
function completenessRoleAssignment(string $name): RoleAssignmentInterface
{
    return match ($name) {
        'round_parity' => new RoundParityRoleAssignment(),
        'balanced' => new BalancedRoleAssignment(),
        default => throw new UnexpectedValueException($name),
    };
}

/**
 * Assert every pairing appears exactly $legs times, each participant plays at
 * most once per round, and all rounds fall within the expected range.
 *
 * The events are read in a loop over the schedule that holds, at its first
 * event, a whole loop over the same schedule: both visit every event (until
 * 0.3.0 the inner loop moved the one cursor of the schedule and the outer
 * loop ended after its first event, issue #54).
 */
function assertCompleteRoundRobin(Schedule $schedule, int $participantCount, int $legs): void
{
    $expectedEvents = intdiv($participantCount * ($participantCount - 1), 2) * $legs;
    expect(count($schedule))->toBe($expectedEvents);

    $roundsPerLeg = $participantCount % 2 === 0 ? $participantCount - 1 : $participantCount;
    $totalRounds = $roundsPerLeg * $legs;

    $pairingCounts = [];
    $participantsByRound = [];
    $visitedByTheOuterLoop = 0;
    $visitedByTheInnerLoop = 0;
    foreach ($schedule as $index => $event) {
        ++$visitedByTheOuterLoop;
        if ($index === 0) {
            foreach ($schedule as $inner) {
                ++$visitedByTheInnerLoop;
            }
        }

        $ids = array_map(fn(Participant $p) => $p->getId(), $event->getParticipants());
        sort($ids);
        $key = implode('|', $ids);
        $pairingCounts[$key] = ($pairingCounts[$key] ?? 0) + 1;

        $round = $event->getRound()?->getNumber();
        expect($round)->not->toBeNull();
        expect($round)->toBeGreaterThanOrEqual(1);
        expect($round)->toBeLessThanOrEqual($totalRounds);

        foreach ($ids as $id) {
            expect($participantsByRound[$round][$id] ?? false)
                ->toBeFalse("Participant {$id} plays more than once in round {$round}");
            $participantsByRound[$round][$id] = true;
        }
    }

    expect($visitedByTheOuterLoop)->toBe($expectedEvents)
        ->and($visitedByTheInnerLoop)->toBe($expectedEvents);

    $expectedPairings = intdiv($participantCount * ($participantCount - 1), 2);
    expect(count($pairingCounts))->toBe($expectedPairings);
    foreach ($pairingCounts as $key => $count) {
        expect($count)->toBe($legs, "Pairing {$key} appears {$count} time(s), expected {$legs}");
    }
}

// Regression: odd participant counts historically dropped the bye round in
// legs after the first, producing incomplete multi-leg schedules.
//
// A role assignment decides roles only, so completeness holds under each.
it('generates complete schedules for every participant count, leg count, strategy, and role assignment', function (
    int $participantCount,
    int $legs,
    string $strategyName,
    string $roleAssignmentName
): void {
    $strategy = match ($strategyName) {
        'mirrored' => new MirroredLegStrategy(),
        'repeated' => new RepeatedLegStrategy(),
        default => throw new UnexpectedValueException($strategyName),
    };

    $schedule = new RoundRobinScheduler()->schedule(
        completenessParticipants($participantCount),
        new RoundRobinOptions(
            legs: $legs,
            strategy: $strategy,
            roleAssignment: completenessRoleAssignment($roleAssignmentName)
        )
    );

    assertCompleteRoundRobin($schedule, $participantCount, $legs);
})
    ->with([[3], [4], [5], [6], [7]])
    ->with([[1], [2], [3]])
    ->with([['mirrored'], ['repeated']])
    ->with([['round_parity'], ['balanced']]);

// Regression: shuffling with a randomizer historically corrupted the bye
// sentinel for odd participant counts, producing duplicate pairings.
it('generates complete randomized schedules for odd and even participant counts', function (
    int $participantCount,
    int $legs,
    int $seed,
    string $roleAssignmentName
): void {
    $scheduler = new RoundRobinScheduler(null, new Randomizer(new Mt19937($seed)));
    $schedule = $scheduler->schedule(
        completenessParticipants($participantCount),
        new RoundRobinOptions(legs: $legs, roleAssignment: completenessRoleAssignment($roleAssignmentName))
    );

    assertCompleteRoundRobin($schedule, $participantCount, $legs);
})
    ->with([[5], [6]])
    ->with([[1], [2]])
    ->with([[42], [1337]])
    ->with([['round_parity'], ['balanced']]);

it('generates complete schedules with the shuffled leg strategy', function (string $roleAssignmentName): void {
    $strategy = new ShuffledLegStrategy(new Randomizer(new Mt19937(42)));
    $schedule = new RoundRobinScheduler()->schedule(
        completenessParticipants(5),
        new RoundRobinOptions(legs: 2, strategy: $strategy, roleAssignment: completenessRoleAssignment($roleAssignmentName))
    );

    assertCompleteRoundRobin($schedule, 5, 2);
})->with([['round_parity'], ['balanced']]);

// Awkward-id sweeps. An id is any string and only ever a name: ids that are
// equal as numbers ('01' and '1', '1e3' and '1000'), that contain the `|` or
// `:` of the library's own keys or the `\` that escapes them, or that look
// empty must give the schedule any other six ids give. Each assertion below
// identifies a pairing by the exact bytes of its two ids.

/**
 * Assert a complete round robin over the given participants, whatever their
 * ids: every pairing exactly $legs times, nobody twice in a round, and
 * every round within the plan.
 *
 * @param array<Participant> $participants
 * @throws JsonException When an id is not valid UTF-8
 */
function assertCompleteRoundRobinOverIds(Schedule $schedule, array $participants, int $legs): void
{
    $count = count($participants);
    $pairings = intdiv($count * ($count - 1), 2);
    $totalRounds = ($count % 2 === 0 ? $count - 1 : $count) * $legs;

    expect(count($schedule))->toBe($pairings * $legs);

    $counts = AwkwardIds::pairingCounts($schedule);
    expect($counts)->toHaveCount($pairings);
    expect(array_values(array_unique($counts)))->toBe([$legs]);

    $seenInRound = [];
    foreach ($schedule as $event) {
        $round = $event->getRound()?->getNumber();
        expect($round)->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual($totalRounds);

        foreach ($event->getParticipants() as $participant) {
            $key = $round . '/' . bin2hex($participant->getId());
            expect(isset($seenInRound[$key]))->toBeFalse();
            $seenInRound[$key] = true;
        }
    }
}

/**
 * A schedule as seats: each event's round and the list positions of its
 * two participants, so two schedules over different ids can be compared.
 *
 * @param array<Participant> $participants
 * @return array<array{int|null, int|false, int|false}>
 */
function scheduleAsSeats(Schedule $schedule, array $participants): array
{
    $ids = array_values(array_map(fn(Participant $participant) => $participant->getId(), $participants));

    return array_map(
        fn(Event $event): array => [
            $event->getRound()?->getNumber(),
            array_search($event->getParticipants()[0]->getId(), $ids, true),
            array_search($event->getParticipants()[1]->getId(), $ids, true),
        ],
        $schedule->getEvents()
    );
}

it('generates the same complete round robin whatever the ids are', function (
    array $ids,
    int $participantCount,
    int $legs,
    string $strategyName
): void {
    $strategy = match ($strategyName) {
        'mirrored' => new MirroredLegStrategy(),
        'repeated' => new RepeatedLegStrategy(),
        default => throw new UnexpectedValueException($strategyName),
    };
    $options = new RoundRobinOptions(legs: $legs, strategy: $strategy);
    $participants = AwkwardIds::participants($ids, $participantCount);
    $plain = completenessParticipants($participantCount);

    $schedule = new RoundRobinScheduler()->schedule($participants, $options);

    assertCompleteRoundRobinOverIds($schedule, $participants, $legs);
    expect(scheduleAsSeats($schedule, $participants))
        ->toBe(scheduleAsSeats(new RoundRobinScheduler()->schedule($plain, $options), $plain));
})
    ->with(AwkwardIds::dataset())
    ->with([[4], [5], [6]])
    ->with([[1], [2], [3]])
    ->with([['mirrored'], ['repeated']]);

it('generates the same randomized and shuffled round robin whatever the ids are', function (
    array $ids,
    int $participantCount,
    int $seed
): void {
    $participants = AwkwardIds::participants($ids, $participantCount);
    $plain = completenessParticipants($participantCount);
    $generate = fn(array $field): Schedule => new RoundRobinScheduler(null, new Randomizer(new Mt19937($seed)))
        ->schedule($field, new RoundRobinOptions(
            legs: 2,
            strategy: new ShuffledLegStrategy(new Randomizer(new Mt19937($seed + 1)))
        ));

    $schedule = $generate($participants);

    assertCompleteRoundRobinOverIds($schedule, $participants, 2);
    expect(scheduleAsSeats($schedule, $participants))->toBe(scheduleAsSeats($generate($plain), $plain));
})
    ->with(AwkwardIds::dataset())
    ->with([[5], [6]])
    ->with([[42], [1337]]);

it('backtracks to the same complete round robin whatever the ids are', function (
    array $ids,
    int $participantCount,
    int $legs
): void {
    // The first participant must meet the others in list order, one per
    // round of each leg: satisfiable, and out of reach of every rotation of
    // the circle method, so the backtracking search builds the leg.
    $constraintsFor = function (array $field): ConstraintSet {
        $ids = array_map(fn(Participant $participant) => $participant->getId(), $field);
        $roundsPerLeg = count($ids) % 2 === 0 ? count($ids) - 1 : count($ids);

        return ConstraintSet::create()->custom(static function (Event $event) use ($ids, $roundsPerLeg): bool {
            $seats = array_map(
                fn(Participant $participant) => array_search($participant->getId(), $ids, true),
                $event->getParticipants()
            );
            $round = $event->getRound()?->getNumber();
            if ($round === null || !in_array(0, $seats, true)) {
                return true;
            }

            return max($seats) === (($round - 1) % $roundsPerLeg) + 1;
        }, 'Fixture Placement')->build();
    };
    $options = new RoundRobinOptions(legs: $legs, backtracking: true);
    $participants = AwkwardIds::participants($ids, $participantCount);
    $plain = completenessParticipants($participantCount);

    $schedule = new RoundRobinScheduler($constraintsFor($participants))->schedule($participants, $options);

    assertCompleteRoundRobinOverIds($schedule, $participants, $legs);
    expect(scheduleAsSeats($schedule, $participants))->toBe(scheduleAsSeats(
        new RoundRobinScheduler($constraintsFor($plain))->schedule($plain, $options),
        $plain
    ));
})
    ->with(AwkwardIds::dataset())
    ->with([[4], [5], [6]])
    ->with([[1], [2]]);

it('pairs a Swiss stage without a repeat whatever the ids are', function (
    array $ids,
    int $participantCount,
    int $seed
): void {
    // Drive two stages, one over the awkward ids and one over plain ids,
    // with the same outcome by seat in every event; the state goes through
    // JSON after every round, as a platform would store it.
    // Three rounds: a field of four to six always has a third round left.
    $rounds = 3;
    $drive = function (array $field) use ($rounds, $seed): array {
        $randomizer = new Randomizer(new Mt19937($seed));
        $engine = new SwissPairingEngine(plannedRounds: $rounds);
        $state = StageState::start($field);
        $ids = array_map(fn(Participant $participant) => $participant->getId(), $field);

        $seats = [];
        while (!$engine->isComplete($state)) {
            $pairing = $engine->pairNextRound($state);
            $results = [];
            foreach ($pairing->getEvents() as $event) {
                $seats[] = [
                    $pairing->getRoundNumber(),
                    array_search($event->getParticipants()[0]->getId(), $ids, true),
                    array_search($event->getParticipants()[1]->getId(), $ids, true),
                ];
                $outcome = $randomizer->getInt(0, 2);
                $results[] = $outcome === 2
                    ? new Result($event)
                    : new Result($event, $event->getParticipants()[$outcome]);
            }
            $state = StageState::fromJson($state->withRoundPlayed($pairing, $results)->toJson());
        }

        return [$seats, $state, $engine];
    };

    $participants = AwkwardIds::participants($ids, $participantCount);
    [$seats, $state, $engine] = $drive($participants);

    $events = $state->getPlayedEvents();
    expect($events)->toHaveCount($rounds * intdiv($participantCount, 2));
    expect(array_values(array_unique(AwkwardIds::pairingCounts($events))))->toBe([1]);
    expect($engine->getPlan($state)->validateIntegrity(new Schedule($events)))->toBe([]);
    expect($engine->getOutcome($state)?->getStandings()->getEntries())->toHaveCount($participantCount);

    expect($seats)->toBe($drive(completenessParticipants($participantCount))[0]);
})
    ->with(AwkwardIds::dataset())
    ->with([[4], [5], [6]])
    ->with([[42], [1337]]);

// The property of issue #52: the same seed and options give the same
// schedule on every run, for every leg strategy. The options are plain
// data, which is all a stored configuration has, and every run builds its
// own from that data; a scheduler that shuffles the field gets a randomizer
// freshly seeded for the run. A scheduler without one must also repeat
// itself call by call, on one options object: that is where a strategy
// which kept the draws of an earlier call would show.
//
// One test per variant loops over the field sizes and the seeds.
it('repeats the schedule of a seed and options on every run, for every field size from 2 to 16', function (
    string $strategy,
    int $legs,
    string $field
): void {
    for ($size = 2; $size <= 16; ++$size) {
        $participants = completenessParticipants($size);
        $bySeed = [];

        foreach ([1, 2, 3] as $seed) {
            $data = ['legs' => $legs, 'strategy' => $strategy];
            if ($strategy === 'shuffled') {
                $data['strategy_seed'] = $seed;
            }
            $label = "{$strategy}, {$legs} leg(s), {$size} participants, {$field}, seed {$seed}";
            $run = fn(): Schedule => new RoundRobinScheduler(
                null,
                $field === 'shuffled field' ? new Randomizer(new Mt19937(1000 + $seed)) : null
            )->schedule($participants, RoundRobinOptions::fromArray($data));

            $first = $run();

            expect(RoundRobinAudit::faults($first, $participants, $legs))->toBe([], $label)
                ->and($run()->toJson())->toBe($first->toJson(), "{$label}: a second run")
                ->and($run()->toJson())->toBe($first->toJson(), "{$label}: a third run");

            if ($field === 'field as given') {
                $scheduler = new RoundRobinScheduler();
                $options = RoundRobinOptions::fromArray($data);

                expect($scheduler->schedule($participants, $options)->toJson())->toBe($first->toJson(), "{$label}: a first call")
                    ->and($scheduler->schedule($participants, $options)->toJson())->toBe($first->toJson(), "{$label}: a second call");
            }

            $bySeed[$seed] = $first->toJson();
        }

        // A seed that decided nothing would pass everything above. From six
        // participants a later leg has 15 roles or more to draw, and three
        // seeds that drew the same ones would be a seed that is not read.
        if ($strategy === 'shuffled' && $legs > 1 && $size >= 6) {
            expect(array_unique($bySeed))->toHaveCount(3, "{$strategy}, {$legs} leg(s), {$size} participants, {$field}");
        }
    }
})
    ->with([['mirrored'], ['repeated'], ['shuffled']])
    ->with([[1], [2], [3]])
    ->with([['field as given'], ['shuffled field']]);

// A constraint that rejects the first layout sends the scheduler through
// its rotations, and each rotation asks the strategy for the later legs
// again. The draws of the layouts that failed are part of the sequence, so
// the schedule must still be the one the seed names, on every run.
it('repeats the schedule of a seeded shuffled strategy when the first layouts are rejected', function (int $seed): void {
    $participants = [];
    for ($i = 1; $i <= 6; ++$i) {
        $participants[] = new Participant("p{$i}", "Player {$i}", $i);
    }
    $data = ['legs' => 2, 'strategy' => 'shuffled', 'strategy_seed' => $seed];
    $constraints = fn(): ConstraintSet => ConstraintSet::create()->add(new SeedProtectionConstraint(2, 0.25))->build();

    // The premise: the layout of the list as given is one the constraint rejects
    $meetingOfTheTopTwo = null;
    foreach (new RoundRobinScheduler()->schedule($participants, RoundRobinOptions::fromArray($data)) as $event) {
        $ids = array_map(fn(Participant $participant): string => $participant->getId(), $event->getParticipants());
        sort($ids);
        $meetingOfTheTopTwo ??= $ids === ['p1', 'p2'] ? $event->getRound()?->getNumber() : null;
    }
    expect($meetingOfTheTopTwo)->toBeLessThanOrEqual(2);

    $scheduler = new RoundRobinScheduler($constraints());
    $first = $scheduler->schedule($participants, RoundRobinOptions::fromArray($data));

    expect(RoundRobinAudit::faults($first, $participants, 2))->toBe([])
        ->and($scheduler->schedule($participants, RoundRobinOptions::fromArray($data))->toJson())->toBe($first->toJson())
        ->and(new RoundRobinScheduler($constraints())->schedule($participants, RoundRobinOptions::fromArray($data))->toJson())
        ->toBe($first->toJson());
})->with([[1], [2], [3], [2026]]);

// One strategy object is what a caller who builds the options once has: it
// serves every call, of every scheduler the options are handed to. The
// draws of one call must leave nothing behind for the next, whether that
// call went through rejected layouts, or failed after it had drawn.
it('repeats the schedule of one seeded shuffled strategy object across calls, schedulers and a failed call', function (
    int $legs,
    int $seed
): void {
    $participants = [];
    for ($i = 1; $i <= 6; ++$i) {
        $participants[] = new Participant("p{$i}", "Player {$i}", $i);
    }
    $constraints = fn(): ConstraintSet => ConstraintSet::create()->add(new SeedProtectionConstraint(2, 0.25))->build();
    $fresh = fn(): RoundRobinOptions => new RoundRobinOptions(legs: $legs, strategy: new ShuffledLegStrategy(seed: $seed));

    $plain = new RoundRobinScheduler()->schedule($participants, $fresh())->toJson();
    $constrained = new RoundRobinScheduler($constraints())->schedule($participants, $fresh())->toJson();

    // The premise: the constraint sends the scheduler past the first layout
    expect($constrained)->not->toBe($plain);

    $shared = $fresh();
    $one = new RoundRobinScheduler($constraints());
    $other = new RoundRobinScheduler();

    expect($one->schedule($participants, $shared)->toJson())->toBe($constrained)
        ->and($one->schedule($participants, $shared)->toJson())->toBe($constrained)
        ->and($other->schedule($participants, $shared)->toJson())->toBe($plain)
        ->and($one->schedule($participants, $shared)->toJson())->toBe($constrained)
        ->and($other->schedule($participants, $shared)->toJson())->toBe($plain);

    // A call that fails in the last round has drawn the roles of every
    // later leg before it fails, in every layout it tried
    $lastRound = 5 * $legs;
    $failing = new RoundRobinScheduler(
        ConstraintSet::create()
            ->custom(static fn(Event $event): bool => $event->getRound()?->getNumber() !== $lastRound, 'No last round')
            ->build()
    );

    expect(fn(): Schedule => $failing->schedule($participants, $shared))->toThrow(IncompleteScheduleException::class)
        ->and($other->schedule($participants, $shared)->toJson())->toBe($plain)
        ->and($one->schedule($participants, $shared)->toJson())->toBe($constrained);
})
    ->with([[2], [3]])
    ->with([[1], [2026]]);

// The backtracking search lays out the first leg when no rotation can, and
// the strategy is then asked for the later legs after every rotation has
// asked and failed. The schedule is still the one the seed names.
it('repeats the schedule of a seeded shuffled strategy that the backtracking search completes', function (
    int $participantCount,
    int $legs,
    int $seed
): void {
    $participants = completenessParticipants($participantCount);
    $ids = array_map(fn(Participant $participant): string => $participant->getId(), $participants);
    $roundsPerLeg = $participantCount % 2 === 0 ? $participantCount - 1 : $participantCount;

    // The first participant meets the others in list order, one per round
    // of each leg: satisfiable, and out of reach of every rotation
    $constraints = fn(): ConstraintSet => ConstraintSet::create()->custom(
        static function (Event $event) use ($ids, $roundsPerLeg): bool {
            $seats = array_map(
                fn(Participant $participant) => array_search($participant->getId(), $ids, true),
                $event->getParticipants()
            );
            $round = $event->getRound()?->getNumber();
            if ($round === null || !in_array(0, $seats, true)) {
                return true;
            }

            return max($seats) === (($round - 1) % $roundsPerLeg) + 1;
        },
        'Fixture Placement'
    )->build();
    $data = ['legs' => $legs, 'strategy' => 'shuffled', 'strategy_seed' => $seed];

    // The premise: without the search there is no schedule
    expect(fn(): Schedule => new RoundRobinScheduler($constraints())->schedule($participants, RoundRobinOptions::fromArray($data)))
        ->toThrow(IncompleteScheduleException::class);

    $data['backtracking'] = true;
    $run = fn(): Schedule => new RoundRobinScheduler($constraints())->schedule($participants, RoundRobinOptions::fromArray($data));
    $first = $run();

    $scheduler = new RoundRobinScheduler($constraints());
    $options = RoundRobinOptions::fromArray($data);

    expect(RoundRobinAudit::faults($first, $participants, $legs))->toBe([])
        ->and($run()->toJson())->toBe($first->toJson())
        ->and($scheduler->schedule($participants, $options)->toJson())->toBe($first->toJson())
        ->and($scheduler->schedule($participants, $options)->toJson())->toBe($first->toJson());

    // A seed that the searched schedule did not read would pass the above
    $otherSeed = new RoundRobinScheduler($constraints())->schedule(
        $participants,
        RoundRobinOptions::fromArray(['strategy_seed' => $seed + 1] + $data)
    );
    expect($otherSeed->toJson())->not->toBe($first->toJson());
})
    ->with([[5], [6]])
    ->with([[2], [3]])
    ->with([[7], [2026]]);

// A seed is not a randomizer the caller built from it by another name only:
// the two must draw the same roles, so that moving from one to the other
// changes nothing.
it('gives from a seed the schedule of a new Xoshiro256StarStar randomizer of that seed', function (int $size, int $legs, int $seed): void {
    $participants = completenessParticipants($size);

    $fromSeed = new RoundRobinScheduler()->schedule(
        $participants,
        new RoundRobinOptions(legs: $legs, strategy: new ShuffledLegStrategy(seed: $seed))
    );
    $fromRandomizer = new RoundRobinScheduler()->schedule(
        $participants,
        new RoundRobinOptions(legs: $legs, strategy: new ShuffledLegStrategy(new Randomizer(new Xoshiro256StarStar($seed))))
    );

    expect($fromSeed->toJson())->toBe($fromRandomizer->toJson());
})
    ->with([[4], [7], [12]])
    ->with([[2], [3]])
    ->with([[0], [42]]);

// The draws of a seed read nothing of the participants, so an id stays a
// name under a seeded shuffled strategy too.
it('generates the same seeded shuffled round robin whatever the ids are', function (
    array $ids,
    int $participantCount,
    int $seed
): void {
    $participants = AwkwardIds::participants($ids, $participantCount);
    $plain = completenessParticipants($participantCount);
    $options = RoundRobinOptions::fromArray(['legs' => 2, 'strategy' => 'shuffled', 'strategy_seed' => $seed]);

    $schedule = new RoundRobinScheduler()->schedule($participants, $options);

    assertCompleteRoundRobinOverIds($schedule, $participants, 2);
    expect(scheduleAsSeats($schedule, $participants))
        ->toBe(scheduleAsSeats(new RoundRobinScheduler()->schedule($plain, $options), $plain));
})
    ->with(AwkwardIds::dataset())
    ->with([[5], [6]])
    ->with([[42], [1337]]);

// The wide sweep: every field size from 2 to 30, single and multi-leg, each
// leg strategy, and a scheduler that shuffles the field. Each schedule is
// held to everything a complete round robin is
// (tests/Support/RoundRobinAudit.php): every pairing once in every leg,
// nobody twice in a round, every round full, rounds 1-based and continuous
// across legs, and the byes of an odd field recorded for the right
// participant in the right round, one per participant per leg, with none in
// an even field.
//
// One test per variant loops over the field sizes, so the sweep adds a
// dozen tests and not several hundred dataset rows.
it('generates a complete round robin with the right byes for every field size from 2 to 30', function (
    string $variant,
    int $legs
): void {
    for ($size = 2; $size <= 30; ++$size) {
        $participants = completenessParticipants($size);
        $strategy = match ($variant) {
            'mirrored', 'shuffled field' => new MirroredLegStrategy(),
            'repeated' => new RepeatedLegStrategy(),
            'shuffled legs' => new ShuffledLegStrategy(new Randomizer(new Mt19937(100 + $size))),
            default => throw new UnexpectedValueException($variant),
        };
        $scheduler = $variant === 'shuffled field'
            ? new RoundRobinScheduler(null, new Randomizer(new Mt19937(200 + $size)))
            : new RoundRobinScheduler();

        $schedule = $scheduler->schedule($participants, new RoundRobinOptions(legs: $legs, strategy: $strategy));

        expect(RoundRobinAudit::faults($schedule, $participants, $legs))
            ->toBe([], "{$variant}, {$legs} leg(s), {$size} participants");

        $roundsPerLeg = $size % 2 === 0 ? $size - 1 : $size;
        expect($schedule->getMetadataValue('participant_count'))->toBe($size)
            ->and($schedule->getMetadataValue('legs'))->toBe($legs)
            ->and($schedule->getMetadataValue('rounds_per_leg'))->toBe($roundsPerLeg)
            ->and($schedule->getMetadataValue('total_rounds'))->toBe($roundsPerLeg * $legs)
            ->and($schedule->getMetadataValue('expected_event_count'))->toBe(intdiv($size * ($size - 1), 2) * $legs);
    }
})
    ->with([['mirrored'], ['repeated'], ['shuffled legs'], ['shuffled field']])
    ->with([[1], [2], [3]]);

// Mirrored legs alternate. The odd-numbered legs have the roles of leg 1
// and the even-numbered legs have them reversed, so over any number of legs:
//
// - a pair's meetings are split as evenly as their number allows: equally
//   over an even number of legs, one apart over an odd number;
// - an even number of legs ends with every participant first-named as often
//   as second-named, and an odd number ends with every participant where
//   leg 1 left it.
//
// Everything is counted from the events (tests/Support/RoleCounts.php).
// Before 0.3.0 every leg after the first was reversed, which split a pair
// 1:2 over three legs and 1:3 over four.

/**
 * The events of one leg as "round of the leg: first-named > second-named",
 * in generated order, so that two legs can be compared whatever rounds
 * they are in.
 *
 * @return list<string>
 */
function mirroredLegRoles(Schedule $schedule, int $leg, int $roundsPerLeg, bool $reversed = false): array
{
    $roles = [];
    foreach ($schedule as $event) {
        $round = $event->getRound()?->getNumber() ?? 0;
        if (intdiv($round - 1, $roundsPerLeg) + 1 !== $leg) {
            continue;
        }

        $ids = array_map(static fn(Participant $participant): string => $participant->getId(), $event->getParticipants());
        if ($reversed) {
            $ids = array_reverse($ids);
        }
        $roles[] = (($round - 1) % $roundsPerLeg + 1) . ': ' . implode(' > ', $ids);
    }

    return $roles;
}

/**
 * A constraint that holds each named pairing to one round of every leg and
 * says nothing about roles.
 *
 * @param array<string, int> $placement "lower id|higher id" => round of the leg
 */
function mirroredLegPlacement(array $placement, int $roundsPerLeg): ConstraintSet
{
    return ConstraintSet::create()->custom(static function (Event $event) use ($placement, $roundsPerLeg): bool {
        $ids = array_map(static fn(Participant $participant): string => $participant->getId(), $event->getParticipants());
        sort($ids);
        $legRound = (($event->getRound()?->getNumber() ?? 1) - 1) % $roundsPerLeg + 1;

        return ($placement[implode('|', $ids)] ?? $legRound) === $legRound;
    }, 'Fixture Placement')->build();
}

it('splits every pairing of mirrored legs as evenly as the leg count allows, for every field size from 2 to 30', function (
    int $legs,
    string $roleAssignmentName
): void {
    for ($size = 2; $size <= 30; ++$size) {
        $label = "{$legs} leg(s), {$size} participants";
        $participants = completenessParticipants($size);
        $roundsPerLeg = $size % 2 === 0 ? $size - 1 : $size;

        $schedule = new RoundRobinScheduler()->schedule($participants, new RoundRobinOptions(
            legs: $legs,
            strategy: new MirroredLegStrategy(),
            roleAssignment: completenessRoleAssignment($roleAssignmentName)
        ));

        expect(RoundRobinAudit::faults($schedule, $participants, $legs))->toBe([], $label);

        // Every pairing: level over an even number of legs, one apart over
        // an odd number
        expect(array_values(array_unique(RoleCounts::pairingSplits($schedule))))->toBe([$legs % 2], $label);

        // Every participant: balanced after an even number of legs, and
        // after an odd number where the first leg alone leaves it
        $firstLeg = RoleCounts::differences(RoleCounts::leg($schedule, 1, $roundsPerLeg));
        ksort($firstLeg);
        $whole = RoleCounts::differences($schedule);
        ksort($whole);
        expect($whole)->toBe($legs % 2 === 0 ? array_fill_keys(array_keys($firstLeg), 0) : $firstLeg, $label);
        if ($legs % 2 === 0) {
            expect(RoleCounts::worstEndImbalance($schedule))->toBe(0, $label);
        }

        // Leg by leg: the first leg again, or the first leg reversed
        $first = mirroredLegRoles($schedule, 1, $roundsPerLeg);
        for ($leg = 2; $leg <= $legs; ++$leg) {
            expect(mirroredLegRoles($schedule, $leg, $roundsPerLeg, reversed: $leg % 2 === 0))
                ->toBe($first, "{$label}, leg {$leg}");
        }
    }
})
    ->with([[1], [2], [3], [4], [5], [6]])
    ->with([['round_parity'], ['balanced']]);

// A scheduler with a randomizer shuffles the field and lays the first leg
// out from the shuffled order. Every later leg is derived from that first
// leg, as it is from the first leg of a scheduler without a randomizer
// (issue #51): the same pairings in the same rounds of the leg, in the roles
// the leg strategy gives them. Up to 0.2.x the later legs were laid out from
// the order as given, so that they were another round robin altogether: about
// half the pairings of two mirrored legs had the same participant first-named
// in both, and a pair could meet in the last round of one leg and the first
// round of the next.
//
// Everything is counted from the events. For each seed:
//
// - every leg has the pairings of the first leg in the same rounds of the
//   leg, so the two meetings of a pair in consecutive legs are exactly one
//   leg apart and never in consecutive rounds (a field of two has one
//   pairing and one round in a leg, and nothing else to play);
// - the share of pairings with the same participant first-named in two
//   consecutive legs is none of them for mirrored legs and all of them for
//   repeated legs;
// - a pairing of mirrored legs is split as evenly as the number of legs
//   allows, which the first leg laid out from another order did not give:
//   over four legs a pairing could be split two apart.
it('derives every later leg from the first leg of a scheduler that shuffles the field', function (
    string $strategyName,
    int $legs,
    string $roleAssignmentName
): void {
    for ($size = 2; $size <= 30; ++$size) {
        foreach ([300 + $size, 1, 2] as $seed) {
            $label = "{$strategyName}, {$legs} legs, {$size} participants, seed {$seed}";
            $participants = completenessParticipants($size);
            $roundsPerLeg = $size % 2 === 0 ? $size - 1 : $size;

            $schedule = new RoundRobinScheduler(null, new Randomizer(new Mt19937($seed)))->schedule(
                $participants,
                new RoundRobinOptions(
                    legs: $legs,
                    strategy: match ($strategyName) {
                        'mirrored' => new MirroredLegStrategy(),
                        'repeated' => new RepeatedLegStrategy(),
                        'shuffled' => new ShuffledLegStrategy(seed: $seed),
                        default => throw new UnexpectedValueException($strategyName),
                    },
                    roleAssignment: completenessRoleAssignment($roleAssignmentName)
                )
            );

            expect(RoundRobinAudit::faults($schedule, $participants, $legs))->toBe([], $label);

            // The same pairings in the same rounds of every leg
            $firstStructure = RoleCounts::structure(RoleCounts::leg($schedule, 1, $roundsPerLeg));
            for ($leg = 2; $leg <= $legs; ++$leg) {
                $structure = array_map(
                    static function (string $meeting) use ($leg, $roundsPerLeg): string {
                        [$round, $pairing] = explode(': ', $meeting, 2);

                        return ((int) $round - ($leg - 1) * $roundsPerLeg) . ': ' . $pairing;
                    },
                    RoleCounts::structure(RoleCounts::leg($schedule, $leg, $roundsPerLeg))
                );
                expect($structure)->toBe($firstStructure, "{$label}, leg {$leg}");
            }

            // No pair meets in two consecutive rounds: its meetings are a
            // whole leg apart
            $rounds = [];
            $firstNamed = [];
            foreach ($schedule as $event) {
                $ids = array_map(static fn(Participant $participant): string => $participant->getId(), $event->getParticipants());
                $first = $ids[0];
                sort($ids);
                $rounds[implode(' + ', $ids)][] = $event->getRound()?->getNumber() ?? 0;
                $firstNamed[implode(' + ', $ids)][] = $first;
            }
            $gaps = [];
            $sameInConsecutiveLegs = 0;
            foreach ($rounds as $pairing => $played) {
                for ($index = 1; $index < count($played); ++$index) {
                    $gaps[$played[$index] - $played[$index - 1]] = true;
                    $sameInConsecutiveLegs += $firstNamed[$pairing][$index] === $firstNamed[$pairing][$index - 1] ? 1 : 0;
                }
            }
            expect(array_keys($gaps))->toBe([$roundsPerLeg], $label);

            if ($strategyName === 'shuffled') {
                continue;
            }

            // The share of pairings with the same participant first-named in
            // two consecutive legs: none when mirrored, all when repeated
            $pairings = intdiv($size * ($size - 1), 2);
            expect($sameInConsecutiveLegs)->toBe($strategyName === 'mirrored' ? 0 : $pairings * ($legs - 1), $label);

            $splits = array_values(array_unique(RoleCounts::pairingSplits($schedule)));
            expect($splits)->toBe([$strategyName === 'mirrored' ? $legs % 2 : $legs], $label);
        }
    }
})
    ->with([['mirrored'], ['repeated'], ['shuffled']])
    ->with([[2], [3], [4]])
    ->with([['round_parity'], ['balanced']]);

/**
 * The leg strategy the 0.3.0 changelog gives to keep the roles of 0.2.x:
 * every leg after the first reversed.
 */
function everyLaterLegReversed(): LegStrategyInterface
{
    return new class implements LegStrategyInterface {
        #[Override]
        public function planLegs(array $participants, int $legs, ConstraintSet $constraints): LegPlanContribution
        {
            return new LegPlanContribution(rolesMirrorAcrossLegs: true, requiresRandomization: false);
        }

        #[Override]
        public function generateEventForLeg(array $participants, int $leg, int $round, SchedulingContext $context): Event
        {
            return new Event($leg === 1 ? $participants : array_reverse($participants), new Round($round));
        }
    };
}

/**
 * The events of the given rounds as the changelog prints them: "R7: 1-4 2-3".
 *
 * @param list<int> $rounds
 * @return list<string>
 */
function mirroredRoundsAsPrinted(Schedule $schedule, array $rounds): array
{
    $lines = [];
    foreach ($schedule as $event) {
        $round = $event->getRound()?->getNumber() ?? 0;
        if (in_array($round, $rounds, true)) {
            $ids = array_map(static fn(Participant $participant): string => substr($participant->getId(), 1), $event->getParticipants());
            $lines[$round] = ($lines[$round] ?? "R{$round}:") . ' ' . implode('-', $ids);
        }
    }

    return array_values($lines);
}

// What the 0.3.0 changelog entry for mirrored legs tells a reader to expect.
// The changelog is not one of the documents whose snippets the suite runs,
// so its table and its migration note are held here:
//
// - the third leg of four participants, before and after;
// - a leg strategy of the caller's own that reverses every leg after the
//   first gives the roles of 0.2.x (the "before" column, and the splits of
//   1:2 and 1:3);
// - from a scheduler without a randomizer no role limit that held is known
//   to be refused now, and from one with a randomizer one is.
it('gives the third leg of four participants as the 0.3.0 changelog prints it, before and after', function (): void {
    $participants = completenessParticipants(4);
    // The roles the entry prints are those of the round-parity role
    // assignment, the default when it was written
    $schedule = static fn(LegStrategyInterface $strategy, int $legs): Schedule => new RoundRobinScheduler()
        ->schedule($participants, new RoundRobinOptions(legs: $legs, strategy: $strategy, roleAssignment: new RoundParityRoleAssignment()));

    $after = $schedule(new MirroredLegStrategy(), 3);
    $before = $schedule(everyLaterLegReversed(), 3);

    expect(mirroredRoundsAsPrinted($after, [7, 8, 9]))->toBe(['R7: 1-4 2-3', 'R8: 2-1 4-3', 'R9: 1-3 4-2'])
        ->and(mirroredRoundsAsPrinted($before, [7, 8, 9]))->toBe(['R7: 4-1 3-2', 'R8: 1-2 3-4', 'R9: 3-1 2-4'])
        // "rounds 1 to 6, the first two legs, are the same in both"
        ->and(mirroredRoundsAsPrinted($before, [1, 2, 3, 4, 5, 6]))->toBe(mirroredRoundsAsPrinted($after, [1, 2, 3, 4, 5, 6]));

    // "The same field over four legs had one participant first-named in nine
    // events in a row and ended 6 apart; it now repeats a role three times
    // at most and ends level"
    expect(RoleCounts::worstStreak($schedule(everyLaterLegReversed(), 4)))->toBe(9)
        ->and(RoleCounts::worstEndImbalance($schedule(everyLaterLegReversed(), 4)))->toBe(6)
        ->and(RoleCounts::worstStreak($schedule(new MirroredLegStrategy(), 4)))->toBe(3)
        ->and(RoleCounts::worstEndImbalance($schedule(new MirroredLegStrategy(), 4)))->toBe(0);

    // The caller's own strategy splits every pair 1:2 and 1:3, as 0.2.x did
    expect(array_values(array_unique(RoleCounts::pairingSplits($before))))->toBe([1])
        ->and(array_values(array_unique(RoleCounts::pairingSplits($schedule(everyLaterLegReversed(), 4)))))->toBe([2]);
});

// A scheduler with a randomizer answers a limit on roles as a scheduler
// without one does. Its legs are the legs of a scheduler without a
// randomizer under other names: the first leg is the circle layout of the
// shuffled order, and every later leg derives from it (issue #51). The two
// role constraints read roles and rounds and no names, so whether a limit
// can be kept over several legs is no longer a matter of the seed.
//
// Up to 0.2.x it was, because the later legs were laid out from another
// order than the first: a limit that the legs of a scheduler without a
// randomizer break could be kept by chance, and one that they keep could be
// broken. Five participants over two mirrored legs under a limit of three in
// a row are the case the first holds for, with the roles that alternate with
// round parity: the two legs meet in a run of four (the figure pinned in
// DefaultRoleAssignmentTest), so the limit is refused without a randomizer,
// and with one it was kept for the seeds 1 to 5. It is refused for them now.
//
// Held for each constraint at every limit from 1 to 3, for both leg
// strategies of rules, two and three legs, three to six participants and two
// seeds. The wider sweep passed as well (two to seven participants, limits
// up to 4, two to four legs, the seeds 1 to 5) and took 19 s where this
// takes 2: almost all of it is the scheduler describing its refusals.
it('completes with a scheduler that shuffles the field exactly the role limits it completes without a randomizer', function (
    string $strategyName,
    string $roleAssignmentName
): void {
    $completed = 0;
    $refused = 0;

    for ($size = 3; $size <= 6; ++$size) {
        $participants = completenessParticipants($size);

        foreach (['consecutive roles', 'role balance'] as $constraintName) {
            for ($limit = 1; $limit <= 3; ++$limit) {
                for ($legs = 2; $legs <= 3; ++$legs) {
                    $completes = static function (?int $seed) use ($participants, $constraintName, $limit, $legs, $strategyName, $roleAssignmentName): bool {
                        $constraints = ConstraintSet::create()->add($constraintName === 'role balance'
                            ? RoleBalanceConstraint::byPosition($limit)
                            : ConsecutiveRoleConstraint::byPosition($limit))->build();
                        $scheduler = new RoundRobinScheduler($constraints, $seed === null ? null : new Randomizer(new Mt19937($seed)));

                        try {
                            $scheduler->schedule($participants, new RoundRobinOptions(
                                legs: $legs,
                                strategy: $strategyName === 'mirrored' ? new MirroredLegStrategy() : new RepeatedLegStrategy(),
                                roleAssignment: completenessRoleAssignment($roleAssignmentName)
                            ));
                        } catch (IncompleteScheduleException) {
                            return false;
                        }

                        return true;
                    };

                    $withoutRandomizer = $completes(null);
                    $withoutRandomizer ? ++$completed : ++$refused;

                    foreach ([1, 2] as $seed) {
                        expect($completes($seed))->toBe(
                            $withoutRandomizer,
                            "{$constraintName} at {$limit}, {$legs} {$strategyName} legs, {$size} participants, seed {$seed}"
                        );
                    }
                }
            }
        }
    }

    // The premise: both answers were compared
    expect($completed)->toBeGreaterThan(0)->and($refused)->toBeGreaterThan(0);
})
    ->with([['mirrored'], ['repeated']])
    ->with([['round_parity'], ['balanced']]);

// What the 0.3.0 changelog entry for the later legs of a scheduler with a
// randomizer tells a reader to expect, held here because the changelog is
// not one of the documents whose snippets the suite runs:
//
// - the second leg of four participants from the seed it names, before and
//   after;
// - the "before" column is what its migration note says the old later legs
//   were: the later legs of a scheduler without a randomizer, after the
//   first leg of the scheduler with one.
it('gives the second leg of four participants from a shuffled field as the 0.3.0 changelog prints it, before and after', function (): void {
    $participants = completenessParticipants(4);
    $options = static fn(int $legs): RoundRobinOptions => new RoundRobinOptions(
        legs: $legs,
        strategy: new MirroredLegStrategy(),
        roleAssignment: new RoundParityRoleAssignment()
    );
    $seeded = static fn(int $legs): Schedule => new RoundRobinScheduler(null, new Randomizer(new Mt19937(1)))
        ->schedule($participants, $options($legs));

    $after = $seeded(2);
    $withoutRandomizer = new RoundRobinScheduler()->schedule($participants, $options(2));

    expect(mirroredRoundsAsPrinted($after, [1, 2, 3]))->toBe(['R1: 4-2 1-3', 'R2: 1-4 2-3', 'R3: 4-3 2-1'])
        ->and(mirroredRoundsAsPrinted($after, [4, 5, 6]))->toBe(['R4: 2-4 3-1', 'R5: 4-1 3-2', 'R6: 3-4 1-2'])
        // The first leg is the single leg of the same seed, as it was
        ->and(mirroredRoundsAsPrinted($seeded(1), [1, 2, 3]))->toBe(mirroredRoundsAsPrinted($after, [1, 2, 3]))
        // "before": the second leg of the list as given
        ->and(mirroredRoundsAsPrinted($withoutRandomizer, [4, 5, 6]))->toBe(['R4: 4-1 3-2', 'R5: 1-2 3-4', 'R6: 3-1 2-4']);
});

// The case the comment above the sweep names, as the 0.3.0 changelog states it.
it('refuses five participants two mirrored legs under a limit of three in a row, with a randomizer as without', function (
    ?int $seed
): void {
    $participants = completenessParticipants(5);
    $limit = ConstraintSet::create()->add(ConsecutiveRoleConstraint::byPosition(3))->build();
    $options = new RoundRobinOptions(legs: 2, strategy: new MirroredLegStrategy(), roleAssignment: new RoundParityRoleAssignment());
    $randomizer = static fn(): ?Randomizer => $seed === null ? null : new Randomizer(new Mt19937($seed));

    expect(RoleCounts::worstStreak(new RoundRobinScheduler(null, $randomizer())->schedule($participants, $options)))->toBe(4)
        ->and(fn() => new RoundRobinScheduler($limit, $randomizer())->schedule($participants, $options))
        ->toThrow(IncompleteScheduleException::class);
})->with([[null], [1], [2], [3], [4], [5]]);

// Without a randomizer nothing of the kind is known, and for the two role
// constraints there is a reason: every boundary between two alternating legs
// is the boundary between legs 1 and 2 or that one with the roles exchanged,
// which 0.2.x had as well, and its other boundary (a leg repeated) is gone.
// A limit that 0.2.x satisfied over three legs or more is therefore still
// satisfied. Held here for each constraint at every limit from 1 to 5.
it('completes with alternating mirrored legs every role limit that completed with the roles of 0.2.x, without a randomizer', function (
    int $legs,
    string $roleAssignmentName
): void {
    $completedBefore = 0;

    for ($size = 2; $size <= 8; ++$size) {
        $participants = completenessParticipants($size);

        foreach (['consecutive roles', 'role balance'] as $constraintName) {
            for ($limit = 1; $limit <= 5; ++$limit) {
                $completes = static function (LegStrategyInterface $strategy) use ($participants, $constraintName, $limit, $legs, $roleAssignmentName): bool {
                    $constraints = ConstraintSet::create()->add($constraintName === 'role balance'
                        ? RoleBalanceConstraint::byPosition($limit)
                        : ConsecutiveRoleConstraint::byPosition($limit))->build();

                    try {
                        new RoundRobinScheduler($constraints)->schedule($participants, new RoundRobinOptions(
                            legs: $legs,
                            strategy: $strategy,
                            roleAssignment: completenessRoleAssignment($roleAssignmentName)
                        ));
                    } catch (IncompleteScheduleException) {
                        return false;
                    }

                    return true;
                };

                if (!$completes(everyLaterLegReversed())) {
                    continue;
                }

                ++$completedBefore;
                expect($completes(new MirroredLegStrategy()))
                    ->toBeTrue("{$constraintName} at {$limit}, {$legs} legs, {$size} participants");
            }
        }
    }

    // The premise: there were configurations to compare
    expect($completedBefore)->toBeGreaterThan(10);
})
    ->with([[3], [4]])
    ->with([['round_parity'], ['balanced']]);

// The backtracking search finds the first leg and the scheduler derives the
// later legs from that leg's events through the leg strategy, on a path of
// its own. The placements are ones no rotation of the circle method
// satisfies, held in every leg; they say nothing about roles.
it('alternates the mirrored legs derived from a first leg that only the backtracking search finds', function (
    int $size,
    array $placement,
    int $legs,
    string $roleAssignmentName
): void {
    $participants = completenessParticipants($size);
    $roundsPerLeg = $size % 2 === 0 ? $size - 1 : $size;
    $constraints = mirroredLegPlacement($placement, $roundsPerLeg);
    $options = static fn(bool $backtracking): RoundRobinOptions => new RoundRobinOptions(
        $legs,
        new MirroredLegStrategy(),
        $backtracking,
        completenessRoleAssignment($roleAssignmentName)
    );

    // The premise: without the search there is no schedule
    expect(fn() => new RoundRobinScheduler($constraints)->schedule($participants, $options(false)))
        ->toThrow(IncompleteScheduleException::class);

    $schedule = new RoundRobinScheduler($constraints)->schedule($participants, $options(true));

    expect(RoundRobinAudit::faults($schedule, $participants, $legs))->toBe([]);
    expect(array_values(array_unique(RoleCounts::pairingSplits($schedule))))->toBe([$legs % 2]);
    if ($legs % 2 === 0) {
        expect(RoleCounts::worstEndImbalance($schedule))->toBe(0);
    }

    $first = mirroredLegRoles($schedule, 1, $roundsPerLeg);
    for ($leg = 2; $leg <= $legs; ++$leg) {
        expect(mirroredLegRoles($schedule, $leg, $roundsPerLeg, reversed: $leg % 2 === 0))->toBe($first, "leg {$leg}");
    }
})
    ->with([
        'four participants' => [4, ['p1|p3' => 1, 'p1|p2' => 2, 'p1|p4' => 3]],
        'five participants, with byes' => [5, ['p1|p2' => 5, 'p1|p3' => 4]],
        'six participants' => [6, ['p1|p2' => 1, 'p1|p3' => 2, 'p1|p4' => 3, 'p1|p6' => 4, 'p1|p5' => 5]],
    ])
    ->with([[2], [3], [4], [5], [6]])
    ->with([['round_parity'], ['balanced']]);

// The constraints on roles read the roles a leg derives. With alternating
// legs, what two mirrored legs satisfy any number of them satisfies:
//
// - ConsecutiveRoleConstraint: every boundary between two legs is the one
//   between legs 1 and 2, or that one with both roles exchanged, so the
//   longest run of one role over two legs is the longest over any number.
// - RoleBalanceConstraint: every two legs end level, so the running totals
//   of legs 3 and 4 are those of legs 1 and 2 again.
//
// The limit is the one two legs need, counted in the events of the
// unconstrained schedule. A constraint that accepts every event changes
// nothing, so the schedule must be the unconstrained one. Before 0.3.0 a
// third leg repeated the roles of the second: four participants reached a
// run of 6 against a limit of 3, and four legs drifted 6 apart.
it('satisfies over any number of mirrored legs the role limits that two mirrored legs satisfy', function (
    string $constraintName,
    string $roleAssignmentName
): void {
    for ($size = 2; $size <= 30; ++$size) {
        $participants = completenessParticipants($size);
        $options = static fn(int $legs): RoundRobinOptions => new RoundRobinOptions(
            legs: $legs,
            strategy: new MirroredLegStrategy(),
            roleAssignment: completenessRoleAssignment($roleAssignmentName)
        );

        $twoLegs = new RoundRobinScheduler()->schedule($participants, $options(2));
        $constraints = ConstraintSet::create()->add(match ($constraintName) {
            'consecutive roles' => ConsecutiveRoleConstraint::byPosition(RoleCounts::worstStreak($twoLegs)),
            'role balance' => RoleBalanceConstraint::byPosition(RoleCounts::worstRunningImbalance($twoLegs)),
            default => throw new UnexpectedValueException($constraintName),
        })->build();

        for ($legs = 2; $legs <= 6; ++$legs) {
            $label = "{$legs} legs, {$size} participants";

            $unconstrained = new RoundRobinScheduler()->schedule($participants, $options($legs));

            // The constraints are put to three and four legs, the smallest
            // odd and even numbers the alternation changes, in fields of up
            // to 20: a role constraint reads a participant's whole history
            // for every event, so the 30 by 6 sweep takes most of a minute.
            // The counts below cover every size and leg count
            if ($size <= 20 && ($legs === 3 || $legs === 4)) {
                $constrained = new RoundRobinScheduler($constraints)->schedule($participants, $options($legs));

                expect($constrained->toArray())->toBe($unconstrained->toArray(), $label);
            }

            expect(RoleCounts::worstStreak($unconstrained))->toBe(RoleCounts::worstStreak($twoLegs), $label)
                ->and(RoleCounts::worstRunningImbalance($unconstrained))
                ->toBe(RoleCounts::worstRunningImbalance($twoLegs), $label);

            // The limit the usage guide gives for the round-parity roles
            // ("Role-Based Constraints") is therefore enough for any number
            if ($roleAssignmentName === 'round_parity') {
                expect(RoleCounts::worstRunningImbalance($unconstrained))
                    ->toBeLessThanOrEqual($size % 2 === 0 ? 3 : 4, $label);
            }
        }
    }
})
    ->with([['consecutive roles'], ['role balance']])
    ->with([['round_parity'], ['balanced']]);

// The audit must see what it is there to see: a schedule with one thing
// wrong is reported for that thing.
it('audits a round robin for each rule it states', function (Closure $spoil, string $expected): void {
    $participants = completenessParticipants(5);
    $schedule = new RoundRobinScheduler()->schedule($participants, new RoundRobinOptions(legs: 2));
    expect(RoundRobinAudit::faults($schedule, $participants, 2))->toBe([]);

    $faults = RoundRobinAudit::faults($spoil($schedule), $participants, 2);

    expect(implode("\n", $faults))->toContain($expected);
})->with([
    'an event dropped' => [
        fn(Schedule $schedule): Schedule => new Schedule(array_slice($schedule->getEvents(), 1), $schedule->getMetadata()),
        '19 events, expected 20',
    ],
    'a round left short' => [
        fn(Schedule $schedule): Schedule => new Schedule(array_slice($schedule->getEvents(), 1), $schedule->getMetadata()),
        'round 1 has 1 events, expected 2',
    ],
    'a pairing played twice in a leg' => [
        function (Schedule $schedule): Schedule {
            $events = $schedule->getEvents();
            $events[1] = new Event($events[0]->getParticipants(), $events[1]->getRound());

            return new Schedule($events, $schedule->getMetadata());
        },
        'meet 2 times in leg 1',
    ],
    'a participant twice in a round' => [
        function (Schedule $schedule): Schedule {
            $events = $schedule->getEvents();
            $events[1] = new Event($events[0]->getParticipants(), $events[1]->getRound());

            return new Schedule($events, $schedule->getMetadata());
        },
        'is in two events of round 1',
    ],
    'a round past the last' => [
        function (Schedule $schedule): Schedule {
            $events = $schedule->getEvents();
            $events[0] = new Event($events[0]->getParticipants(), new Round(11));

            return new Schedule($events, $schedule->getMetadata());
        },
        'is in round 11, outside 1 to 10',
    ],
    'a round left empty' => [
        fn(Schedule $schedule): Schedule => new Schedule(array_slice($schedule->getEvents(), 2), $schedule->getMetadata()),
        'the rounds used are not exactly 1 to 10',
    ],
    'the byes of two rounds swapped' => [
        function (Schedule $schedule): Schedule {
            $byes = $schedule->getMetadataValue('byes');
            assert(is_array($byes));
            [$byes[1], $byes[2]] = [$byes[2], $byes[1]];

            return new Schedule($schedule->getEvents(), ['byes' => $byes] + $schedule->getMetadata());
        },
        'round 1 records the bye of',
    ],
    'a bye missing' => [
        function (Schedule $schedule): Schedule {
            $byes = $schedule->getMetadataValue('byes');
            assert(is_array($byes));
            unset($byes[10]);

            return new Schedule($schedule->getEvents(), ['byes' => $byes] + $schedule->getMetadata());
        },
        'has 0 byes in leg 2',
    ],
    'no byes recorded' => [
        fn(Schedule $schedule): Schedule => new Schedule($schedule->getEvents(), ['byes' => []] + $schedule->getMetadata()),
        'byes are not recorded for exactly the rounds 1 to 10, in order',
    ],
]);

it('reports a bye recorded in a field of even size', function (): void {
    $participants = completenessParticipants(4);
    $schedule = new RoundRobinScheduler()->schedule($participants);

    expect(RoundRobinAudit::faults($schedule, $participants, 1))->toBe([])
        ->and(RoundRobinAudit::faults(new Schedule($schedule->getEvents(), ['byes' => [1 => 'p1']]), $participants, 1))
        ->toBe(['1 bye(s) recorded in a field of even size']);
});
