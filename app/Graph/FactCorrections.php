<?php

namespace App\Graph;

use App\Extraction\ExtractionItemKind;
use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionStatus;
use App\Models\Extraction;
use App\Models\ExtractionItem;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteCapture;
use App\Notes\NoteOrigin;
use App\Notes\NoteVisibility;
use App\Permissions\PermissionFilter;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * A member's correction of a fact about themselves: a note by the member and a correction extraction that a realm or global admin reviews; nothing changes in the graph until then.
 */
class FactCorrections
{
    /**
     * @param FactsAboutMembers $about the rule for which facts are about a member
     * @param NoteCapture $capture the single write path for notes
     * @param PermissionFilter $permissions the single rule for what a user may see
     * @param Neo4jConnection $connection the app's Neo4j client binding
     */
    public function __construct(
        private readonly FactsAboutMembers $about,
        private readonly NoteCapture $capture,
        private readonly PermissionFilter $permissions,
        private readonly Neo4jConnection $connection,
    ) {
    }

    /**
     * Correct a fact about the member: capture the explanation as a correction note with the fact's visibility and propose the closure of the fact at the given date (else the note's time) and, for a replace, the same fact from the member's side to the target from that moment.
     *
     * @param string $edgeId the fact to correct
     * @param string $text the member's explanation
     * @param DateTimeInterface|null $validTo the day the fact stopped holding; null for the moment of the correction
     * @param array{id?: string, name?: string}|null $target for a replace: a visible node of the replaced end's label by id, or a new one by name
     *
     * @throws AuthorizationException when the fact is not about the member
     * @throws GraphWriteRefused when the fact is closed, the end does not lie after its start or the target is missing or does not fit
     */
    public function correct(User $member, Realm $realm, string $edgeId, CorrectionKind $kind, string $text, ?DateTimeInterface $validTo = null, ?array $target = null): Extraction
    {
        $fact = $this->about->fact($member, $realm, $edgeId);

        if ($fact['closed']) {
            throw new GraphWriteRefused('This fact was closed meanwhile; there is nothing left to correct.');
        }

        $end = $validTo === null ? null : CarbonImmutable::parse($validTo->format('Y-m-d'), 'UTC')->startOfDay();

        $ends = $kind === CorrectionKind::Replace ? $this->replacedEnds($member, $realm, $fact, $target) : null;

        return DB::transaction(function () use ($member, $realm, $fact, $text, $end, $ends): Extraction {
            $description = "{$fact['from_name']} {$fact['type']} {$fact['to_name']} (since ".CarbonImmutable::parse($fact['valid_from'])->toDateString().')';
            $note = $this->capture->capture(
                $member,
                $realm,
                "Correction of {$description}:\n\n{$text}",
                NoteVisibility::from($fact['visibility']),
                origin: NoteOrigin::Correction,
            )->note->refresh();
            $closing = $end ?? CarbonImmutable::instance($note->created_at);
            $start = CarbonImmutable::parse($fact['valid_from']);

            if ($closing <= $start) {
                throw new GraphWriteRefused('The fact can only end after it started ('.$start->toDateString().').');
            }

            $moment = $closing->format(DateTimeInterface::RFC3339_EXTENDED);
            $extraction = Extraction::create(['note_id' => $note->id, 'realm_id' => $realm->id, 'status' => ExtractionStatus::Proposed]);

            $this->item($extraction, ExtractionItemKind::Closure, 'c1', ['edge_id' => $fact['id'], 'description' => $description, 'valid_to' => $moment]);

            if ($ends !== null) {
                $this->item($extraction, ExtractionItemKind::Edge, 'e1', ['type' => $fact['type'], 'from' => 'from', 'to' => 'to', 'valid_from' => $moment, 'ends' => $ends]);
            }

            return $extraction;
        });
    }

    /**
     * Store one proposed item of the correction extraction.
     *
     * @param array<string, mixed> $proposal
     */
    private function item(Extraction $extraction, ExtractionItemKind $kind, string $key, array $proposal): void
    {
        ExtractionItem::create([
            'extraction_id' => $extraction->id,
            'realm_id' => $extraction->realm_id,
            'kind' => $kind->value,
            'key' => $key,
            'proposal' => $proposal,
            'confidence' => 1.0,
            'status' => ExtractionItemStatus::Proposed,
        ]);
    }

    /**
     * The ends of the replacing fact: the member's person stays, the other end becomes the target.
     *
     * @param array{from_id: string, to_id: string, from_label: string, to_label: string, from_name: string, to_name: string, person_id: string} $fact
     * @param array{id?: string, name?: string}|null $target
     * @return array{from: array{label: string, id: string|null, name: string, new: bool}, to: array{label: string, id: string|null, name: string, new: bool}}
     *
     * @throws GraphWriteRefused when the target is missing, not a visible node of the replaced end's label, the replaced end itself or the member's own person
     */
    private function replacedEnds(User $member, Realm $realm, array $fact, ?array $target): array
    {
        $replaced = $fact['from_id'] === $fact['person_id'] ? 'to' : 'from';
        $label = $fact["{$replaced}_label"];
        $new = $this->target($member, $realm, $label, $target);

        if ($new['id'] !== null && $new['id'] === $fact["{$replaced}_id"]) {
            throw new GraphWriteRefused('The replacement is the same as the fact you correct.');
        }

        if ($new['id'] !== null && $new['id'] === $fact['person_id']) {
            throw new GraphWriteRefused('A fact about you cannot point back to yourself.');
        }

        $ends = [
            'from' => ['label' => $fact['from_label'], 'id' => $fact['from_id'], 'name' => $fact['from_name'], 'new' => false],
            'to' => ['label' => $fact['to_label'], 'id' => $fact['to_id'], 'name' => $fact['to_name'], 'new' => false],
        ];
        $ends[$replaced] = $new;

        return $ends;
    }

    /**
     * The target of a replace: a node of the label the member sees in the realm, or a new node of the label by name.
     *
     * @param array{id?: string, name?: string}|null $target
     * @return array{label: string, id: string|null, name: string, new: bool}
     *
     * @throws GraphWriteRefused when there is no target, the node is not visible or of another label, or the name is empty
     */
    private function target(User $member, Realm $realm, string $label, ?array $target): array
    {
        $id = $target['id'] ?? null;

        if (is_string($id) && $id !== '') {
            $visible = $this->permissions->visibleNode($member, $realm, 'n');
            $rows = $this->connection->client()->run(
                "MATCH (n {id: \$id}) WHERE labels(n)[0] = \$label AND {$visible->where} RETURN coalesce(n.name, n.title) AS name LIMIT 1",
                [...$visible->parameters, 'id' => $id, 'label' => $label],
            );

            if ($rows->isEmpty()) {
                throw new GraphWriteRefused("Pick a {$label} you can see in this realm.");
            }

            return ['label' => $label, 'id' => $id, 'name' => (string) $rows->first()->get('name'), 'new' => false];
        }

        $name = trim((string) ($target['name'] ?? ''));

        if ($name === '') {
            throw new GraphWriteRefused("Pick a {$label} or give the name of a new one.");
        }

        return ['label' => $label, 'id' => null, 'name' => $name, 'new' => true];
    }
}
