<?php

namespace App\Http\Controllers\Imports;

use App\Graph\Ontology;
use App\Http\Controllers\Controller;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportFileReader;
use App\Imports\ImportMappingForm;
use App\Models\ImportBatch;
use App\Models\ImportPreset;
use App\Realms\ActiveRealmResolver;
use App\Realms\RealmAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

/**
 * Shows one batch: its headers and first rows, the mapping form and the preset picker.
 */
class ImportBatchController extends Controller
{
    use ResolvesImportBatch;

    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param RealmAccess $access the rule for who may write in which realm
     * @param ImportFileReader $reader reads the headers and first rows of the file
     * @param ImportMappingForm $form converts between form fields and mapping arrays
     * @param Ontology $ontology the only reader of the ontology config
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly RealmAccess $access,
        private readonly ImportFileReader $reader,
        private readonly ImportMappingForm $form,
        private readonly Ontology $ontology,
    ) {
    }

    /**
     * Show the batch.
     */
    public function show(Request $request, int $batch): View
    {
        $batch = $this->visibleBatch($request, $this->resolver, $batch);
        $path = Storage::disk('local')->path($batch->stored_path);
        $labels = array_values(array_diff($this->ontology->labels(), ['Note']));
        $relationshipTypes = array_values(array_diff($this->ontology->relationshipTypes(), ['MENTIONED_IN', 'SAME_AS']));
        $mayWrite = $this->access->mayWrite($request->user(), $batch->realm);

        return view('imports.show', [
            'batch' => $batch,
            'mayWrite' => $mayWrite,
            'mayManage' => $this->access->mayManageMembers($request->user(), $batch->realm),
            'running' => in_array($batch->status, [ImportBatchStatus::Proposing, ImportBatchStatus::Writing], true),
            'headers' => $this->reader->headers($path, $batch->sheet),
            'rows' => $this->reader->preview($path, $batch->sheet),
            'presets' => ImportPreset::query()->where('realm_id', $batch->realm_id)->orderBy('name')->get(),
            'labels' => $labels,
            'targets' => $this->targets($labels),
            'relationshipTypes' => $relationshipTypes,
            'endpoints' => $this->endpoints($relationshipTypes),
            'values' => $this->formValues($request, $batch),
        ]);
    }

    /**
     * The allowed kind pairs of every relationship type, for the mapping form to filter the relation choices with.
     *
     * @param list<string> $types
     *
     * @return array<string, list<array{string, string}>>
     */
    private function endpoints(array $types): array
    {
        $pairs = [];

        foreach ($types as $type) {
            $ends = $this->ontology->endpoints($type);

            foreach ($ends['from'] as $from) {
                foreach ($ends['to'] as $to) {
                    $pairs[$type][] = [$from, $to];
                }
            }
        }

        return $pairs;
    }

    /**
     * Every label.property choice of the ontology.
     *
     * @param list<string> $labels
     *
     * @return list<string>
     */
    private function targets(array $labels): array
    {
        $targets = [];

        foreach ($labels as $label) {
            foreach ($this->ontology->properties($label) as $property) {
                $targets[] = "{$label}.{$property}";
            }
        }

        return $targets;
    }

    /**
     * The values to fill the mapping form with: what was submitted when the form comes back with errors, else the mapping the batch was proposed with, else the applied preset.
     *
     * @return array<string, mixed>
     */
    private function formValues(Request $request, ImportBatch $batch): array
    {
        $old = $request->session()->getOldInput();

        if ($old !== [] && isset($old['columns'])) {
            $headers = $this->reader->headers(Storage::disk('local')->path($batch->stored_path), $batch->sheet);

            return $this->form->toForm($this->form->toMapping($old, $headers));
        }

        return $this->form->toForm($batch->mapping ?? $batch->preset?->mapping);
    }
}
