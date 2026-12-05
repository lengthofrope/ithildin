<?php

namespace App\Http\Controllers\Graph;

use App\Graph\CorrectionKind;
use App\Graph\FactCorrections;
use App\Graph\FactsAboutMembers;
use App\Graph\GraphWriteRefused;
use App\Http\Controllers\Controller;
use App\Models\Realm;
use App\Notes\NoteCapture;
use App\Realms\ActiveRealmResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The correction form for a fact about the signed-in member, and its submission for an admin's review.
 */
class FactCorrectionController extends Controller
{
    /**
     * @param ActiveRealmResolver $resolver the user's active realm
     * @param FactsAboutMembers $about the rule for which facts are about a member
     * @param FactCorrections $corrections turns a correction into a note and a correction extraction
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly FactsAboutMembers $about,
        private readonly FactCorrections $corrections,
    ) {
    }

    /**
     * Show the form: end the fact at a date, or replace its other end with a picked or new node, with an explanation.
     */
    public function create(Request $request, string $edge): View
    {
        $realm = $this->realm($request);
        $fact = $this->about->fact($request->user(), $realm, $edge);
        $replaced = $fact['from_id'] === $fact['person_id'] ? 'to' : 'from';

        return view('graph.correct', ['realm' => $realm, 'fact' => $fact, 'replacedLabel' => $fact["{$replaced}_label"]]);
    }

    /**
     * Submit the correction and go to the member's own person page with a status.
     *
     * @throws ValidationException when the input is invalid or the graph refuses the correction
     */
    public function store(Request $request, string $edge): RedirectResponse
    {
        $realm = $this->realm($request);
        $fact = $this->about->fact($request->user(), $realm, $edge);
        $data = $request->validate([
            'kind' => ['required', Rule::enum(CorrectionKind::class)],
            'valid_to' => ['nullable', 'date', 'before_or_equal:today'],
            'target_id' => ['nullable', 'string', 'max:255'],
            'target_name' => ['nullable', 'string', 'max:255', Rule::requiredIf(fn () => $request->input('kind') === CorrectionKind::Replace->value && blank($request->input('target_id')))],
            'text' => ['required', 'string', 'max:'.NoteCapture::MAX_LENGTH],
        ]);
        $kind = CorrectionKind::from($data['kind']);
        $target = $kind === CorrectionKind::Replace ? array_filter(['id' => $data['target_id'] ?? null, 'name' => $data['target_name'] ?? null]) : null;

        try {
            $this->corrections->correct(
                $request->user(),
                $realm,
                $edge,
                $kind,
                $data['text'],
                empty($data['valid_to']) ? null : CarbonImmutable::parse($data['valid_to']),
                $target,
            );
        } catch (GraphWriteRefused $refused) {
            throw ValidationException::withMessages(['kind' => $refused->getMessage()]);
        }

        return redirect()->route('graph.people.show', $fact['person_id'])->with('status', __('Your correction waits for the review of an admin.'));
    }

    /**
     * The user's active realm.
     */
    private function realm(Request $request): Realm
    {
        $realm = $this->resolver->resolve($request->user());
        abort_if($realm === null, 404);

        return $realm;
    }
}
