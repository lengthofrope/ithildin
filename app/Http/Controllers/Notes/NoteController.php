<?php

namespace App\Http\Controllers\Notes;

use App\Http\Controllers\Controller;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteCapture;
use App\Notes\NoteVisibility;
use App\Realms\ActiveRealmResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Captures notes from the capture form (redirect) and from the offline sync (JSON).
 */
class NoteController extends Controller
{
    /**
     * @param NoteCapture $capture the single write path for captured notes
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     */
    public function __construct(
        private readonly NoteCapture $capture,
        private readonly ActiveRealmResolver $resolver,
    ) {
    }

    /**
     * Capture a note; JSON answers 201 for a new and 200 for a replayed client id, a form post redirects back.
     */
    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'text' => ['required', 'string'],
            'visibility' => ['nullable', Rule::enum(NoteVisibility::class)],
            'client_id' => ['nullable', 'string', 'max:64'],
            'realm_id' => ['nullable', 'integer', 'exists:realms,id'],
        ]);

        $user = $request->user();
        $result = $this->capture->capture(
            $user,
            $this->realm($user, $data['realm_id'] ?? null),
            $data['text'],
            NoteVisibility::from($data['visibility'] ?? NoteVisibility::Shared->value),
            $data['client_id'] ?? null,
        );

        if ($request->expectsJson()) {
            return response()->json(['id' => $result->note->id], $result->created ? 201 : 200);
        }

        return redirect()->back()->with('status', __('Note saved.'));
    }

    /**
     * The realm named in the request, otherwise the user's active realm.
     *
     * @throws ValidationException when there is no realm to capture into
     */
    private function realm(User $user, ?int $realmId): Realm
    {
        $realm = $realmId !== null ? Realm::find($realmId) : $this->resolver->resolve($user);

        return $realm ?? throw ValidationException::withMessages(['realm_id' => __('Choose a realm first.')]);
    }
}
