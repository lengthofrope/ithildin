<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Security\WebAuthnFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Lets a signed-in user register named security keys and passkeys under Account › Security; the browser
 * exchanges standard WebAuthn JSON with these endpoints.
 */
class WebAuthnCredentialController extends Controller
{
    /**
     * @param WebAuthnFactor $webAuthn runs the registration ceremony
     */
    public function __construct(private readonly WebAuthnFactor $webAuthn)
    {
    }

    /**
     * Start a registration and return the creation options for `navigator.credentials.create()`.
     */
    public function options(Request $request): JsonResponse
    {
        return response()->json($this->webAuthn->registrationOptions($request->user()));
    }

    /**
     * Store the credential the browser created, under the name the user gave it.
     *
     * @throws ValidationException when the response does not answer this user's challenge or fails a check
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'credential' => ['required', 'array'],
        ]);

        $credential = $this->webAuthn->register($request->user(), $validated['name'], $validated['credential']);

        if ($credential === null) {
            throw ValidationException::withMessages(['credential' => __('The security key could not be registered.')]);
        }

        return response()->json(['id' => $credential->getKey(), 'name' => $credential->name], 201);
    }
}
