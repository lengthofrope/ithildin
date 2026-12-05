<?php

namespace App\Http\Controllers\Imports;

use App\Graph\UnknownOntologyType;
use App\Http\Controllers\Controller;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportFileReader;
use App\Imports\ImportMapping;
use App\Imports\ImportMappingForm;
use App\Imports\ImportPresets;
use App\Imports\InvalidImportMapping;
use App\Models\ImportPreset;
use App\Realms\ActiveRealmResolver;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Saves the mapping of a batch as a preset and applies a preset to a batch.
 */
class ImportPresetController extends Controller
{
    use ResolvesImportBatch;

    private const APPLICABLE = [ImportBatchStatus::Uploaded, ImportBatchStatus::Review, ImportBatchStatus::Failed];

    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param RealmAccess $access the rule for who may write in which realm
     * @param ImportPresets $presets saves and applies presets
     * @param ImportMappingForm $form converts the form fields into a mapping array
     * @param ImportFileReader $reader reads the headers of the file
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly RealmAccess $access,
        private readonly ImportPresets $presets,
        private readonly ImportMappingForm $form,
        private readonly ImportFileReader $reader,
    ) {
    }

    /**
     * Save the submitted mapping under the given name.
     *
     * @throws AuthorizationException when the user may not write in the batch's realm
     */
    public function store(Request $request, int $batch): RedirectResponse
    {
        $batch = $this->writableBatch($request, $this->resolver, $this->access, $batch);
        $data = $request->validate(['preset_name' => ['required', 'string', 'max:255']]);
        $headers = $this->reader->headers(Storage::disk('local')->path($batch->stored_path), $batch->sheet);

        $errors = $this->form->errors($request->all(), $headers);

        if ($errors !== []) {
            return redirect()->route('imports.show', $batch)->withInput()->withErrors($errors);
        }

        try {
            $mapping = ImportMapping::fromArray($this->form->toMapping($request->all(), $headers));
        } catch (InvalidImportMapping|UnknownOntologyType $exception) {
            return redirect()->route('imports.show', $batch)->withInput()->withErrors(['mapping' => $exception->getMessage()]);
        }

        $this->presets->save($request->user(), $batch->realm, trim($data['preset_name']), $mapping);

        return redirect()->route('imports.show', $batch)->with('status', __('Preset :name saved.', ['name' => trim($data['preset_name'])]));
    }

    /**
     * Apply a preset of the realm to the batch; a batch that is not waiting for a mapping is refused.
     *
     * @throws AuthorizationException when the user may not write in the batch's realm
     */
    public function apply(Request $request, int $batch): RedirectResponse
    {
        $batch = $this->writableBatch($request, $this->resolver, $this->access, $batch);

        if (! in_array($batch->status, self::APPLICABLE, true)) {
            return redirect()->route('imports.show', $batch)->withErrors(['preset_id' => __('The batch is :status; a preset cannot be applied now.', ['status' => $batch->status->value])]);
        }
        $data = $request->validate(['preset_id' => ['required', 'integer']]);
        $preset = ImportPreset::query()->where('realm_id', $batch->realm_id)->find($data['preset_id']);

        if ($preset === null) {
            return redirect()->route('imports.show', $batch)->withErrors(['preset_id' => __('Choose a preset of this realm.')]);
        }

        try {
            $this->presets->apply($preset, $batch);
        } catch (InvalidImportMapping $exception) {
            return redirect()->route('imports.show', $batch)->withErrors(['preset_id' => $exception->getMessage()]);
        }

        return redirect()->route('imports.show', $batch)->with('status', __('Preset :name applied.', ['name' => $preset->name]));
    }
}
