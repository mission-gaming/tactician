<?php

declare(strict_types=1);

use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\DTO\Result;
use MissionGaming\Tactician\DTO\Round;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\Stage\RoundPairing;
use MissionGaming\Tactician\Stage\StageState;
use MissionGaming\Tactician\Stage\StageTable;
use MissionGaming\Tactician\Standings\Adjustment;
use MissionGaming\Tactician\Standings\RankingStrategy;
use MissionGaming\Tactician\Standings\Standings;
use MissionGaming\Tactician\Standings\StandingsCalculator;
use MissionGaming\Tactician\Standings\WinDrawLossRanking;

// The table of a stage is assembled in one place (#266): the list it covers,
// what a bye is credited with, and the table in the order of that list where
// results do not decide (ADR 0004, 0009, 0014, 0017, 0019). Every engine's
// table and every engine's outcome go through it, so these are the rules
// each of them follows.

/**
 * @param array<Participant> $participants
 * @return list<string>
 */
function stageTableIds(array $participants): array
{
    return array_values(array_map(static fn(Participant $participant): string => $participant->getId(), $participants));
}

/**
 * @return list<string>
 */
function stageTableOrder(Standings $standings): array
{
    return stageTableIds(array_map(
        static fn($entry): Participant => $entry->getParticipant(),
        $standings->getEntries()
    ));
}

