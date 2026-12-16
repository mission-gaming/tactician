<?php

declare(strict_types=1);

use MissionGaming\Tactician\Constraints\ConsecutiveRoleConstraint;
use MissionGaming\Tactician\Constraints\ConstraintSet;
use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\DTO\Schedule;
use MissionGaming\Tactician\Exceptions\IncompleteScheduleException;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\LegStrategies\RepeatedLegStrategy;
use MissionGaming\Tactician\LegStrategies\ShuffledLegStrategy;
use MissionGaming\Tactician\RoleAssignment\BalancedRoleAssignment;
use MissionGaming\Tactician\RoleAssignment\RoleFallback;
use MissionGaming\Tactician\RoleAssignment\RoundParityRoleAssignment;
use MissionGaming\Tactician\Scheduling\RoundRobinOptions;
use MissionGaming\Tactician\Scheduling\RoundRobinScheduler;
use MissionGaming\Tactician\Scheduling\SchedulingContext;
use MissionGaming\Tactician\Validation\ConstraintViolation;

/**
 * What one call of a scheduler comes to, as a value two calls can be
 * compared by: the schedule, or the failure with its message, its
 * violations and whether it carries an analysis; and in both cases the
 * violations the scheduler reports after the call.
 *
 * @param array<Participant> $participants
 * @return array<string, mixed>
 * @throws InvalidConfigurationException
 * @throws JsonException
 */
function reuseOutcome(RoundRobinScheduler $scheduler, array $participants, RoundRobinOptions $options): array
{
    $violations = static fn(array $list): array => array_map(
        static fn(ConstraintViolation $violation): string => $violation->getConstraintName() . ': ' . $violation->getDescription(),
        $list
    );

    try {
        $outcome = ['schedule' => json_encode($scheduler->schedule($participants, $options)->toArray(), JSON_THROW_ON_ERROR)];
    } catch (IncompleteScheduleException $failure) {
        $outcome = [
            'failure' => $failure->getMessage(),
            'violations' => $violations($failure->getViolationCollector()->getViolations()),
            'analysed' => $failure->getAnalysis() !== null,
        ];
    }

    $outcome['scheduler violations'] = $violations($scheduler->getViolationCollector()->getViolations());

    return $outcome;
}

/**
 * @return list<Participant>
 */
function reuseField(string ...$ids): array
{
    return array_map(static fn(string $id): Participant => new Participant($id, strtoupper($id)), array_values($ids));
}

describe('RoundRobinScheduler called again', function (): void {
    // The state of a generation is the call's own (RoundRobinGenerationRun,
    // with one RoundRobinSearchLedger for every attempt), so a scheduler
    // asked again answers as a new one does: after a schedule, after a
    // failure, and after a fall-back of the default that held a search to
    // the allowance of a schedule in hand.
    it('gives on one instance what a fresh instance gives, call after call, failures included', function (): void {
        // p1 never meets p2: any field with both fails, any field without
        // one of them does not. The two closures are constraints the role
        // search does not reason about exactly, so the default takes its
        // three steps, and the limit on streaks gives the balanced search
        // work, which in a league of twelve over two legs it does not get
        // through within the allowance of a schedule in hand.
        $limit = ConsecutiveRoleConstraint::byPosition(2);
        $constraints = ConstraintSet::create()
            ->custom(static function (Event $event): bool {
                $ids = array_map(static fn(Participant $participant): string => $participant->getId(), $event->getParticipants());
                sort($ids);

                return $ids !== ['p1', 'p2'];
            }, 'p1 never meets p2')
            ->custom(
                static fn(Event $event, SchedulingContext $context): bool => $limit->isSatisfied($event, $context),
                'Two in a row, as a closure'
            )
            ->build();
        $league = reuseField('p1', 'p3', 'p4', 'p5', 'p6', 'p7', 'p8', 'p9', 'p10', 'p11', 'p12', 'p13');

        $calls = [
            'a schedule under the default' => [reuseField('p1', 'p3', 'p4', 'p5', 'p6', 'p7'), new RoundRobinOptions()],
            'a failure under the default' => [reuseField('p1', 'p2', 'p3', 'p4'), new RoundRobinOptions()],
            'a schedule of repeated legs under the default' => [reuseField('p1', 'p3', 'p4', 'p5', 'p6', 'p7', 'p8', 'p9'), new RoundRobinOptions(legs: 2, strategy: new RepeatedLegStrategy())],
            'a failure of a backtracking search under a named role assignment' => [reuseField('p1', 'p2', 'p3', 'p4'), new RoundRobinOptions(backtracking: true, roleAssignment: new BalancedRoleAssignment())],
            'a schedule of shuffled legs' => [reuseField('p2', 'p3', 'p4', 'p5', 'p6'), new RoundRobinOptions(legs: 2, strategy: new ShuffledLegStrategy(seed: 7))],
            'a fall-back of the default held to the allowance of a schedule in hand' => [$league, new RoundRobinOptions(legs: 2)],
            'a failure of a backtracking search under round parity' => [reuseField('p1', 'p2', 'p3', 'p4'), new RoundRobinOptions(backtracking: true, roleAssignment: new RoundParityRoleAssignment())],
            'the first schedule again' => [reuseField('p1', 'p3', 'p4', 'p5', 'p6', 'p7'), new RoundRobinOptions()],
        ];

        $reused = new RoundRobinScheduler($constraints);
        $kinds = [];
        foreach ($calls as $name => [$participants, $options]) {
            $again = reuseOutcome($reused, $participants, $options);
            $fresh = reuseOutcome(new RoundRobinScheduler($constraints), $participants, $options);

            expect($again)->toBe($fresh, $name);
            $kinds[] = isset($again['schedule'])
                ? (RoleFallback::of(Schedule::fromArray(json_decode($again['schedule'], true, flags: JSON_THROW_ON_ERROR)))->value ?? 'schedule')
                : 'failure';
        }

        // The sequence holds what it says it holds
        expect($kinds)->toBe(['schedule', 'failure', 'schedule', 'failure', 'schedule', 'balanced_roles_rejected', 'failure', 'schedule']);
    });

    it('says unsatisfiable for a backtracking search that went through everything, on a reused instance too', function (): void {
        $constraints = ConstraintSet::create()
            ->custom(static function (Event $event): bool {
                $ids = array_map(static fn(Participant $participant): string => $participant->getId(), $event->getParticipants());
                sort($ids);

                return $ids !== ['p1', 'p2'];
            }, 'p1 never meets p2')
            ->build();
        $options = new RoundRobinOptions(backtracking: true, roleAssignment: new RoundParityRoleAssignment());
        $scheduler = new RoundRobinScheduler($constraints);

        foreach ([1, 2] as $call) {
            $outcome = reuseOutcome($scheduler, reuseField('p1', 'p2', 'p3', 'p4'), $options);

            expect($outcome['failure'] ?? '')->toContain('so the configuration is unsatisfiable');
        }
    });
});
