<?php

namespace App\Extraction;

use App\ModelProviders\JsonSchemaValidator;

/**
 * The JSON schema of an extraction response, sent as the format of the chat call, and its validation.
 */
class ExtractionSchema
{
    public const VALID_FROM_PATTERN = '^\d{4}(-\d{2}(-\d{2})?)?$';

    /**
     * @param JsonSchemaValidator $validator the one checker of schema-constrained model replies
     */
    public function __construct(private readonly JsonSchemaValidator $validator)
    {
    }

    /**
     * Whether a valid_from or valid_to is absent or a real year, year and month, or calendar date.
     */
    public static function isValidFrom(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (! is_string($value) || preg_match('/^(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?$/D', $value, $parts) !== 1) {
            return false;
        }

        return checkdate((int) ($parts[2] ?? 1), (int) ($parts[3] ?? 1), (int) $parts[1]);
    }

    /**
     * Whether a validity period of two dates written as YYYY, YYYY-MM or YYYY-MM-DD ends after it starts, comparing the first moment of each; true when either is absent.
     */
    public static function endsAfterStart(?string $validFrom, ?string $validTo): bool
    {
        if ($validFrom === null || $validTo === null) {
            return true;
        }

        return self::startOf($validTo) > self::startOf($validFrom);
    }

    /**
     * The first day of a year, month or day written as YYYY, YYYY-MM or YYYY-MM-DD, as YYYY-MM-DD.
     */
    public static function startOf(string $date): string
    {
        return substr($date.'-01-01', 0, 10);
    }

    /**
     * The schema: proposed nodes (a local key, an existing candidate id or null, a label and properties), edges between node keys (with when they started, whether they ended and when) and proposed new types.
     *
     * @return array<string, mixed>
     */
    public function schema(): array
    {
        $text = ['type' => 'string', 'minLength' => 1];
        $confidence = ['type' => 'number', 'minimum' => 0, 'maximum' => 1];

        return [
            'type' => 'object',
            'required' => ['nodes', 'edges', 'new_types'],
            'properties' => [
                'nodes' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'required' => ['key', 'label', 'properties'],
                    'properties' => [
                        'key' => $text,
                        'id' => ['type' => ['string', 'null']],
                        'label' => $text,
                        'properties' => [
                            'type' => 'object',
                            'additionalProperties' => ['type' => ['string', 'number', 'array'], 'items' => ['type' => 'string']],
                        ],
                        'confidence' => $confidence,
                    ],
                ]],
                'edges' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'required' => ['from', 'type', 'to', 'confidence'],
                    'properties' => [
                        'from' => $text,
                        'type' => $text,
                        'to' => $text,
                        'valid_from' => ['type' => ['string', 'null'], 'pattern' => self::VALID_FROM_PATTERN],
                        'ended' => ['type' => 'boolean'],
                        'valid_to' => ['type' => ['string', 'null'], 'pattern' => self::VALID_FROM_PATTERN],
                        'confidence' => $confidence,
                    ],
                ]],
                'new_types' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'required' => ['kind', 'name', 'description'],
                    'properties' => [
                        'kind' => ['type' => 'string', 'enum' => ['label', 'relationship']],
                        'name' => $text,
                        'description' => ['type' => 'string'],
                    ],
                ]],
            ],
        ];
    }

    /**
     * Validate a decoded response against the schema and return its violations, each prefixed with its path; empty when valid.
     *
     * @return list<string>
     */
    public function validate(mixed $response): array
    {
        return $this->validator->validate($response, $this->schema());
    }
}
