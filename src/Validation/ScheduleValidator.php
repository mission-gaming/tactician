<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Validation;

use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\DTO\Schedule;
use MissionGaming\Tactician\Exceptions\IncompleteScheduleException;
use MissionGaming\Tactician\Stage\PlanViolation;
use MissionGaming\Tactician\Stage\StagePlan;

/**
 * Generic validation service for scheduling completeness.
 *
 * Validates a generated schedule against its stage plan: the expected
 * event count and the plan's format-specific integrity checks. All shape
 * facts come from the plan; this service performs no algorithm-specific
 * arithmetic of its own.
 *
 * @internal Not public API: the schedulers run it before they return a
 *           schedule. To check a schedule yourself, call the plan's
 *           `validateIntegrity()`.
 */
final class ScheduleValidator
{
    /**
     * Validate that a generated schedule matches its plan.
     *
     * A plan whose expected event count is unknowable up front (null) only
     * runs integrity validation.
     *
     * @param array<Participant> $participants
     * @throws IncompleteScheduleException
     */
    public function validateScheduleCompleteness(
        Schedule $generated,
        StagePlan $plan,
        ConstraintViolationCollector $violations,
        array $participants
    ): void {
        $expectedEventCount = $plan->getExpectedEventCount();
        $actualEventCount = count($generated);

        if ($expectedEventCount !== null && $actualEventCount !== $expectedEventCount) {
            throw new IncompleteScheduleException(
                $expectedEventCount,
                $actualEventCount,
                $violations,
                $plan,
                $participants
            );
        }

        $integrityViolations = $plan->validateIntegrity($generated);
        if ($integrityViolations !== []) {
            throw new IncompleteScheduleException(
                $expectedEventCount,
                $actualEventCount,
                $violations,
                $plan,
                $participants,
                sprintf(
                    'Generated schedule failed %s integrity validation: %s',
                    $plan->getAlgorithm(),
                    implode(' ', array_map(
                        static fn(PlanViolation|string $violation): string => (string) $violation,
                        array_slice($integrityViolations, 0, 3)
                    ))
                )
            );
        }
    }

    /**
     * Generate a detailed diagnostic report.
     *
     * @deprecated since 0.2.2, removed in 1.0.0. Nothing in the library calls
     *             it. There is no replacement: a generation that fails
     *             throws an `IncompleteScheduleException`, and its
     *             `getDiagnosticReport()` is the report.
     */
    #[\Deprecated(message: 'there is no replacement; read IncompleteScheduleException::getDiagnosticReport() for the report of a failed generation', since: '0.2.2')]
    public function generateDiagnosticReport(
        ConstraintViolationCollector $violations,
        int $expectedEvents,
        int $actualEvents,
        string $algorithmName
    ): string {
        $missing = $expectedEvents - $actualEvents;
        $report = "Cannot generate complete {$algorithmName} schedule.\n";
        $report .= "Expected: {$expectedEvents} events\n";
        $report .= "Generated: {$actualEvents} events ({$missing} missing)\n\n";

        if ($violations->hasViolations()) {
            $report .= "Constraint violations:\n";

            $violationsByConstraint = $violations->getViolationsByConstraint();
            foreach ($violationsByConstraint as $constraintName => $constraintViolations) {
                $count = count($constraintViolations);
                $rounds = [];
                foreach ($constraintViolations as $violation) {
                    if ($violation->roundNumber !== null) {
                        $rounds[] = $violation->roundNumber;
                    }
                }
                $rounds = array_unique($rounds);
                sort($rounds);
                $roundsText = $rounds === [] ? '' : ' in rounds [' . implode(',', $rounds) . ']';

                $report .= "  - {$constraintName}: {$count} violations{$roundsText}\n";
            }

            $report .= "\nParticipant impact:\n";
            $violationsByParticipant = $violations->getViolationsByParticipant();
            foreach ($violationsByParticipant as $participantId => $participantViolations) {
                $count = count($participantViolations);
                $report .= "  - {$participantId}: {$count} violations\n";
            }
        }

        return $report;
    }

    /**
     * Generate constraint adjustment suggestions.
     *
     * @deprecated since 0.2.2, removed in 1.0.0. Nothing in the library calls
     *             it. There is no replacement: the suggestions for a
     *             generation that failed are in the `DiagnosticReport` that
     *             `IncompleteScheduleException::getAnalysis()` returns.
     *
     * @throws \DivisionByZeroError
     */
    #[\Deprecated(message: 'there is no replacement; read the suggestions of a failed generation from IncompleteScheduleException::getAnalysis()', since: '0.2.2')]
    public function generateConstraintSuggestions(
        ConstraintViolationCollector $violations,
        int $participantCount
    ): string {
        if (!$violations->hasViolations()) {
            return '';
        }

        $suggestions = "\nSuggestions:\n";
        $violationCounts = $violations->getViolationCountsByConstraint();

        foreach ($violationCounts as $constraintName => $violationCount) {
            // Generate constraint-specific suggestions
            if (str_contains($constraintName, 'consecutive')) {
                $suggestions .= "  - Consider increasing the consecutive limit for '{$constraintName}'\n";
            } elseif (str_contains($constraintName, 'rest')) {
                $suggestions .= "  - Consider reducing rest period requirements for '{$constraintName}'\n";
            } elseif (str_contains($constraintName, 'seed')) {
                $suggestions .= "  - Consider reducing seed protection rounds for '{$constraintName}'\n";
            } else {
                $suggestions .= "  - Review configuration for '{$constraintName}' ({$violationCount} violations)\n";
            }
        }

        // General suggestions based on violation patterns
        $totalViolations = $violations->getViolationCount();
        $violationRatio = $totalViolations / ($participantCount * ($participantCount - 1) / 2);

        if ($violationRatio > 0.5) {
            $suggestions .= "  - High violation ratio ({$totalViolations} violations) suggests constraints may be too restrictive\n";
            $suggestions .= "  - Consider relaxing constraint parameters or reducing participant count\n";
        }

        return $suggestions;
    }
}
