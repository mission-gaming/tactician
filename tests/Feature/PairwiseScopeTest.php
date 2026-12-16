<?php

declare(strict_types=1);

use MissionGaming\Tactician\Constraints\CallableConstraint;
use MissionGaming\Tactician\Constraints\ConsecutiveRoleConstraint;
use MissionGaming\Tactician\Constraints\ConstraintSet;
use MissionGaming\Tactician\Constraints\MetadataConstraint;
use MissionGaming\Tactician\Constraints\MinimumRestPeriodsConstraint;
use MissionGaming\Tactician\Constraints\NoRepeatPairings;
use MissionGaming\Tactician\Constraints\RoleBalanceConstraint;
use MissionGaming\Tactician\Constraints\SeedProtectionConstraint;
use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\DTO\Result;
use MissionGaming\Tactician\DTO\Round;
use MissionGaming\Tactician\DTO\Schedule;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationReason;
use MissionGaming\Tactician\Exceptions\UnresolvedRoundException;
use MissionGaming\Tactician\LegStrategies\LegPlanContribution;
use MissionGaming\Tactician\LegStrategies\LegStrategyInterface;
use MissionGaming\Tactician\LegStrategies\MirroredLegStrategy;
use MissionGaming\Tactician\LegStrategies\RepeatedLegStrategy;
use MissionGaming\Tactician\LegStrategies\ShuffledLegStrategy;
use MissionGaming\Tactician\Quality\OptimizedSchedule;
use MissionGaming\Tactician\Quality\PairingSpacingMetric;
use MissionGaming\Tactician\Quality\RestSpreadMetric;
use MissionGaming\Tactician\Quality\RoleBalanceMetric;
use MissionGaming\Tactician\Quality\RoleStreakMetric;
use MissionGaming\Tactician\Quality\ScheduleOptimizer;
use MissionGaming\Tactician\Quality\ScheduleScorer;
use MissionGaming\Tactician\Repack\MovableEvent;
use MissionGaming\Tactician\Repack\PinnedEvent;
use MissionGaming\Tactician\RoleAssignment\BalancedRoleAssignment;
use MissionGaming\Tactician\RoleAssignment\BalancedWherePossibleRoleAssignment;
use MissionGaming\Tactician\RoleAssignment\RoleAssignmentInterface;
use MissionGaming\Tactician\RoleAssignment\RoleFallback;
use MissionGaming\Tactician\Scheduling\DoubleEliminationEngine;
use MissionGaming\Tactician\Scheduling\RoundRobinEngine;
use MissionGaming\Tactician\Scheduling\RoundRobinOptions;
use MissionGaming\Tactician\Scheduling\RoundRobinScheduler;
use MissionGaming\Tactician\Scheduling\SchedulingContext;
use MissionGaming\Tactician\Scheduling\SingleEliminationEngine;
use MissionGaming\Tactician\Scheduling\SwissPairingEngine;
use MissionGaming\Tactician\Stage\BestOfRankSelector;
use MissionGaming\Tactician\Stage\BracketNode;
use MissionGaming\Tactician\Stage\BracketNodeStatus;
use MissionGaming\Tactician\Stage\BracketQualifiersSelector;
use MissionGaming\Tactician\Stage\BracketSide;
use MissionGaming\Tactician\Stage\BracketTie;
use MissionGaming\Tactician\Stage\EliminationPlan;
use MissionGaming\Tactician\Stage\MatchOutcomeSelector;
use MissionGaming\Tactician\Stage\PairingReadiness;
use MissionGaming\Tactician\Stage\PlanViolation;
use MissionGaming\Tactician\Stage\PlanViolationKind;
use MissionGaming\Tactician\Stage\PoolDistributor;
use MissionGaming\Tactician\Stage\PotDrawPlan;
use MissionGaming\Tactician\Stage\RankRangeSelector;
use MissionGaming\Tactician\Stage\RecordedRound;
use MissionGaming\Tactician\Stage\RoundPairing;
use MissionGaming\Tactician\Stage\RoundRobinPlan;
use MissionGaming\Tactician\Stage\StageOutcome;
use MissionGaming\Tactician\Stage\StagePlan;
use MissionGaming\Tactician\Stage\StageState;
use MissionGaming\Tactician\Stage\SwissPlan;
use MissionGaming\Tactician\Stage\TieDecision;
use MissionGaming\Tactician\Standings\BetweenTiedParticipants;
use MissionGaming\Tactician\Standings\BuchholzTiebreaker;
use MissionGaming\Tactician\Standings\RankingValueTiebreaker;
use MissionGaming\Tactician\Standings\ScoreDifferenceTiebreaker;
use MissionGaming\Tactician\Standings\ScoresForTiebreaker;
use MissionGaming\Tactician\Standings\SonnebornBergerTiebreaker;
use MissionGaming\Tactician\Standings\StandingEntry;
use MissionGaming\Tactician\Standings\StandingsCalculator;
use MissionGaming\Tactician\Standings\TiebreakerInterface;
use MissionGaming\Tactician\Standings\WinDrawLossRanking;
use MissionGaming\Tactician\Standings\WinsTiebreaker;
use MissionGaming\Tactician\Timeline\BlackoutRule;
use MissionGaming\Tactician\Timeline\MinimumRestRule;
use MissionGaming\Tactician\Timeline\ScheduledEvent;
use MissionGaming\Tactician\Timeline\ScheduledSchedule;
use MissionGaming\Tactician\Timeline\TimelineAssigner;
use MissionGaming\Tactician\Timeline\TimelineDefinition;
use MissionGaming\Tactician\Validation\ConstraintViolation;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\AssertionFailedError;

