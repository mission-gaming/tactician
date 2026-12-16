<?php

declare(strict_types=1);

use MissionGaming\Tactician\DTO\Decider;
use MissionGaming\Tactician\DTO\Event;
use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\DTO\Result;
use MissionGaming\Tactician\DTO\Round;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationReason;
use MissionGaming\Tactician\Stage\MatchOutcomeSelector;
use MissionGaming\Tactician\Stage\RankRangeSelector;
use MissionGaming\Tactician\Stage\RoundPairing;
use MissionGaming\Tactician\Stage\StageOutcome;
use MissionGaming\Tactician\Standings\StandingsCalculator;

/**
 * An outcome where the given participants finished in the given order
 * (each beat everyone below them).
 *
 * @param array<Participant> $ordered Best first
 *
 * @throws InvalidConfigurationException
 */
function outcomeWithOrder(array $ordered): StageOutcome
{
    $results = [];
    $counted = count($ordered);
    for ($i = 0; $i < $counted - 1; ++$i) {
        for ($j = $i + 1; $j < $counted; ++$j) {
            $results[] = new Result(new Event([$ordered[$i], $ordered[$j]], new Round(1)), $ordered[$i]);
        }
    }

    $standings = new StandingsCalculator()->calculate($ordered, $results);

    return new StageOutcome($standings, $results);
}

describe('RankRangeSelector', function (): void {
    beforeEach(function (): void {
        $this->alice = new Participant('p1', 'Alice');
        $this->bob = new Participant('p2', 'Bob');
        $this->carol = new Participant('p3', 'Carol');
        $this->dave = new Participant('p4', 'Dave');
    });

    it('selects an overall rank slice in standings order', function (): void {
        $outcome = outcomeWithOrder([$this->alice, $this->bob, $this->carol, $this->dave]);

        $selector = RankRangeSelector::overall(1, 2);
        expect($selector->getSelectionSize())->toBe(2);
        expect(array_map(fn(Participant $p) => $p->getId(), $selector->select($outcome)))
            ->toBe(['p1', 'p2']);

        expect(array_map(fn(Participant $p) => $p->getId(), RankRangeSelector::overall(3, 4)->select($outcome)))
            ->toBe(['p3', 'p4']);
    });

    it('rejects an overall range past the table', function (): void {
        $outcome = outcomeWithOrder([$this->alice, $this->bob]);

        expect(fn() => RankRangeSelector::overall(1, 3)->select($outcome))
            ->toThrow(InvalidConfigurationException::class, 'past');
    });

    it('selects per-group blocks pool by pool, winners first', function (): void {
        $poolA = outcomeWithOrder([$this->alice, $this->bob]);
        $poolB = outcomeWithOrder([$this->carol, $this->dave]);
        $combined = StageOutcome::combining(['A' => $poolA, 'B' => $poolB]);

        $qualifiers = RankRangeSelector::topPerGroup(2)->select($combined);

        // Pool winners head the list in pool order, then runners-up: the
        // ordering fold seeding wants for cross-pool knockout pairings
        expect(array_map(fn(Participant $p) => $p->getId(), $qualifiers))
            ->toBe(['p1', 'p3', 'p2', 'p4']);

        $runnersUp = RankRangeSelector::perGroup(2, 2)->select($combined);
        expect(array_map(fn(Participant $p) => $p->getId(), $runnersUp))->toBe(['p2', 'p4']);
    });

    it('reports no fixed size for per-group selections', function (): void {
        expect(RankRangeSelector::topPerGroup(2)->getSelectionSize())->toBeNull();
    });

    it('rejects per-group selection over an unpooled outcome', function (): void {
        $outcome = outcomeWithOrder([$this->alice, $this->bob]);

        expect(fn() => RankRangeSelector::topPerGroup(1)->select($outcome))
            ->toThrow(InvalidConfigurationException::class, 'pooled');
    });

    it('rejects a rank a pool cannot supply', function (): void {
        $combined = StageOutcome::combining([
            'A' => outcomeWithOrder([$this->alice, $this->bob]),
        ]);

        expect(fn() => RankRangeSelector::perGroup(3, 3)->select($combined))
            ->toThrow(InvalidConfigurationException::class, 'no rank 3');
    });

    it('round-trips through plain configuration data', function (): void {
        $selector = RankRangeSelector::fromArray(['mode' => 'per-group', 'from' => 3, 'to' => 4]);
        expect($selector->toArray())->toBe(['format_version' => 1, 'mode' => 'per-group', 'from' => 3, 'to' => 4]);

        expect(RankRangeSelector::overall(1, 8)->toArray())
            ->toBe(['format_version' => 1, 'mode' => 'overall', 'from' => 1, 'to' => 8]);
    });

    it('rejects invalid configuration', function (): void {
        expect(fn() => RankRangeSelector::fromArray(['mode' => 'sideways', 'from' => 1, 'to' => 2]))
            ->toThrow(InvalidConfigurationException::class, 'mode');
        expect(fn() => RankRangeSelector::fromArray(['mode' => 'overall', 'from' => 'one', 'to' => 2]))
            ->toThrow(InvalidConfigurationException::class, 'integers');
        expect(fn() => RankRangeSelector::overall(3, 2))
            ->toThrow(InvalidConfigurationException::class, 'from <= to');
    });
});

