<?php

namespace App\Permissions;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * The moment or period a graph read asks about: a node or edge passes when its `valid_from` to `valid_to` span (start
 * inclusive, end exclusive, either side open when absent) holds at that moment or overlaps that period. Nodes without
 * validity always pass.
 */
final readonly class Validity
{
    /**
     * @param DateTimeInterface $from the moment, or the start of the period
     * @param DateTimeInterface|null $to the end of the period (exclusive), or null for a single moment
     */
    private function __construct(
        public DateTimeInterface $from,
        public ?DateTimeInterface $to,
    ) {
    }

    /**
     * What holds at this moment, the default of every graph read.
     */
    public static function now(): self
    {
        return new self(CarbonImmutable::now(), null);
    }

    /**
     * What holds at the given moment.
     */
    public static function at(DateTimeInterface $moment): self
    {
        return new self($moment, null);
    }

    /**
     * What holds at some point from the start up to (not including) the end of the period.
     *
     * @throws \InvalidArgumentException when the period does not end after it starts
     */
    public static function between(DateTimeInterface $from, DateTimeInterface $to): self
    {
        if ($to <= $from) {
            throw new \InvalidArgumentException('A validity period must end after it starts.');
        }

        return new self($from, $to);
    }

    /**
     * The condition on a node or relationship alias, with its parameters.
     *
     * @throws \InvalidArgumentException when the alias is not a plain identifier, since it is written into the query text
     */
    public function cypher(string $alias): CypherCondition
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias) !== 1) {
            throw new \InvalidArgumentException("Invalid Cypher alias [{$alias}].");
        }

        if ($this->to === null) {
            return new CypherCondition(
                "(({$alias}.valid_from IS NULL OR {$alias}.valid_from <= datetime(\$validity_at)) AND ({$alias}.valid_to IS NULL OR {$alias}.valid_to > datetime(\$validity_at)))",
                ['validity_at' => $this->from->format(DateTimeInterface::RFC3339_EXTENDED)],
            );
        }

        return new CypherCondition(
            "(({$alias}.valid_from IS NULL OR {$alias}.valid_from < datetime(\$validity_to)) AND ({$alias}.valid_to IS NULL OR {$alias}.valid_to > datetime(\$validity_from)))",
            [
                'validity_from' => $this->from->format(DateTimeInterface::RFC3339_EXTENDED),
                'validity_to' => $this->to->format(DateTimeInterface::RFC3339_EXTENDED),
            ],
        );
    }
}