// The rule (docs/adr/0003-multi-participant-events-are-a-2-0-goal.md, #63):
// through 1.x events are pairwise. `DTO\Event` accepts two or more
// participants all the same, so a public entry point can be handed an event
// of three. Each one either handles it correctly (it holds it, or reads
// nothing that has two sides) or refuses it through the failure channel its
// contract already has: an InvalidConfigurationException with the reason
// `NonPairwiseEvent`, or a PlanViolation of the kind `NonPairwiseEvent`
// where the contract reports instead of throwing. None answers as if the
// event were pairwise, and none leaves it out without saying so.
//
// Which entry points: every public method of a type of `src/` that is not
// `@internal`, declared by that type, with a parameter whose declared type,
// or `@param` type (its own, or that of the interface method it
// implements), names one of the types in PAIRWISE_SCOPE_CARRIERS: the
// types that hold an event or a result. Interfaces are left out, because
// their implementations in `src/` are in the list. The list is computed from
// the source and compared with the cases below, so a new entry point fails
// this test until it has a case of its own.
//
// Gaps left knowingly:
// - An entry point that takes events only as plain data (the `fromArray()`
//   of a container, JSON) is not enumerated: the containers hold an event
//   of three, and what reads it afterwards is enumerated.
// - The schedulers take participants, not events, and are not enumerated.
//   The one way an event of three reaches a scheduler is from a leg
//   strategy of the caller's, which is a case of its own below.
// - A public method that takes no event but returns an object of an
//   `@internal` class that does is not enumerated: the role assignments'
//   rule() returns such a constraint, which a case of its own below puts
//   the event of three to.
// - Repack takes no event: `MovableEvent` and `PinnedEvent` have two
//   participants by their constructors, so an event of three cannot be put
//   to it, and a case below holds that fact.

const PAIRWISE_SCOPE_CARRIERS = [
    'Event',
    'Result',
    'Schedule',
    'RecordedRound',
    'RoundPairing',
    'StageState',
    'StageOutcome',
    'ScheduledEvent',
    'ScheduledSchedule',
    'MovableEvent',
    'PinnedEvent',
    'RepackRequest',
    'SchedulingContext',
];

/**
 * Every public entry point that takes events or results, as
 * `Namespace\Class::method` relative to `MissionGaming\Tactician`, sorted.
 *
 * @return list<string>
 *
 * @throws ReflectionException
 * @throws UnexpectedValueException
 */
function pairwiseScopeEntryPoints(): array
{
    $root = dirname(__DIR__, 2);
    $prefix = 'MissionGaming\\Tactician\\';
    $carrier = '/\b(' . implode('|', PAIRWISE_SCOPE_CARRIERS) . ')\b/';

    $paramType = static function (ReflectionMethod $method, ReflectionParameter $parameter): string {
        $docs = [(string) $method->getDocComment()];
        try {
            $docs[] = (string) $method->getPrototype()->getDocComment();
        } catch (ReflectionException) {
            // Implements no interface method
        }

        foreach ($docs as $doc) {
            if (preg_match('/@param\s+(.+?)\s+\$' . $parameter->getName() . '\b/', $doc, $match) === 1) {
                // The signature of a callable names what the callable is
                // given, not what the method is
                return (string) preg_replace('/(callable|Closure)\([^)]*\)/', '$1', $match[1]);
            }
        }

        return '';
    };

    $entryPoints = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }

        $relative = str_replace('/', '\\', substr($file->getPathname(), strlen($root . '/src/'), -strlen('.php')));
        $name = $prefix . $relative;
        // An interface is left out, and so is a trait, whose methods are
        // read on the classes that use it
        if (!class_exists($name)) {
            continue;
        }

        $class = new ReflectionClass($name);
        if (str_contains((string) $class->getDocComment(), '@internal')) {
            continue;
        }

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== $class->getName()
                || str_contains((string) $method->getDocComment(), '@internal')) {
                continue;
            }

            foreach ($method->getParameters() as $parameter) {
                if (preg_match($carrier, (string) $parameter->getType()) === 1
                    || preg_match($carrier, $paramType($method, $parameter)) === 1) {
                    $entryPoints[] = $relative . '::' . $method->getName();

                    break;
                }
            }
        }
    }
    sort($entryPoints);

    return $entryPoints;
}

/**
 * Assert that the call refuses the event of three: an
 * InvalidConfigurationException with the reason NonPairwiseEvent and the
 * event's participants in its context.
 *
 * @param Closure(): mixed $call
 *
 * @throws AssertionFailedError
 */
function expectPairwiseRefusal(Closure $call, string $entryPoint): void
{
    try {
        $call();
    } catch (InvalidConfigurationException $refusal) {
        expect($refusal->getReason())->toBe(InvalidConfigurationReason::NonPairwiseEvent, $entryPoint)
            ->and($refusal->getContext()['participants'] ?? null)->toBe(['a', 'b', 'c'], $entryPoint);

        return;
    }

    Assert::fail("{$entryPoint} took an event of three participants and did not refuse it.");
}

/**
 * Assert that a plan's integrity check reports the event of three, the
 * first event of the schedule, as a violation of the kind NonPairwiseEvent.
 *
 * @param array<PlanViolation|string> $violations
 */
function expectPairwiseViolation(array $violations, string $entryPoint): void
{
    $first = $violations[0] ?? null;
    expect($first)->toBeInstanceOf(PlanViolation::class, $entryPoint);
    assert($first instanceof PlanViolation);
    expect($first->getKind())->toBe(PlanViolationKind::NonPairwiseEvent, $entryPoint)
        ->and($first->getContext())->toBe(['event' => 1, 'participants' => ['a', 'b', 'c']], $entryPoint);
}

