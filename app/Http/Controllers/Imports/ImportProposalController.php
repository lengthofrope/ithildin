<?php

namespace App\Http\Controllers\Imports;

use App\Graph\Ontology;
use App\Graph\UnknownOntologyType;
use App\Http\Controllers\Controller;
use App\Imports\FixedNodes;
use App\Imports\ImportBatchOwner;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportFileReader;
use App\Imports\ImportMapping;
use App\Imports\ImportMappingForm;
use App\Imports\InvalidImportMapping;
use App\Imports\ProposeImportBatch;
use App\Realms\ActiveRealmResolver;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Starts the proposals of a batch with the submitted mapping.
 */
class ImportProposalController extends Controller
{
    use ResolvesImportBatch;

    private const PROPOSABLE = [ImportBatchStatus::Uploaded, ImportBatchStatus::Review, ImportBatchStatus::Failed];

    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param RealmAccess $access the rule for who may write in which realm
     * @param ImportMappingForm $form converts the form fields into a mapping array
     * @param ImportFileReader $reader reads the headers of the file
     * @param Ontology $ontology the only reader of the ontology config
     * @param FixedNodes $fixedNodes checks the chosen owner person
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly RealmAccess $access,
        private readonly ImportMappingForm $form,
        private readonly ImportFileReader $reader,
        private readonly Ontology $ontology,
        private readonly FixedNodes $fixedNodes,
    ) {
    }

    /**
     * Validate the mapping and the owner, save the owner on the batch and queue the proposals job; a batch that is not waiting for a mapping is refused.
     *
     * @throws AuthorizationException when the user may not write in the batch's realm
     */
    public function store(Request $request, int $batch): RedirectResponse
    {
        $batch = $this->writableBatch($request, $this->resolver, $this->access, $batch);
        $back = redirect()->route('imports.show', $batch);

        if (! in_array($batch->status, self::PROPOSABLE, true)) {
            return $back->withInput()->withErrors(['mapping' => __('The batch is :status; it cannot be proposed now.', ['status' => $batch->status->value])]);
        }

        $headers = $this->reader->headers(Storage::disk('local')->path($batch->stored_path), $batch->sheet);

        $errors = $this->form->errors($request->all(), $headers);

        if ($errors !== []) {
            return $back->withInput()->withErrors($errors);
        }

        try {
            $mapping = ImportMapping::fromArray($this->form->toMapping($request->all(), $headers));
            $owner = ImportBatchOwner::fromInput($request->all(), $mapping->labels(), $this->ontology);

            if ($owner !== null) {
                $this->fixedNodes->name($batch, ImportBatchOwner::PERSON, $owner->nodeId);
            }
        } catch (InvalidImportMapping|UnknownOntologyType $exception) {
            return $back->withInput()->withErrors(['mapping' => $exception->getMessage()]);
        }

        $batch->update(ImportBatchOwner::columns($owner));
        ProposeImportBatch::dispatch($batch->id, $mapping->toArray());

        return $back->with('status', __('Proposals queued.'))->with('queued', true);
    }
}
