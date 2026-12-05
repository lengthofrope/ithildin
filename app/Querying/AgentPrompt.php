<?php

namespace App\Querying;

use App\Graph\Ontology;
use App\ModelProviders\ToolDefinition;
use App\Models\Realm;
use App\Querying\Tools\GraphTraversal;
use Carbon\CarbonImmutable;

/**
 * The fixed texts of the agent loop: the system prompt, the terminal answer tool and the correction for a reply without tool calls. Permissions live in the tools, never here.
 */
class AgentPrompt
{
    public const string ANSWER_TOOL = 'answer';

    public const string CORRECTION = 'Reply only with tool calls. Call a data tool to look something up, or call the answer tool with the answer and the ids of the nodes, edges and notes it is based on.';

    private const string NOTE_LABEL = 'Note';

    private const string SYSTEM = <<<'PROMPT'
        You answer questions about the knowledge graph and the notes of the realm "%s". Today is %s.
        Entities have one of these labels: %s.
        Facts are edges between entities with one of these relationship types: %s.
        Use find_entity to get the ids of people, works, artists and other entities, then get_neighbors, shortest_path or common_neighbors to see how they relate. Use search_notes for fuzzy recall of what was written.
        Edges with origin enrichment come from an external database (the edge's enrichment_source, such as Discogs, TMDB or MusicBrainz); when an answer rests on one, name that database as its source.
        Base the answer only on what the tools returned. When you know the answer, call the answer tool with the answer and the ids of the nodes, edges and notes it is based on. If the tools found nothing useful, say so in the answer.
        PROMPT;

    /**
     * @param Ontology $ontology the labels and relationship types of the graph
     */
    public function __construct(private readonly Ontology $ontology)
    {
    }

    /**
     * The system prompt for a question in the realm: its name, today's date and the entity labels and relationship types the tools work with.
     */
    public function system(Realm $realm): string
    {
        return sprintf(
            self::SYSTEM,
            $realm->name,
            CarbonImmutable::now()->toDateString(),
            implode(', ', array_diff($this->ontology->labels(), [self::NOTE_LABEL])),
            implode(', ', array_diff($this->ontology->relationshipTypes(), GraphTraversal::NOT_FOLLOWED)),
        );
    }

    /**
     * The terminal tool that ends the loop with the answer and the ids it cites.
     */
    public function answerTool(): ToolDefinition
    {
        $ids = fn (string $what): array => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => "Ids of the {$what} the answer is based on, as the tools returned them."];

        return new ToolDefinition(self::ANSWER_TOOL, 'Give the final answer to the question and cite what it is based on. Call it once, as the last step.', [
            'type' => 'object',
            'properties' => [
                'answer' => ['type' => 'string', 'description' => 'The answer in plain words.'],
                'cited_node_ids' => $ids('entities (nodes)'),
                'cited_edge_ids' => $ids('facts (edges)'),
                'cited_note_ids' => $ids('written notes'),
            ],
            'required' => ['answer'],
            'additionalProperties' => false,
        ]);
    }
}
