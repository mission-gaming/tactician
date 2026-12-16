<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Exceptions;

/**
 * Why a configuration was rejected, as a value code can branch on.
 *
 * {@see InvalidConfigurationException::getReason()} returns one of these for
 * a configuration error the library raises, so a caller does not have to
 * match the message text. A case says what kind of mistake was made, not
 * which component found it: `TooFewParticipants` comes from the round-robin
 * scheduler, the Swiss engine and the elimination engines alike. The
 * exception's context (`getContext()`) carries the values involved.
 *
 * The backing strings are stable identifiers for logs, serialization and
 * caller-side dispatch. New cases may be added in any release, so a `match`
 * over the reason needs a `default` arm.
 *
 * @api
 */
enum InvalidConfigurationReason: string
{
    // Participants

    /** Fewer participants than the format, or one pool of it, needs. */
    case TooFewParticipants = 'too_few_participants';

    /** Two participants in one list share an ID. */
    case DuplicateParticipantIds = 'duplicate_participant_ids';

    /**
     * An event, or the event of a result, has more than two participants,
     * and the component that was given it reads events of two. Through 1.x
     * the library generates, records, ranks and repacks pairwise events
     * only (events of more participants are a goal for 2.0), so a pairwise
     * component refuses such an event and never reads it as a pairing of
     * two of its participants. The context holds the IDs of the event's
     * participants under `participants` and its round number, or null,
     * under `round`.
     */
    case NonPairwiseEvent = 'non_pairwise_event';

    // Options and plain-data configuration

    /**
     * The number of legs is not an integer the format accepts: at least 1
     * for a round robin, 1 or 2 for an elimination tie.
     */
    case InvalidLegCount = 'invalid_leg_count';

    /**
     * The number of rounds is not a positive integer, or is more than the
     * format can provide for the participants given.
     */
    case InvalidRoundCount = 'invalid_round_count';

    /** A scheduler was given the options object of another format. */
    case UnsupportedOptions = 'unsupported_options';

    /**
     * Two settings that are each valid cannot be used together, or one
     * setting needs another that was not given.
     */
    case IncompatibleOptions = 'incompatible_options';

    /**
     * A string that selects a strategy, an algorithm or a mode is not one
     * of the known identifiers. The context lists the known ones.
     */
    case UnknownIdentifier = 'unknown_identifier';

    /**
     * A value has the wrong type: a string where an integer is needed, an
     * object of the wrong class, a list entry of the wrong shape. A required
     * key that plain-data configuration leaves out is reported this way too:
     * the value read for it is null, which is not of the type needed.
     */
    case WrongValueType = 'wrong_value_type';

    /**
     * A number has the right type and is outside the range allowed for it:
     * a weight below zero, a count below 1, a range whose start is after
     * its end.
     */
    case ValueOutOfRange = 'value_out_of_range';

    /** A list that needs at least one entry is empty. */
    case EmptyList = 'empty_list';

    /** Two entries of one list carry the same name. */
    case DuplicateName = 'duplicate_name';

    /** The configuration is valid and has no plain-data form to serialize to. */
    case NotSerializable = 'not_serializable';

    /** The leg strategy cannot produce the legs the configuration asks for. */
    case UnsatisfiableLegStrategy = 'unsatisfiable_leg_strategy';

    /**
     * A role assignment returned something other than the seatings it was
     * given, each one unchanged or reversed. It may decide roles only.
     */
    case InvalidRoleAssignment = 'invalid_role_assignment';

    /**
     * Plain-data configuration (options, a ranking, a timeline, a grid, a
     * rule, a selector) holds a key its form does not have. The context
     * lists the unknown keys under `unknown` and the known ones under
     * `known`.
     */
    case UnknownOptionKey = 'unknown_option_key';

    /**
     * Plain-data configuration states a format version this release does
     * not read: one higher than the newest it knows (the data was written
     * by a later release), one below 1, or a value that is not an integer.
     * The context holds the version under `format_version` and the newest
     * one read under `newest_supported`.
     */
    case UnsupportedFormatVersion = 'unsupported_format_version';

    // Pot draws

    /**
     * The format has every participant in every round and issues no bye,
     * and the number of participants is odd.
     */
    case OddParticipantCount = 'odd_participant_count';

    /**
     * The participants do not divide into the number of pots asked for, so
     * the pots cannot be of equal size.
     */
    case UnequalPots = 'unequal_pots';

    /**
     * A participant is asked to meet more opponents from one pot than its
     * own pot has other members.
     */
    case TooManyOpponentsPerPot = 'too_many_opponents_per_pot';

    /**
     * A pot of odd size cannot hold an odd number of events per member
     * inside itself: the events inside a pot number pot size times
     * opponents per pot, divided by two.
     */
    case OddPotWithOddOpponents = 'odd_pot_with_odd_opponents';

    /**
     * The configuration is feasible and the library has no construction
     * for it yet. The context carries the numbers and what is supported.
     */
    case ConfigurationNotYetSupported = 'configuration_not_yet_supported';

    // Results-driven stages

    /** A further round was asked of a bracket that has already finished. */
    case BracketComplete = 'bracket_complete';