/**
 * The values every case is built from: four participants, an event of the
 * first three in round 1, its result, and the containers that hold them.
 */
final readonly class PairwiseScopeFixture
{
    /**
     * @param list<Participant> $field
     */
    private function __construct(
        public Participant $a,
        public Participant $b,
        public Participant $c,
        public Participant $d,
        public array $field,
        public Event $three,
        public Result $result,
        public Schedule $schedule,
        public RoundPairing $pairing,
        public StageState $state,
        public SchedulingContext $context,
        public StageOutcome $outcome,
        public StageOutcome $pooled,
    ) {}

    /**
     * @throws InvalidConfigurationException
     */
    public static function build(): self
    {
        $a = new Participant('a', 'A', 1);
        $b = new Participant('b', 'B', 2);
        $c = new Participant('c', 'C', 3);
        $d = new Participant('d', 'D', 4);
        $field = [$a, $b, $c, $d];
        $three = new Event([$a, $b, $c], new Round(1));
        $result = new Result($three, $a, ['a' => 3, 'b' => 2, 'c' => 1]);
        $pairing = new RoundPairing(1, null, [$three], [$d]);
        $table = new StandingsCalculator()->calculate($field, []);
        $outcome = new StageOutcome($table, [$result], [], $pairing, [], $field);

        return new self(
            $a,
            $b,
            $c,
            $d,
            $field,
            $three,
            $result,
            new Schedule([$three]),
            $pairing,
            StageState::start($field)->withRoundPlayed($pairing, [$result]),
            new SchedulingContext($field, new RoundRobinPlan($field, 1), [$three]),
            $outcome,
            new StageOutcome($table, [], [], null, ['A' => $outcome], $field),
        );
    }
}

/**
 * A case for an entry point that refuses the event of three.
 *
 * @param Closure(PairwiseScopeFixture): mixed $call
 * @param-later-invoked-callable $call
 * @return Closure(PairwiseScopeFixture, string): void
 */
function pairwiseScopeRefuses(Closure $call): Closure
{
    return static function (PairwiseScopeFixture $f, string $entryPoint) use ($call): void {
        expectPairwiseRefusal(static fn(): mixed => $call($f), $entryPoint);
    };
}

/**
 * A case for a plan, whose integrity check reports the event of three.
 *
 * @param Closure(PairwiseScopeFixture): StagePlan $planOf
 * @param-later-invoked-callable $planOf
 * @return Closure(PairwiseScopeFixture, string): void
 */
function pairwiseScopeReports(Closure $planOf): Closure
{
    return static function (PairwiseScopeFixture $f, string $entryPoint) use ($planOf): void {
        expectPairwiseViolation($planOf($f)->validateIntegrity($f->schedule), $entryPoint);
    };
}

/**
 * A case for a leg strategy, which decides the roles of a pairing and
 * refuses three participants.
 *
 * @return Closure(PairwiseScopeFixture, string): void
 */
function pairwiseScopeLegStrategyRefuses(LegStrategyInterface $strategy): Closure
{
    return pairwiseScopeRefuses(
        static fn(PairwiseScopeFixture $f): ?Event => $strategy->generateEventForLeg([$f->a, $f->b, $f->c], 2, 4, $f->context)
    );
}

/**
 * A case for a container, which holds the event as it was given.
 *
 * @template T
 *
 * @param Closure(PairwiseScopeFixture): T $build
 * @param Closure(T): Event $read
 * @param-later-invoked-callable $build
 * @param-later-invoked-callable $read
 * @return Closure(PairwiseScopeFixture, string): void
 */
function pairwiseScopeHolds(Closure $build, Closure $read): Closure
{
    return static function (PairwiseScopeFixture $f, string $entryPoint) use ($build, $read): void {
        expect($read($build($f)))->toBe($f->three, $entryPoint);
    };
}

/**
 * A case for a tiebreaker that reads only the entries: it reads no event,
 * and gives the same value whatever results it is handed.
 *
 * @param Closure(): TiebreakerInterface $tiebreakerOf
 * @param-later-invoked-callable $tiebreakerOf
 * @return Closure(PairwiseScopeFixture, string): void
 */
function pairwiseScopeReadsEntriesOnly(Closure $tiebreakerOf): Closure
{
    return static function (PairwiseScopeFixture $f, string $entryPoint) use ($tiebreakerOf): void {
        $entries = ['a' => new StandingEntry($f->a, 1, 1, 0, 0, 3.0, 3.0, 3.0)];
        expect($tiebreakerOf()->calculate($f->a, [$f->result], $entries))
            ->toBe($tiebreakerOf()->calculate($f->a, [], $entries), $entryPoint);
    };
}

/**
 * The cases of the engines.
 *
 * @return array<string, Closure(PairwiseScopeFixture, string): void>
 *
 * @throws InvalidConfigurationException
 */
