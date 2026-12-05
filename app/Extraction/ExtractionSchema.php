<?php

namespace App\Extraction;

/**
 * The JSON schema of an extraction response, sent as the format of the chat call, and its own validator for the subset of JSON Schema it uses.
 */
class ExtractionSchema
{
    public const VALID_FROM_PATTERN = '^\d{4}(-\d{2}(-\d{2})?)?$';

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
        return $this->check($response, $this->schema(), '$');
    }

    /**
     * Check a value against one schema node.
     *
     * @param array<string, mixed> $schema
     * @return list<string>
     */
    private function check(mixed $value, array $schema, string $path): array
    {
        $types = (array) ($schema['type'] ?? []);
        $type = $this->typeOf($value, $types);

        if ($types !== [] && $type === null) {
            return ["{$path}: must be of type ".$this->joinTypes($types)];
        }

        return match ($type) {
            'object' => $this->checkObject($value, $schema, $path),
            'array' => $this->checkList($value, $schema, $path),
            'string' => $this->checkString($value, $schema, $path),
            'number' => $this->checkNumber($value, $schema, $path),
            default => [],
        };
    }

    /**
     * Check the required and the declared or additional properties of an object.
     *
     * @param array<string, mixed> $value
     * @param array<string, mixed> $schema
     * @return list<string>
     */
    private function checkObject(array $value, array $schema, string $path): array
    {
        $errors = [];

        foreach ($schema['required'] ?? [] as $property) {
            if (! array_key_exists($property, $value)) {
                $errors[] = "{$path}: missing required property \"{$property}\"";
            }
        }

        foreach ($value as $property => $item) {
            $propertySchema = $schema['properties'][$property] ?? $schema['additionalProperties'] ?? null;

            if (is_array($propertySchema)) {
                $errors = [...$errors, ...$this->check($item, $propertySchema, "{$path}.{$property}")];
            }
        }

        return $errors;
    }

    /**
     * Check every item of a list.
     *
     * @param list<mixed> $value
     * @param array<string, mixed> $schema
     * @return list<string>
     */
    private function checkList(array $value, array $schema, string $path): array
    {
        if (! isset($schema['items'])) {
            return [];
        }

        $errors = [];

        foreach ($value as $index => $item) {
            $errors = [...$errors, ...$this->check($item, $schema['items'], "{$path}[{$index}]")];
        }

        return $errors;
    }

    /**
     * Check the length, enum and pattern of a string.
     *
     * @param array<string, mixed> $schema
     * @return list<string>
     */
    private function checkString(string $value, array $schema, string $path): array
    {
        if (isset($schema['minLength']) && mb_strlen($value) < $schema['minLength']) {
            return ["{$path}: must not be empty"];
        }

        if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            return ["{$path}: must be one of ".implode(', ', $schema['enum'])];
        }

        if (isset($schema['pattern']) && preg_match('/'.str_replace('/', '\/', $schema['pattern']).'/u', $value) !== 1) {
            return ["{$path}: must match {$schema['pattern']}"];
        }

        return [];
    }

    /**
     * Check the bounds of a number.
     *
     * @param array<string, mixed> $schema
     * @return list<string>
     */
    private function checkNumber(int|float $value, array $schema, string $path): array
    {
        if (isset($schema['minimum']) && $value < $schema['minimum']) {
            return ["{$path}: must be at least {$schema['minimum']}"];
        }

        if (isset($schema['maximum']) && $value > $schema['maximum']) {
            return ["{$path}: must be at most {$schema['maximum']}"];
        }

        return [];
    }

    /**
     * The first allowed JSON type the value has, or null when it has none of them.
     *
     * @param list<string> $types
     */
    private function typeOf(mixed $value, array $types): ?string
    {
        foreach ($types as $type) {
            $matches = match ($type) {
                'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
                'array' => is_array($value) && array_is_list($value),
                'string' => is_string($value),
                'number' => (is_int($value) || is_float($value)),
                'boolean' => is_bool($value),
                'null' => $value === null,
                default => false,
            };

            if ($matches) {
                return $type;
            }
        }

        return null;
    }

    /**
     * The allowed types as readable text: "string", "string or null", "string, number or array".
     *
     * @param list<string> $types
     */
    private function joinTypes(array $types): string
    {
        $last = array_pop($types);

        return $types === [] ? $last : implode(', ', $types)." or {$last}";
    }
}