    /**
     * A further round was asked of a Swiss stage that has played every one
     * of its planned rounds, or of a round-robin stage that has recorded
     * every round of its schedule.
     */
    case PlannedRoundsPlayed = 'planned_rounds_played';

    /**
     * The next round was asked for while an event of a recorded round still
     * awaits its result: some ties of a bracket's current round have no
     * complete result, or a Swiss round has an event without one. The
     * exception is an {@see UnresolvedRoundException}, which carries the
     * events.
     */
    case RoundPartiallyResolved = 'round_partially_resolved';

    /**
     * An event has no round number where one is required. Results are
     * recorded against the events the engines produce, which carry one.
     */
    case EventWithoutRoundNumber = 'event_without_round_number';

    /**
     * A recorded result cannot belong to the stage it was recorded in: it
     * names a participant outside the tie or the pools, or spans two pools.
     * A result whose event has more than two participants is
     * {@see self::NonPairwiseEvent}.
     */
    case InvalidResult = 'invalid_result';

    /** Two results were recorded for the same match. */
    case DuplicateResult = 'duplicate_result';

    /**
     * A tie that must produce a winner has none: it ended level, or it has
     * no complete result, and no tie decision names a winner. A bracket
     * engine gives it when the next round is asked for while a recorded
     * tie is level and awaits its decider (reading such a bracket throws
     * nothing; see `Stage\PairingReadiness::getUndecidedEvents()`), and
     * `MatchOutcomeSelector` when it is asked to read such a round.
     */
    case UndecidedTie = 'undecided_tie';

    /**
     * A progression selector was given an outcome of a shape it cannot read:
     * one with no final round, or one that is not pooled. A final round
     * that holds an event of more than two participants is
     * {@see self::NonPairwiseEvent}.
     */
    case IncompatibleOutcome = 'incompatible_outcome';

    /** A progression selector asked for a rank the standings do not have. */
    case RankUnavailable = 'rank_unavailable';

    /**
     * A rank selection was asked of a table with no recorded result: no
     * place in it is decided.
     */
    case UnplayedStage = 'unplayed_stage';

    /**
     * A rank selection cuts through entries that no result separates: some
     * of a tied set are inside the selected ranks and some outside, so the
     * results do not say who is selected.
     */
    case TieAcrossSelection = 'tie_across_selection';

    /**
     * Entries that no result separates are all inside the selected ranks:
     * who is selected is decided, and the order they are selected in is
     * not.
     */
    case TieWithinSelection = 'tie_within_selection';

    /**
     * A selection that compares entrants of different pools was asked of
     * pools of unequal size, and the selector was not told how to compare
     * them. The context lists the pool sizes by pool label (`pool_sizes`)
     * and the methods there are (`known`).
     */
    case PoolComparisonRequired = 'pool_comparison_required';

    /**
     * A selection placed for a bracket cannot keep the entrants of one pool
     * apart in its first round: every entrant comes from the one pool the
     * outcome has (`BracketQualifiersSelector`). The context holds the
     * number of pools (`pools`).
     */
    case PoolMatesInFirstRound = 'pool_mates_in_first_round';

    // Recording a results-driven stage

    /**
     * A round was recorded out of play order: its number is not above the
     * number of the last round recorded. Also a round named as the one
     * played before another (TimelineAssigner::assignRound()) that is not
     * below it, or is below 0.
     */
    case RoundOutOfSequence = 'round_out_of_sequence';

    /**
     * A participant who is not one of the entrants is named: by a history
     * supplied to `StageState::fromHistory()`, in an event, a bye, a result,
     * a withdrawal or an adjustment; by a round given to
     * `StageState::withRoundPlayed()` or `withRoundPaired()`, in an event or
     * a bye; or by a round after the first of stored data read by
     * `StageState::fromArray()`.
     */
    case ParticipantNotAnEntrant = 'participant_not_an_entrant';

    /**
     * A round holds one participant twice: in two events against different
     * opponents, in an event and among the byes, or in an event listed
     * twice (the same pair in either order with the same tie leg). The round
     * is one of a history supplied to `StageState::fromHistory()`, one given
     * to `StageState::withRoundPlayed()` or `withRoundPaired()`, or one of
     * stored data read by `StageState::fromArray()`.
     */
    case ParticipantTwiceInRound = 'participant_twice_in_round';

    /**
     * A history supplied to `StageState::fromHistory()` holds rounds and a
     * withdrawal that does not say after which of them it happened: a plain
     * participant where a `Stage\Withdrawal` is required.
     */
    case WithdrawalWithoutRound = 'withdrawal_without_round';

    /**
     * A history supplied to `StageState::fromHistory()` holds rounds and an
     * adjustment that does not say after which of them it was made: an
     * `Standings\Adjustment` without `madeAfterRound()`.
     */
    case AdjustmentWithoutRound = 'adjustment_without_round';

    /**
     * An event, or the event of a result, does not belong to the round it
     * was recorded with: it carries another round number, or the round's
     * pairing does not hold it. An event that carries no round number at
     * all is {@see self::EventWithoutRoundNumber}.
     */
    case EventNotInRound = 'event_not_in_round';

