<?php

namespace App\Imports\Suggestion;

use App\Enrichment\EnrichmentSource;
use App\Extraction\ExtractableTypes;
use App\Graph\Ontology;

/**
 * Builds the messages of a mapping suggestion call: the instructions, the ontology and the external id sources as system message, the file's headers, sample rows and graph candidates as JSON user message.
 */
class MappingSuggestionPrompt
{
    private const INSTRUCTIONS = <<<'PROMPT'
        You look at the headers and first rows of a spreadsheet a person wants to import into their knowledge graph, and suggest how its columns map onto the graph.
        Reply with JSON holding "description", "columns", "edges", "fixed" and "owner".
        - description: a short name for what the file holds, such as "Vinyl collection export".
        - columns: one entry per header, with "header" exactly as given, a "target" and a one-line "reason". The target is "Label.property" with a label and one of its properties below, "Label.external_ids" for a column holding the ids of an external database (then set "source" to one of the sources below), or "skip" for a column that fits nowhere. Every mapped label needs a column for the property it is named by.
        - edges: relationships between two mapped labels, with "type" one of the relationship types below, and "from" and "to" the labels it connects in its direction.
        - fixed: a list of nodes every row is connected to, such as the collection the file belongs to; empty when there is none. Per node, "label" and "name" describe it; when it is one of the existing entities given with the file, set "id" to its id, else leave "id" out and it is created by name. "type" is the relationship type, "mapped" the mapped label it connects to, and "direction" is "out" when the relationship runs from the mapped label to this node and "in" when it runs from this node to the mapped label.
        - owner: when the rows belong to the person importing them (their own collection, things they watched), set "relation" to the relationship type from that person to the rows, else null.
        Use only the labels, properties, relationship types and sources listed here. Reuse the ids of existing entities instead of inventing new nodes with the same name.

        Labels:
        %s

        Relationship types (from -> to):
        %s

        External id sources: %s
        PROMPT;

    /**
     * @param Ontology $ontology the only reader of the ontology config
     * @param ExtractableTypes $types the entity labels and relationship types a suggestion may use
     */
    public function __construct(private readonly Ontology $ontology, private readonly ExtractableTypes $types)
    {
    }

    /**
     * The system and user message for suggesting a mapping of the sample with the given candidates.
     *
     * @param array{person: array{id: string, label: string, name: string}|null, collections: list<array{id: string, label: string, name: string}>, matches: list<array{value: string, column: string, id: string, label: string, name: string}>} $candidates
     * @return list<array{role: string, content: string}>
     */
    public function messages(SuggestionSample $sample, array $candidates): array
    {
        return [
            ['role' => 'system', 'content' => sprintf(self::INSTRUCTIONS, $this->labels(), $this->relationships(), $this->sources())],
            ['role' => 'user', 'content' => json_encode(
                [
                    'headers' => $sample->headers,
                    'rows' => $sample->rows,
                    'importing_person' => $candidates['person'],
                    'collections' => $candidates['collections'],
                    'matching_entities' => $candidates['matches'],
                ],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            )],
        ];
    }

    /**
     * One line per label: its naming property and allowed properties.
     */
    private function labels(): string
    {
        return implode("\n", array_map(
            fn (string $label): string => sprintf(
                '- %s (named by %s; properties: %s)',
                $label,
                $this->ontology->namingProperty($label),
                implode(', ', $this->ontology->properties($label)),
            ),
            $this->types->labels(),
        ));
    }

    /**
     * One line per relationship type: the labels it may start and end at.
     */
    private function relationships(): string
    {
        return implode("\n", array_map(function (string $type): string {
            $endpoints = $this->ontology->endpoints($type);

            return sprintf('- %s: %s -> %s', $type, implode(' | ', $endpoints['from']), implode(' | ', $endpoints['to']));
        }, $this->types->relationshipTypes()));
    }

    /**
     * The external id sources a column may hold, comma separated.
     */
    private function sources(): string
    {
        return implode(', ', array_map(fn (EnrichmentSource $source): string => $source->value, EnrichmentSource::cases()));
    }
}
