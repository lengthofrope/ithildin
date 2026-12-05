<?php

namespace App\Http\Controllers\Admin;

use App\Graph\DuplicateCheck;
use App\Graph\GraphWriteRefused;
use App\Graph\NodeMerge;
use App\Http\Controllers\Controller;
use App\Models\MergeCandidate;
use App\Models\Realm;
use App\Realms\ActiveRealmResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Admin › Merge candidates: realm admins merge or dismiss the pairs of their realm, global admins those of every realm and also see the rare relationship types.
 */
class MergeCandidateController extends Controller
{
    use ResolvesManagedRealm;

    /**
     * @param NodeMerge $merger merges two nodes and enforces who may
     * @param DuplicateCheck $check reads the rare relationship types
     * @param ActiveRealmResolver $resolver the active realm of a realm admin
     */
    public function __construct(
        private readonly NodeMerge $merger,
        private readonly DuplicateCheck $check,
        private readonly ActiveRealmResolver $resolver,
    ) {
    }

    /**
     * Show the open pairs: those of every realm to a global admin, those of the active realm to its realm admin.
     *
     * @throws AuthorizationException when the user is neither a global admin nor a realm admin of the active realm
     */
    public function index(Request $request): View
    {
        $user = $request->user();
        $realms = $user->is_global_admin ? Realm::query()->orderBy('name')->get() : collect([$this->authorisedRealm($request)]);

        return view('admin.merge-candidates.index', [
            'candidates' => MergeCandidate::query()->with('realm')->whereIn('realm_id', $realms->pluck('id'))->where('status', MergeCandidate::OPEN)
                ->orderBy('realm_id')->orderBy('label')->orderBy('name_a')->orderBy('id')->get()->groupBy('realm_id'),
            'rareTypes' => $user->is_global_admin ? $realms->mapWithKeys(fn (Realm $realm) => [$realm->id => $this->check->rareTypes($realm)])->filter() : collect(),
            'realms' => $realms->keyBy('id'),
            'threshold' => (int) config('ithildin.duplicates.rare_type_threshold'),
        ]);
    }

    /**
     * Merge the second node of the pair into the first.
     *
     * @throws AuthorizationException when the user may not merge nodes in the realm of the pair
     * @throws ValidationException when the pair is decided already or the merge is refused
     */
    public function merge(Request $request, MergeCandidate $candidate): RedirectResponse
    {
        $this->open($request, $candidate);

        try {
            $this->merger->merge($request->user(), $candidate->realm, $candidate->node_a_id, $candidate->node_b_id);
        } catch (GraphWriteRefused $refused) {
            throw ValidationException::withMessages(['candidate' => $refused->getMessage()]);
        }

        $this->decide($request, $candidate, MergeCandidate::MERGED);

        return redirect()->route('admin.merge-candidates.index')->with('status', 'merged');
    }

    /**
     * Keep both nodes and stop proposing the pair.
     *
     * @throws AuthorizationException when the user may not merge nodes in the realm of the pair
     * @throws ValidationException when the pair is decided already
     */
    public function dismiss(Request $request, MergeCandidate $candidate): RedirectResponse
    {
        $this->open($request, $candidate);
        $this->decide($request, $candidate, MergeCandidate::DISMISSED);

        return redirect()->route('admin.merge-candidates.index')->with('status', 'dismissed');
    }

    /**
     * The active realm when the user may merge nodes in it.
     *
     * @throws AuthorizationException when the user may not
     */
    private function authorisedRealm(Request $request): Realm
    {
        $realm = $this->managedRealm($request, $this->resolver);
        $this->merger->authorize($request->user(), $realm);

        return $realm;
    }

    /**
     * Check that the user may merge nodes in the realm of the pair and that the pair is still open.
     *
     * @throws AuthorizationException when the user may not
     * @throws ValidationException when the pair is decided already
     */
    private function open(Request $request, MergeCandidate $candidate): void
    {
        $this->merger->authorize($request->user(), $candidate->realm);

        if ($candidate->status !== MergeCandidate::OPEN) {
            throw ValidationException::withMessages(['candidate' => __('This pair is decided already.')]);
        }
    }

    /**
     * Record the decision and who took it.
     */
    private function decide(Request $request, MergeCandidate $candidate, string $status): void
    {
        $candidate->update(['status' => $status, 'decided_by' => $request->user()->id, 'decided_at' => now()]);
    }
}