describe('StageTable', function (): void {
    beforeEach(function (): void {
        // Seeds that run against the list, so that an order by seed is told
        // apart from an order by position
        $this->ana = new Participant('ana', 'Ana', 4);
        $this->ben = new Participant('ben', 'Ben', 3);
        $this->cleo = new Participant('cleo', 'Cleo', 2);
        $this->dev = new Participant('dev', 'Dev', 1);
        // Two who withdraw before the draw with an adjustment each: their
        // IDs order 9 before 10, the order they are first seen in is 10, 9
        $this->ten = new Participant('10', 'Ten');
        $this->nine = new Participant('9', 'Nine');

        $this->state = StageState::start([$this->ana, $this->ben, $this->cleo, $this->dev, $this->ten, $this->nine])
            ->withAdjustment(new Adjustment('10', 1.0))
            ->withAdjustment(new Adjustment('9', 1.0))
            ->withoutParticipant($this->ten)
            ->withoutParticipant($this->nine)
            ->withRoundPlayed(new RoundPairing(1, null, [
                new Event([$this->ana, $this->ben], new Round(1)),
                new Event([$this->cleo, $this->dev], new Round(1)),
            ]), [])
            ->withoutParticipant($this->ben);

        $this->withoutByeValue = new readonly class implements RankingStrategy {
            /**
             * @param array<Result> $results
             */
            #[Override]
            public function rank(Participant $participant, array $results): float
            {
                return (float) count(array_filter($results, static fn(Result $result): bool => $result->isWinFor($participant)));
            }
        };
    });

    // The order of StageState::getAllSeenParticipants() is documented on it;
    // the Swiss list once relied on the active participants coming first
    it('reads a state whose participants are seen in the documented order', function (): void {
        expect(stageTableIds($this->state->getAllSeenParticipants()))
            ->toBe(['ana', 'cleo', 'dev', 'ben', '10', '9']);
    });

    it('sees the byes of a round after its events, an adjustment before an entrant nothing names, and that entrant last', function (): void {
        // Neither the entrant list nor the IDs give this order: y has the
        // bye of round 1 and is seen before f, who plays only in round 2; z
        // is named by an adjustment alone and is seen before h, whom
        // nothing recorded names, although h comes first in the entrant list
        $ids = ['a', 'b', 'c', 'd', 'f', 'h', 'y', 'z'];
        $participant = array_combine($ids, array_map(static fn(string $id): Participant => new Participant($id, strtoupper($id)), $ids));

        $state = StageState::start(array_values($participant))
            ->withRoundPlayed(new RoundPairing(1, null, [
                new Event([$participant['c'], $participant['d']], new Round(1)),
                new Event([$participant['a'], $participant['b']], new Round(1)),
            ], [$participant['y']]), [])
            ->withRoundPlayed(new RoundPairing(2, null, [
                new Event([$participant['f'], $participant['a']], new Round(2)),
            ]), [])
            ->withAdjustment(new Adjustment('z', 1.0)->madeAfterRound(2));
        foreach (['h', 'z', 'f', 'y', 'd', 'c', 'b'] as $id) {
            $state = $state->withoutParticipant($participant[$id]);
        }

        expect(stageTableIds($state->getAllSeenParticipants()))->toBe(['a', 'c', 'd', 'b', 'y', 'f', 'z', 'h']);
    });

    describe('the list of a bracket or a league', function (): void {
        it('keeps a withdrawn entrant in its place and lists everyone else seen after, in ID order', function (): void {
            // ben withdrew from the live stage and keeps his place; 9 and 10
            // withdrew before the draw and have none
            expect(stageTableIds(StageTable::entrantsThenOthers($this->state)))
                ->toBe(['ana', 'ben', 'cleo', 'dev', '9', '10']);
        });

        it('is the entrant list itself when everyone seen is an entrant', function (): void {
            $state = StageState::start([$this->dev, $this->ana, $this->cleo]);

            expect(StageTable::entrantsThenOthers($state))->toBe([$this->dev, $this->ana, $this->cleo]);
        });
    });

    describe('the list of a Swiss stage', function (): void {
        it('lists the active participants in their order, then every withdrawn one in ID order', function (): void {
            // ben has no position once he has withdrawn, so he follows the
            // active participants with the others, by ID
            expect(stageTableIds(StageTable::activeThenWithdrawn($this->state)))
                ->toBe(['ana', 'cleo', 'dev', '9', '10', 'ben']);
        });

        it('does not depend on the order the withdrawn were recorded in', function (): void {
            // The round names dev before ana in one state and ana before dev
            // in the other, so the two states see the withdrawn in opposite
            // orders; the list orders them by ID in both
            $start = StageState::start([$this->ana, $this->ben, $this->cleo, $this->dev]);
            $devFirstRound = new RoundPairing(1, null, [
                new Event([$this->dev, $this->ben], new Round(1)),
                new Event([$this->ana, $this->cleo], new Round(1)),
            ]);
            $anaFirstRound = new RoundPairing(1, null, [
                new Event([$this->ana, $this->cleo], new Round(1)),
                new Event([$this->dev, $this->ben], new Round(1)),
            ]);

            $devFirst = $start->withRoundPlayed($devFirstRound, [])->withoutParticipant($this->dev)->withoutParticipant($this->ana);
            $anaFirst = $start->withRoundPlayed($anaFirstRound, [])->withoutParticipant($this->ana)->withoutParticipant($this->dev);

            expect(stageTableIds(array_slice(array_values($devFirst->getAllSeenParticipants()), 2)))->toBe(['dev', 'ana'])
                ->and(stageTableIds(array_slice(array_values($anaFirst->getAllSeenParticipants()), 2)))->toBe(['ana', 'dev'])
                ->and(stageTableIds(StageTable::activeThenWithdrawn($devFirst)))->toBe(['ben', 'cleo', 'ana', 'dev'])
                ->and(StageTable::activeThenWithdrawn($anaFirst))->toEqual(StageTable::activeThenWithdrawn($devFirst));
        });
    });

    describe('the order-independence of the bracket and league list', function (): void {
        it('lists the others in ID order whatever order their adjustments were recorded in', function (): void {
            // Both withdraw before the draw, so the entrant list names
            // neither; the adjustments name them in opposite orders
            $start = StageState::start([$this->ana, $this->ben, $this->ten, $this->nine]);
            $withdraw = static fn(StageState $state): StageState => $state
                ->withoutParticipant(new Participant('10', 'Ten'))
                ->withoutParticipant(new Participant('9', 'Nine'));

            $tenFirst = $withdraw($start->withAdjustment(new Adjustment('10', 1.0))->withAdjustment(new Adjustment('9', 1.0)));
            $nineFirst = $withdraw($start->withAdjustment(new Adjustment('9', 1.0))->withAdjustment(new Adjustment('10', 1.0)));

            expect(stageTableIds($tenFirst->getAllSeenParticipants()))->toBe(['ana', 'ben', '10', '9'])
                ->and(stageTableIds($nineFirst->getAllSeenParticipants()))->toBe(['ana', 'ben', '9', '10'])
                ->and(stageTableIds(StageTable::entrantsThenOthers($tenFirst)))->toBe(['ana', 'ben', '9', '10'])
                ->and(StageTable::entrantsThenOthers($nineFirst))->toEqual(StageTable::entrantsThenOthers($tenFirst));
        });
    });

    describe('the credit of a bye', function (): void {
        it('is once for each leg of the tie under a strategy that says what a bye is worth', function (): void {
            $calculator = new StandingsCalculator(new WinDrawLossRanking());

            expect(StageTable::creditsPerBye($calculator))->toBe(1)
                ->and(StageTable::creditsPerBye($calculator, 2))->toBe(2);
        });

        it('is nothing under a strategy that does not say', function (): void {
            $calculator = new StandingsCalculator($this->withoutByeValue);

            expect(StageTable::creditsPerBye($calculator))->toBe(0)
                ->and(StageTable::creditsPerBye($calculator, 2))->toBe(0);
        });
    });

    describe('the table', function (): void {
        it('puts entries that results leave level in the order of the list, not of seed or ID', function (): void {
            $list = [$this->dev, $this->ana, $this->cleo, $this->ben];

            $table = StageTable::calculate(new StandingsCalculator(), $list, [], [], [], 1);

            expect(stageTableOrder($table))->toBe(['dev', 'ana', 'cleo', 'ben']);
        });

        it('orders by results first and by the list only where they are level', function (): void {
            $list = [$this->ana, $this->ben, $this->cleo, $this->dev];
            $results = [
                new Result(new Event([$this->ana, $this->dev], new Round(1)), $this->dev),
                new Result(new Event([$this->ben, $this->cleo], new Round(1)), $this->cleo),
            ];

            $table = StageTable::calculate(new StandingsCalculator(), $list, $results, [], [], 1);

            expect(stageTableOrder($table))->toBe(['cleo', 'dev', 'ana', 'ben']);
        });

        it('credits a bye as often as it is told to, and counts it either way', function (): void {
            $list = [$this->ana, $this->ben];
            $calculator = new StandingsCalculator(new WinDrawLossRanking());

            $credited = StageTable::calculate($calculator, $list, [], ['ben' => 1], [], 1);
            $counted = StageTable::calculate($calculator, $list, [], ['ben' => 1], [], 0);

            expect(stageTableOrder($credited))->toBe(['ben', 'ana'])
                ->and($credited->getEntries()[0]->getRankingValue())->toBe(3.0)
                ->and(stageTableOrder($counted))->toBe(['ana', 'ben'])
                ->and($counted->getEntries()[1]->getByes())->toBe(1)
                ->and($counted->getEntries()[1]->getRankingValue())->toBe(0.0);
        });

        it('credits a bye once for each leg of the tie it stands for', function (): void {
            $calculator = new StandingsCalculator(new WinDrawLossRanking());

            $table = StageTable::calculate($calculator, [$this->ana, $this->ben], [], ['ben' => 1], [], StageTable::creditsPerBye($calculator, 2));

            expect($table->getEntries()[0]->getParticipant()->getId())->toBe('ben')
                ->and($table->getEntries()[0]->getRankingValue())->toBe(6.0);
        });

        it('refuses a bye to credit with a value under a strategy that does not say what one is worth', function (): void {
            StageTable::calculate(new StandingsCalculator($this->withoutByeValue), [$this->ana, $this->ben], [], ['ben' => 1], [], 1);
        })->throws(InvalidConfigurationException::class);

        it('counts a bye and credits nothing under a strategy without a bye value given its credit', function (): void {
            $calculator = new StandingsCalculator($this->withoutByeValue);

            $table = StageTable::calculate($calculator, [$this->ana, $this->ben], [], ['ben' => 1], [], StageTable::creditsPerBye($calculator));

            expect(stageTableOrder($table))->toBe(['ana', 'ben'])
                ->and($table->getEntries()[1]->getByes())->toBe(1)
                ->and($table->getEntries()[1]->getRankingValue())->toBe(0.0);
        });

        it('puts the adjustments in the ranking values', function (): void {
            $list = [$this->ana, $this->ben];

            $table = StageTable::calculate(new StandingsCalculator(), $list, [], [], [new Adjustment('ben', 1.0)], 1);

            expect(stageTableOrder($table))->toBe(['ben', 'ana']);
        });

        it('orders by tier before anything else, and by the list inside a tier', function (): void {
            $list = [$this->ana, $this->ben, $this->cleo, $this->dev];

            $table = StageTable::calculate(
                new StandingsCalculator(),
                $list,
                [],
                [],
                [],
                1,
                ['ana' => 1, 'ben' => 0, 'cleo' => 1, 'dev' => 0]
            );

            expect(stageTableOrder($table))->toBe(['ben', 'dev', 'ana', 'cleo']);
        });
    });

    describe('a table given an entrant list', function (): void {
        it('is put in the order of the list where entries are level', function (): void {
            $standings = new StandingsCalculator()->calculate([$this->ana, $this->ben, $this->cleo], []);

            // Without a list the calculator falls back on the seed
            expect(stageTableOrder($standings))->toBe(['cleo', 'ben', 'ana'])
                ->and(stageTableOrder(StageTable::orderedBy($standings, [$this->ana, $this->ben, $this->cleo])))
                ->toBe(['ana', 'ben', 'cleo']);
        });

        it('is kept as it is given no list', function (): void {
            $standings = new StandingsCalculator()->calculate([$this->ana, $this->ben, $this->cleo], []);

            expect(StageTable::orderedBy($standings, []))->toBe($standings);
        });
    });
});
