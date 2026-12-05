<?php

namespace App\Querying;

/**
 * What a tool call returns: the compact JSON payload for the model plus the nodes, edges and notes it may be cited for.
 */
final readonly class ToolResult
{
    /**
     * @param string $payload the compact JSON the model reads
     * @param list<array{id: string, label: string, name: string|null, origin: string}> $nodes citable nodes
     * @param list<array{id: string, type: string, from: string|null, to: string|null, origin: string, source_note_id: string|null, valid_from: string|null, valid_to: string|null}> $edges citable edges
     * @param list<array{id: string, excerpt: string, created_at: string}> $notes citable notes
     * @param bool $error whether the call failed or was refused
     * @param bool $truncated whether the payload was cut at the character limit
     */
    public function __construct(
        public string $payload,
        public array $nodes = [],
        public array $edges = [],
        public array $notes = [],
        public bool $error = false,
        public bool $truncated = false,
    ) {
    }

    /**
     * A failed or refused call with a message the model can act on; it cites nothing.
     *
     * @param string $message why the call failed
     */
    public static function error(string $message): self
    {
        return new self(self::encode(['error' => $message]), error: true);
    }

    /**
     * Encode data as compact JSON.
     *
     * @param array<mixed> $data
     */
    private static function encode(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
