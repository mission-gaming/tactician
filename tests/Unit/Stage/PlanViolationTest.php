<?php

declare(strict_types=1);

use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\DTO\Round;
use MissionGaming\Tactician\DTO\Schedule;
use MissionGaming\Tactician\Stage\EliminationPlan;
use MissionGaming\Tactician\Stage\PlanViolation;
use MissionGaming\Tactician\Stage\PlanViolationKind;
use MissionGaming\Tactician\Stage\PotDrawPlan;
use MissionGaming\Tactician\Stage\RoundRobinPlan;
use MissionGaming\Tactician\Stage\SwissPlan;
use MissionGaming\Tactician\Tests\Support\UncheckedEvent;

// What a plan's integrity check says of a schedule, as code reads it: the
// kind of each finding and the values under the keys its kind names
// (PlanViolationKind). The wording of the messages is pinned in each plan's
// own test; this one pins the kinds and the contexts, which are what a
// caller branches on.

/**
 * Participants "a", "b", ... in seeding order.
 *
 * @return list<Participant>
 */
function violationField(int $count): array
{
    $field = [];
    for ($i = 0; $i < $count; ++$i) {
        $id = chr(ord('a') + $i);
        $field[] = new Participant($id, strtoupper($id));
    }

    return $field;
}

/**
 * Each violation as its kind's backing string and its context, in order.
 *
 * @param array<PlanViolation|string> $violations
 * @return list<array{0: string, 1: array<string, mixed>}>
 */
function violationFacts(array $violations): array
{
    return array_values(array_map(static function (PlanViolation|string $violation): array {
        assert($violation instanceof PlanViolation);

        return [$violation->getKind()->value, $violation->getContext()];
    }, $violations));
}

describe('PlanViolation', function (): void {
    it('holds its kind, message and context, and reads as its message', function (): void {
        $violation = new PlanViolation(PlanViolationKind::IncompleteRound, 'Round 2 has 0 of the 4 participants.', ['round' => 2, 'actual' => 0, 'expected' => 4]);

        expect($violation->getKind())->toBe(PlanViolationKind::IncompleteRound)
            ->and($violation->getMessage())->toBe('Round 2 has 0 of the 4 participants.')
            ->and($violation->getContext())->toBe(['round' => 2, 'actual' => 0, 'expected' => 4])
            ->and((string) $violation)->toBe('Round 2 has 0 of the 4 participants.')
            ->and("{$violation}")->toBe('Round 2 has 0 of the 4 participants.')
            ->and(implode(' ', [$violation, $violation]))->toBe('Round 2 has 0 of the 4 participants. Round 2 has 0 of the 4 participants.')
            ->and(new PlanViolation(PlanViolationKind::RoleCountImbalance, 'x')->getContext())->toBe([]);
    });

    it('has a stable backing string for every kind', function (): void {
        expect(array_map(static fn(PlanViolationKind $kind): string => $kind->value, PlanViolationKind::cases()))->toBe([
            'non_pairwise_event',
            'invalid_round_number',
            'participant_listed_twice',
            'participant_not_in_stage',
            'participant_twice_in_round',
            'repeated_pairing',
            'pairing_count_mismatch',
            'incomplete_round',
            'opponents_from_pot_mismatch',
            'unequal_roles_against_pot',
            'role_count_imbalance',
        ]);
    });
});