function pairwiseScopeEngineCases(): array
{
    // Every method an engine has that takes a state refuses one that holds
    // an event of three: in a recorded round, or as the event of a result
    $engines = [
        'SwissPairingEngine' => new SwissPairingEngine(plannedRounds: 3, seed: 1),
        'SingleEliminationEngine' => new SingleEliminationEngine(),
        'DoubleEliminationEngine' => new DoubleEliminationEngine(),
        'RoundRobinEngine' => new RoundRobinEngine(seed: 1),
    ];
    $engineCases = [];
    foreach ($engines as $name => $engine) {
        $calls = [
            'getPlan' => static fn(StageState $state): mixed => $engine->getPlan($state),
            'pairNextRound' => static fn(StageState $state): mixed => $engine->pairNextRound($state),
            'isComplete' => static fn(StageState $state): mixed => $engine->isComplete($state),
            'getOutcome' => static fn(StageState $state): mixed => $engine->getOutcome($state),
            'getReadiness' => static fn(StageState $state): mixed => $engine->getReadiness($state),
            'getRecordedRounds' => static fn(StageState $state): mixed => $engine->getRecordedRounds($state),
            'getStandings' => static fn(StageState $state): mixed => $engine->getStandings($state),
        ];
        if ($engine instanceof SwissPairingEngine || $engine instanceof RoundRobinEngine) {
            $calls['pairNextRoundOnIncompleteResults'] = static fn(StageState $state): mixed => $engine->pairNextRoundOnIncompleteResults($state);
        } else {
            $calls['getBracket'] = static fn(StageState $state): mixed => $engine->getBracket($state);
        }

        foreach ($calls as $method => $call) {
            $engineCases["Scheduling\\{$name}::{$method}"] = static function (PairwiseScopeFixture $f, string $entryPoint) use ($call): void {
                expectPairwiseRefusal(static fn(): mixed => $call($f->state), $entryPoint);
            };
        }
    }

    return $engineCases;
}

/**
 * The cases of the rank selectors.
 *
 * @return array<string, Closure(PairwiseScopeFixture, string): void>
 *
 * @throws InvalidConfigurationException
 */
function pairwiseScopeSelectorCases(): array
{
    // A rank selector reads the table the outcome holds, which the outcome
    // was given and an event cannot change: the answer, or the refusal, is
    // the same with the result of three in the outcome as with a result of
    // two in its place. (Of pools of unequal size compared by
    // PoolComparison::DiscardLowest, the best-of-rank selector calculates
    // the table again, and the standings calculator refuses the result.)
    $selectors = [
        'Stage\\BestOfRankSelector' => BestOfRankSelector::ofRank(1, 1),
        'Stage\\RankRangeSelector' => RankRangeSelector::overall(1, 1),
        'Stage\\BracketQualifiersSelector' => BracketQualifiersSelector::of(RankRangeSelector::topPerGroup(1), BestOfRankSelector::ofRank(2, 1)),
    ];
    $selectorCases = [];
    foreach ($selectors as $name => $selector) {
        $calls = [
            'select' => static fn(StageOutcome $outcome): mixed => $selector->select($outcome),
            'selection' => static fn(StageOutcome $outcome): mixed => $selector->selection($outcome),
        ];
        foreach ($calls as $method => $call) {
            $selectorCases["{$name}::{$method}"] = static function (PairwiseScopeFixture $f, string $entryPoint) use ($call): void {
                $answer = static function (StageOutcome $outcome) use ($call): string {
                    try {
                        return serialize($call($outcome));
                    } catch (Throwable $refusal) {
                        return $refusal::class . ': ' . $refusal->getMessage();
                    }
                };
                $pairwise = [new Result(new Event([$f->a, $f->d], new Round(1)), $f->a)];
                $without = new StageOutcome($f->outcome->getStandings(), $pairwise, [], null, [], $f->field);

                expect($answer($f->outcome))->toBe($answer($without), $entryPoint)
                    ->and($answer($f->pooled))->toBe($answer(new StageOutcome($f->outcome->getStandings(), [], [], null, ['A' => $without], $f->field)), $entryPoint);
            };
        }
    }

    return $selectorCases;
}

/**
 * What every entry point does with the event of three, keyed as
 * pairwiseScopeEntryPoints() names it. Each case asserts it.
 *
 * @return array<string, Closure(PairwiseScopeFixture, string): void>
 *
 * @throws InvalidConfigurationException
 */
