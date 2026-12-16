<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Stage;

use MissionGaming\Tactician\DTO\Participant;
use MissionGaming\Tactician\DTO\Result;
use MissionGaming\Tactician\Exceptions\InvalidConfigurationException;
use MissionGaming\Tactician\Standings\Adjustment;
use MissionGaming\Tactician\Standings\EntryOrder;
use MissionGaming\Tactician\Standings\RankingStrategyWithByeValue;
use MissionGaming\Tactician\Standings\Standings;
use MissionGaming\Tactician\Standings\StandingsCalculator;

/**
 * The one place the table of a stage is assembled: the ordered list it
 * covers, what a bye is credited with, and the table itself.
 *
 * Every engine builds its tables here, and StageOutcome puts the table it
 * is given in the order of its entrant list here. The rules are the ADRs'
 * and are only held here:
 *
 * - Where results do not decide an order, the position in the entrant
 *   list does, and a participant with no position follows in the order of
 *   its ID (docs/adr/0004-position-decides-where-results-do-not.md).
 *   Two lists exist. A bracket and a league keep a withdrawn entrant in
 *   the place it had (entrantsThenOthers()); a Swiss stage puts the
 *   withdrawn after the active participants (activeThenWithdrawn()).
 * - A bye is credited with what the ranking strategy says it is worth,
 *   once for each leg of the tie it stands for, and with nothing under a
 *   strategy that does not say (creditsPerBye(): ADR 0009, 0014, 0019). A
 *   league rest is credited with nothing under every strategy (ADR 0017),
 *   so a league passes 0 and does not ask.
 * - The table is one call of StandingsCalculator::calculateWith(), given
 *   the tiers where a bracket has them, followed by
 *   Standings::withTiedSetsOrderedBy() with the same list (calculate()).
 *
 * @internal Not public API: the engines and StageOutcome share it, and its
 *           methods carry no compatibility guarantee.
 */
final class StageTable
{
    /**
     * The list of a stage whose withdrawn entrants keep their place: the
     * entrant list of the state (StageState::getEntrants()), then every
     * other participant the state has seen, in the order of their IDs (the
     * total order the standings calculator falls back on,
     * EntryOrder::compareIds()). The others are the participants the
     * entrant list does not name, such as one given an adjustment who
     * withdrew before the draw. The list is the same whatever order the
     * recorded events, results and adjustments are in.
     *
     * The list of a bracket and of a league.
     *
     * @return list<Participant>
     */
    public static function entrantsThenOthers(StageState $state): array
    {
        $entrants = $state->getEntrants();

        return [...$entrants, ...self::othersInIdOrder($state, $entrants)];
    }

    /**
     * The list of a stage whose withdrawn participants lose their place:
     * the active participants in the order of the state's list
     * (StageState::getParticipants()), then every other participant the
     * state has seen, the withdrawn, in the order of their IDs
     * (EntryOrder::compareIds()). The list is the same whatever order the
     * recorded events, results and adjustments are in.
     *
     * The list of a Swiss stage, and the entrant list of its outcome.
     *
     * @return list<Participant>
     */
    public static function activeThenWithdrawn(StageState $state): array
    {
        $active = array_values($state->getParticipants());

        return [...$active, ...self::othersInIdOrder($state, $active)];
    }

    /**
     * How many times a table credits each bye with the value of a bye:
     * once for each leg of the tie the bye stands for where the
     * calculator's ranking strategy says what a bye is worth
     * (RankingStrategyWithByeValue), and no times where it does not, so
     * that the bye is counted (StandingEntry::getByes()) and adds nothing
     * (StandingsCalculator::calculateWith()).
     *
     * @param int $legs The legs of the tie a bye stands for: 1 in a Swiss stage, the legs of a tie
     *                  in a bracket
     */
    public static function creditsPerBye(StandingsCalculator $calculator, int $legs = 1): int
    {
        return $calculator->getRankingStrategy() instanceof RankingStrategyWithByeValue ? $legs : 0;
    }

    /**
     * The table of a stage: the calculator's table of the participants of
     * the list (StandingsCalculator::calculateWith()), with the entries
     * that results leave level in the order of that list
     * (Standings::withTiedSetsOrderedBy()).
     *
     * @param array<Participant> $list The participants of the table in the order that decides
     *                                 where results do not (entrantsThenOthers() or
     *                                 activeThenWithdrawn())
     * @param array<Result> $results The results the records are computed from
     * @param array<int|string, int> $byes Bye counts keyed by participant ID
     * @param array<Adjustment> $adjustments The adjustments in the ranking values
     * @param int $creditsPerBye How many times each bye is credited (creditsPerBye(), or 0 for
     *                           a league rest)
     * @param array<int|string, int> $tiers The tier of each participant by ID; empty for a table
     *                                      without tiers
     *
     * @throws InvalidConfigurationException When there is a bye to credit with a value
     *                                       ($creditsPerBye above 0) and the ranking strategy does
     *                                       not say what a bye is worth, which creditsPerBye()
     *                                       never asks for
     */
    public static function calculate(
        StandingsCalculator $calculator,
        array $list,
        array $results,
        array $byes,
        array $adjustments,
        int $creditsPerBye,
        array $tiers = []
    ): Standings {
        return $calculator
            ->calculateWith($list, $results, $byes, $adjustments, $creditsPerBye, $tiers)
            ->withTiedSetsOrderedBy($list);
    }

    /**
     * The table with the entries of each tied set in the order of an
     * entrant list (Standings::withTiedSetsOrderedBy()), or the table as
     * given where there is no list: it then keeps the calculator's own
     * fallback order (seed, then participant ID).
     *
     * @param array<Participant> $entrants The entrant list, position 1 first; empty for none
     */
    public static function orderedBy(Standings $standings, array $entrants): Standings
    {
        return $entrants === [] ? $standings : $standings->withTiedSetsOrderedBy($entrants);
    }

    /**
     * Every participant the state has seen that the list does not name,
     * in the order of their IDs.
     *
     * @param list<Participant> $listed
     * @return list<Participant>
     */
    private static function othersInIdOrder(StageState $state, array $listed): array
    {
        $ids = [];
        foreach ($listed as $participant) {
            $ids[$participant->getId()] = true;
        }

        $others = array_values(array_filter(
            $state->getAllSeenParticipants(),
            static fn(Participant $participant): bool => !isset($ids[$participant->getId()])
        ));
        usort(
            $others,
            static fn(Participant $first, Participant $second): int => EntryOrder::compareIds($first->getId(), $second->getId())
        );

        return $others;
    }
}
