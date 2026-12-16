# Roadmap

What the library does today, release by release, what is known to be limited,
and what has been set aside. The entries of each release are in the
[changelog](../CHANGELOG.md); this file does not repeat them. Planned work is
in the [GitHub milestones](https://github.com/mission-gaming/tactician/milestones):
see [What is next](#what-is-next).

## What has shipped

| Release | Date | What it brought |
|---------|------|-----------------|
| 0.1.0 | 2026-07-04 | The first published release, with all five phases below |
| 0.1.1 | 2026-07-04 | A correction to `composer.json`; no code change |
| 0.2.0 | 2026-08-11 | [Schedule repacking](#schedule-repacking-020) |
| 0.2.1 | 2026-10-06 | No change in library behaviour: a smaller installed package, the versioning policy, executed documentation and pinned output |
| 0.2.2 | 2026-10-09 | The additions under [0.2.2](#022), and fixes to output that was broken |
| 0.2.3 | 2026-10-13 | No additions: three fixes to repack output that was broken ([placement fixes](design/schedule-repack.md#placement-fixes-023)) |
| 0.3.0 | 2026-11-03 | PHP 8.4; the additions under [0.3.0](#030), breaking changes with migration notes, and fixes to output that was broken |
| 0.4.0 | 2026-11-30 | The additions under [0.4.0](#040), breaking changes with migration notes, and fixes to output that was broken |

The work before 0.1.0 was planned in five phases. All five were complete in
0.1.0, and the names are kept because the design notes refer to them.

### Phase 1: Round robin core (0.1.0)
- Round-robin scheduler using the circle method, with roles that alternate by round (the split is bounded, not equal: see [Known limitations](#known-limitations))
- Immutable value objects for participants, events, rounds and results, and an iterable schedule
- Constraints as hard filters, built with a fluent builder: rounds between repeat meetings, seed protection, consecutive roles, role balance, metadata rules, and custom predicates
- Validation of every generated schedule against its plan, and failure with diagnostics instead of a partial schedule
- Retry over rotated participant orderings when constraints reject a schedule
- Multi-leg schedules with leg strategies (mirrored, repeated, shuffled) and first-class byes

### Phase 2: Additional algorithms (0.1.0)
- Swiss pairing engine: standings-aware Monrad pairing with repeat avoidance, bye rotation (a bye counts as a win in the pairing order), role balancing, and withdrawals
- Single and double elimination brackets: fold seeding by list position, byes, round labels, losers bracket, and optional grand-final reset
- Group stages as a composition: serpentine pools, per-pool standings, and qualification across pools
- Results, standings, and tiebreakers: a win/draw/loss ranking (3/1/0 and 1/½/0 presets) with wins, Buchholz and Sonneborn–Berger tiebreakers (more in [0.3.0](#030))
- JSON round-tripping for schedules, events, and participants

### Phase 3: Algorithm-neutral core (0.1.0)
- `StagePlan`: the shape of a stage declared by the algorithm and read by validation, diagnostics and constraints
- Typed per-algorithm options, constructible from plain data, and `RankingStrategy` with `WinDrawLossRanking`
- One results-driven interface for the engines (`StageEngineInterface`) with a serializable `StageState`, `RoundPairing` and `StageOutcome`
- Progression, pools, and brackets as compositions: `ProgressionSelector` with `RankRangeSelector`/`MatchOutcomeSelector`, `CompositionValidator`, `PoolDistributor`, pooled `StageOutcome::combining()`, and two-legged ties decided app-side and recorded as `tie_winner` result metadata (since 0.3.0 the decider of a result, `DTO\Decider`, and the metadata is deprecated)

Design note: [phase-3-algorithm-neutral-core.md](design/phase-3-algorithm-neutral-core.md)

### Phase 4: Timeline assignment (0.1.0)
- Slot-based time assignment, round-aligned or staggered, from one declarative slot model (`TimelineDefinition`, `TimelineAssigner`, serializable `ScheduledEvent`/`ScheduledSchedule`), with start times in UTC and a bridge for results-driven stages (`assignRound()`)
- Time-aware validation after assignment (`TimelineRule` with `MinimumRestRule` and `BlackoutRule`)
- Named resources: concurrent start times per slot, each scheduled event carrying its resource
- Scope: mechanism only. Slot patterns in, timestamped events out; config parsing, persistence, and notification policy stay application-side

Design note: [timeline-assignment.md](design/timeline-assignment.md)

### Phase 5: Advanced features (0.1.0)
- Quality metrics, a weighted `ScheduleScorer`, and best-of-N `ScheduleOptimizer` ([schedule-quality.md](design/schedule-quality.md))
- Opt-in backtracking generation for constraint sets the rotations cannot satisfy ([backtracking-generation.md](design/backtracking-generation.md))
- Constraint attribution on generation failures, by probing ([diagnostics-attribution.md](design/diagnostics-attribution.md))
- Integration guides for Symfony and Laravel in [`integrations/`](integrations/), and the framework-free request-cycle pattern as a runnable example. The test suite does not execute the guides' framework code; their library usage is quoted from runnable examples (11, 15, 19, 23 and 24) and checked by `tests/Feature/IntegrationGuidesTest.php`

### Schedule repacking (0.2.0)
- `ScheduleRepacker` assigns existing movable events to `(session, slot)` positions on a declarative `SessionGrid`, around pinned events that may not move, with no participant double-booked and each participant's events within a session back to back where possible
- Infeasibility is reported as data: `RepackOutcome` carries itemised violations instead of throwing, the one sanctioned exception to the loud-failure rule; `RepackOptions(throwOnViolations: true)` opts back into throwing

Design note: [schedule-repack.md](design/schedule-repack.md)

### 0.2.2

The changelog's `0.2.2` section has the detail and the output changes.

- **Pot draws** (`PotDrawScheduler`, `PotDrawOptions`, `PotDrawPlan`): pairings drawn up front from seeded pots. Experimental
- **Balanced role assignment** for round robin, opt-in in 0.2.2; since 0.3.0 the default is balanced where possible, which falls back to the round-parity roles, with a mark, where it finds no schedule with balanced ones ([role-assignment.md](design/role-assignment.md))
- **Level single-leg elimination events** recorded with a tie winner (`'tie_winner'` metadata; a `DTO\Decider` since 0.3.0)
- **Tied sets**: `Standings::getTiedSets()` reports where only the fallback orders a table
- **Exceptions**: the `TacticianException` marker on every exception the library throws, a reason on every configuration error, and `PinConflictException`
- **Stage state**: `withResultReplaced()`, and an optional engine fingerprint that makes an engine refuse a state another engine or configuration paired
- **Repack**: shape-only grids, position ordinals, unbounded slot capacity, a typed accessor per violation kind, `isBudgetExhausted()`, and `fingerprint()`
- **Stability annotations**: `@api`, `@experimental` or `@internal` on every type, held to the README's lists by a test
- **Cost**: an index behind `SchedulingContext`'s lookups, one failure analysis per failed round robin, and a Swiss round search that skips branches with no pairing; a benchmark suite (`composer bench`)
- **Deprecations**, listed in the [usage guide](USAGE.md#deprecations)

### 0.3.0

The changelog's `0.3.0` section has the detail, the breaking changes with
their migration notes, and the output changes.

- **PHP 8.4** is the floor; every concrete class is `final`, the interfaces being the extension points ([ADR 0022](adr/0022-classes-are-final-and-the-interfaces-are-the-extension-points.md)); `Schedule` is a readonly `IteratorAggregate`
- **Leagues run round by round** (`RoundRobinEngine`) and **stages built from the application's rows** (`StageState::fromHistory()`), with a round recorded when it is paired (`withRoundPaired()`)
- **The bracket view** (`getBracket()`) and the opt-in **third-place tie**
- **Roles balanced where possible** as the round-robin default, with the roles of the first leg searched ([role-assignment.md](design/role-assignment.md))
- **Standings**: the value of a bye set by the ranking strategy, score-difference and scores-for tiebreakers, tiebreakers between the tied participants, tiers, shared ranks, a chain and a calculator from plain data, decisions on level entries, awarded results and adjustments, and the typed decider of a level tie (`DTO\Decider`)
- **Selection across pools** (`BestOfRankSelector`, `BracketQualifiersSelector`, `PoolComparison`) and the yield of a selection
- **Repack**: objectives, the figures of an outcome, and `ShortestGridFinder`
- **Stored data**: a format version on every serialized form, unknown keys refused; typed diagnostics and typed identifiers; the `tie_winner` metadata deprecated

### 0.4.0

The changelog's `0.4.0` section has the detail, the breaking changes with
their migration notes, and the output changes.

- **Repack**: objectives ranked ahead of gap slots (`RepackObjective::FewestGapSlots`), lone participant-sessions as a figure of every outcome and as an objective, more events placed and fewer gap slots on seasons with their first rounds pinned and on requests with scattered pins, and a search for fewer gap slots that stops at a bound no placement goes below
- **Session grids** of up to 200,000 positions, with position lookups that no longer walk the grid
- **Timeline**: the slot times of any round (`getRoundSlotTimes()`), `assignRound()` told the round played before, start times written with their fraction of a second, a declared timezone that is a region or an offset and never an abbreviation, rests and intervals refused where they would wrap round, and assignment linear in its rounds under a relative round interval
- **Brackets**: a round drawn by hand read as drawn ([ADR 0025](adr/0025-a-round-drawn-by-hand-is-read-as-drawn.md)), and only a winners tie its results decided drops its loser ([ADR 0026](adr/0026-only-a-winners-tie-its-results-decided-drops-its-loser.md))
- **Composition**: the yield of a knockout round counted with the byes of the bracket
- **Swiss**: a pre-drawn schedule of a field of odd size gives nobody a second bye
- **Cost**: one failure analysis for a round robin that fails under a factory-built `ConsecutiveRoleConstraint`, each known constraint asked once per role order there, and less bookkeeping in round robin validation, seed protection, the Swiss round search, role streaks and the repack's leftover insertion

### 0.5.0

The changelog's `0.5.0` section has the detail, the breaking change with
its migration note, and the output changes.

- **Repack**: a list with an objective ranked ahead of gap slots never ranks below the same request with no objective, at any budget (it can spend up to twice the steps it could); requests with scattered pins place at least as many events as 0.2.3; a season pinned in order no longer spends its search where nothing is left to gain, and a pinned round closes its position whether or not its slot has places to spare; the first choice of schedule breaks ties on late starts where neither schedule has a gap
- **Internals**: the repack problem, the choice between the schedules a repack makes and its step budget each held in one internal type; the round robin scheduler holds no state of a call, and its role search uses memory in proportion to its events
- **Releases**: each release is benchmarked against the previous tag, with two repack benchmarks for paths no subject reached before

### 0.6.0

The changelog's `0.6.0` section has the detail, the breaking changes with
their migration notes, and the deprecations.

- **Pairwise scope**: every pairwise component refuses an event of more than two participants with the reason `NonPairwiseEvent`, or reports it where its contract reports, and a plan's integrity violations are typed (`Stage\PlanViolation`); events with more participants are a 2.0 goal (#95)
- **Neutral names**: `getStartsAt()` and the serialized key `starts_at` for the start time, and `byPosition()` for the two-position role presets; `getKickoff()`, `hasKickoff()` and `homeAway()` are deprecated and go at 1.0.0
- **Events**: an event holds its participants as a list, so every component reads its roles in the same order
- **Internals**: the table of every stage is assembled in one internal type

## Known limitations

Each is a statement about `main`. The usage guide describes the behaviour
where a link is given.

**Round robin**

- **Greedy generation is the default.** A constraint set that every rotated ordering fails, with every choice of roles the next item describes, throws `IncompleteScheduleException` even when a schedule exists, unless `RoundRobinOptions(backtracking: true)` is set.
- **The roles of the first leg are searched within what the role assignment keeps, and without backtracking in the layouts of the circle method only.** Under the two balanced role assignments (`BalancedRoleAssignment`, and the default, which is balanced where possible) the scheduler looks for another balanced first leg where the constraints reject the one it starts from, in each rotated order it tried. A limit on roles that no balanced first leg keeps in those layouts fails under `BalancedRoleAssignment` without `backtracking: true`, although another way to play the leg might keep it; the default falls back to the round-parity roles if they keep it, and fails as round parity does if they do not. `RoundParityRoleAssignment` states no rule, so under it the roles of the first leg are searched with `backtracking: true` only; the later legs of a shuffled schedule are searched in every case, because their roles are draws ([design note](design/backtracking-generation.md#roles-across-legs)).
- **Role searches are bounded.** A search of the roles of later legs stops after 20,000 rejected roles for a layout, the searches of first-leg roles within a role assignment's rule after 20,000 rejected roles or 200,000 events put to the constraints over all the layouts of a call, and a backtracking search after 200,000 steps; a failure says when a bound stopped it, and then does not say that no roles exist. Under the default, a balanced first leg for two to four mirrored legs under a limit of two same-role events in a row was found for every field of even size from 6 to 20 and for 3, 5, 7, 9 and 11 participants (over two legs, for every field of even size up to 30), and the search stopped at its bound for every field of odd size from 13 up that was measured (to 29 over two legs); a limit of three in a row was found for every field from 3 to 20. A rule that fixes the roles of single pairings is not searched for but solved, whatever the size of the field. With a constraint set that holds a closure, a metadata rule or a class of your own, a search goes back one event at a time unless a role limit of the library explains the rejection, so under `BalancedRoleAssignment` a limit on same-role runs written as a closure, which the library's own constraint has a balanced first leg for, stops at the bound from 12 participants over two mirrored legs, and the later legs of a shuffled schedule under a limit of two same-role events in a row were found for every seed measured up to 24 participants and not for every seed from 30 up. Where only the first leg can repair a schedule under round-parity roles, a backtracking search found two to four repeated legs of up to 24 participants under that limit. Under a limit on the role totals (`RoleBalanceConstraint`, 2 or 3 apart) with round-parity roles it found two repeated legs up to 16 participants and stopped at its budget from 20 up, and three repeated legs under a limit of 3 up to 10 participants; the balanced roles of the default satisfy those limits without a search ([design note](design/backtracking-generation.md#bounds)).
- **The default is not always balanced.** It falls back to the round-parity roles where it finds no schedule with balanced ones, and says so in the schedule's metadata (`RoleFallback`); a caller that does not read the mark does not learn it. Two cases: a rule that itself puts a participant out of balance (one that names a participant first, or second, in more of its events of a leg than half of them rounded up) leaves no balanced leg at all; and a limit on what a participant did before (a streak, a running total) written as a closure or a class of your own is searched for only as far as 4,000 events put to the constraints once the round-parity roles have completed the schedule, because the search of roles cannot reason about such a constraint and goes back one event at a time: enough for a limit of two same-role events in a row over two mirrored legs of 6 and 8 participants, and not from 10 up. For the second, the library's own `ConsecutiveRoleConstraint` and `RoleBalanceConstraint` are searched exactly, and `BalancedRoleAssignment`, named, searches to its bounds and fails where it finds nothing ([usage guide](USAGE.md#balanced-where-possible)).
- **Balanced roles are a property of one leg.** `BalancedRoleAssignment` (and the default, wherever it does not fall back) balances every leg on its own; what the whole schedule adds up to depends on the leg strategy, which keeps its meaning. Mirrored legs alternate, so in a field of even size they are balanced overall for an even number of legs and one apart for an odd number; repeated legs are as many apart as there are legs. Where two mirrored legs meet, the roles it gives repeat a role three times in a row in a field of even size and up to four times in a field of odd size, which is one more than round parity in most fields; a `ConsecutiveRoleConstraint` makes the scheduler look for a balanced first leg that does not ([design note](design/role-assignment.md)).
- **A scheduler that holds a `Randomizer` is not repeatable call by call.** Its second call continues the random sequence. A `ShuffledLegStrategy` that holds one continues its sequence in the same way; built from an integer seed, in code or as `strategy_seed` in plain data, it draws the same roles on every call ([usage guide](USAGE.md#deterministic-randomization)).
- **A league held as a stage state draws its fixtures again on every call.** `RoundRobinEngine` generates the schedule from the entrant list whenever it is asked, so it is built with the same options, constraints and seed for the whole stage: the fingerprint holds the options and the seed, and keeping the constraints the same is the caller's to do. An engine built with other constraints is not refused by the stamp; it is refused only once a round of its schedule would pair a meeting the recorded rounds have already played as often as the league has legs, which can be some rounds later. A round drawn by hand moves no later fixture, so a later round that would pair a meeting it took again is refused, and is the application's to draw by hand too. Each call costs the generation of the whole schedule (about 20 ms at 64 participants over two legs). The fixtures of an entrant who withdraws stay in the draw, await no result and count for nobody; whether they are awarded, or what was played is taken back, is the application's to record ([usage guide](USAGE.md#leagues-run-round-by-round)).

**Constraints**

- **Purity is assumed and not enforced.** A constraint that keeps state, reads a random source or throws gets results that depend on how often and in which order the library asks ([usage guide](USAGE.md#what-a-constraint-may-rely-on)).
- **Constraints have no plain-data form.** Options, selectors, timelines and grids are constructible from arrays; a `ConstraintSet` is built in code. So are tiebreakers and quality metrics.
- **Suggestions in a failure report are generic.** The attribution in the report is probed; the list of suggestions after it is chosen by constraint class.

**Stages, standings and brackets**

- **The entrants a bracket puts out in one round share their places.** The table of an elimination outcome is the bracket placement. A single elimination bracket decides places 3 and 4 only with the opt-in third-place tie ([usage guide](USAGE.md#a-third-place-tie)): without it the two who went out in the semifinals are ordered by their records and, where those are level, by list position, and `getTiedSets()` reports them ([usage guide](USAGE.md#who-won-the-bracket)); an application that places them by a rule of its own gives the order to the table or to a rank selector as a decision ([usage guide](USAGE.md#settling-a-tied-set-by-a-decision)). There is no tie for the places below fourth, and the third-place tie has the number of legs of every other tie of the bracket.
- **A bye is credited only where the ranking strategy says what it is worth.** A Swiss stage, and a re-seeded bracket that has a bye, credit each bye with the value the ranking strategy states (`RankingStrategyWithByeValue`; `WinDrawLossRanking` values a bye as a win unless it is given another value). Under a `RankingStrategy` that does not implement that interface the bye is counted and credited with nothing, in a Swiss stage and a bracket alike, and no stage is refused for it: implement the interface to give a bye a value ([ADR 0019](adr/0019-a-swiss-bye-under-a-strategy-without-a-bye-value-is-worth-nothing.md)). A tiebreaker that reads opponents' ranking values (Buchholz, Sonneborn–Berger) leaves byes out by default, as it did before a bye could be valued, and counts them when it is given a `ByeTreatment`. Under `OwnRankingValue`, Sonneborn–Berger counts the participant's own bye in full, as an opponent beaten, whatever a bye is worth: a competition that values a bye as a draw and wants half of it there has no treatment for that ([usage guide](USAGE.md#byes-in-a-table)).
- **A run of tiebreakers between the tied participants is not taken again over a subset it leaves level.** `BetweenTiedParticipants` tiebreakers that follow one another in a chain are one small table of the participants level when the first of them is asked: each is computed from the events among all of those. Where their values leave some of the set level, the same measures are not applied again to the events among that subset alone: the next tiebreaker of another kind is asked about it. A competition that re-applies its measures until nothing changes gives the chain a further run, after a tiebreaker of another kind, of `TiedParticipantsTiebreaker`s of its own under other names; the same `BetweenTiedParticipants` measure twice in one chain is refused ([usage guide](USAGE.md#between-the-tied-participants)).
- **A table that stands alone has no plain-data form for a ranking strategy or a tiebreaker of the application.** `StandingsCalculator::fromArray()` and `TiebreakerChain::fromIdentifiers()` build the library's `WinDrawLossRanking` and the library's tiebreakers; there is no registry an application adds an identifier of its own to, and an engine's options, constraints and randomizer still have no plain-data form, so a stage cannot be stored whole ([usage guide](USAGE.md#a-chain-from-plain-data)).
- **An awarded result names one winner or none.** It counts for the participant it names and against the other, or as a draw for both. A `Result` cannot say that an event is lost by both sides, so an event awarded against both is not something the table can count. Whether an awarded result counts in a tiebreaker computed between the tied participants only is the choice of the awarded result policy, for `BetweenTiedParticipants` and for a `TiedParticipantsTiebreaker` of the application's alike ([usage guide](USAGE.md#awarded-results)).
- **A round is read from what was recorded before it.** A stage state records after which round each adjustment was made and each participant withdrew, and an engine reads a recorded round from what was known when it was paired ([ADR 0007](adr/0007-recorded-rounds-are-read-not-derived.md)). The verbs record both without being told, and a history states the round of every withdrawal and every adjustment once it holds a round ([ADR 0012](adr/0012-a-withdrawal-states-its-round.md)). To a state a round is paired when it is recorded, so the documented loop records a round when it is paired (`withRoundPaired()`) and adds its results as they come: an application that records a round only once it has been played reads an adjustment made during it as known when it was paired, and in double elimination can place an entrant of an unrecorded losers round one stage lower. A withdrawal of an entrant a round names is read correctly either way: a round that names an entrant is read as paired while it was in the stage, so a round that names an entrant who had left before it was paired (among byes listed as everyone without an event) puts the entrant back in the stage for that round and those before it. Data stored by 0.2.x has withdrawals of unknown time, read from the rounds that name the participant. No verb removes an adjustment; the opposite amount takes one back ([usage guide](USAGE.md#when-a-withdrawal-or-an-adjustment-happened)).
- **A tie both entrants left is void, and a finished bracket keeps its winner.** Where both entrants of a bracket tie withdraw before either went through it, nobody goes on ([ADR 0011](adr/0011-a-tie-both-entrants-left-is-void.md)). A last tie (the final, the third-place tie, the grand final or its reset) is decided the moment its results or the withdrawal of one of its entrants decide it, and a bracket is read as it stood when it was over, so a withdrawal afterwards takes nothing back ([ADR 0013](adr/0013-a-finished-bracket-keeps-its-winner.md)); a withdrawal is not refused for coming after the end, because the state does not know which engine reads it. Only 0.2.x data, without the times of its withdrawals, can still hold a void last tie ([usage guide](USAGE.md#withdrawals-from-a-bracket)).
- **Only the Swiss and round-robin engines pair a round early.** `pairNextRoundOnIncompleteResults()` pairs a Swiss round from the table as it stands, and a round-robin round as the schedule has it. A bracket's next round holds who advanced, so it cannot be paired while a tie of the round before is undecided; the bracket view (`getBracket()`) shows the slots of that round as placeholders until they are decided ([usage guide](USAGE.md#rounds-that-are-not-finished), [drawing the bracket](USAGE.md#drawing-the-bracket)).
- **A Swiss engine that holds a `Randomizer` cannot say what it would have paired.** What it drew when a round was paired is not part of the state, so `RecordedRound::getDerivation()` is null for it and no round is reported as manual. A seeded engine (`SwissPairingEngine(seed:)`) draws each round from the seed and the round number and has no such limit ([usage guide](USAGE.md#rounds-the-engine-would-have-paired-otherwise)).
- **A double elimination stage recorded by hand has to keep the shape of the stage.** The later stages take their entrants by place, so a recorded stage that leaves more or fewer entrants in the bracket than the stage has places is refused (`RecordedRoundMismatch`). A single elimination round has no such limit.
- **A pre-drawn Swiss schedule of a field of odd size is not a uniform draw.** A bye counts as a win in the pairing order, so in a results-free `SwissScheduler` schedule the participants who have had a bye are ordered first and paired first ([usage guide](USAGE.md#swiss-tournaments)).
- **A rank selector sees a table and nothing else.** It refuses a pool with no result and a selection that level entries leave undecided, until the application supplies their order as a decision; it cannot know that a pool with some results has events still to play. Its per-group order keeps a pool's entrants apart in a bracket of exactly the selected entrants and means nothing in particular elsewhere ([usage guide](USAGE.md#selections-that-results-do-not-decide)).
- **The best of a rank across pools are compared on what the tables hold.** `BestOfRankSelector` lists them best first and does not place them for a bracket; `BracketQualifiersSelector` places them with a per-group selection so that no two entrants of one pool meet in the first round, and keeps later meetings of one pool as late as it can one rank after another, settling each rank for good and not revisiting it for a later one ([usage guide](USAGE.md#qualifiers-placed-for-a-bracket), [ADR 0016](adr/0016-qualifiers-for-a-bracket-keep-their-tiers.md)). The selector counts the entries of the pools' tables and not their events: pools of one size that played different numbers of events are compared without a method unless one is chosen. A comparison per event played divides a tiebreaker value once, by the entrant's own events, which does not put a Buchholz or Sonneborn–Berger value of a larger pool on one footing with that of a smaller one; and the figures compared are those of the results and the adjustments, without a bye that a pool's own table credits ([usage guide](USAGE.md#the-best-of-a-rank-across-pools), [ADR 0006](adr/0006-pools-of-unequal-size-are-compared-by-a-method-the-caller-names.md)).
- **A decision orders a whole set of level entries, one after the other, and no stage state holds it.** `Standings::withDecisions()` and the rank selectors take the order of every member of a tied set, also where only its first places matter, and a decision cannot leave two entries on one place: the members of a decided set have one rank each (`Standings::getRank()` shares a rank inside a tied set that is undecided, and nowhere else). Decisions are kept by the application beside its results and given to a table or a selector; an engine reads none, so a Swiss round and a re-seeded bracket round are paired from the entrant list where results are level, whatever was decided about the table ([usage guide](USAGE.md#settling-a-tied-set-by-a-decision), [ADR 0008](adr/0008-a-decision-orders-level-entries-and-never-a-result.md)).
- **Level means equal, to the last bit, in a table.** A standings table and `getTiedSets()` compare ranking values exactly, so a scale that floats cannot hold (0.1 for a draw) can separate two entries that the same results in another order would leave level. The Swiss engine allows for that rounding when it pairs; the table of its outcome does not ([usage guide](USAGE.md#tied-sets)).
- **A participant who withdraws from a Swiss stage loses its place in the table.** `StageState::withoutParticipant()` takes it out of the active list, so in the table of a Swiss stage it stands after the active participants it is level with, and withdrawn participants who are level with each other are in the order of their IDs ([ADR 0004](adr/0004-position-decides-where-results-do-not.md)). A bracket reads the entrant list in which a participant who withdrew after the first round was recorded keeps its place (`StageState::getEntrants()`). A state stored by an earlier release does not hold that list: a participant who had withdrawn has no place in it.
- **`StandingsCalculator` recognises an event by its round, participants and tie leg.** Two results whose events agree on all three are one event, and are refused, also after storage. An event has no identifier beyond that, so one table over results that share round numbers (two seasons, or two stages that each count their rounds from 1) refuses a pair that met in the same round of both, and an event with no round is still recognised by the object alone ([usage guide](USAGE.md#results-and-standings)).
- **A scheduled schedule keeps the entrant list only where it is given one.** `TimelineAssigner::assign()` passes the schedule's entrants on; a `ScheduledSchedule` built without them, or read from an array without `entrants`, lists its participants in the order they first appear in its events.
- **An engine fingerprint is an opaque stamp, and a change of rules refuses the stamps of the configurations it changes.** A patch release keeps every fingerprint; a minor release raises the version of the rules of exactly the configurations it pairs differently, and a state stamped under the earlier version is refused until the application stamps it again. A state that was never stamped is accepted by every engine, so a stage carried on unstamped across such a change is paired by the new rules without a refusal (`getRecordedRounds()` reports the rounds the earlier rules paired otherwise as manual). The fingerprint is not a description an engine can be rebuilt from ([usage guide](USAGE.md#recording-which-engine-pairs-a-state), [ADR 0015](adr/0015-an-engine-fingerprint-versions-the-rules-of-each-configuration.md)).
- **Nothing picks a format, a selector or a timeline rule from plain data.** Each class has `fromArray()`; which class to build is the application's to store.
- **Events are pairwise.** `Event` accepts more than two participants, but nothing generates such an event, a `Result` cannot hold a finishing order, and standings and repack work on pairs. Every pairwise component refuses an event of more participants (reason `NonPairwiseEvent`, or a plan violation of that kind) rather than read it as a pair ([usage guide](USAGE.md#pairwise-events)). Events with more participants are a goal for 2.0 ([ADR 0003](adr/0003-multi-participant-events-are-a-2-0-goal.md), [#95](https://github.com/mission-gaming/tactician/issues/95)).

**Pot draws**

- **A pot draw is built directly and then walked, not searched.** `PotDrawScheduler` draws any even pot size, and an odd pot size with two opponents per pot. An odd pot size with four or more opponents per pot can exist and is refused (`ConfigurationNotYetSupported`). What is built (who meets whom in which round) is the start of a walk of two moves that keep every rule, and the length of the walk was chosen by measurement; roles are given last, by one rule that can draw every assignment that keeps the role counts. The result is not claimed to be uniform over every schedule the format allows: it is not proved that the walk can reach every way to meet, and the roles are drawn after the walk, so pairings that allow more assignments of roles are not drawn more often for that. Two kinds of field keep part of the shape they were built with: 6 entrants in 3 pots of 2 (every round keeps its pots), and one pot in which every member meets every other (a single round robin, with the circle method's rounds when the pot size less one is prime) ([usage guide](USAGE.md#how-a-draw-is-made-and-what-it-is-uniform-over)). Pots are cut from list order and cannot be given explicitly, and there is no input for pairs of entrants that must not meet.

**Timeline and quality**

- **An interval in hours is elapsed time.** `PT24H` and `PT168H` shift by an hour across a daylight-saving change; `P1D` and `P7D` keep the time of day, except that a start time in the hour the clocks skip is moved on by that hour, for the round it falls in and no later one ([usage guide](USAGE.md#timeline-assignment)).
- **The assigner checks who plays within a round only.** It refuses a round that has one participant in two events at one instant. Rest between start times at different times, and a clash between two stages whose timelines overlap in time, are checked by a `MinimumRestRule` and not otherwise.
- **Some intervals have no plain-data form.** A timeline or a grid built with an interval from `DateInterval::createFromDateString()`, with one from `diff()` that has hours, minutes or seconds, or with one that has a fraction of a second or a sign, works and cannot be written by `toArray()` ([usage guide](USAGE.md#timeline-assignment)).
- **`ScheduleOptimizer` samples; it does not search.** It keeps the best of N seeded candidates and works with whole-schedule generators only ([design note](design/schedule-quality.md)).

**Repack**

- **Repack objectives are not optimised exactly, and rank after events placed and gap slots.** `RepackObjective::LeastChurn` is searched for by holding events where they are and letting go of them where that costs an event or a gap slot; the other two objectives are a tie-break and a repair by single moves. Where the schedule that exists has a gap another schedule avoids, the fewest moved events can end as the schedule made with no objective, in which most events move. Which events stay unplaced is not chosen by an objective, and without `LeastChurn` the count of moved events can depend on the ids of the request ([usage guide](USAGE.md#objectives), [design note](design/schedule-repack.md#objectives-030)). A list that ranks an objective ahead of gap slots never comes out below the repack with no objective by its own ranking, at any budget (with `LeastChurn` and current positions, on the figures ranked before `LeastChurn`: that repack's count of moved events follows the ids), but to keep that it makes the repack with no objective again where the schedule it starts from could differ from it, which can double the steps and adds time on those requests (design note, decision 104).
- **Requests with scattered pins take several times as long as they did in 0.2.3.** On 200 round robins of 16 to 40 with an eighth to a half of their events pinned at random on a grid with no room to spare, every request now places at least as many events as 0.2.3 at the default budget, and the corpus places more than 0.2.3 at every budget from 2,000 steps up, but the last placement step spends most of its work on searches that fail, and the pass of short paths that places the extra events spends a second work limit: the 90th percentile at the default budget is several times 0.2.3's ([design note](design/schedule-repack.md#short-paths-050), decision 101). Below the default budget, where the budget is reported stopped, a request can come back with as many events placed and more gap slots than before that pass (3 of 980 in one corpus measured, where 415 ranked better). A search that finds the same paths for less work is #294; the provably optimal repack mode, which reworks the same search, is planned after 1.0.0 (#64).
- **A season with its first rounds pinned in order is still slower than in 0.2.3, and one shape keeps gap slots.** With no objective, the rounds laid on the positions an event can take are now tried first, and a layout that places every event with no gap and no late start is the outcome (#242): on 160 single and double round robins of 22 to 40 with a fifth or a half of their rounds pinned in order, the median time fell from 60 ms to 21 (0.2.3: 6) and no budget is reported stopped where 26 were, and the same seasons with a place to spare in each slot lost their 80 gap slots and 644 late starts. What is left is the layout's own search, on seasons whose remaining rounds are part of one leg and all of another, and some 36 and 40 participants in two legs on sessions of four slots with few rounds played, on which the layout leaves gaps and every schedule is made as before, with the budget reported stopped and up to nine gap slots that 0.2.3 did not leave ([design note](design/schedule-repack.md#nothing-left-to-gain-050), decision 99). 0.2.3 was fast here because it took the events in the order of their ids, which an order made from the request gave up. Planned beside the provably optimal repack mode (#64).
- **The shortest grid is the shortest the repacker finds.** `ShortestGridFinder` tries one number of sessions after another and proves a smaller number impossible by counting only; where a repack leaves an event unplaced on a smaller grid, that grid may still hold a placement ([usage guide](USAGE.md#the-shortest-grid)).

## Deferred work

Not planned. Each item waits for a concrete need.

- **Timeline**: cross-stage clash validation and per-resource availability windows ([design note](design/timeline-assignment.md)).
- **Optimization**: search algorithms (local search, annealing) behind the existing `ScheduleScorer`.
- **Backtracking**: searched generation for other whole-schedule formats.
- **Pot draws**: keep-apart rules (pairs of entrants that must not meet) as a dedicated input, explicit pot membership, and the configurations that need a search.
- **Repack tidy-ups** with no functional gain: merging `EventUnplaced` with `UnplacedEvent` (the same three fields), and a shared base for `MovableEvent` and `PinnedEvent`. Both change public classes in a namespace the README lists as stable, so they need a breaking release.

## What is next

Planned work is tracked in the
[GitHub milestones](https://github.com/mission-gaming/tactician/milestones),
one per release. This file does not repeat them.
