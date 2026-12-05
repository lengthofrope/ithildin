<?php

namespace App\Http\Controllers\Graph;

use App\Graph\FactHiding;
use App\Graph\GraphWriteRefused;
use App\Http\Controllers\Controller;
use App\Realms\ActiveRealmResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Hides a fact about the signed-in member from everyone but them and admins, or shows it again.
 */
class FactHidingController extends Controller
{
    /**
     * @param ActiveRealmResolver $resolver the user's active realm
     * @param FactHiding $hiding hides and shows facts about members
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly FactHiding $hiding,
    ) {
    }

    /**
     * Hide the fact and go back to the page the member came from.
     *
     * @throws ValidationException when the fact is already hidden or cannot be hidden
     */
    public function store(Request $request, string $edge): RedirectResponse
    {
        return $this->change($request, fn ($realm) => $this->hiding->hide($request->user(), $realm, $edge), __('The fact is hidden.'));
    }

    /**
     * Show the hidden fact again and go back to the page the member came from.
     *
     * @throws ValidationException when the fact is not hidden
     */
    public function destroy(Request $request, string $edge): RedirectResponse
    {
        return $this->change($request, fn ($realm) => $this->hiding->unhide($request->user(), $realm, $edge), __('The fact is shown again.'));
    }

    /**
     * Run the change in the active realm and go back with a status, or with the refusal as an error on `fact`.
     *
     * @param callable(\App\Models\Realm): mixed $change
     *
     * @throws ValidationException when the graph refuses the change
     */
    private function change(Request $request, callable $change, string $status): RedirectResponse
    {
        $realm = $this->resolver->resolve($request->user());
        abort_if($realm === null, 404);

        try {
            $change($realm);
        } catch (GraphWriteRefused $refused) {
            throw ValidationException::withMessages(['fact' => $refused->getMessage()]);
        }

        return back()->with('status', $status);
    }
}