function pairwiseScopeCases(): array
{
    return [
        ...pairwiseScopeEngineCases(),
        ...pairwiseScopeSelectorCases(),

        // Constraints. The two that read two roles refuse; the rest read
        // the event's participants, or pairs of them, whatever their number
        'Constraints\RoleBalanceConstraint::isSatisfied' => pairwiseScopeRefuses(fn(PairwiseScopeFixture $f) => new RoleBalanceConstraint(1)->isSatisfied($f->three, $f->context)),
        'Constraints\ConsecutiveRoleConstraint::isSatisfied' => static function (PairwiseScopeFixture $f, string $entryPoint): void {
            expectPairwiseRefusal(fn() => ConsecutiveRoleConstraint::byPosition(1)->isSatisfied($f->three, $f->context), $entryPoint);
            // A role for each position reads an event of any size
            expect(ConsecutiveRoleConstraint::position(1)->isSatisfied(new Event([$f->b, $f->c, $f->a], new Round(2)), $f->context))
                ->toBeTrue($entryPoint);
        },
        'Constraints\ConstraintSet::isSatisfied' => static function (PairwiseScopeFixture $f, string $entryPoint): void {
            expectPairwiseRefusal(fn() => ConstraintSet::create()->add(new RoleBalanceConstraint(1))->build()->isSatisfied($f->three, $f->context), $entryPoint);
            expect(ConstraintSet::create()->build()->isSatisfied($f->three, $f->context))->toBeTrue($entryPoint);
        },
        'Constraints\CallableConstraint::isSatisfied' => static function (PairwiseScopeFixture $f, string $entryPoint): void {
            $seen = [];
            $constraint = new CallableConstraint(function (Event $event) use (&$seen): bool {
                $seen[] = $event;

                return true;
            }, 'Caller');
            expect($constraint->isSatisfied($f->three, $f->context))->toBeTrue($entryPoint)
                ->and($seen)->toBe([$f->three], $entryPoint);
        },
        'Constraints\MetadataConstraint::isSatisfied' => static function (PairwiseScopeFixture $f, string $entryPoint): void {
            $sameGroup = MetadataConstraint::requireSameValue('group');
            expect($sameGroup->isSatisfied($f->three, $f->context))->toBeTrue($entryPoint)
                ->and($sameGroup->isSatisfied(new Event([
                    new Participant('a', 'A', 1, ['group' => 1]),
                    $f->b,
                    new Participant('c', 'C', 3, ['group' => 2]),
                ], new Round(2)), $f->context))->toBeFalse($entryPoint);
        },
        'Constraints\MinimumRestPeriodsConstraint::isSatisfied' => static function (PairwiseScopeFixture $f, string $entryPoint): void {
            // c and a met in round 1, among the three
            expect(new MinimumRestPeriodsConstraint(2)->isSatisfied(new Event([$f->c, $f->a], new Round(2)), $f->context))
                ->toBeFalse($entryPoint)
                ->and(new MinimumRestPeriodsConstraint(2)->isSatisfied(new Event([$f->c, $f->d], new Round(2)), $f->context))
                ->toBeTrue($entryPoint);
        },
        'Constraints\NoRepeatPairings::isSatisfied' => static function (PairwiseScopeFixture $f, string $entryPoint): void {
            // Every two of the three have met
            expect(new NoRepeatPairings()->isSatisfied(new Event([$f->b, $f->c], new Round(2)), $f->context))->toBeFalse($entryPoint)
                ->and(new NoRepeatPairings()->isSatisfied(new Event([$f->b, $f->d], new Round(2)), $f->context))->toBeTrue($entryPoint);
        },
        'Constraints\SeedProtectionConstraint::isSatisfied' => static function (PairwiseScopeFixture $f, string $entryPoint): void {
            // Seeds 1 and 2 are both in the event: two top seeds in one event
            expect(new SeedProtectionConstraint(2, 1.0)->isSatisfied($f->three, $f->context))->toBeFalse($entryPoint)
                ->and(new SeedProtectionConstraint(1, 1.0)->isSatisfied($f->three, $f->context))->toBeTrue($entryPoint);
        },

        // Containers hold the event
        'DTO\Result::__construct' => pairwiseScopeHolds(fn(PairwiseScopeFixture $f) => $f->result, fn(Result $result) => $result->getEvent()),
        'DTO\Schedule::__construct' => pairwiseScopeHolds(fn(PairwiseScopeFixture $f) => $f->schedule, fn(Schedule $schedule) => $schedule->getEvents()[0]),
        'DTO\Schedule::addEvent' => pairwiseScopeHolds(fn(PairwiseScopeFixture $f) => new Schedule()->addEvent($f->three), fn(Schedule $schedule) => $schedule->getEvents()[0]),
        'Exceptions\UnresolvedRoundException::__construct' => pairwiseScopeHolds(fn(PairwiseScopeFixture $f) => new UnresolvedRoundException(1, [$f->three]), fn(UnresolvedRoundException $exception) => $exception->getUnresolvedEvents()[0]),
        'Quality\OptimizedSchedule::__construct' => pairwiseScopeHolds(fn(PairwiseScopeFixture $f) => new OptimizedSchedule($f->schedule, 0.0, [], 1, 0), fn(OptimizedSchedule $optimized) => $optimized->getSchedule()->getEvents()[0]),
        'Scheduling\SchedulingContext::__construct' => pairwiseScopeHolds(fn(PairwiseScopeFixture $f) => $f->context, fn(SchedulingContext $context) => $context->getExistingEvents()[0]),
        'Scheduling\SchedulingContext::withEvents' => pairwiseScopeHolds(
            fn(PairwiseScopeFixture $f) => new SchedulingContext($f->field, new RoundRobinPlan($f->field, 1))->withEvents([$f->three]),
            fn(SchedulingContext $context) => $context->getExistingEvents()[0]
        ),
        'Stage\BracketNode::__construct' => pairwiseScopeHolds(
            fn(PairwiseScopeFixture $f) => new BracketNode(BracketSide::Main, 1, 1, null, [], BracketNodeStatus::Decided, $f->a, [$f->b, $f->c], [$f->three], [$f->result]),
            fn(BracketNode $node) => $node->getEvents()[0]
        ),
        'Stage\PairingReadiness::awaitingResults' => pairwiseScopeHolds(fn(PairwiseScopeFixture $f) => PairingReadiness::awaitingResults(2, [$f->three]), fn(PairingReadiness $readiness) => $readiness->getUnresolvedEvents()[0]),
        'Stage\RecordedRound::__construct' => pairwiseScopeHolds(fn(PairwiseScopeFixture $f) => new RecordedRound($f->pairing, null, true), fn(RecordedRound $round) => $round->getPairing()->getEvents()[0]),
        'Stage\RoundPairing::__construct' => pairwiseScopeHolds(fn(PairwiseScopeFixture $f) => $f->pairing, fn(RoundPairing $pairing) => $pairing->getEvents()[0]),
        'Stage\StageOutcome::__construct' => pairwiseScopeHolds(fn(PairwiseScopeFixture $f) => $f->outcome, fn(StageOutcome $outcome) => $outcome->getResults()[0]->getEvent()),
        'Stage\StageState::fromHistory' => pairwiseScopeHolds(fn(PairwiseScopeFixture $f) => StageState::fromHistory($f->field, [$f->pairing], [$f->result]), fn(StageState $state) => $state->getPlayedEvents()[0]),
        'Stage\StageState::withAdditionalResults' => pairwiseScopeHolds(
            fn(PairwiseScopeFixture $f) => StageState::start($f->field)->withRoundPaired($f->pairing)->withAdditionalResults([$f->result]),
            fn(StageState $state) => $state->getResults()[0]->getEvent()
        ),
        'Stage\StageState::withResultReplaced' => pairwiseScopeHolds(
            fn(PairwiseScopeFixture $f) => $f->state->withResultReplaced(new Result($f->three, $f->b)),
            fn(StageState $state) => $state->getResults()[0]->getEvent()
        ),
        'Stage\StageState::withRoundPaired' => pairwiseScopeHolds(fn(PairwiseScopeFixture $f) => StageState::start($f->field)->withRoundPaired($f->pairing), fn(StageState $state) => $state->getPlayedEvents()[0]),
        'Stage\StageState::withRoundPlayed' => pairwiseScopeHolds(fn(PairwiseScopeFixture $f) => $f->state, fn(StageState $state) => $state->getPlayedEvents()[0]),
        'Timeline\ScheduledEvent::__construct' => pairwiseScopeHolds(fn(PairwiseScopeFixture $f) => new ScheduledEvent($f->three, new DateTimeImmutable('2026-08-01 19:00 UTC')), fn(ScheduledEvent $event) => $event->getEvent()),
        'Timeline\ScheduledSchedule::__construct' => pairwiseScopeHolds(
            fn(PairwiseScopeFixture $f) => new ScheduledSchedule([new ScheduledEvent($f->three, new DateTimeImmutable('2026-08-01 19:00 UTC'))]),
            fn(ScheduledSchedule $scheduled) => $scheduled->getScheduledEvents()[0]->getEvent()
        ),
        'Validation\ConstraintViolation::__construct' => pairwiseScopeHolds(
            fn(PairwiseScopeFixture $f) => new ConstraintViolation(new NoRepeatPairings(), $f->three, 'repeat', [$f->a], 1),
            fn(ConstraintViolation $violation) => $violation->rejectedEvent
        ),

        // Leg strategies decide the roles of a pairing
        'LegStrategies\MirroredLegStrategy::generateEventForLeg' => pairwiseScopeLegStrategyRefuses(new MirroredLegStrategy()),
        'LegStrategies\RepeatedLegStrategy::generateEventForLeg' => pairwiseScopeLegStrategyRefuses(new RepeatedLegStrategy()),
        'LegStrategies\ShuffledLegStrategy::generateEventForLeg' => pairwiseScopeLegStrategyRefuses(new ShuffledLegStrategy(seed: 1)),

        // Quality: the metrics that read pairs or roles refuse; the rest
        // spread reads the rounds a participant plays in
        'Quality\PairingSpacingMetric::measure' => pairwiseScopeRefuses(fn(PairwiseScopeFixture $f) => new PairingSpacingMetric()->measure($f->schedule)),
        'Quality\RoleBalanceMetric::measure' => pairwiseScopeRefuses(fn(PairwiseScopeFixture $f) => new RoleBalanceMetric()->measure($f->schedule)),
        'Quality\RoleStreakMetric::measure' => pairwiseScopeRefuses(fn(PairwiseScopeFixture $f) => new RoleStreakMetric()->measure($f->schedule)),
        'Quality\RestSpreadMetric::measure' => static function (PairwiseScopeFixture $f, string $entryPoint): void {
            // a plays rounds 1, 2 and 5: gaps 1 and 3, variance 1; b and c
            // play two rounds and add 0, d plays one and adds 0
            $schedule = $f->schedule->addEvent(new Event([$f->a, $f->d], new Round(2)))->addEvent(new Event([$f->a, $f->b], new Round(5)));
            expect(new RestSpreadMetric()->measure($schedule))->toBe(0.25, $entryPoint);
        },
        'Quality\ScheduleScorer::score' => pairwiseScopeRefuses(fn(PairwiseScopeFixture $f) => new ScheduleScorer([['metric' => new RoleBalanceMetric(), 'weight' => 1.0]])->score($f->schedule)),
        'Quality\ScheduleScorer::report' => pairwiseScopeRefuses(fn(PairwiseScopeFixture $f) => new ScheduleScorer([['metric' => new RoleBalanceMetric(), 'weight' => 1.0]])->report($f->schedule)),
        'Quality\ScheduleOptimizer::optimize' => pairwiseScopeRefuses(fn(PairwiseScopeFixture $f) => new ScheduleOptimizer(
            new ScheduleScorer([['metric' => new RoleBalanceMetric(), 'weight' => 1.0]]),
            new Random\Randomizer(new Random\Engine\Xoshiro256StarStar(1))
        )->optimize(fn() => $f->schedule, 1)),

        // Repack has two participants by its constructors: see the gap above
        'Repack\RepackRequest::__construct' => static fn(PairwiseScopeFixture $f, string $entryPoint) => pairwiseScopeRepackIsPairwise($entryPoint),
        'Repack\ScheduleRepacker::repack' => static fn(PairwiseScopeFixture $f, string $entryPoint) => pairwiseScopeRepackIsPairwise($entryPoint),
        'Repack\ShortestGridFinder::find' => static fn(PairwiseScopeFixture $f, string $entryPoint) => pairwiseScopeRepackIsPairwise($entryPoint),

        // Reads the schedule's metadata only
        'RoleAssignment\RoleFallback::of' => static function (PairwiseScopeFixture $f, string $entryPoint): void {
            expect(RoleFallback::of($f->schedule))->toBeNull($entryPoint);
        },

        // Plans report, and a round-robin plan's query of results refuses
        'Stage\RoundRobinPlan::validateIntegrity' => pairwiseScopeReports(fn(PairwiseScopeFixture $f) => new RoundRobinPlan($f->field, 1)),
        'Stage\SwissPlan::validateIntegrity' => pairwiseScopeReports(fn(PairwiseScopeFixture $f) => new SwissPlan($f->field, 3)),
        'Stage\EliminationPlan::validateIntegrity' => pairwiseScopeReports(fn(PairwiseScopeFixture $f) => new EliminationPlan($f->field, 'single-elimination')),
        'Stage\PotDrawPlan::validateIntegrity' => pairwiseScopeReports(fn(PairwiseScopeFixture $f) => new PotDrawPlan($f->field, 2, 1)),
        'Stage\RoundRobinPlan::findUnplayedPairings' => pairwiseScopeRefuses(fn(PairwiseScopeFixture $f) => new RoundRobinPlan($f->field, 1)->findUnplayedPairings([$f->result])),

        // Composition
        'Stage\MatchOutcomeSelector::select' => pairwiseScopeRefuses(fn(PairwiseScopeFixture $f) => MatchOutcomeSelector::winners()->select($f->outcome)),
        'Stage\TieDecision::advancer' => pairwiseScopeRefuses(fn(PairwiseScopeFixture $f) => TieDecision::advancer([$f->result], $f->a, $f->b, 1)),
        'Stage\StageOutcome::combining' => pairwiseScopeRefuses(fn(PairwiseScopeFixture $f) => StageOutcome::combining(['A' => $f->outcome])),
        'Stage\BracketTie::of' => static function (PairwiseScopeFixture $f, string $entryPoint): void {
            // Reads the event's metadata only
            expect(BracketTie::of($f->three))->toBeNull($entryPoint);
        },
        'Stage\PoolDistributor::splitResults' => static function (PairwiseScopeFixture $f, string $entryPoint): void {
            // Sorts each result into the pool of its participants, whatever their number
            expect(PoolDistributor::splitResults(['A' => [$f->a, $f->b, $f->c], 'B' => [$f->d]], [$f->result]))
                ->toBe(['A' => [$f->result], 'B' => []], $entryPoint);
        },

        // Standings: wins, draws and losses are outcomes of an event between
        // two, and so is an opponent
        'Standings\StandingsCalculator::calculate' => pairwiseScopeRefuses(fn(PairwiseScopeFixture $f) => new StandingsCalculator()->calculate($f->field, [$f->result])),
        'Standings\StandingsCalculator::calculateWith' => pairwiseScopeRefuses(fn(PairwiseScopeFixture $f) => new StandingsCalculator()->calculateWith($f->field, [$f->result])),
        'Standings\WinDrawLossRanking::rank' => pairwiseScopeRefuses(fn(PairwiseScopeFixture $f) => new WinDrawLossRanking()->rank($f->b, [$f->result])),
        'Standings\BuchholzTiebreaker::calculate' => pairwiseScopeRefuses(fn(PairwiseScopeFixture $f) => new BuchholzTiebreaker()->calculate($f->b, [$f->result], [])),
        'Standings\SonnebornBergerTiebreaker::calculate' => pairwiseScopeRefuses(fn(PairwiseScopeFixture $f) => new SonnebornBergerTiebreaker()->calculate($f->a, [$f->result], [])),
        'Standings\BetweenTiedParticipants::calculate' => pairwiseScopeRefuses(fn(PairwiseScopeFixture $f) => new BetweenTiedParticipants(new BuchholzTiebreaker())->calculate($f->b, [$f->result], [])),
        'Standings\WinsTiebreaker::calculate' => pairwiseScopeReadsEntriesOnly(fn() => new WinsTiebreaker()),
        'Standings\ScoreDifferenceTiebreaker::calculate' => pairwiseScopeReadsEntriesOnly(fn() => new ScoreDifferenceTiebreaker()),
        'Standings\ScoresForTiebreaker::calculate' => pairwiseScopeReadsEntriesOnly(fn() => new ScoresForTiebreaker()),
        'Standings\RankingValueTiebreaker::calculate' => pairwiseScopeReadsEntriesOnly(fn() => new RankingValueTiebreaker()),

        // Timeline: a kickoff for every event, and rules per participant
        'Timeline\TimelineAssigner::assign' => static function (PairwiseScopeFixture $f, string $entryPoint): void {
            $scheduled = new TimelineAssigner()->assign($f->schedule, pairwiseScopeTimeline());
            expect($scheduled->getScheduledEvents()[0]->getEvent())->toBe($f->three, $entryPoint);
        },
        'Timeline\TimelineAssigner::assignRound' => static function (PairwiseScopeFixture $f, string $entryPoint): void {
            $scheduled = new TimelineAssigner()->assignRound($f->pairing, pairwiseScopeTimeline());
            expect($scheduled[0]->getEvent())->toBe($f->three, $entryPoint);
        },
        'Timeline\MinimumRestRule::validate' => static function (PairwiseScopeFixture $f, string $entryPoint): void {
            // c plays twice an hour apart: the rule names c, of the three
            $scheduled = new ScheduledSchedule([
                new ScheduledEvent($f->three, new DateTimeImmutable('2026-08-01 19:00 UTC')),
                new ScheduledEvent(new Event([$f->c, $f->d], new Round(2)), new DateTimeImmutable('2026-08-01 20:00 UTC')),
            ]);
            expect(new MinimumRestRule(new DateInterval('P1D'))->validate($scheduled))->toHaveCount(1, $entryPoint)
                ->and(new MinimumRestRule(new DateInterval('P1D'))->validate($scheduled)[0])->toStartWith('C has an event at 2026-08-01 19:00 UTC', $entryPoint);
        },
        'Timeline\BlackoutRule::validate' => static function (PairwiseScopeFixture $f, string $entryPoint): void {
            $scheduled = new ScheduledSchedule([new ScheduledEvent($f->three, new DateTimeImmutable('2026-08-01 19:00 UTC'))]);
            $rule = new BlackoutRule([['from' => new DateTimeImmutable('2026-08-01 18:00 UTC'), 'to' => new DateTimeImmutable('2026-08-01 20:00 UTC')]]);
            expect($rule->validate($scheduled))->toHaveCount(1, $entryPoint);
        },
    ];
}