describe('The kinds and contexts of the integrity violations', function (): void {
    it('of a round-robin plan: the events in schedule order, then the pairings in field order', function (): void {
        [$a, $b, $c] = violationField(3);
        $outsider = new Participant('x', 'X');
        $schedule = new Schedule([
            new Event([$a, $b, $c], new Round(1)),
            UncheckedEvent::of([$a, $a], new Round(1)),
            new Event([$a, $outsider], new Round(1)),
            new Event([$a, $b], new Round(1)),
            new Event([$b, $a], new Round(2)),
        ]);

        expect(violationFacts(new RoundRobinPlan([$a, $b, $c], 1)->validateIntegrity($schedule)))->toBe([
            ['non_pairwise_event', ['event' => 1, 'participants' => ['a', 'b', 'c']]],
            ['participant_listed_twice', ['event' => 2, 'participant' => 'a']],
            ['participant_not_in_stage', ['event' => 3]],
            // a and b met twice in one leg; a and c, and b and c, never
            ['pairing_count_mismatch', ['participants' => ['a', 'b'], 'actual' => 2, 'expected' => 1]],
            ['pairing_count_mismatch', ['participants' => ['a', 'c'], 'actual' => 0, 'expected' => 1]],
            ['pairing_count_mismatch', ['participants' => ['b', 'c'], 'actual' => 0, 'expected' => 1]],
        ]);
    });

    it('of a Swiss plan: the events in schedule order, then the rounds', function (): void {
        [$a, $b, $c, $d] = violationField(4);
        $outsider = new Participant('x', 'X');
        $schedule = new Schedule([
            new Event([$a, $b, $c], new Round(1)),
            new Event([$a, $b], new Round(3)),
            new Event([$a, $b]),
            UncheckedEvent::of([$c, $c], new Round(1)),
            new Event([$a, $outsider], new Round(1)),
            new Event([$b, $a], new Round(1)),
            new Event([$a, $b], new Round(2)),
            new Event([$a, $c], new Round(1)),
            new Event([$d, $c], new Round(2)),
        ]);

        expect(violationFacts(new SwissPlan([$a, $b, $c, $d], 2)->validateIntegrity($schedule)))->toBe([
            ['non_pairwise_event', ['event' => 1, 'participants' => ['a', 'b', 'c']]],
            ['invalid_round_number', ['event' => 2, 'round' => 3]],
            ['invalid_round_number', ['event' => 3, 'round' => null]],
            ['participant_listed_twice', ['event' => 4, 'participant' => 'c']],
            ['participant_not_in_stage', ['event' => 5]],
            // Event 7: b and a meet again, in key order
            ['repeated_pairing', ['participants' => ['a', 'b'], 'count' => 2]],
            // Event 8: a is in round 1 twice
            ['participant_twice_in_round', ['participant' => 'a', 'round' => 1]],
            // Round 1 holds b, a and c; round 2 all four
            ['incomplete_round', ['round' => 1, 'actual' => 3, 'expected' => 4]],
        ]);
    });

    it('of an elimination plan', function (): void {
        [$a, $b, $c, $d] = violationField(4);
        $schedule = new Schedule([
            new Event([$a, $b, $c], new Round(1)),
            new Event([$d, new Participant('x', 'X')], new Round(1)),
            new Event([$a, $b], new Round(1)),
        ]);

        expect(violationFacts(new EliminationPlan([$a, $b, $c, $d], 'single-elimination')->validateIntegrity($schedule)))->toBe([
            ['non_pairwise_event', ['event' => 1, 'participants' => ['a', 'b', 'c']]],
            ['participant_not_in_stage', ['event' => 2]],
        ]);
    });

    it('of a pot draw plan: the events in schedule order, then the rounds, then each entrant', function (): void {
        // Two pots of two (a, b | c, d), one opponent from each pot
        [$a, $b, $c, $d] = violationField(4);
        $schedule = new Schedule([
            new Event([$a, $b, $c], new Round(1)),
            new Event([$a, $b], new Round(3)),
            UncheckedEvent::of([$c, $c], new Round(1)),
            new Event([$c, new Participant('x', 'X')], new Round(1)),
            new Event([$a, $c], new Round(1)),
            new Event([$a, $d], new Round(1)),
            new Event([$c, $a], new Round(2)),
        ]);

        expect(violationFacts(new PotDrawPlan([$a, $b, $c, $d], 2, 1)->validateIntegrity($schedule)))->toBe([
            ['non_pairwise_event', ['event' => 1, 'participants' => ['a', 'b', 'c']]],
            ['invalid_round_number', ['event' => 2, 'round' => 3]],
            ['participant_listed_twice', ['event' => 3, 'participant' => 'c']],
            ['participant_not_in_stage', ['event' => 4]],
            // Event 6: a is in round 1 twice
            ['participant_twice_in_round', ['participant' => 'a', 'round' => 1]],
            // Event 7: c and a meet again, in key order
            ['repeated_pairing', ['participants' => ['a', 'c']]],
            // Round 1 holds a, c and d; round 2 c and a
            ['incomplete_round', ['round' => 1, 'actual' => 3, 'expected' => 4]],
            ['incomplete_round', ['round' => 2, 'actual' => 2, 'expected' => 4]],
            // a met c twice and d once, and nobody of its own pot
            ['opponents_from_pot_mismatch', ['participant' => 'a', 'pot' => 1, 'actual' => 0, 'expected' => 1]],
            ['opponents_from_pot_mismatch', ['participant' => 'a', 'pot' => 2, 'actual' => 3, 'expected' => 1]],
            ['opponents_from_pot_mismatch', ['participant' => 'b', 'pot' => 1, 'actual' => 0, 'expected' => 1]],
            ['opponents_from_pot_mismatch', ['participant' => 'b', 'pot' => 2, 'actual' => 0, 'expected' => 1]],
            ['opponents_from_pot_mismatch', ['participant' => 'c', 'pot' => 1, 'actual' => 2, 'expected' => 1]],
            ['opponents_from_pot_mismatch', ['participant' => 'c', 'pot' => 2, 'actual' => 0, 'expected' => 1]],
            ['opponents_from_pot_mismatch', ['participant' => 'd', 'pot' => 2, 'actual' => 0, 'expected' => 1]],
        ]);
    });

    it('of a pot draw plan whose opponents per pot are even: roles against each pot, and overall', function (): void {
        // Two pots of three (a, b, c | d, e, f), two opponents from each
        // pot: against each pot a participant is in each role once. Here
        // a is first-named against d and e, two of pot 2
        $field = violationField(6);
        $schedule = new Schedule([
            new Event([$field[0], $field[3]], new Round(1)),
            new Event([$field[0], $field[4]], new Round(2)),
        ]);

        $facts = violationFacts(new PotDrawPlan($field, 2, 2)->validateIntegrity($schedule));

        expect($facts)->toContain(['unequal_roles_against_pot', ['participant' => 'a', 'pot' => 2]])
            ->and($facts)->toContain(['unequal_roles_against_pot', ['participant' => 'd', 'pot' => 1]])
            ->and($facts)->toContain(['unequal_roles_against_pot', ['participant' => 'e', 'pot' => 1]])
            ->and($facts)->toContain(['role_count_imbalance', ['participant' => 'a', 'difference' => 2]])
            // b is in no event: it has no role against either pot to be
            // unequal (it is reported short of opponents instead)
            ->and($facts)->not->toContain(['unequal_roles_against_pot', ['participant' => 'b', 'pot' => 2]])
            ->and($facts)->toContain(['opponents_from_pot_mismatch', ['participant' => 'b', 'pot' => 2, 'actual' => 0, 'expected' => 2]]);
    });
});