    /**
     * Results were added or replaced in a stage that has no recorded round
     * to hold them.
     */
    case NoRoundRecorded = 'no_round_recorded';

    /** A result was to be replaced for an event that has no recorded result. */
    case ResultNotRecorded = 'result_not_recorded';

    /**
     * A result was to be replaced in a round that a later recorded round
     * was paired from. Only the last recorded round can be corrected.
     */
    case RoundSuperseded = 'round_superseded';

    /** A stage state was to be stamped with an empty engine fingerprint. */
    case EmptyEngineFingerprint = 'empty_engine_fingerprint';

    /**
     * A stage state carries the fingerprint of another engine, or of the
     * same engine under another configuration, than the one reading it.
     */
    case EngineFingerprintMismatch = 'engine_fingerprint_mismatch';

    /**
     * A round recorded on a stage state cannot be read as a round of the
     * bracket reading it: it holds a third-place tie where the single
     * elimination engine plays none, it leaves another number of entrants
     * in a double elimination stage than the stage has places for, or it is
     * a round of a re-seeded bracket that an entrant had withdrawn before,
     * in a state that holds an adjustment which does not say after which
     * round it was made. A round-robin engine refuses a state that names a
     * participant outside its entrant list, from which it could not draw
     * the league again (one with an event of more than two participants is
     * {@see self::NonPairwiseEvent}); it refuses to pair a round of its schedule that would
     * pair two participants more often than the league has legs, where the
     * recorded rounds are not the schedule's (a round drawn by hand took a
     * meeting from it, or other constraints paired them); the recorded
     * rounds are still read. A round that only pairs the entrants otherwise
     * than the engine would have is read, and reported as manual.
     */
    case RecordedRoundMismatch = 'recorded_round_mismatch';

    // Repack requests

    /** A movable or pinned event has an empty ID. */
    case EmptyEventId = 'empty_event_id';

    /** An event names the same participant on both sides. */
    case IdenticalParticipants = 'identical_participants';

    /** Two events of one repack request share an ID. */
    case DuplicateEventId = 'duplicate_event_id';

    /** A pinned event sits at a session and slot the grid does not have. */
    case PinOffGrid = 'pin_off_grid';

    /** More events are pinned at one position than a slot can hold. */
    case PinCapacityExceeded = 'pin_capacity_exceeded';

    /**
     * One participant is pinned in two events at the same session and slot.
     * The exception is a {@see PinConflictException}, which carries the IDs
     * of the two events.
     */
    case PinConflict = 'pin_conflict';

    // Grids, timelines and time

    /**
     * A session, slot, round or resource index is outside the grid or
     * timeline it addresses.
     */
    case PositionOutOfRange = 'position_out_of_range';

    /**
     * A datetime, its timezone or an ISO 8601 duration cannot be parsed, or
     * the datetime does not state an instant by itself: it is relative to
     * the current time or leaves the date or its year out, or it does not
     * mean what it writes (a date or a time that does not exist, a weekday
     * name that is not the weekday of the date, a second timezone that is
     * not the first). The previous exception is the one PHP raised, where
     * PHP raised one: it accepts all of those, so that error has none.
     */
    case UnparseableTime = 'unparseable_time';

    /**
     * A time carries a timezone that contradicts the declared one: a zone
     * or offset embedded in a datetime string, or session starts in
     * different zones.
     */
    case TimezoneMismatch = 'timezone_mismatch';

    /**
     * A declared timezone in plain data is an abbreviation (`BST`, `EST`,
     * `GMT`), which PHP reads as a fixed offset all year; the names of UTC
     * itself (`Z`, `UTC`, `UCT`) are not refused. The context has
     * that offset under `fixed_offset`; declare a region identifier
     * (`Europe/London`) for a place or the offset itself for a fixed
     * offset.
     */
    case TimezoneAbbreviation = 'timezone_abbreviation';

    /**
     * Something that must move time forward does not: an interval of zero
     * or less, a window that ends before it starts, session starts that
     * are not ascending.
     */
    case NonAdvancingTime = 'non_advancing_time';

    /**
     * Two positions that are meant to follow one another are at the same
     * time or the wrong way round: the slots of one round of a timeline, or
     * of one session of a grid, run up to or past the first slot of the
     * next, or two slots of one round or session are not at rising times.
     */
    case OverlappingTime = 'overlapping_time';

    /** The assigned timeline breaks one or more of the time rules given. */
    case TimeRuleViolation = 'time_rule_violation';

    /** A round has more events than the timeline has places for. */
    case TimelineCapacityExceeded = 'timeline_capacity_exceeded';

    /**
     * One participant is in two events of a round that the timeline places
     * at the same instant, on two resources of one slot.
     */
    case ParticipantDoubleBooked = 'participant_double_booked';

    // The generic factories on SchedulingException

    /** Built by {@see SchedulingException::constraintViolation()}, which is deprecated. */
    case ConstraintViolation = 'constraint_violation';

    /** Built by {@see SchedulingException::invalidSchedule()}, which is deprecated. */
    case InvalidSchedule = 'invalid_schedule';
}
