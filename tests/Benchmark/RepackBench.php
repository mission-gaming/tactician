<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Tests\Benchmark;

use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\Exceptions\RepackViolationsException;
use MissionGaming\Tactician\Repack\MovableEvent;
use MissionGaming\Tactician\Repack\PinnedEvent;
use MissionGaming\Tactician\Repack\RepackObjective;
use MissionGaming\Tactician\Repack\RepackOptions;
use MissionGaming\Tactician\Repack\RepackRequest;
use MissionGaming\Tactician\Repack\ScheduleRepacker;
use MissionGaming\Tactician\Repack\SessionGrid;
use Random\Engine\Mt19937;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use RuntimeException;

/**
 * Schedule repack of a complete single round robin, at the two field sizes
 * the acceptance of the benchmark suite names: 24 participants (276 events)
 * and 40 (780).
 *
 * Each size is measured on two grids. The even grid has sessions of four
 * slots at half the field per slot, with a couple of sessions more than the
 * events need. The uneven grid is nearer to a real season: sessions of four,
 * five and six slots by turns, and some events pinned where they are. All
 * run with the default step budget, which several of them use up: these
 * measure what a caller waits for, not the best case.
 *
 * Two shapes more measure paths that the others do not reach: seasons with
 * their first rounds pinned in order, with and without a list of objectives
 * ranked ahead of gap slots, and a round robin whose pins are scattered on
 * a grid with no position to spare.
 *
 * Run with `composer bench`. RoundRobinBench says how the classes and the
 * tool that runs them are kept apart.
 */
final class RepackBench
{
    /** @var array<string, RepackRequest> */
    private array $requests;

    /**
     * @throws InvalidConfigurationException
     */
    public function __construct()
    {
        $this->requests = [
            'even 24' => self::request(24, uneven: false),
            'uneven 24' => self::request(24, uneven: true),
            'even 40' => self::request(40, uneven: false),
            'uneven 40' => self::request(40, uneven: true),
            'season 36' => self::seasonWithLeadingRoundsPinned(36),
            'season 40' => self::seasonWithLeadingRoundsPinned(40, slots: 4, playedOneIn: 5),
            'season 36 ranked' => self::seasonWithLeadingRoundsPinned(36, options: new RepackOptions(objectives: [
                RepackObjective::FewestLoneParticipantSessions,
                RepackObjective::FewestIdleSessions,
                RepackObjective::FewestGapSlots,
            ])),
            'scattered 30' => self::roundRobinWithScatteredPins(30, slots: 4, pinnedPerMille: 400, seed: 7),
        ];
    }

    /**
     * The season of 36 of bench36TwoLegsWithLeadingRoundsPinned(), with a
     * list that ranks lone participant-sessions and idle sessions ahead of
     * gap slots. On this request the floor of the list makes a choice the
     * repack with no objective does not, so that repack is made as well and
     * the better of the two returned (decision 104 of the design note,
     * #293): the request costs the objectives' steps and a second repack.
     *
     * @throws InvalidConfigurationException
     * @throws RepackViolationsException
     * @throws RuntimeException When the benchmark did not produce what it measures
     */
    public function bench36TwoLegsWithLeadingRoundsPinnedAndObjectivesAheadOfGapSlots(): void
    {
        $this->repack('season 36 ranked');
    }

    /**
     * A single round robin of 30 with two events in five pinned at
     * scattered legal positions, on sessions of four slots and exactly as
     * many positions as it has rounds. On this request the last placement
     * step ends its moves short of its ceiling and makes them again with
     * short paths (decision 101 of the design note, #287): it measures the
     * shape that takes several times as long as in 0.2.3.
     *
     * @throws InvalidConfigurationException
     * @throws RepackViolationsException
     * @throws RuntimeException When the benchmark did not produce what it measures
     */
    public function bench30WithScatteredPinsAndNoPositionToSpare(): void
    {
        $this->repack('scattered 30');
    }

    /**
     * A season of 40 in two legs on sessions of four slots, a fifth of its
     * rounds played and pinned in order. The rounds left over are part of
     * the first leg and the whole second, which no simple layout lays
     * whole, and every schedule a repack made of it took the search a
     * long way: the packing of the planned schedule spent the whole first
     * budget, and the repack took about a second where release 0.2.3 took
     * some 20 milliseconds. Its outcome is the rounds laid on the positions
     * an event can take, which are now laid first (#242).
     *
     * @throws InvalidConfigurationException
     * @throws RepackViolationsException
     * @throws RuntimeException When the benchmark did not produce what it measures
     */
    public function bench40TwoLegsWithAFifthOfRoundsPinned(): void
    {
        $this->repack('season 40');
    }

