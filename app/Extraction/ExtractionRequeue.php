<?php

namespace App\Extraction;

use App\Models\Extraction;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Runs a failed extraction again: the failed one is superseded and a new extraction of the same note is queued.
 */
class ExtractionRequeue
{
    /**
     * @param Extractor $extractor creates and dispatches the new extraction
     */
    public function __construct(private readonly Extractor $extractor)
    {
    }

    /**
     * Supersede the failed extraction and queue a new one for its note; a failing dispatch is reported and the new extraction comes back failed with the reason, so it can be re-queued again; when no new extraction could be created the failed one is restored.
     *
     * @throws AuthorizationException when the user may not review the extraction
     * @throws ReviewDecisionRefused when the extraction is not failed (any more) or its note is withdrawn
     */
    public function requeue(User $user, Extraction $extraction): Extraction
    {
        if (Gate::forUser($user)->denies('decide', $extraction)) {
            throw new AuthorizationException('You may not review the proposals of this note.');
        }

        $note = $extraction->note;

        if ($note->withdrawn_at !== null) {
            throw new ReviewDecisionRefused('This note was withdrawn, so it cannot be extracted again.');
        }

        $superseded = Extraction::query()->whereKey($extraction->id)->where('status', ExtractionStatus::Failed->value)->update(['status' => ExtractionStatus::Superseded->value]);

        if ($superseded !== 1) {
            throw new ReviewDecisionRefused('Only a failed extraction can be extracted again.');
        }

        try {
            return $this->extractor->queue($note);
        } catch (Throwable $failure) {
            report($failure);

            return Extraction::query()->where('note_id', $note->id)->where('id', '>', $extraction->id)->latest('id')->first()
                ?? $this->restore($extraction);
        }
    }

    /**
     * Put the superseded extraction back to failed when no new extraction could be created, so the note stays on the failed list.
     */
    private function restore(Extraction $extraction): Extraction
    {
        Extraction::query()->whereKey($extraction->id)->where('status', ExtractionStatus::Superseded->value)->update(['status' => ExtractionStatus::Failed->value]);

        return $extraction->refresh();
    }
}
