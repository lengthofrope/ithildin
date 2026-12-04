<?php

namespace Tests\Support;

use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;
use OpenSSLAsymmetricKey;
use ParagonIE\ConstantTime\Base64UrlSafe;

/**
 * A software security key for tests: holds a real P-256 key pair and builds the standard WebAuthn JSON that
 * a browser sends after `navigator.credentials.create()` (attestation format `none`) and
 * `navigator.credentials.get()` (signed assertion).
 */
class FakeAuthenticator
{
    private const int FLAG_USER_PRESENT = 0x01;

    private const int FLAG_USER_VERIFIED = 0x04;

    private const int FLAG_ATTESTED_CREDENTIAL_DATA = 0x40;

    public readonly string $credentialId;

    private OpenSSLAsymmetricKey $privateKey;

    private int $signCount = 0;

    /**
     * Generate a fresh key pair and a random credential id.
     */
    public function __construct()
    {
        $this->privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->credentialId = random_bytes(16);
    }

    /**
     * Return the credential id as the base64url text the browser and the database use.
     */
    public function encodedCredentialId(): string
    {
        return Base64UrlSafe::encodeUnpadded($this->credentialId);
    }

    /**
     * Answer creation options with a new credential, as the JSON a browser posts after registration.
     *
     * @param array<string, mixed> $options the creation options JSON the server returned
     * @param array{origin?: string, challenge?: string} $overrides values a misbehaving or phishing client would send instead
     *
     * @return array<string, mixed>
     */
    public function attest(array $options, array $overrides = []): array
    {
        $clientData = $this->clientData('webauthn.create', $options['challenge'], $overrides);
        $authenticatorData = $this->authenticatorData($options['rp']['id'], self::FLAG_ATTESTED_CREDENTIAL_DATA)
            .str_repeat("\0", 16)
            .pack('n', strlen($this->credentialId))
            .$this->credentialId
            .$this->coseKey();

        $attestationObject = MapObject::create()
            ->add(TextStringObject::create('fmt'), TextStringObject::create('none'))
            ->add(TextStringObject::create('attStmt'), MapObject::create())
            ->add(TextStringObject::create('authData'), ByteStringObject::create($authenticatorData));

        return $this->credential([
            'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
            'attestationObject' => Base64UrlSafe::encodeUnpadded((string) $attestationObject),
            'transports' => ['usb'],
        ]);
    }

    /**
     * Answer request options with a signed assertion, as the JSON a browser posts after the second step.
     *
     * @param array<string, mixed> $options the request options JSON the server returned
     * @param array{origin?: string, challenge?: string} $overrides values a misbehaving or phishing client would send instead
     *
     * @return array<string, mixed>
     */
    public function assert(array $options, array $overrides = []): array
    {
        $clientData = $this->clientData('webauthn.get', $options['challenge'], $overrides);
        $authenticatorData = $this->authenticatorData($options['rpId']);

        openssl_sign($authenticatorData.hash('sha256', $clientData, true), $signature, $this->privateKey, OPENSSL_ALGO_SHA256);

        return $this->credential([
            'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
            'authenticatorData' => Base64UrlSafe::encodeUnpadded($authenticatorData),
            'signature' => Base64UrlSafe::encodeUnpadded($signature),
            'userHandle' => null,
        ]);
    }

    /**
     * Wrap an authenticator response in the PublicKeyCredential JSON shape.
     *
     * @param array<string, mixed> $response
     *
     * @return array<string, mixed>
     */
    private function credential(array $response): array
    {
        return [
            'id' => $this->encodedCredentialId(),
            'rawId' => $this->encodedCredentialId(),
            'type' => 'public-key',
            'response' => $response,
            'clientExtensionResults' => [],
            'authenticatorAttachment' => 'cross-platform',
        ];
    }

    /**
     * Build the client data JSON the browser signs over.
     *
     * @param array{origin?: string, challenge?: string} $overrides
     */
    private function clientData(string $type, string $challenge, array $overrides): string
    {
        return json_encode([
            'type' => $type,
            'challenge' => $overrides['challenge'] ?? $challenge,
            'origin' => $overrides['origin'] ?? config('webauthn.origin'),
            'crossOrigin' => false,
        ], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Build authenticator data for the relying party with the user present and verified, counting one use.
     */
    private function authenticatorData(string $rpId, int $extraFlags = 0): string
    {
        $this->signCount++;

        return hash('sha256', $rpId, true)
            .chr(self::FLAG_USER_PRESENT | self::FLAG_USER_VERIFIED | $extraFlags)
            .pack('N', $this->signCount);
    }

    /**
     * Encode the public key as a COSE EC2 key for ES256.
     */
    private function coseKey(): string
    {
        $details = openssl_pkey_get_details($this->privateKey)['ec'];

        return (string) MapObject::create()
            ->add(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2))
            ->add(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7))
            ->add(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1))
            ->add(NegativeIntegerObject::create(-2), ByteStringObject::create(str_pad($details['x'], 32, "\0", STR_PAD_LEFT)))
            ->add(NegativeIntegerObject::create(-3), ByteStringObject::create(str_pad($details['y'], 32, "\0", STR_PAD_LEFT)));
    }
}
