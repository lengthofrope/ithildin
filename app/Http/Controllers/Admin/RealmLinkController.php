<?php

namespace App\Http\Controllers\Admin;

use App\Graph\GraphWriteRefused;
use App\Http\Controllers\Controller;
use App\Models\Realm;
use App\Models\RealmLink;
use App\Models\SameAsProposal;
use App\RealmLinks\RealmLinker;
use App\RealmLinks\RealmLinkRefused;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Admin › Realm links: global admins link realms, decide their SAME_AS proposals and unlink them.
 */
class RealmLinkController extends Controller
{
    /**
     * @param RealmLinker $linker links, decides and unlinks, and enforces the global admin rule
     */
    public function __construct(private readonly RealmLinker $linker)
    {
    }

    /**
     * Show the active links with their open proposals, the earlier links and the link form.
     *
     * @throws AuthorizationException when the user is not a global admin
     */
    public function index(Request $request): View
    {
        $this->linker->authorize($request->user());

        $links = RealmLink::query()->with(['realmA', 'realmB', 'linkedBy', 'unlinkedBy'])->orderByDesc('linked_at')->orderByDesc('id')->get();

        return view('admin.realm-links.index', [
            'active' => $links->filter(fn (RealmLink $link) => $link->isActive())->values(),
            'past' => $links->reject(fn (RealmLink $link) => $link->isActive())->values(),
            'proposals' => SameAsProposal::query()
                ->whereIn('realm_link_id', $links->filter(fn (RealmLink $link) => $link->isActive())->pluck('id'))
                ->where('status', SameAsProposal::OPEN)
                ->orderBy('label')->orderBy('name_a')->orderBy('id')
                ->get()
                ->groupBy('realm_link_id'),
            'realms' => Realm::query()->orderBy('name')->get(),
        ]);
    }

    /**
     * Link the two realms of the form.
     *
     * @throws AuthorizationException when the user is not a global admin
     */
    public function store(Request $request): RedirectResponse
    {
        $this->linker->authorize($request->user());

        $data = $request->validate([
            'realm_a' => ['required', 'integer', 'exists:realms,id'],
            'realm_b' => ['required', 'integer', 'exists:realms,id'],
        ]);

        try {
            $this->linker->link($request->user(), Realm::findOrFail($data['realm_a']), Realm::findOrFail($data['realm_b']));
        } catch (RealmLinkRefused $refused) {
            throw ValidationException::withMessages(['realm_b' => $refused->getMessage()]);
        }

        return redirect()->route('admin.realm-links.index')->with('status', 'realms-linked');
    }

    /**
     * Approve a SAME_AS proposal.
     *
     * @throws AuthorizationException when the user is not a global admin
     */
    public function approve(Request $request, SameAsProposal $proposal): RedirectResponse
    {
        return $this->decide(fn () => $this->linker->approve($request->user(), $proposal), 'same-as-approved');
    }

    /**
     * Reject a SAME_AS proposal.
     *
     * @throws AuthorizationException when the user is not a global admin
     */
    public function reject(Request $request, SameAsProposal $proposal): RedirectResponse
    {
        return $this->decide(fn () => $this->linker->reject($request->user(), $proposal), 'same-as-rejected');
    }

    /**
     * Queue the SAME_AS proposals of an active link again, so nodes created after linking get proposed.
     *
     * @throws AuthorizationException when the user is not a global admin
     * @throws ValidationException when the link is already unlinked
     */
    public function propose(Request $request, RealmLink $link): RedirectResponse
    {
        try {
            $this->linker->propose($request->user(), $link);
        } catch (RealmLinkRefused $refused) {
            throw ValidationException::withMessages(['link' => $refused->getMessage()]);
        }

        return redirect()->route('admin.realm-links.index')->with('status', 'same-as-proposing');
    }

    /**
     * Ask before unlinking: name both realms and say how many approved SAME_AS edges the unlink closes.
     *
     * @throws AuthorizationException when the user is not a global admin
     * @throws ValidationException when the link is already unlinked
     */
    public function confirmUnlink(Request $request, RealmLink $link): View
    {
        $this->linker->authorize($request->user());

        if (! $link->isActive()) {
            throw ValidationException::withMessages(['link' => __('These realms are already unlinked.')]);
        }

        return view('admin.realm-links.confirm-unlink', [
            'link' => $link->load(['realmA', 'realmB']),
            'closing' => $link->proposals()->where('status', SameAsProposal::APPROVED)->count(),
        ]);
    }

    /**
     * Unlink the realms of a link.
     *
     * @throws AuthorizationException when the user is not a global admin
     */
    public function destroy(Request $request, RealmLink $link): RedirectResponse
    {
        try {
            $this->linker->unlink($request->user(), $link);
        } catch (RealmLinkRefused $refused) {
            throw ValidationException::withMessages(['link' => $refused->getMessage()]);
        }

        return redirect()->route('admin.realm-links.index')->with('status', 'realms-unlinked');
    }

    /**
     * Run a decision and send a refusal back as an error on the proposal.
     *
     * @param callable(): void $decision
     */
    private function decide(callable $decision, string $status): RedirectResponse
    {
        try {
            $decision();
        } catch (RealmLinkRefused|GraphWriteRefused $refused) {
            throw ValidationException::withMessages(['proposal' => $refused->getMessage()]);
        }

        return redirect()->route('admin.realm-links.index')->with('status', $status);
    }
}
