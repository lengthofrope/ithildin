<?php

namespace App\Imports\Suggestion;

use App\ModelProviders\JsonSchemaValidator;

/**
 * The JSON schema of a mapping suggestion reply, sent as the format of the chat call, and its validation; whether the labels, properties and types exist is checked against the ontology afterwards.
 */
class MappingSuggestionSchema
{
    public const TARGET_PATTERN = '^(skip|[A-Za-z]+\.[A-Za-z_]+)$';

    /**
     * @param JsonSchemaValidator $validator the one checker of schema-constrained model replies
     */
    public function __construct(private readonly JsonSchemaValidator $validator)
    {
    }

    /**
     * The schema: a description of the data, a target and reason per header, edges between mapped labels, fixed nodes by existing id or new name, and the owner relation or null.
     *
     * @return array<string, mixed>
     */
    public function schema(): array
    {
        $text = ['type' => 'string', 'minLength' => 1];

        return [
            'type' => 'object',
            'required' => ['description', 'columns', 'edges', 'fixed', 'owner'],
            'properties' => [
                'description' => $text,
                'columns' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'required' => ['header', 'target', 'reason'],
                    'properties' => [
                        'header' => $text,
                        'target' => ['type' => 'string', 'pattern' => self::TARGET_PATTERN],
                        'source' => ['type' => ['string', 'null']],
                        'reason' => ['type' => 'string'],
                    ],
                ]],
                'edges' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'required' => ['type', 'from', 'to'],
                    'properties' => [
                        'type' => $text,
                        'from' => $text,
                        'to' => $text,
                    ],
                ]],
                'fixed' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'required' => ['label', 'name', 'type', 'direction', 'mapped'],
                    'properties' => [
                        'label' => $text,
                        'id' => ['type' => ['string', 'null']],
                        'name' => $text,
                        'type' => $text,
                        'direction' => ['type' => 'string', 'enum' => ['out', 'in']],
                        'mapped' => $text,
                    ],
                ]],
                'owner' => [
                    'type' => ['object', 'null'],
                    'required' => ['relation'],
                    'properties' => ['relation' => $text],
                ],
            ],
        ];
    }

    /**
     * Validate a decoded reply against the schema and return its violations, each prefixed with its path; empty when valid.
     *
     * @return list<string>
     */
    public function validate(mixed $reply): array
    {
        return $this->validator->validate($reply, $this->schema());
    }
}