    /**
     * A season in progress: a double round robin of 36 on sessions of
     * three slots, its first half of rounds played and pinned in order,
     * the rest movable. It is the common shape of a repack request, and
     * the shape on which the packer used to spend the whole of its first
     * budget (#242).
     *
     * @throws InvalidConfigurationException
     * @throws RepackViolationsException
     * @throws RuntimeException When the benchmark did not produce what it measures
     */
    public function bench36TwoLegsWithLeadingRoundsPinned(): void
    {
        $this->repack('season 36');
    }

    /**
     * @throws InvalidConfigurationException
     * @throws RepackViolationsException
     * @throws RuntimeException When the benchmark did not produce what it measures
     */
    public function bench24OnEvenSessions(): void
    {
        $this->repack('even 24');
    }

    /**
     * @throws InvalidConfigurationException
     * @throws RepackViolationsException
     * @throws RuntimeException When the benchmark did not produce what it measures
     */
    public function bench24OnUnevenSessionsWithPins(): void
    {
        $this->repack('uneven 24');
    }

    /**
     * @throws InvalidConfigurationException
     * @throws RepackViolationsException
     * @throws RuntimeException When the benchmark did not produce what it measures
     */
    public function bench40OnEvenSessions(): void
    {
        $this->repack('even 40');
    }

    /**
     * @throws InvalidConfigurationException
     * @throws RepackViolationsException
     * @throws RuntimeException When the benchmark did not produce what it measures
     */
    public function bench40OnUnevenSessionsWithPins(): void
    {
        $this->repack('uneven 40');
    }

    /**
     * @throws InvalidConfigurationException
     * @throws RepackViolationsException
     * @throws RuntimeException When an event is neither assigned nor reported unplaced
     */
    private function repack(string $name): void
    {
        $request = $this->requests[$name];
        $outcome = new ScheduleRepacker()->repack($request);

        if (count($outcome->getAssignments()) + count($outcome->getUnplaced()) !== count($request->getMovableEvents())) {
            throw new RuntimeException("The benchmark did not account for every movable event of the {$name} request.");
        }
    }

    /**
     * A complete single round robin of the field, shuffled with a fixed
     * seed so that the events do not arrive round by round.
     *
     * @throws InvalidConfigurationException
     */
    private static function request(int $size, bool $uneven): RepackRequest
    {
        $participants = [];
        for ($i = 1; $i <= $size; ++$i) {
            $participants[] = new Participant(sprintf('p%02d', $i), "Participant {$i}");
        }

        $pairs = [];
        for ($a = 0; $a < $size; ++$a) {
            for ($b = $a + 1; $b < $size; ++$b) {
                $pairs[] = [$a, $b];
            }
        }
        $pairs = new Randomizer(new Mt19937($size))->shuffleArray($pairs);

        // Half the field can play at once. The even grid has two sessions
        // more than the events fill; the uneven one a fifth more room.
        $capacity = intdiv($size, 2);
        $roomNeeded = $uneven ? intdiv(count($pairs) * 6, 5) : count($pairs) + 2 * 4 * $capacity;
        $slotsBySession = [];
        for ($room = 0; $room < $roomNeeded; $room += $slots * $capacity) {
            $slots = $uneven ? 4 + count($slotsBySession) % 3 : 4;
            $slotsBySession[] = $slots;
        }
        $grid = SessionGrid::shapeOnly(count($slotsBySession), 4, $slotsBySession, $capacity);

        // On the uneven grid, one event in every 78 stays where it is: a
        // different session and slot each time, so no participant is pinned
        // twice at one position.
        $pinEvery = $uneven ? 78 : 0;
        $movable = [];
        $pinned = [];
        foreach ($pairs as $index => [$a, $b]) {
            $id = sprintf('e%04d', $index);
            if ($pinEvery > 0 && $index % $pinEvery === 0) {
                $session = count($pinned) % count($slotsBySession);
                $pinned[] = new PinnedEvent($id, $participants[$a], $participants[$b], $session, count($pinned) % $slotsBySession[$session]);
            } else {
                $movable[] = new MovableEvent($id, $participants[$a], $participants[$b]);
            }
        }

        return new RepackRequest($movable, $pinned, $grid);
    }

