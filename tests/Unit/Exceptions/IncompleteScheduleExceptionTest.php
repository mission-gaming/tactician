<?php

declare(strict_types=1);

use MissionGaming\Tactician\Constraints\ConsecutiveRoleConstraint;
use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\Exceptions\IncompleteScheduleException;
use MissionGaming\Tactician\Stage\RoundRobinPlan;
use MissionGaming\Tactician\Tests\Support\DecimalCommaLocale;
use MissionGaming\Tactician\Validation\ConstraintViolation;
use MissionGaming\Tactician\Validation\ConstraintViolationCollector;

describe('IncompleteScheduleException', function (): void {
    beforeEach(function (): void {
        $this->participant1 = new Participant('p1', 'Alice');
        $this->participant2 = new Participant('p2', 'Bob');
        $this->participant3 = new Participant('p3', 'Carol');
        $this->participant4 = new Participant('p4', 'Dave');

        $this->participants = [$this->participant1, $this->participant2, $this->participant3, $this->participant4];
        $this->plan = new RoundRobinPlan($this->participants, 2);
        $this->constraint = ConsecutiveRoleConstraint::byPosition(2);
    });

    // Tests that exception properly stores all diagnostic information
    it('stores comprehensive diagnostic information', function (): void {
        // Given: Violation collector with some violations
        $violationCollector = new ConstraintViolationCollector();
        $violation = new ConstraintViolation(
            constraint: $this->constraint,
            rejectedEvent: new Event([$this->participant1, $this->participant3]),
            reason: 'Would exceed consecutive home limit',
            affectedParticipants: [$this->participant1],
            roundNumber: 3
        );
        $violationCollector->recordViolation($violation);

        // When: Creating exception with diagnostic data
        $exception = new IncompleteScheduleException(
            expectedEventCount: 12,
            actualEventCount: 2,
            violationCollector: $violationCollector,
            plan: $this->plan,
            participants: $this->participants
        );

        // Then: Should store all information correctly
        expect($exception->getExpectedEventCount())->toBe(12);
        expect($exception->getActualEventCount())->toBe(2);
        expect($exception->getViolationCollector())->toBe($violationCollector);
    });

    // Tests that exception generates comprehensive diagnostic reports
    it('generates comprehensive diagnostic reports', function (): void {
        // Given: Exception with violation data
        $violationCollector = new ConstraintViolationCollector();
        $violation = new ConstraintViolation(
            constraint: $this->constraint,
            rejectedEvent: new Event([$this->participant1, $this->participant3]),
            reason: 'Would exceed consecutive home limit',
            affectedParticipants: [$this->participant1],
            roundNumber: 3
        );
        $violationCollector->recordViolation($violation);

        $exception = new IncompleteScheduleException(
            expectedEventCount: 12,
            actualEventCount: 2,
            violationCollector: $violationCollector,
            plan: $this->plan,
            participants: $this->participants
        );

        // When: Getting diagnostic report
        $report = $exception->getDiagnosticReport();

        // Then: Should contain comprehensive information
        expect($report)->toContain('INCOMPLETE SCHEDULE DIAGNOSTIC REPORT');
        expect($report)->toContain('Expected Events: 12');
        expect($report)->toContain('Generated Events: 2');
        expect($report)->toContain('Missing Events: 10');
        expect($report)->toContain('Participants: 4');
        expect($report)->toContain('Legs: 2');
        expect($report)->toContain('First/second consecutive limit (2): 1 violations');
    });

    // The report is text an application logs and may match; it must read the
    // same on every machine. Some PHP builds take the locale from the
    // environment at startup, so a comma locale needs no setlocale() call.
    it('states the share of missing events to one decimal place', function (int $expected, int $actual, string $line): void {
        $exception = new IncompleteScheduleException(
            expectedEventCount: $expected,
            actualEventCount: $actual,
            violationCollector: new ConstraintViolationCollector(),
            plan: $this->plan,
            participants: $this->participants
        );

        expect(explode("\n", $exception->getDiagnosticReport()))->toContain($line);
        expect(explode("\n", DecimalCommaLocale::during($exception->getDiagnosticReport(...))))->toContain($line);
    })->with([
        'all missing' => [12, 0, 'Missing Events: 12 (100.0%)'],
        'a share that is not whole' => [12, 2, 'Missing Events: 10 (83.3%)'],
        'a share that rounds up' => [12, 4, 'Missing Events: 8 (66.7%)'],
        'none missing' => [12, 12, 'Missing Events: 0 (0.0%)'],
        'nothing expected' => [0, 0, 'Missing Events: 0 (0.0%)'],
    ]);

    // Tests that exception properly calculates event count differences
    it('calculates missing event counts correctly', function (): void {
        // Given: Exception with known event counts
        $exception = new IncompleteScheduleException(
            expectedEventCount: 12,
            actualEventCount: 2,
            violationCollector: new ConstraintViolationCollector(),
            plan: $this->plan,
            participants: $this->participants
        );

        // When: Getting missing event count
        $missingEvents = $exception->getMissingEventCount();

        // Then: Should calculate difference correctly
        expect($missingEvents)->toBe(10); // 12 expected - 2 actual = 10 missing
    });

    // Tests that exception handles empty violation collectors gracefully
    it('handles empty violation collectors', function (): void {
        // Given: Exception without violations
        $exception = new IncompleteScheduleException(
            expectedEventCount: 12,
            actualEventCount: 2,
            violationCollector: new ConstraintViolationCollector(),
            plan: $this->plan,
            participants: $this->participants
        );

        // When: Getting diagnostic report
        $report = $exception->getDiagnosticReport();

        // Then: Should handle gracefully (no violations section when empty)
        expect($report)->toContain('INCOMPLETE SCHEDULE DIAGNOSTIC REPORT');
        expect($report)->not->toContain('CONSTRAINT VIOLATIONS');
        expect($report)->toContain('SUGGESTIONS');
    });

    // Tests that exception message is informative by default
    it('provides informative default messages', function (): void {
        // Given: Exception with default message
        $exception = new IncompleteScheduleException(
            expectedEventCount: 12,
            actualEventCount: 2,
            violationCollector: new ConstraintViolationCollector(),
            plan: $this->plan,
            participants: $this->participants
        );

        // When: Getting exception message
        $message = $exception->getMessage();

        // Then: Should be informative
        expect($message)->toContain('Incomplete schedule generated');
        expect($message)->toContain('2 events created out of 12 expected');
        expect($message)->toContain('10 missing');
    });

    // An unknowable expected count (open-ended stage failing integrity
    // validation) must never be reported as a known, exactly-met expectation
    it('handles an unknowable expected count honestly', function (): void {
        $exception = new IncompleteScheduleException(
            expectedEventCount: null,
            actualEventCount: 3,
            violationCollector: new ConstraintViolationCollector(),
            plan: $this->plan,
            participants: $this->participants
        );

        expect($exception->getExpectedEventCount())->toBeNull();
        expect($exception->getMissingEventCount())->toBe(0);
        expect($exception->getMessage())->toContain('expected count unknowable up front');

        $report = $exception->getDiagnosticReport();
        expect($report)->toContain('Expected Events: unknown (not knowable up front for this stage)');
        expect($report)->toContain('Generated Events: 3');
        expect($report)->not->toContain('Missing Events:');
    });

    // Tests that exception allows custom messages
    it('allows custom exception messages', function (): void {
        // Given: Exception with custom message
        $customMessage = 'Custom error message for incomplete schedule';
        $exception = new IncompleteScheduleException(
            expectedEventCount: 12,
            actualEventCount: 2,
            violationCollector: new ConstraintViolationCollector(),
            plan: $this->plan,
            participants: $this->participants,
            message: $customMessage
        );

        // When: Getting exception message
        $message = $exception->getMessage();

        // Then: Should use custom message
        expect($message)->toBe($customMessage);
    });

    // Tests that exception handles edge case of complete schedule incorrectly flagged
    it('handles complete schedule edge cases', function (): void {
        // Given: Exception where actual equals expected (edge case)
        $exception = new IncompleteScheduleException(
            expectedEventCount: 2,
            actualEventCount: 2, // Same as expected
            violationCollector: new ConstraintViolationCollector(),
            plan: new RoundRobinPlan($this->participants, 1),
            participants: $this->participants
        );

        // When: Getting missing event count
        $missingEvents = $exception->getMissingEventCount();

        // Then: Should handle gracefully
        expect($missingEvents)->toBe(0);
    });

    // Tests that exception aggregates violation information correctly in diagnostic report
    it('aggregates violation information correctly', function (): void {
        // Given: Multiple violations of different types
        $violationCollector = new ConstraintViolationCollector();

        $byPositionConstraint = ConsecutiveRoleConstraint::byPosition(2);
        $positionConstraint = ConsecutiveRoleConstraint::position(3);

        $violation1 = new ConstraintViolation(
            constraint: $byPositionConstraint,
            rejectedEvent: new Event([$this->participant1, $this->participant2]),
            reason: 'First/second violation 1',
            affectedParticipants: [$this->participant1],
            roundNumber: 2
        );

        $violation2 = new ConstraintViolation(
            constraint: $byPositionConstraint,
            rejectedEvent: new Event([$this->participant2, $this->participant3]),
            reason: 'First/second violation 2',
            affectedParticipants: [$this->participant2],
            roundNumber: 3
        );

        $violation3 = new ConstraintViolation(
            constraint: $positionConstraint,
            rejectedEvent: new Event([$this->participant3, $this->participant4]),
            reason: 'Position violation',
            affectedParticipants: [$this->participant3],
            roundNumber: 4
        );

        $violationCollector->recordViolation($violation1);
        $violationCollector->recordViolation($violation2);
        $violationCollector->recordViolation($violation3);

        $exception = new IncompleteScheduleException(
            expectedEventCount: 12,
            actualEventCount: 2,
            violationCollector: $violationCollector,
            plan: $this->plan,
            participants: $this->participants
        );

        // When: Getting diagnostic report
        $report = $exception->getDiagnosticReport();

        // Then: Should aggregate violations correctly
        expect($report)->toContain('CONSTRAINT VIOLATIONS');
        expect($report)->toContain('First/second consecutive limit (2): 2 violations');
        expect($report)->toContain('Position consecutive limit (3): 1 violations');
        expect($report)->toContain('Most affected participants');
        // Rounds are now grouped by constraint type
        expect($report)->toContain('Affected rounds: 2 (1), 3 (1)'); // First/second violations
        expect($report)->toContain('Affected rounds: 4 (1)'); // Position violations
    });

    // Tests that diagnostic report includes the plan's algorithm identifier
    it('includes algorithm information in diagnostic report', function (): void {
        // Given: Exception with round robin calculator
        $exception = new IncompleteScheduleException(
            expectedEventCount: 12,
            actualEventCount: 2,
            violationCollector: new ConstraintViolationCollector(),
            plan: $this->plan,
            participants: $this->participants
        );

        // When: Getting diagnostic report
        $report = $exception->getDiagnosticReport();

        // Then: Should include algorithm name
        expect($report)->toContain('Algorithm: round-robin');
    });

    // Each known constraint family gets targeted suggestions; unknown
    // constraints get the generic review line
    it('suggests per constraint family in the diagnostic report', function (): void {
        $event = new Event([$this->participant1, $this->participant2]);
        $violationCollector = new ConstraintViolationCollector();
        foreach ([
            new MissionGaming\Tactician\Constraints\MinimumRestPeriodsConstraint(3),
            new MissionGaming\Tactician\Constraints\NoRepeatPairings(),
            new MissionGaming\Tactician\Constraints\SeedProtectionConstraint(2, 0.5),
            new MissionGaming\Tactician\Constraints\CallableConstraint(fn() => false, 'Mystery Rule'),
        ] as $constraint) {
            $violationCollector->recordViolation(new ConstraintViolation(
                $constraint,
                $event,
                'violated',
                [$this->participant1]
            ));
        }

        $report = new IncompleteScheduleException(
            expectedEventCount: 12,
            actualEventCount: 2,
            violationCollector: $violationCollector,
            plan: $this->plan,
            participants: $this->participants
        )->getDiagnosticReport();

        expect($report)->toContain('Reduce the minimum rest period requirement');
        expect($report)->toContain('may be mathematically impossible');
        expect($report)->toContain('Adjust seed protection settings');
        expect($report)->toContain('Review CallableConstraint settings');
    });

    // Tests that diagnostic report provides suggestions section
    it('provides suggestions in diagnostic report', function (): void {
        // Given: Exception with constraint violations
        $violationCollector = new ConstraintViolationCollector();
        $violation = new ConstraintViolation(
            constraint: $this->constraint,
            rejectedEvent: new Event([$this->participant1, $this->participant3]),
            reason: 'Would exceed consecutive home limit',
            affectedParticipants: [$this->participant1]
        );
        $violationCollector->recordViolation($violation);

        $exception = new IncompleteScheduleException(
            expectedEventCount: 12,
            actualEventCount: 2,
            violationCollector: $violationCollector,
            plan: $this->plan,
            participants: $this->participants
        );

        // When: Getting diagnostic report
        $report = $exception->getDiagnosticReport();

        // Then: Should provide actionable suggestions
        expect($report)->toContain('SUGGESTIONS');
        // The limit is the most events in a row a participant may have in one
        // role, so the way to relax the constraint is to raise it
        expect($report)->toContain('Try raising the consecutive role constraint limit');
        expect($report)->not->toContain('reducing the consecutive role constraint limit');
        expect($report)->toContain('Consider increasing the number of participants');
        expect($report)->toContain('Add more legs to provide more scheduling flexibility');
    });

    it('suggests rounds rather than legs for formats without legs', function (): void {
        $violationCollector = new ConstraintViolationCollector();
        $violationCollector->recordViolation(new ConstraintViolation(
            MissionGaming\Tactician\Constraints\ConsecutiveRoleConstraint::byPosition(1),
            new Event([$this->participant1, $this->participant2]),
            'violated',
            [$this->participant1]
        ));

        $report = new IncompleteScheduleException(
            expectedEventCount: 6,
            actualEventCount: 2,
            violationCollector: $violationCollector,
            plan: new MissionGaming\Tactician\Stage\SwissPlan($this->participants, 3),
            participants: $this->participants
        )->getDiagnosticReport();

        expect($report)->toContain('Add more rounds to provide more scheduling flexibility');
        expect($report)->not->toContain('Add more legs');
    });

    // The scheduler attaches the deep analysis at its throw sites, so
    // the report names which constraint blocks which pairing where
    it('renders the attached constraint attribution', function (): void {
        $teams = [];
        for ($i = 1; $i <= 4; ++$i) {
            $teams[] = new Participant("t{$i}", "Team {$i}", $i);
        }

        $noDerby = MissionGaming\Tactician\Constraints\ConstraintSet::create()
            ->custom(static function (Event $event): bool {
                $ids = array_map(fn(Participant $p) => $p->getId(), $event->getParticipants());
                sort($ids);

                return implode('|', $ids) !== 't1|t2';
            }, 'Derby Ban')->build();

        try {
            new MissionGaming\Tactician\Scheduling\RoundRobinScheduler($noDerby)->schedule($teams);
            expect(false)->toBeTrue('Expected IncompleteScheduleException was not thrown');
        } catch (IncompleteScheduleException $e) {
            expect($e->getAnalysis())->not->toBeNull();

            $report = $e->getDiagnosticReport();
            expect($report)->toContain('=== BLOCKED PAIRINGS ===');
            expect($report)->toContain('Team 1 vs Team 2 cannot join the generated schedule in any round (blocked by: Derby Ban)');
            expect($report)->toContain('=== CONSTRAINT ATTRIBUTION ===');
            expect($report)->toContain('Derby Ban rejects Team 1 vs Team 2 in 3 of 3 rounds');
        }
    });

    it('renders no attribution sections without an analysis', function (): void {
        $exception = new IncompleteScheduleException(
            6,
            5,
            new ConstraintViolationCollector(),
            $this->plan,
            $this->participants
        );

        expect($exception->getAnalysis())->toBeNull();
        expect($exception->getDiagnosticReport())->not->toContain('BLOCKED PAIRINGS');
        expect($exception->getDiagnosticReport())->not->toContain('CONSTRAINT ATTRIBUTION');
    });

    // A violation with round 0 has no round: the round-robin scheduler
    // records 0 for an event without one, and the collector leaves it out
    // of getAffectedRounds(). The report listed it as "0 (1)".
    it('does not list round 0 as an affected round', function (): void {
        $collector = new ConstraintViolationCollector();
        foreach ([0, 2, null, 0] as $round) {
            $collector->recordViolation(new ConstraintViolation(
                constraint: $this->constraint,
                rejectedEvent: new Event([$this->participant1, $this->participant3]),
                reason: 'Would exceed consecutive home limit',
                affectedParticipants: [$this->participant1],
                roundNumber: $round
            ));
        }

        $report = new IncompleteScheduleException(12, 2, $collector, $this->plan, $this->participants)->getDiagnosticReport();

        expect($report)->toContain("  Affected rounds: 2 (1)\n")
            ->and($report)->not->toContain('Affected rounds: 0')
            ->and($collector->getAffectedRounds())->toBe([1 => 2]);
    });

    it('writes no line of affected rounds when no violation has a round', function (): void {
        $collector = new ConstraintViolationCollector();
        $collector->recordViolation(new ConstraintViolation(
            constraint: $this->constraint,
            rejectedEvent: new Event([$this->participant1, $this->participant3]),
            reason: 'Would exceed consecutive home limit',
            affectedParticipants: [$this->participant1],
            roundNumber: 0
        ));

        $report = new IncompleteScheduleException(12, 2, $collector, $this->plan, $this->participants)->getDiagnosticReport();

        expect($report)->not->toContain('Affected rounds')
            ->and($report)->toContain('Most affected participants: p1 (1)');
    });
});
