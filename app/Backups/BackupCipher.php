<?php

namespace App\Backups;

use SodiumException;

/**
 * Encrypts and decrypts backup streams with libsodium secretstream under BACKUP_KEY.
 *
 * The file is the 24-byte stream header followed by chunks, each a 4-byte big-endian length and the
 * encrypted chunk. The last chunk carries the FINAL tag, so a truncated file never decrypts.
 */
final class BackupCipher
{
    public const CHUNK_SIZE = 65536;

    public const HEADER_BYTES = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;

    private const MAX_ENCRYPTED_CHUNK = self::CHUNK_SIZE + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;

    private readonly string $key;

    /**
     * @param string $key The BACKUP_KEY value: 32 bytes, base64 encoded, optionally prefixed with "base64:".
     *
     * @throws BackupException When the key is missing or has the wrong length.
     */
    public function __construct(string $key)
    {
        $decoded = base64_decode(str_starts_with($key, 'base64:') ? substr($key, 7) : $key, true);

        if ($decoded === false || strlen($decoded) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
            throw new BackupException('BACKUP_KEY must be 32 random bytes, base64 encoded (generate one with make init-env).');
        }

        $this->key = $decoded;
    }

    /**
     * Reads the plaintext stream to its end and writes the encrypted stream.
     *
     * @param resource $plain Readable stream.
     * @param resource $encrypted Writable stream.
     */
    public function encrypt($plain, $encrypted): void
    {
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($this->key);
        $this->write($encrypted, $header);

        $chunk = $this->readChunk($plain);

        do {
            $next = $this->readChunk($plain);
            $tag = $next === '' ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
            $cipherText = sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, '', $tag);
            $this->write($encrypted, pack('N', strlen($cipherText)).$cipherText);
            $chunk = $next;
        } while ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
    }

    /**
     * Decrypts the stream and writes the plaintext only after the whole stream verified.
     *
     * @param resource $encrypted Readable stream.
     * @param resource $plain Writable stream; stays untouched when this throws.
     *
     * @throws BackupException On a wrong key, a corrupted file or a truncated file.
     */
    public function decrypt($encrypted, $plain): void
    {
        $buffer = fopen('php://temp', 'w+b');

        try {
            $this->decryptInto($encrypted, $buffer);
            rewind($buffer);
            stream_copy_to_stream($buffer, $plain);
        } finally {
            fclose($buffer);
        }
    }

    /**
     * Decrypts every chunk into the buffer and checks that the FINAL tag arrived.
     *
     * @param resource $encrypted
     * @param resource $buffer
     */
    private function decryptInto($encrypted, $buffer): void
    {
        $header = $this->readExactly($encrypted, self::HEADER_BYTES);

        try {
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $this->key);
            $final = false;

            while (! $final && ! feof($encrypted)) {
                $prefix = fread($encrypted, 4);

                if ($prefix === '' || $prefix === false) {
                    break;
                }

                $length = strlen($prefix) === 4 ? unpack('N', $prefix)[1] : 0;

                if ($length < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES || $length > self::MAX_ENCRYPTED_CHUNK) {
                    throw new BackupException('The backup file is corrupted or truncated.');
                }

                $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $this->readExactly($encrypted, $length));

                if ($result === false) {
                    throw new BackupException('The backup could not be decrypted: wrong BACKUP_KEY or a corrupted file.');
                }

                $this->write($buffer, $result[0]);
                $final = $result[1] === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
            }
        } catch (SodiumException) {
            throw new BackupException('The backup could not be decrypted: wrong BACKUP_KEY or a corrupted file.');
        }

        if (! $final) {
            throw new BackupException('The backup file is truncated.');
        }
    }

    /**
     * Reads up to one chunk, looping because streams may return less than asked.
     *
     * @param resource $stream
     */
    private function readChunk($stream): string
    {
        $data = '';

        while (strlen($data) < self::CHUNK_SIZE && ! feof($stream)) {
            $part = fread($stream, self::CHUNK_SIZE - strlen($data));

            if ($part === false || $part === '') {
                break;
            }

            $data .= $part;
        }

        return $data;
    }

    /**
     * Reads exactly the given number of bytes or throws.
     *
     * @param resource $stream
     *
     * @throws BackupException When the stream ends early.
     */
    private function readExactly($stream, int $length): string
    {
        $data = '';

        while (strlen($data) < $length) {
            $part = fread($stream, $length - strlen($data));

            if ($part === false || $part === '') {
                throw new BackupException('The backup file is truncated.');
            }

            $data .= $part;
        }

        return $data;
    }

    /**
     * Writes all bytes or throws.
     *
     * @param resource $stream
     *
     * @throws BackupException When the write fails.
     */
    private function write($stream, string $bytes): void
    {
        if ($bytes !== '' && fwrite($stream, $bytes) !== strlen($bytes)) {
            throw new BackupException('Writing the backup stream failed.');
        }
    }
}
