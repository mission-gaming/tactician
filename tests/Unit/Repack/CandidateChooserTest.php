<?php

declare(strict_types=1);

use MissionGaming\Tactician\Repack\Internal\Candidate;
use MissionGaming\Tactician\Repack\Internal\CandidateChooser;
use MissionGaming\Tactician\Repack\Internal\Producer;
use MissionGaming\Tactician\Repack\Internal\Producers;

/**
 * A hand-made candidate whose figures are written into its positions:
 * event i is at session figures[i], so that the figures the chooser is
 * given read them back (chooserFigures()). The events left out are
 * numbered from 100 on.
 *
 * @param list<int> $figures
 */
function chooserCandidate(array $figures, int $left = 0, Producer $madeBy = Producer::Planned): Candidate
{
    $positions = [];
    foreach ($figures as $event => $figure) {
        $positions[$event] = [$figure, $event];
    }

    return new Candidate($positions, $left === 0 ? [] : range(100, 99 + $left), $madeBy);
}

/**
 * The figures of a candidate made by chooserCandidate().
 *
 * @return Closure(array<int, array{int, int}>): list<int>
 */
function chooserFigures(): Closure
{
    return static fn(array $positions): array => array_values(array_map(
        static fn(array $position): int => $position[0],
        $positions
    ));
}

/**
 * A chooser with gap slots first on candidates made by chooserCandidate()
 * from [gap slots, tie-break, late starts].
 */
function gapSlotsFirstChooser(bool $tieBreaks = true, bool $lateStarts = false): CandidateChooser
{
    return CandidateChooser::gapSlotsFirst(
        static fn(array $positions): int => $positions[0][0],
        $tieBreaks ? static fn(array $positions): array => [$positions[1][0]] : null,
        $lateStarts ? static fn(array $positions): int => $positions[2][0] : null
    );
}

