<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Stage;

/**
 * One finding of a plan's integrity check (StagePlan::validateIntegrity()):
 * what is wrong as a kind code can branch on, the values involved, and a
 * sentence for people.
 *
 * It is `Stringable`, and its string is the sentence, so a violation still
 * reads as the text the check returned before it returned objects: in
 * `echo`, `implode()` and string interpolation. A strict comparison with a
 * string does not match it; compare getKind(), or the string of
 * `(string) $violation`.
 *
 * @experimental
 */
final readonly class PlanViolation implements \Stringable
{
    /**
     * @param PlanViolationKind $kind What is wrong
     * @param string $message One sentence for people. It is not stable: branch on the kind
     * @param array<string, int|string|list<string>|null> $context The values involved, under the
     *                                                             keys the kind names. An event
     *                                                             is named by its position in
     *                                                             the schedule, counted from 1,
     *                                                             under `event`
     */
    public function __construct(
        private PlanViolationKind $kind,
        private string $message,
        private array $context = []
    ) {}

    /**
     * What is wrong, for code that has to tell violations apart without
     * reading the message.
     */
    public function getKind(): PlanViolationKind
    {
        return $this->kind;
    }

    /**
     * One sentence for people, the one the check returned as a string
     * before it returned violations. It is not stable.
     */
    public function getMessage(): string
    {
        return $this->message;
    }

    /**
     * The values involved, keyed as the kind's docblock says.
     *
     * @return array<string, int|string|list<string>|null>
     */
    public function getContext(): array
    {
        return $this->context;
    }

    /**
     * The message.
     */
    #[\Override]
    public function __toString(): string
    {
        return $this->message;
    }
}
