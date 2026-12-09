<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Repack\Internal;

/**
 * Which producers a repack runs. A repack runs every one; a test can
 * switch some off to see what the others make without them.
 *
 * Producer::Planned cannot be switched off: every other schedule is
 * offered against it.
 *
 * @internal
 */
final readonly class Producers
{
    /**
     * @param list<Producer> $off
     */
    private function __construct(private array $off) {}

    /**
     * Every producer: what a repack runs.
     */
    public static function all(): self
    {
        return new self([]);
    }

    /**
     * Every producer but the ones given (Producer::Planned is run anyway).
     */
    public static function allBut(Producer ...$off): self
    {
        return new self(array_values($off));
    }

    /**
     * Whether a producer is run.
     */
    public function runs(Producer $producer): bool
    {
        return $producer === Producer::Planned || !in_array($producer, $this->off, true);
    }
}