    /**
     * A double round robin of the field by the circle method, one round to
     * a slot on sessions of three slots (or as many as given), half the
     * field to a slot. The first half of the rounds (or one in as many as
     * given) stays where it was played; the rest is movable with no
     * position of its own. The repack runs on the options given.
     *
     * @throws InvalidConfigurationException
     */
    private static function seasonWithLeadingRoundsPinned(
        int $size,
        int $slots = 3,
        int $playedOneIn = 2,
        RepackOptions $options = new RepackOptions()
    ): RepackRequest {
        $participants = [];
        for ($i = 1; $i <= $size; ++$i) {
            $participants[] = new Participant(sprintf('p%02d', $i), "Participant {$i}");
        }

        $ids = range(0, $size - 1);
        $rounds = [];
        for ($round = 0; $round < $size - 1; ++$round) {
            $pairs = [];
            for ($k = 0; $k < intdiv($size, 2); ++$k) {
                $pairs[] = [$ids[$k], $ids[$size - 1 - $k]];
            }
            $rounds[] = $pairs;
            $last = array_pop($ids);
            array_splice($ids, 1, 0, [$last]);
        }
        $rounds = [...$rounds, ...array_map(
            static fn(array $pairs): array => array_map(static fn(array $pair): array => [$pair[1], $pair[0]], $pairs),
            $rounds
        )];

        $played = intdiv(count($rounds), $playedOneIn);
        $movable = [];
        $pinned = [];
        foreach ($rounds as $round => $pairs) {
            foreach ($pairs as $index => [$a, $b]) {
                $id = sprintf('r%02d-%02d', $round, $index);
                if ($round < $played) {
                    $pinned[] = new PinnedEvent($id, $participants[$a], $participants[$b], intdiv($round, $slots), $round % $slots);
                } else {
                    $movable[] = new MovableEvent($id, $participants[$a], $participants[$b]);
                }
            }
        }
        $sessions = intdiv(count($rounds) + $slots - 1, $slots);

        return new RepackRequest($movable, $pinned, SessionGrid::shapeOnly($sessions, $slots, [], intdiv($size, 2)), $options);
    }

    /**
     * A single round robin of the field by the circle method, shuffled with
     * a fixed seed, on a grid of exactly as many positions as it has rounds
     * (the last session shorter where the slots do not divide them), half
     * the field to a slot. The first of the shuffled events, as many per
     * thousand as given, are pinned each at a position drawn from those
     * where it is legal: room left, and neither participant there already.
     * Every other event is movable with no position of its own.
     *
     * @throws InvalidConfigurationException
     */
    private static function roundRobinWithScatteredPins(int $size, int $slots, int $pinnedPerMille, int $seed): RepackRequest
    {
        $random = new Randomizer(new Xoshiro256StarStar($seed));

        $participants = [];
        for ($i = 1; $i <= $size; ++$i) {
            $participants[] = new Participant(sprintf('p%02d', $i), "Participant {$i}");
        }

        $pairs = [];
        $seats = range(0, $size - 1);
        for ($round = 0; $round < $size - 1; ++$round) {
            for ($k = 0; $k < intdiv($size, 2); ++$k) {
                $pairs[] = [$seats[$k], $seats[$size - 1 - $k]];
            }
            array_splice($seats, 1, 0, [array_pop($seats)]);
        }
        $pairs = $random->shuffleArray($pairs);

        $positionCount = $size - 1;
        $sessions = intdiv($positionCount + $slots - 1, $slots);
        $slotsBySession = $positionCount % $slots === 0 ? [] : [$sessions - 1 => $positionCount % $slots];
        $capacity = intdiv($size, 2);
        $positions = [];
        for ($session = 0; $session < $sessions; ++$session) {
            for ($slot = 0; $slot < ($slotsBySession[$session] ?? $slots); ++$slot) {
                $positions[] = [$session, $slot];
            }
        }

        $toPin = intdiv(count($pairs) * $pinnedPerMille, 1000);
        $room = array_fill(0, count($positions), $capacity);
        $busy = [];
        $movable = [];
        $pinned = [];
        foreach ($pairs as $index => [$a, $b]) {
            $id = sprintf('e%04d', $index);
            $legal = [];
            if ($index < $toPin) {
                foreach (array_keys($positions) as $position) {
                    if ($room[$position] > 0 && !isset($busy[$position][$a]) && !isset($busy[$position][$b])) {
                        $legal[] = $position;
                    }
                }
            }
            if ($legal === []) {
                $movable[] = new MovableEvent($id, $participants[$a], $participants[$b]);

                continue;
            }
            $position = $legal[$random->getInt(0, count($legal) - 1)];
            --$room[$position];
            $busy[$position][$a] = true;
            $busy[$position][$b] = true;
            $pinned[] = new PinnedEvent($id, $participants[$a], $participants[$b], $positions[$position][0], $positions[$position][1]);
        }

        return new RepackRequest($movable, $pinned, SessionGrid::shapeOnly($sessions, $slots, $slotsBySession, $capacity));
    }
}
