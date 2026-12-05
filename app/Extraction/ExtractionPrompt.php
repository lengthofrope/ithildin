<?php

namespace App\Extraction;

use App\Graph\Ontology;
use App\Models\Note;

/**
 * Builds the messages of an extraction call: the instructions and the ontology as system message, the author, the candidates and the note text as user message.
 */
class ExtractionPrompt
{
    private const INSTRUCTIONS = <<<'PROMPT'
        You turn a personal note into graph facts. Propose only what the note states; do not guess.
        Reply with JSON holding "nodes", "edges" and "new_types".
        - nodes: every entity the facts need. "key" is your own short reference such as "n1". When the entity is one of the existing entities listed with the note, set "id" to its id, else set "id" to null. "label" is one of the labels below and "properties" holds only that label's properties, always including the property it is named by.
        - edges: facts between two nodes. "from" and "to" are node keys, "type" is one of the relationship types below and must connect the labels it lists. "valid_from" is the date the fact starts (YYYY, YYYY-MM or YYYY-MM-DD) when the note says so, else null. "confidence" is how sure you are, from 0 to 1. Set "ended" to true when the note says the fact no longer holds ("I no longer live in Amsterdam", "we broke up"); the reviewer then closes the existing fact. "valid_to" is the date the fact stopped (same forms as valid_from) when the note says so, else null. A type marked "one at a time" holds one fact per person at a time: a new one, such as a move, replaces the old one, so do not mark the old one as ended.
        - new_types: only when a fact truly needs a label or relationship type that is missing below; give its kind ("label" or "relationship"), an UPPER_SNAKE_CASE relationship or PascalCase label name and a one-line description. You may then use that name in nodes or edges.
        The author of the note is the person "I", "me" and "my" refer to. When an existing entity is marked as the author, use its id for I, me and my.
        An existing entity marked with a quoted phrase is who that phrase in the note refers to. When the phrase is marked ambiguous, several entities share it: pick the one the note fits, the reviewer confirms it.

        Labels:
        %s

        Relationship types (from -> to):
        %s
        PROMPT;

    private const USER_MESSAGE = <<<'PROMPT'
        Author: %s
        Written on: %s

        Existing entities: %s

        Note:
        %s
        PROMPT;

    /**
     * @param Ontology $ontology the only reader of the ontology config
     * @param ExtractableTypes $types the labels and relationship types an extraction may propose
     */
    public function __construct(private readonly Ontology $ontology, private readonly ExtractableTypes $types)
    {
    }

    /**
     * The system and user message for extracting the note with the given candidates.
     *
     * @param list<array{id: string, label: string, name: string, score?: float, role?: string, phrase?: string|null, ambiguous?: bool}> $candidates
     * @return list<array{role: string, content: string}>
     */
    public function messages(Note $note, array $candidates): array
    {
        return [
            ['role' => 'system', 'content' => sprintf(self::INSTRUCTIONS, $this->labels(), $this->relationships())],
            ['role' => 'user', 'content' => sprintf(
                self::USER_MESSAGE,
                $note->author->name,
                $note->created_at->toDateString(),
                $this->candidates($candidates),
                $note->text,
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
     * One line per relationship type: the labels it may start and end at, and whether it holds one fact at a time.
     */
    private function relationships(): string
    {
        return implode("\n", array_map(function (string $type): string {
            $endpoints = $this->ontology->endpoints($type);

            $single = $this->ontology->isSingle($type) ? ' (one at a time)' : '';

            return sprintf('- %s: %s -> %s%s', $type, implode(' | ', $endpoints['from']), implode(' | ', $endpoints['to']), $single);
        }, $this->types->relationshipTypes()));
    }

    /**
     * The candidates as "[id] Label: name" lines with what found them (the author, a relational phrase or a name score), or "none".
     *
     * @param list<array{id: string, label: string, name: string, score?: float, role?: string, phrase?: string|null, ambiguous?: bool}> $candidates
     */
    private function candidates(array $candidates): string
    {
        if ($candidates === []) {
            return 'none';
        }

        return "\n".implode("\n", array_map(
            fn (array $candidate): string => "- [{$candidate['id']}] {$candidate['label']}: {$candidate['name']}".$this->origin($candidate),
            $candidates,
        ));
    }

    /**
     * What found the candidate, in parentheses; nothing for a candidate without a role.
     *
     * @param array{score?: float, role?: string, phrase?: string|null, ambiguous?: bool} $candidate
     */
    private function origin(array $candidate): string
    {
        return match ($candidate['role'] ?? null) {
            'author' => ' (the author: I, me, my)',
            'relation' => sprintf(' ("%s"%s)', $candidate['phrase'], ($candidate['ambiguous'] ?? false) ? ', ambiguous' : ''),
            'name' => sprintf(' (score %.3f)', $candidate['score'] ?? 0.0),
            default => '',
        };
    }
}
