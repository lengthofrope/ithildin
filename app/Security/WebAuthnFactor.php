<?php

namespace App\Security;

use App\Models\User;
use App\Models\WebAuthnCredential;
use Cose\Algorithms;
use Exception;
use Illuminate\Contracts\Session\Session;
use Illuminate\Validation\ValidationException;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * Registers a user's security keys and passkeys and accepts an assertion with one of them as the second step;
 * the ceremony and cryptographic checks are done by web-auth/webauthn-lib (ADR-005).
 */
class WebAuthnFactor
{
    public const string REGISTRATION_SESSION_KEY = 'webauthn.registration';

    public const string ASSERTION_SESSION_KEY = 'webauthn.assertion';

    private const int CHALLENGE_BYTES = 32;

    private SerializerInterface $serializer;

    /**
     * @param Session $session the current session store, which holds the single-use ceremony challenges
     * @param SecondFactors $secondFactors keeps a global admin from removing their last factor
     */
    public function __construct(private readonly Session $session, private readonly SecondFactors $secondFactors)
    {
        $this->serializer = (new WebauthnSerializerFactory(
            AttestationStatementSupportManager::create([NoneAttestationStatementSupport::create()]),
        ))->create();
    }

    /**
     * Start registering a new credential for the user: store a fresh challenge in the session and return the
     * creation options as standard WebAuthn JSON for `navigator.credentials.create()`.
     *
     * @return array<string, mixed>
     */
    public function registrationOptions(User $user): array
    {
        $options = PublicKeyCredentialCreationOptions::create(
            rp: PublicKeyCredentialRpEntity::create(config('webauthn.relying_party.name'), config('webauthn.relying_party.id')),
            user: PublicKeyCredentialUserEntity::create($user->username, $this->userHandle($user), $user->username),
            challenge: random_bytes(self::CHALLENGE_BYTES),
            pubKeyCredParams: [
                PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_ES256),
                PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_RS256),
            ],
            authenticatorSelection: AuthenticatorSelectionCriteria::create(
                userVerification: config('webauthn.user_verification'),
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_DISCOURAGED,
            ),
            attestation: config('webauthn.attestation'),
            excludeCredentials: $this->descriptors($user),
            timeout: $this->timeoutSeconds() * 1000,
        );

        return $this->storeChallenge(self::REGISTRATION_SESSION_KEY, $user, $options);
    }

    /**
     * Remove one of the user's own credentials, so it no longer works as the second step; a global admin
     * cannot remove their last confirmed factor.
     *
     * @return bool whether a credential with this id belonged to the user and was removed
     *
     * @throws ValidationException on `credential` when it is the last confirmed factor of a global admin
     */
    public function remove(User $user, int $credentialId): bool
    {
        return $this->secondFactors->keepingOneForGlobalAdmin($user, 'credential', fn () => WebAuthnCredential::query()
            ->whereKey($credentialId)
            ->where('user_id', $user->getKey())
            ->delete() === 1);
    }

    /**
     * Start the second step for the user: store a fresh challenge bound to the user in the session and return
     * the request options, which allow only the user's own credentials, for `navigator.credentials.get()`.
     *
     * @return array<string, mixed>
     */
    public function assertionOptions(User $user): array
    {
        $options = PublicKeyCredentialRequestOptions::create(
            challenge: random_bytes(self::CHALLENGE_BYTES),
            rpId: config('webauthn.relying_party.id'),
            allowCredentials: $this->descriptors($user),
            userVerification: config('webauthn.user_verification'),
            timeout: $this->timeoutSeconds() * 1000,
        );

        return $this->storeChallenge(self::ASSERTION_SESSION_KEY, $user, $options);
    }

    /**
     * Finish registering a credential for the user under the given name; the challenge is used up whatever
     * the outcome.
     *
     * @param array<string, mixed> $credential the PublicKeyCredential JSON the browser returned
     *
     * @return WebAuthnCredential|null the stored credential, or null when the response does not answer an
     *                                 unexpired challenge of this user or fails a ceremony check
     */
    public function register(User $user, string $name, array $credential): ?WebAuthnCredential
    {
        $optionsJson = $this->pullChallenge(self::REGISTRATION_SESSION_KEY, $user);

        if ($optionsJson === null) {
            return null;
        }

        try {
            $options = $this->serializer->deserialize($optionsJson, PublicKeyCredentialCreationOptions::class, 'json');
            $publicKeyCredential = $this->serializer->deserialize(json_encode($credential), PublicKeyCredential::class, 'json');

            if (! $publicKeyCredential->response instanceof AuthenticatorAttestationResponse) {
                return null;
            }

            $record = AuthenticatorAttestationResponseValidator::create($this->ceremonies()->creationCeremony())
                ->check($publicKeyCredential->response, $options, config('webauthn.relying_party.id'));
        } catch (Exception) {
            return null;
        }

        $credentialId = Base64UrlSafe::encodeUnpadded($record->publicKeyCredentialId);

        if (WebAuthnCredential::query()->where('credential_id', $credentialId)->exists()) {
            return null;
        }

        return WebAuthnCredential::query()->create([
            'user_id' => $user->getKey(),
            'name' => $name,
            'credential_id' => $credentialId,
            'credential_source' => $this->toJson($record),
            'sign_count' => $record->counter,
            'transports' => $record->transports,
            'aaguid' => $record->aaguid->toRfc4122(),
        ]);
    }

    /**
     * Accept an assertion as the second step when it is signed by one of the user's own registered credentials
     * and answers the user's unexpired challenge; the challenge is used up whatever the outcome.
     *
     * @param array<string, mixed> $credential the PublicKeyCredential JSON the browser returned
     */
    public function verify(User $user, array $credential): bool
    {
        $optionsJson = $this->pullChallenge(self::ASSERTION_SESSION_KEY, $user);

        if ($optionsJson === null) {
            return false;
        }

        try {
            $options = $this->serializer->deserialize($optionsJson, PublicKeyCredentialRequestOptions::class, 'json');
            $publicKeyCredential = $this->serializer->deserialize(json_encode($credential), PublicKeyCredential::class, 'json');
        } catch (Exception) {
            return false;
        }

        if (! $publicKeyCredential->response instanceof AuthenticatorAssertionResponse) {
            return false;
        }

        $stored = WebAuthnCredential::query()
            ->where('credential_id', Base64UrlSafe::encodeUnpadded($publicKeyCredential->rawId))
            ->where('user_id', $user->getKey())
            ->first();

        if ($stored === null) {
            return false;
        }

        try {
            $record = $this->serializer->deserialize($stored->credential_source, CredentialRecord::class, 'json');
            $record->counter = $stored->sign_count;

            $record = AuthenticatorAssertionResponseValidator::create($this->ceremonies()->requestCeremony())->check(
                $record,
                $publicKeyCredential->response,
                $options,
                config('webauthn.relying_party.id'),
                $this->userHandle($user),
            );
        } catch (Exception) {
            return false;
        }

        return WebAuthnCredential::query()
            ->whereKey($stored->getKey())
            ->where('sign_count', $stored->sign_count)
            ->update([
                'sign_count' => $record->counter,
                'credential_source' => $this->toJson($record),
                'last_used_at' => now(),
            ]) === 1;
    }

    /**
     * Store ceremony options with the user and an expiry in the session, replacing an earlier challenge of the
     * same ceremony, and return them as standard WebAuthn JSON.
     *
     * @return array<string, mixed>
     */
    private function storeChallenge(
        string $key,
        User $user,
        PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options,
    ): array {
        $json = $this->toJson($options);

        $this->session->put($key, [
            'user_id' => $user->getKey(),
            'options' => $json,
            'expires_at' => now()->addSeconds($this->timeoutSeconds())->getTimestamp(),
        ]);

        return json_decode($json, true);
    }

    /**
     * Take the stored ceremony options out of the session, so they work once, when they belong to the user
     * and have not expired.
     *
     * @return string|null the options JSON, or null without a matching unexpired challenge
     */
    private function pullChallenge(string $key, User $user): ?string
    {
        $pending = $this->session->pull($key);

        if (! is_array($pending) || ! isset($pending['user_id'], $pending['options'], $pending['expires_at'])) {
            return null;
        }

        if ($pending['user_id'] !== $user->getKey() || now()->getTimestamp() > $pending['expires_at']) {
            return null;
        }

        return $pending['options'];
    }

    /**
     * Describe the user's registered credentials, so the browser can exclude or allow exactly those.
     *
     * @return list<PublicKeyCredentialDescriptor>
     */
    private function descriptors(User $user): array
    {
        return WebAuthnCredential::query()
            ->where('user_id', $user->getKey())
            ->get()
            ->map(fn (WebAuthnCredential $credential) => PublicKeyCredentialDescriptor::create(
                PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                Base64UrlSafe::decodeNoPadding($credential->credential_id),
                $credential->transports,
            ))
            ->values()
            ->all();
    }

    /**
     * Build the ceremony checks with the one allowed origin.
     */
    private function ceremonies(): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory();
        $factory->setAllowedOrigins([config('webauthn.origin')]);

        return $factory;
    }

    /**
     * Return the WebAuthn user handle: the user's id, which reveals nothing about the user.
     */
    private function userHandle(User $user): string
    {
        return (string) $user->getKey();
    }

    /**
     * Return how long a ceremony may take, which is also how long its challenge stays valid.
     */
    private function timeoutSeconds(): int
    {
        return (int) config('webauthn.timeout_seconds');
    }

    /**
     * Serialize WebAuthn options or a credential record to standard JSON without null members.
     */
    private function toJson(PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions|CredentialRecord $value): string
    {
        return $this->serializer->serialize($value, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]);
    }
}
