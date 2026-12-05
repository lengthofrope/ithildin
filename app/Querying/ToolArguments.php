<?php

namespace App\Querying;

/**
 * Checks tool call arguments against a tool's JSON schema: required keys, types, enums, integer bounds and unknown keys.
 */
final class ToolArguments
{
    /**
     * Validate the arguments and return an error result naming the first bad field, or null when they are valid.
     *
     * @param array<string, mixed> $schema the tool's object schema
     * @param array<mixed> $arguments the arguments the model sent
     */
    public static function validate(array $schema, array $arguments): ?ToolResult
    {
        $properties = $schema['properties'] ?? [];

        foreach ($schema['required'] ?? [] as $field) {
            if (! array_key_exists($field, $arguments)) {
                return ToolResult::error(sprintf('The argument "%s" is required.', $field));
            }
        }

        foreach ($arguments as $field => $value) {
            if (! isset($properties[$field])) {
                if (($schema['additionalProperties'] ?? true) === false) {
                    return ToolResult::error(sprintf('The argument "%s" is unknown; allowed: %s.', $field, implode(', ', array_keys($properties))));
                }

                continue;
            }

            $problem = self::problem($properties[$field], $value);

            if ($problem !== null) {
                return ToolResult::error(sprintf('The argument "%s" %s.', $field, $problem));
            }
        }

        return null;
    }

    /**
     * Describe what is wrong with one value, or null when it fits its property schema.
     *
     * @param array<string, mixed> $property the property schema
     */
    private static function problem(array $property, mixed $value): ?string
    {
        $types = (array) ($property['type'] ?? []);

        if ($types !== [] && ! array_any($types, fn (string $candidate): bool => self::hasType($candidate, $value))) {
            return sprintf('must be of type %s', implode(' or ', $types));
        }

        if (isset($property['enum']) && ! in_array($value, $property['enum'], true)) {
            return sprintf('must be one of: %s', implode(', ', $property['enum']));
        }

        if (isset($property['minimum']) && is_numeric($value) && ! is_string($value) && $value < $property['minimum']) {
            return sprintf('must be at least %s', $property['minimum']);
        }

        if (isset($property['maximum']) && is_numeric($value) && ! is_string($value) && $value > $property['maximum']) {
            return sprintf('must be at most %s', $property['maximum']);
        }

        if (in_array('array', $types, true) && is_array($value) && isset($property['items'])) {
            foreach ($value as $item) {
                $itemProblem = self::problem($property['items'], $item);

                if ($itemProblem !== null) {
                    return 'has an item that '.$itemProblem;
                }
            }
        }

        return null;
    }

    /**
     * Whether the value has the JSON schema type.
     */
    private static function hasType(string $type, mixed $value): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'array' => is_array($value) && array_is_list($value),
            'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
            'null' => $value === null,
            default => false,
        };
    }
}
