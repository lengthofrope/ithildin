<?php

use App\Backups\BackupCipher;
use App\Backups\BackupException;

/**
 * Open an in-memory stream holding the given bytes, positioned at the start.
 *
 * @return resource
 */
function memoryStream(string $bytes = '')
{
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $bytes);
    rewind($stream);

    return $stream;
}

/**
 * Read everything from a stream from its start.
 */
function streamContents($stream): string
{
    rewind($stream);

    return stream_get_contents($stream);
}

/**
 * Encrypt the plaintext with the key and return the ciphertext bytes.
 */
function encryptedWith(string $key, string $plaintext): string
{
    $out = memoryStream();
    (new BackupCipher($key))->encrypt(memoryStream($plaintext), $out);

    return streamContents($out);
}

test('decrypting with the key that encrypted gives back the plaintext, also for an empty stream', function (string $plaintext) {
    $key = 'base64:'.base64_encode(random_bytes(32));
    $out = memoryStream();

    (new BackupCipher($key))->decrypt(memoryStream(encryptedWith($key, $plaintext)), $out);

    expect(streamContents($out))->toBe($plaintext);
})->with([
    'empty' => '',
    'short' => 'hello graph',
    'several chunks' => fn () => random_bytes(BackupCipher::CHUNK_SIZE * 2 + 123),
]);

test('the ciphertext does not contain the plaintext', function () {
    $key = 'base64:'.base64_encode(random_bytes(32));

    expect(encryptedWith($key, 'a very recognisable sentence'))->not->toContain('recognisable');
});

test('decrypting with another key fails and writes nothing', function () {
    $encrypted = encryptedWith('base64:'.base64_encode(str_repeat('a', 32)), 'secret notes');
    $out = memoryStream();

    expect(fn () => (new BackupCipher('base64:'.base64_encode(str_repeat('b', 32))))->decrypt(memoryStream($encrypted), $out))
        ->toThrow(BackupException::class);
    expect(streamContents($out))->toBe('');
});

test('decrypting a truncated file fails and writes nothing', function () {
    $key = 'base64:'.base64_encode(random_bytes(32));
    $encrypted = encryptedWith($key, random_bytes(BackupCipher::CHUNK_SIZE * 3));
    $out = memoryStream();

    expect(fn () => (new BackupCipher($key))->decrypt(memoryStream(substr($encrypted, 0, (int) (strlen($encrypted) * 0.6))), $out))
        ->toThrow(BackupException::class);
    expect(streamContents($out))->toBe('');
});

test('decrypting a file cut exactly at a chunk boundary fails and writes nothing', function () {
    $key = 'base64:'.base64_encode(random_bytes(32));
    $encrypted = encryptedWith($key, random_bytes(BackupCipher::CHUNK_SIZE * 2));
    $out = memoryStream();

    $cut = BackupCipher::HEADER_BYTES + 4 + BackupCipher::CHUNK_SIZE + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;

    expect(fn () => (new BackupCipher($key))->decrypt(memoryStream(substr($encrypted, 0, $cut)), $out))
        ->toThrow(BackupException::class);
    expect(streamContents($out))->toBe('');
});

test('a key that is not 32 bytes of base64 is refused', function (string $key) {
    new BackupCipher($key);
})->with(['empty' => '', 'short' => 'base64:'.'YWJj', 'not base64' => 'base64:!!!'])->throws(BackupException::class);