describe('CandidateChooser', function (): void {
    it('ranks a candidate by the events it leaves out, then by its figures in order', function (): void {
        $chooser = CandidateChooser::onRanking(chooserFigures());

        expect($chooser->key(chooserCandidate([3, 1], left: 2)))->toBe([2, 3, 1])
            // Events placed outrank every figure
            ->and($chooser->prefers(chooserCandidate([9, 9]), chooserCandidate([0, 0], left: 1)))->toBeTrue()
            ->and($chooser->prefers(chooserCandidate([0, 0], left: 1), chooserCandidate([9, 9])))->toBeFalse()
            // Then the first figure, then the next
            ->and($chooser->prefers(chooserCandidate([1, 9]), chooserCandidate([2, 0])))->toBeTrue()
            ->and($chooser->prefers(chooserCandidate([2, 0]), chooserCandidate([2, 1])))->toBeTrue()
            ->and($chooser->prefers(chooserCandidate([2, 1]), chooserCandidate([2, 0])))->toBeFalse();
    });

    it('keeps the schedule in hand on a tie', function (): void {
        $chooser = CandidateChooser::onRanking(chooserFigures());
        $holder = chooserCandidate([1, 2], left: 1);
        $challenger = chooserCandidate([1, 2], left: 1, madeBy: Producer::ParticipantOrder);

        expect($chooser->prefers($challenger, $holder))->toBeFalse()
            ->and($chooser->takes($challenger, $holder))->toBeFalse()
            ->and(gapSlotsFirstChooser()->takes($challenger, $holder))->toBeFalse();
    });

    it('takes a schedule made on a work limit of its own only where it places more events, when told to', function (): void {
        $chooser = CandidateChooser::onRanking(chooserFigures());
        $holder = chooserCandidate([5, 5], left: 1);

        expect($chooser->takes(chooserCandidate([0, 0], left: 1), $holder))->toBeTrue()
            ->and($chooser->takes(chooserCandidate([0, 0], left: 1), $holder, onlyIfMorePlaced: true))->toBeFalse()
            ->and($chooser->takes(chooserCandidate([9, 9]), $holder, onlyIfMorePlaced: true))->toBeTrue();
    });

    it('ranks by gap slots, then the objectives after them, then late starts where they break ties', function (): void {
        $withLate = gapSlotsFirstChooser(lateStarts: true);
        $withoutLate = gapSlotsFirstChooser();

        expect($withLate->key(chooserCandidate([2, 3, 4], left: 1)))->toBe([1, 2, 3, 4])
            ->and($withoutLate->key(chooserCandidate([2, 3, 4], left: 1)))->toBe([1, 2, 3])
            ->and(gapSlotsFirstChooser(tieBreaks: false)->key(chooserCandidate([2, 3, 4])))->toBe([0, 2])
            // Gap slots outrank the objectives, which outrank late starts
            ->and($withLate->prefers(chooserCandidate([1, 9, 9]), chooserCandidate([2, 0, 0])))->toBeTrue()
            ->and($withLate->prefers(chooserCandidate([1, 0, 9]), chooserCandidate([1, 1, 0])))->toBeTrue()
            ->and($withLate->prefers(chooserCandidate([1, 1, 0]), chooserCandidate([1, 1, 1])))->toBeTrue()
            // Without them, late starts decide nothing
            ->and($withoutLate->prefers(chooserCandidate([1, 1, 0]), chooserCandidate([1, 1, 1])))->toBeFalse();
    });

    it('makes the first choice with gap slots first as every later choice, but what ranks after gap slots decides it only between two schedules with no gap', function (): void {
        $chooser = gapSlotsFirstChooser(lateStarts: true);

        // More events placed, then fewer gap slots
        expect($chooser->opening(chooserCandidate([0, 0, 0], left: 1), chooserCandidate([5, 5, 5], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::RoundLayout)
            ->and($chooser->opening(chooserCandidate([0, 0, 0]), chooserCandidate([5, 5, 5], left: 1, madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::Planned)
            ->and($chooser->opening(chooserCandidate([2, 0, 0]), chooserCandidate([1, 5, 5], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::RoundLayout)
            // With no gap in either, the objectives decide
            ->and($chooser->opening(chooserCandidate([0, 2, 0]), chooserCandidate([0, 1, 5], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::RoundLayout)
            // With as many gap slots above zero, they do not, though they break that tie in the later choices
            ->and($chooser->opening(chooserCandidate([1, 2, 0]), chooserCandidate([1, 1, 0], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::Planned)
            ->and($chooser->takes(chooserCandidate([1, 1, 0], madeBy: Producer::RoundLayout), chooserCandidate([1, 2, 0])))->toBeTrue()
            // Then late starts, where they break ties, and again only between two schedules with no gap
            ->and($chooser->opening(chooserCandidate([0, 1, 5]), chooserCandidate([0, 1, 0], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::RoundLayout)
            ->and($chooser->opening(chooserCandidate([1, 1, 5]), chooserCandidate([1, 1, 0], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::Planned)
            ->and(gapSlotsFirstChooser()->opening(chooserCandidate([0, 1, 5]), chooserCandidate([0, 1, 0], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::Planned)
            // The chooser the repacker builds with objectives after gap
            // slots has no late starts: the objectives decide with no gap,
            // and not with as many gap slots above zero
            ->and(gapSlotsFirstChooser()->opening(chooserCandidate([0, 2, 0]), chooserCandidate([0, 1, 0], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::RoundLayout)
            ->and(gapSlotsFirstChooser()->opening(chooserCandidate([3, 2, 0]), chooserCandidate([3, 1, 0], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::Planned)
            ->and(gapSlotsFirstChooser()->opening(chooserCandidate([3, 1, 0], left: 1), chooserCandidate([3, 2, 0], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::RoundLayout);

        // With no objective, late starts break the tie of two schedules with
        // no gap. With as many gap slots above zero they do not, though they
        // break that tie in the later choices: the search for fewer gap slots
        // starts from the schedule chosen here, and one chosen for its late
        // starts can end it with more gap slots than the other
        $withoutObjectives = gapSlotsFirstChooser(tieBreaks: false, lateStarts: true);
        expect($withoutObjectives->opening(chooserCandidate([0, 9, 2]), chooserCandidate([0, 9, 1], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::RoundLayout)
            ->and($withoutObjectives->opening(chooserCandidate([0, 9, 1]), chooserCandidate([0, 9, 2], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::Planned)
            ->and($withoutObjectives->opening(chooserCandidate([2, 9, 2]), chooserCandidate([2, 9, 1], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::Planned)
            ->and($withoutObjectives->takes(chooserCandidate([2, 9, 1], madeBy: Producer::RoundLayout), chooserCandidate([2, 9, 2])))->toBeTrue()
            // More events placed still win with as many gap slots above zero
            ->and($withoutObjectives->opening(chooserCandidate([2, 9, 0], left: 1), chooserCandidate([2, 9, 5], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::RoundLayout)
            ->and($withoutObjectives->opening(chooserCandidate([2, 9, 5]), chooserCandidate([2, 9, 0], left: 1, madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::Planned)
            // Fewer gap slots still win whatever the late starts
            ->and($withoutObjectives->opening(chooserCandidate([2, 9, 0]), chooserCandidate([1, 9, 7], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::RoundLayout)
            ->and($withoutObjectives->opening(chooserCandidate([2, 9, 1]), chooserCandidate([2, 9, 1], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::Planned)
            // And where they do not break ties, two schedules that place as many with as many gap slots tie, and the planned one stays
            ->and(gapSlotsFirstChooser(tieBreaks: false)->opening(chooserCandidate([0, 2, 0]), chooserCandidate([0, 1, 0], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::Planned)
            ->and(gapSlotsFirstChooser(tieBreaks: false)->opening(chooserCandidate([1, 2, 2]), chooserCandidate([1, 1, 0], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::Planned);
    });

    it('makes the first choice on a ranking as every other choice', function (): void {
        $chooser = CandidateChooser::onRanking(chooserFigures());

        expect($chooser->opening(chooserCandidate([1, 2]), chooserCandidate([1, 1], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::RoundLayout)
            ->and($chooser->opening(chooserCandidate([1, 1]), chooserCandidate([1, 1], madeBy: Producer::RoundLayout))->madeBy)->toBe(Producer::Planned);
    });

    it('always takes the search for fewer gap slots with gap slots first, and turns nothing down', function (): void {
        $before = chooserCandidate([0, 0, 0]);
        $after = chooserCandidate([3, 3, 3], madeBy: Producer::GapSearch);

        expect(gapSlotsFirstChooser()->afterSearch($before, $after))->toBe([$after, null])
            ->and(CandidateChooser::onRanking(chooserFigures(), searchMustWin: false)->afterSearch($before, $after))->toBe([$after, null]);
    });

    it('takes the search for fewer gap slots on a ranking only where it wins, and returns the other as turned down', function (): void {
        $chooser = CandidateChooser::onRanking(chooserFigures());
        $before = chooserCandidate([2, 1]);
        $better = chooserCandidate([1, 5], madeBy: Producer::GapSearch);
        $worse = chooserCandidate([1, 5], madeBy: Producer::GapSearch);
        $holderOfWorse = chooserCandidate([0, 9]);
        $tied = new Candidate([0 => [2, 7], 1 => [1, 7]], [], Producer::GapSearch);
        $same = new Candidate($before->positions, $before->left, Producer::GapSearch);

        expect($chooser->afterSearch($before, $better))->toBe([$better, $before])
            ->and($chooser->afterSearch($holderOfWorse, $worse))->toBe([$holderOfWorse, $worse])
            // A tie keeps the schedule in hand; the same schedule is not turned down at all
            ->and($chooser->afterSearch($before, $tied))->toBe([$before, $tied])
            ->and($chooser->afterSearch($before, $same))->toBe([$before, null]);
    });

    it('takes the search for the schedule in hand where it lists the same positions and events left out in another order', function (): void {
        $chooser = CandidateChooser::onRanking(chooserFigures());
        $before = new Candidate([0 => [2, 0], 1 => [1, 1], 2 => [3, 2]], [7, 9], Producer::Planned);
        $unsorted = new Candidate([2 => [3, 2], 0 => [2, 0], 1 => [1, 1]], [9, 7], Producer::GapSearch);
        $unsortedBefore = new Candidate($unsorted->positions, [9, 7], Producer::Planned);
        $sortedAfter = new Candidate($before->positions, [7, 9], Producer::GapSearch);

        // The same schedule however either lists it: nothing is turned down
        expect($chooser->afterSearch($before, $unsorted))->toBe([$before, null])
            ->and($chooser->afterSearch($unsortedBefore, $sortedAfter))->toBe([$unsortedBefore, null])
            // Another position, or another event left out, is another schedule
            ->and($chooser->afterSearch($before, new Candidate([2 => [3, 2], 0 => [2, 0], 1 => [1, 2]], [9, 7], Producer::GapSearch))[1])->not->toBeNull()
            ->and($chooser->afterSearch($before, new Candidate($unsorted->positions, [9, 8], Producer::GapSearch))[1])->not->toBeNull();
    });

    it('tells the same schedule from another on each of its two lists alone, and on what each position holds', function (): void {
        $chooser = CandidateChooser::onRanking(chooserFigures());
        // Sessions all 1, so that a listing order changes none of the figures
        $before = new Candidate([0 => [1, 0], 1 => [1, 1]], [2, 3], Producer::Planned);
        $nothingPlaced = new Candidate([], [3, 1, 2], Producer::Planned);

        // Only the events left out in another order, only the positions in
        // another order, and nothing placed at all: the same schedule
        expect($chooser->afterSearch($before, new Candidate($before->positions, [3, 2], Producer::GapSearch)))->toBe([$before, null])
            ->and($chooser->afterSearch($before, new Candidate([1 => [1, 1], 0 => [1, 0]], [2, 3], Producer::GapSearch)))->toBe([$before, null])
            ->and($chooser->afterSearch($nothingPlaced, new Candidate([], [1, 2, 3], Producer::GapSearch)))->toBe([$nothingPlaced, null]);

        // Two events that trade positions, a position with its session and
        // slot the other way round, and an event placed in one and left out
        // in the other: another schedule, turned down where it ties and taken
        // where it ranks better
        $traded = new Candidate([0 => [1, 1], 1 => [1, 0]], [2, 3], Producer::GapSearch);
        $turned = new Candidate([0 => [0, 1], 1 => [1, 1]], [2, 3], Producer::GapSearch);
        $swappedOut = new Candidate([0 => [1, 0], 2 => [1, 1]], [1, 3], Producer::GapSearch);
        expect($chooser->afterSearch($before, $traded))->toBe([$before, $traded])
            ->and($chooser->afterSearch($before, $turned))->toBe([$turned, $before])
            ->and($chooser->afterSearch($before, $swappedOut))->toBe([$before, $swappedOut]);
    });

    it('keeps nothing aside where the search found the schedule in hand listed in another order', function (): void {
        $chooser = CandidateChooser::onRanking(chooserFigures());
        $before = new Candidate([0 => [1, 0], 1 => [1, 1]], [], Producer::Planned);

        [$kept, $turnedDown] = $chooser->afterSearch($before, new Candidate([1 => [1, 1], 0 => [1, 0]], [], Producer::GapSearch));
        $chooser->setAside($turnedDown);

        expect($kept)->toBe($before)
            ->and($chooser->turnedDown())->toBe([]);

        // Another schedule that ties is kept aside, in ascending event order
        [, $turnedDown] = $chooser->afterSearch($before, new Candidate([1 => [1, 0], 0 => [1, 1]], [], Producer::GapSearch));
        $chooser->setAside($turnedDown);

        expect($chooser->turnedDown())->toEqual([new Candidate([0 => [1, 1], 1 => [1, 0]], [], Producer::GapSearch)]);
    });

    it('keeps aside only the schedules that place every event, in the order they were turned down, by event', function (): void {
        $chooser = CandidateChooser::onRanking(chooserFigures());
        $first = new Candidate([2 => [0, 1], 0 => [0, 0]], [], Producer::GapSearch);

        $chooser->setAside($first);
        $chooser->setAside(null);
        $chooser->setAside(chooserCandidate([1, 1], left: 1));
        $chooser->setAside(chooserCandidate([3], madeBy: Producer::FreePositionLayout));

        expect($chooser->turnedDown())->toEqual([
            new Candidate([0 => [0, 0], 2 => [0, 1]], [], Producer::GapSearch),
            chooserCandidate([3], madeBy: Producer::FreePositionLayout),
        ])
            ->and(array_keys($chooser->turnedDown()[0]->positions))->toBe([0, 2]);
    });

    it('says when nothing can beat a candidate, and when a ranking finds anything to gain on it', function (): void {
        $ranking = CandidateChooser::onRanking(chooserFigures());

        expect($ranking->cannotBeBeaten(chooserCandidate([0, 0])))->toBeTrue()
            ->and($ranking->cannotBeBeaten(chooserCandidate([0, 1])))->toBeFalse()
            ->and($ranking->cannotBeBeaten(chooserCandidate([0, 0], left: 1)))->toBeFalse()
            ->and($ranking->ranksAboveZero(chooserCandidate([0, 0])))->toBeFalse()
            ->and($ranking->ranksAboveZero(chooserCandidate([0, 1])))->toBeTrue()
            // With gap slots first the caller counts the gap slots itself
            ->and(gapSlotsFirstChooser()->ranksAboveZero(chooserCandidate([1, 1, 1])))->toBeFalse();
    });

    it('says when only late starts are left to gain, where they decide nothing', function (): void {
        $chooser = gapSlotsFirstChooser();

        expect($chooser->onlyLateStartsToGain(chooserCandidate([0, 4, 4])))->toBeTrue()
            ->and($chooser->onlyLateStartsToGain(chooserCandidate([1, 0, 0])))->toBeFalse()
            ->and($chooser->onlyLateStartsToGain(chooserCandidate([0, 0, 0], left: 1)))->toBeFalse()
            // Where late starts break ties, a schedule made for them is chosen like any other
            ->and(gapSlotsFirstChooser(lateStarts: true)->onlyLateStartsToGain(chooserCandidate([0, 4, 4])))->toBeFalse()
            ->and(CandidateChooser::onRanking(chooserFigures())->onlyLateStartsToGain(chooserCandidate([0, 0])))->toBeFalse();
    });

    it('polishes the chosen schedule and every one kept aside, and takes one kept aside only where it then ranks better', function (): void {
        $chooser = CandidateChooser::onRanking(chooserFigures());
        // The polish lowers every figure of a schedule by one, down to zero
        $polished = [];
        $polish = static function (array $positions, array $left) use (&$polished): array {
            $polished[] = [$positions, $left];

            return array_map(static fn(array $position): array => [max(0, $position[0] - 1), $position[1]], $positions);
        };

        // Kept aside: one that is the chosen schedule, one worse, one better
        // once polished, one as good as that, and the better one again
        $chosen = chooserCandidate([3, 3], madeBy: Producer::ParticipantOrder);
        $chooser->setAside(chooserCandidate([3, 3], madeBy: Producer::GapSearch));
        $chooser->setAside(chooserCandidate([4, 4], madeBy: Producer::GapSearch));
        $chooser->setAside(chooserCandidate([2, 9], madeBy: Producer::GapSearch));
        $asGood = new Candidate([0 => [2, 5], 1 => [9, 5]], [], Producer::FreePositionLayout);
        $chooser->setAside($asGood);
        $chooser->setAside(chooserCandidate([2, 9], madeBy: Producer::GapSearch));

        [$winner, $fromAside] = $chooser->afterPolish($chosen, $polish);

        expect($fromAside)->toBeTrue()
            ->and($winner)->toEqual(new Candidate(chooserCandidate([1, 8])->positions, [], Producer::Polish))
            // The chosen schedule, then each one kept aside but the one that
            // is the chosen schedule and the one tried already
            ->and(array_column($polished, 0))->toBe([
                chooserCandidate([3, 3])->positions,
                chooserCandidate([4, 4])->positions,
                chooserCandidate([2, 9])->positions,
                $asGood->positions,
            ]);
    });

    it('keeps the chosen schedule, polished with its events left out, where nothing kept aside ranks better', function (): void {
        $chooser = CandidateChooser::onRanking(chooserFigures());
        $calls = [];
        $polish = static function (array $positions, array $left) use (&$calls): array {
            $calls[] = $left;

            return $positions;
        };
        $chosen = chooserCandidate([1, 1], left: 2, madeBy: Producer::HeldInPlace);
        $chooser->setAside(chooserCandidate([5, 5]));

        [$winner, $fromAside] = $chooser->afterPolish($chosen, $polish);

        // One event left out outweighs every figure of a schedule that places them all
        expect($fromAside)->toBeTrue()
            ->and($calls)->toBe([[100, 101], []]);

        $calls = [];
        $chooser = CandidateChooser::onRanking(chooserFigures());
        $chooser->setAside(chooserCandidate([5, 5]));
        [$winner, $fromAside] = $chooser->afterPolish(chooserCandidate([1, 1], madeBy: Producer::HeldInPlace), $polish);

        expect($fromAside)->toBeFalse()
            ->and($winner->positions)->toBe(chooserCandidate([1, 1])->positions)
            ->and($calls)->toBe([[], []]);
    });
});

describe('Producers', function (): void {
    it('runs every producer, or every one but those switched off, and always the planned schedule', function (): void {
        $off = Producers::allBut(Producer::GapSearch, Producer::Planned, Producer::Polish);

        expect(array_filter(Producer::cases(), Producers::all()->runs(...)))->toBe(Producer::cases())
            ->and($off->runs(Producer::GapSearch))->toBeFalse()
            ->and($off->runs(Producer::Polish))->toBeFalse()
            ->and($off->runs(Producer::Planned))->toBeTrue()
            ->and($off->runs(Producer::ScrambledOrder))->toBeTrue();
    });
});