/**
 * @throws InvalidConfigurationException
 */
function pairwiseScopeTimeline(): TimelineDefinition
{
    return new TimelineDefinition(new DateTimeImmutable('2026-08-01 19:00', new DateTimeZone('UTC')), new DateInterval('P7D'));
}

/**
 * Repack is handed events as MovableEvent and PinnedEvent, whose
 * constructors take two participants each and no Event: an event of three
 * cannot be put to it.
 */
function pairwiseScopeRepackIsPairwise(string $entryPoint): void
{
    foreach ([MovableEvent::class, PinnedEvent::class] as $class) {
        $constructor = new ReflectionMethod($class, '__construct');
        $types = array_map(fn(ReflectionParameter $parameter): string => (string) $parameter->getType(), $constructor->getParameters());

        expect(array_count_values($types)[Participant::class] ?? 0)->toBe(2, "{$entryPoint}: {$class}")
            ->and(array_filter($types, fn(string $type): bool => str_contains($type, 'Event') || str_contains($type, 'array')))
            ->toBe([], "{$entryPoint}: {$class}");
    }
}

describe('the pairwise scope through 1.x', function (): void {
    it('has a case for every public entry point that takes events or results, and no other', function (): void {
        $entryPoints = pairwiseScopeEntryPoints();
        $cases = array_keys(pairwiseScopeCases());
        sort($cases);

        // About a hundred when this was written: a broken scan finds few
        expect(count($entryPoints))->toBeGreaterThan(90)
            ->and(array_values(array_diff($entryPoints, $cases)))->toBe([], 'entry points without a case')
            ->and(array_values(array_diff($cases, $entryPoints)))->toBe([], 'cases of no entry point');
    });

    it('handles or refuses an event of three participants at every entry point', function (string $entryPoint): void {
        pairwiseScopeCases()[$entryPoint](PairwiseScopeFixture::build(), $entryPoint);
    })->with(array_keys(pairwiseScopeCases()));

    it('keeps an event of more than two participants a valid event', function (): void {
        $f = PairwiseScopeFixture::build();

        expect($f->three->getParticipants())->toBe([$f->a, $f->b, $f->c])
            ->and(Event::fromArray($f->three->toArray(), ['a' => $f->a, 'b' => $f->b, 'c' => $f->c])->getParticipants())
            ->toBe([$f->a, $f->b, $f->c]);
    });

    // The schedulers take participants. The one way an event of three
    // reaches one is from a leg strategy of the caller's, which the
    // scheduler refuses as the library's strategies refuse to make one,
    // with and without the backtracking search
    it('refuses an event of three that a leg strategy of the caller\'s makes', function (bool $backtracking): void {
        $f = PairwiseScopeFixture::build();
        $strategy = new readonly class ($f->d) implements LegStrategyInterface {
            public function __construct(private Participant $extra) {}

            #[Override]
            public function planLegs(array $participants, int $legs, ConstraintSet $constraints): LegPlanContribution
            {
                return new LegPlanContribution(rolesMirrorAcrossLegs: false, requiresRandomization: false);
            }

            #[Override]
            public function generateEventForLeg(array $participants, int $leg, int $round, SchedulingContext $context): Event
            {
                $others = array_filter([$this->extra], fn(Participant $extra): bool => !in_array($extra, $participants, true));

                return new Event([...$participants, ...($others === [] ? [] : $others)], new Round($round));
            }
        };

        try {
            new RoundRobinScheduler()->schedule([$f->a, $f->b, $f->c], new RoundRobinOptions(legs: 2, strategy: $strategy, backtracking: $backtracking));
        } catch (InvalidConfigurationException $refusal) {
            expect($refusal->getReason())->toBe(InvalidConfigurationReason::NonPairwiseEvent)
                ->and($refusal->getContext()['participants'])->toHaveCount(3);

            return;
        }

        Assert::fail('The scheduler took an event of three participants from a leg strategy.');
    })->with(['greedy' => [false], 'backtracking' => [true]]);

    // The rule of a role assignment is a constraint the caller can hold and
    // ask, of a class that is not public API: it reads two roles, and
    // refuses the event of three as RoleBalanceConstraint does
    it('refuses an event of three in the rule of a role assignment', function (RoleAssignmentInterface $assignment): void {
        $f = PairwiseScopeFixture::build();
        $rule = $assignment->rule();
        assert($rule !== null);

        expectPairwiseRefusal(fn() => $rule->isSatisfied($f->three, $f->context), $rule::class . '::isSatisfied');
        expectPairwiseRefusal(fn() => $rule->isSatisfied(new Event([$f->a, $f->d], new Round(2)), $f->context), $rule::class . '::isSatisfied');
    })->with([
        'balanced' => [new BalancedRoleAssignment()],
        'balanced where possible' => [new BalancedWherePossibleRoleAssignment()],
    ]);
});
