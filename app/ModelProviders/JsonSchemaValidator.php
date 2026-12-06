<?php

namespace App\ModelProviders;

/**
 * Validates a decoded schema-constrained model reply against the subset of JSON Schema the app sends as chat format: type (with null), required, properties, additionalProperties, items, minLength, enum, pattern, minimum and maximum.
 */
class JsonSchemaValidator
{
    /**
     * Validate a decoded value against the schema and return its violations, each prefixed with its path; empty when valid.
     *
     * @param array<string, mixed> $schema
     * @return list<string>
     */
    public function validate(mixed $value, array $schema): array
    {
        return $this->check($value, $schema, '$');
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
