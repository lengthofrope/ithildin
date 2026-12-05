<?php

namespace App\Graph;

use DateTimeImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Reads and writes the version-controlled file of approved ontology types (ADR-015).
 */
class OntologyAdditions
{
    private const DEFAULT_PATH = 'config/ontology-additions.json';

    private const LABEL_PATTERN = '/^[A-Z][A-Za-z0-9]*$/';

    private const RELATIONSHIP_PATTERN = '/^[A-Z][A-Z0-9]*(_[A-Z0-9]+)*$/';

    private readonly string $path;

    /**
     * @param string|null $path The additions file; the one in config/ when null.
     */
    public function __construct(?string $path = null)
    {
        $this->path = $path ?? base_path(self::DEFAULT_PATH);
    }

    /**
     * Merge the labels and relationship types of an additions file into an ontology config array.
     *
     * @param array<string, mixed> $base
     *
     * @return array<string, mixed>
     */
    public static function merge(array $base, string $path): array
    {
        $additions = self::read($path);

        $base['labels'] = [...($base['labels'] ?? []), ...$additions['labels']];
        $base['relationships'] = [...($base['relationships'] ?? []), ...$additions['relationships']];

        return $base;
    }

    /**
     * Add an approved label or relationship type to the file and to the running config, under a lock so two approvals at once cannot overwrite each other's read-modify-write.
     *
     * @param string $kind `label` or `relationship`
     * @param list<string> $from Start labels of a relationship.
     * @param list<string> $to End labels of a relationship.
     *
     * @throws OntologyAdditionRefused
     */
    public function add(string $kind, string $name, string $description, array $from = [], array $to = []): void
    {
        $section = $kind === 'label' ? 'labels' : 'relationships';

        $entry = Cache::lock('ontology-additions', 10)->block(5, function () use ($kind, $name, $description, $from, $to, $section): array {
            $document = self::read($this->path);
            $other = $section === 'labels' ? 'relationships' : 'labels';

            if (isset($document[$other][$name])) {
                throw new OntologyAdditionRefused("\"{$name}\" is already approved as another kind of type.");
            }

            $entry = $this->entry($kind, $name, $description, $from, $to, $document[$section][$name] ?? null);
            $document[$section][$name] = $entry;
            $this->write($document);

            return $entry;
        });

        config()->set("ontology.{$section}.{$name}", $entry);
    }

    /**
     * Read the file; a missing or unreadable file counts as no additions.
     *
     * @return array{labels: array<string, array<string, mixed>>, relationships: array<string, array<string, mixed>>}
     */
    private static function read(string $path): array
    {
        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $decoded = is_array($decoded) ? $decoded : [];

        return [
            'labels' => is_array($decoded['labels'] ?? null) ? $decoded['labels'] : [],
            'relationships' => is_array($decoded['relationships'] ?? null) ? $decoded['relationships'] : [],
        ];
    }

    /**
     * Validate the arguments and build the stored entry.
     *
     * @param list<string> $from
     * @param list<string> $to
     * @param array<string, mixed>|null $approved The entry already approved under this name, if any.
     *
     * @return array<string, mixed>
     *
     * @throws OntologyAdditionRefused
     */
    private function entry(string $kind, string $name, string $description, array $from, array $to, ?array $approved): array
    {
        $ontology = new Ontology();

        if (trim($description) === '') {
            throw new OntologyAdditionRefused('A description is required.');
        }

        $base = ['description' => trim($description)];
        $approvedAt = ['approved_at' => (new DateTimeImmutable())->format(DATE_ATOM)];

        if ($kind === 'label') {
            $this->assertName($name, self::LABEL_PATTERN, 'PascalCase', $approved === null && in_array($name, $ontology->labels(), true));

            return [...$base, 'naming_property' => 'name', 'properties' => ['name', 'aliases'], ...$approvedAt];
        }

        if ($kind !== 'relationship') {
            throw new OntologyAdditionRefused("Unknown type kind \"{$kind}\".");
        }

        $this->assertName($name, self::RELATIONSHIP_PATTERN, 'UPPER_SNAKE_CASE', $approved === null && $this->relationshipExists($ontology, $name));
        $this->assertEndpoints($ontology, $from, $to);
        $this->assertSameEndpoints($approved, $name, $from, $to);

        return [...$base, 'from' => array_values($from), 'to' => array_values($to), ...$approvedAt];
    }

    /**
     * Throw when an approved relationship is re-added with other endpoints; endpoint order does not matter.
     *
     * @param array<string, mixed>|null $approved
     * @param list<string> $from
     * @param list<string> $to
     *
     * @throws OntologyAdditionRefused
     */
    private function assertSameEndpoints(?array $approved, string $name, array $from, array $to): void
    {
        if ($approved === null) {
            return;
        }

        $same = fn (array $a, array $b): bool => array_diff($a, $b) === [] && array_diff($b, $a) === [];

        if (! $same($approved['from'] ?? [], $from) || ! $same($approved['to'] ?? [], $to)) {
            throw new OntologyAdditionRefused("\"{$name}\" is already approved with other endpoints.");
        }
    }

    /**
     * Throw unless the name has the case style of its kind and is not taken.
     *
     * @throws OntologyAdditionRefused
     */
    private function assertName(string $name, string $pattern, string $style, bool $exists): void
    {
        if (preg_match($pattern, $name) !== 1) {
            throw new OntologyAdditionRefused("\"{$name}\" is not {$style}.");
        }

        if ($exists) {
            throw new OntologyAdditionRefused("\"{$name}\" already exists in the ontology.");
        }
    }

    /**
     * Whether the name is a relationship type or a synonym, ignoring case.
     */
    private function relationshipExists(Ontology $ontology, string $name): bool
    {
        try {
            $ontology->canonicalRelationship($name);

            return true;
        } catch (UnknownOntologyType) {
            return false;
        }
    }

    /**
     * Throw unless both endpoint lists are filled with known labels.
     *
     * @param list<string> $from
     * @param list<string> $to
     *
     * @throws OntologyAdditionRefused
     */
    private function assertEndpoints(Ontology $ontology, array $from, array $to): void
    {
        if ($from === [] || $to === []) {
            throw new OntologyAdditionRefused('A relationship needs at least one start and one end label.');
        }

        foreach ([...$from, ...$to] as $label) {
            if (! in_array($label, $ontology->labels(), true)) {
                throw new OntologyAdditionRefused("Unknown endpoint label \"{$label}\".");
            }
        }
    }

    /**
     * Replace the file atomically: write a sibling temporary file, then rename it over the original.
     *
     * @param array<string, mixed> $document
     */
    private function write(array $document): void
    {
        $document = [
            'labels' => $document['labels'] === [] ? new \stdClass() : $document['labels'],
            'relationships' => $document['relationships'] === [] ? new \stdClass() : $document['relationships'],
        ];
        $temporary = $this->path.'.'.bin2hex(random_bytes(4));

        file_put_contents($temporary, json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL);
        rename($temporary, $this->path);
    }
}