describe('MatchOutcomeSelector', function (): void {
    beforeEach(function (): void {
        $this->alice = new Participant('p1', 'Alice');
        $this->bob = new Participant('p2', 'Bob');
        $this->carol = new Participant('p3', 'Carol');
        $this->dave = new Participant('p4', 'Dave');
        $this->eve = new Participant('p5', 'Eve');
    });

    it('selects winners in bracket order with byes appended', function (): void {
        $event1 = new Event([$this->alice, $this->bob], new Round(1));
        $event2 = new Event([$this->carol, $this->dave], new Round(1));
        $results = [new Result($event1, $this->alice), new Result($event2, $this->dave)];
        $finalRound = new RoundPairing(1, 'quarterfinal', [$event1, $event2], [$this->eve]);

        $standings = new StandingsCalculator()->calculate(
            [$this->alice, $this->bob, $this->carol, $this->dave, $this->eve],
            $results
        );
        $outcome = new StageOutcome($standings, $results, ['p5' => 1], $finalRound);

        $winners = MatchOutcomeSelector::winners()->select($outcome);
        expect(array_map(fn(Participant $p) => $p->getId(), $winners))->toBe(['p1', 'p4', 'p5']);

        $losers = MatchOutcomeSelector::losers()->select($outcome);
        expect(array_map(fn(Participant $p) => $p->getId(), $losers))->toBe(['p2', 'p3']);
    });

    it('resolves two-legged final rounds through the tie decision', function (): void {
        $leg1 = new Event([$this->alice, $this->bob], new Round(1), ['tie_leg' => 1]);
        $leg2 = new Event([$this->bob, $this->alice], new Round(1), ['tie_leg' => 2]);
        $results = [
            new Result($leg1, $this->alice),
            new Result($leg2, $this->bob, [], [], null, new Decider(['p2'])),
        ];
        $finalRound = new RoundPairing(1, 'final', [$leg1, $leg2]);

        $standings = new StandingsCalculator()->calculate([$this->alice, $this->bob], $results);
        $outcome = new StageOutcome($standings, $results, [], $finalRound);

        $winners = MatchOutcomeSelector::winners()->select($outcome);
        expect(array_map(fn(Participant $p) => $p->getId(), $winners))->toBe(['p2']);

        $losers = MatchOutcomeSelector::losers()->select($outcome);
        expect(array_map(fn(Participant $p) => $p->getId(), $losers))->toBe(['p1']);
    });

    it('rejects outcomes without a final round', function (): void {
        $outcome = outcomeWithOrder([$this->alice, $this->bob]);

        expect(fn() => MatchOutcomeSelector::winners()->select($outcome))
            ->toThrow(InvalidConfigurationException::class, 'final round');
    });

    it('rejects final rounds with missing or drawn results', function (): void {
        $event = new Event([$this->alice, $this->bob], new Round(1));
        $standings = new StandingsCalculator()->calculate([$this->alice, $this->bob], []);

        $missing = new StageOutcome($standings, [], [], new RoundPairing(1, 'final', [$event]));
        expect(fn() => MatchOutcomeSelector::winners()->select($missing))
            ->toThrow(InvalidConfigurationException::class, 'no complete recorded result');

        $drawn = new StageOutcome(
            $standings,
            [new Result($event)],
            [],
            new RoundPairing(1, 'final', [$event])
        );
        expect(fn() => MatchOutcomeSelector::winners()->select($drawn))
            ->toThrow(InvalidConfigurationException::class, 'draw');
    });

    it('rejects round-less events instead of colliding them', function (): void {
        $event = new Event([$this->alice, $this->bob]); // no round
        $standings = new StandingsCalculator()->calculate([$this->alice, $this->bob], []);
        $outcome = new StageOutcome(
            $standings,
            [new Result($event, $this->alice)],
            [],
            new RoundPairing(1, 'final', [new Event([$this->alice, $this->bob], new Round(1))])
        );

        expect(fn() => MatchOutcomeSelector::winners()->select($outcome))
            ->toThrow(InvalidConfigurationException::class, 'round numbers');
    });

    it('reports no fixed size and round-trips through configuration', function (): void {
        expect(MatchOutcomeSelector::winners()->getSelectionSize())->toBeNull();
        expect(MatchOutcomeSelector::winners()->toArray())->toBe(['format_version' => 1, 'mode' => 'winners']);
        expect(MatchOutcomeSelector::fromArray(['mode' => 'losers'])->toArray())->toBe(['format_version' => 1, 'mode' => 'losers']);
        expect(fn() => MatchOutcomeSelector::fromArray(['mode' => 'survivors']))
            ->toThrow(InvalidConfigurationException::class, 'mode');
    });

    // An event built from an array with other keys than 0 and 1 holds its
    // participants in the order given (#147). The selector read the two
    // sides by the keys 0 and 1 and spread the IDs into a call, so before
    // that other keys were a raw PHP warning or error.
    it('reads the two sides of an event by their order, whatever the array keys are', function (array $keys): void {
        $event1 = new Event([$keys[0] => $this->alice, $keys[1] => $this->bob], new Round(1));
        $event2 = new Event([$keys[0] => $this->carol, $keys[1] => $this->dave], new Round(1));
        $results = [new Result($event1, $this->alice), new Result($event2, $this->dave)];
        $outcome = new StageOutcome(
            new StandingsCalculator()->calculate([$this->alice, $this->bob, $this->carol, $this->dave], []),
            $results,
            [],
            new RoundPairing(1, 'semifinal', [$event1, $event2])
        );

        expect(array_map(fn(Participant $p) => $p->getId(), MatchOutcomeSelector::winners()->select($outcome)))->toBe(['p1', 'p4'])
            ->and(array_map(fn(Participant $p) => $p->getId(), MatchOutcomeSelector::losers()->select($outcome)))->toBe(['p2', 'p3']);
    })->with([
        'a list' => [[0, 1]],
        'string keys' => [['home', 'away']],
        'sparse integer keys' => [[3, 7]],
    ]);

    // A winner and a loser are a reading of two participants. Of three, the
    // losers mode returned the first or the second and said nothing: with
    // Carol the winner it named Alice the loser and left Bob out.
    it('refuses a final round that holds an event of more than two participants', function (
        MatchOutcomeSelector $selector,
        string $winnerId
    ): void {
        $three = [$this->alice, $this->bob, $this->carol];
        $event = new Event($three, new Round(1));
        $winner = $winnerId === 'p3' ? $this->carol : $this->alice;
        $outcome = new StageOutcome(
            new StandingsCalculator()->calculate($three, []),
            [new Result($event, $winner)],
            [],
            new RoundPairing(1, 'final', [$event])
        );

        try {
            $selector->select($outcome);
        } catch (InvalidConfigurationException $exception) {
            expect($exception->getReason())->toBe(InvalidConfigurationReason::NonPairwiseEvent)
                ->and($exception->getConfigurationIssue())
                ->toBe('Match outcome selection reads events of two participants, and an event of round 1 holds 3 (p1, p2, p3).'
                    . ' Through 1.x events are pairwise; events of more participants are a goal for 2.0')
                ->and($exception->getContext())->toBe(['participants' => ['p1', 'p2', 'p3'], 'round' => 1]);

            return;
        }

        $this->fail('An event of three participants was read as a tie of two.');
    })->with([
        'losers, won by the third' => [MatchOutcomeSelector::losers(), 'p3'],
        'losers, won by the first' => [MatchOutcomeSelector::losers(), 'p1'],
        'winners, won by the third' => [MatchOutcomeSelector::winners(), 'p3'],
        'winners, won by the first' => [MatchOutcomeSelector::winners(), 'p1'],
    ]);

    it('refuses the whole round when one of its events has more than two participants', function (): void {
        $pair = new Event([$this->dave, $this->eve], new Round(1));
        $three = new Event([$this->alice, $this->bob, $this->carol], new Round(1));
        $outcome = new StageOutcome(
            new StandingsCalculator()->calculate([$this->alice, $this->bob, $this->carol, $this->dave, $this->eve], []),
            [new Result($pair, $this->dave), new Result($three, $this->alice)],
            [],
            new RoundPairing(1, 'final', [$pair, $three])
        );

        expect(fn() => MatchOutcomeSelector::winners()->select($outcome))
            ->toThrow(InvalidConfigurationException::class, 'an event of round 1 holds 3');
    });
});
