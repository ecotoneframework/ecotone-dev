<?php

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 */

declare(strict_types=1);

namespace Ecotone\DataProtection\Protection;

use Ecotone\Api\DataProtection\ErrorCode\DataProtectionErrorCode;
use Ecotone\Api\DataProtection\Key;
use Ecotone\DataProtection\Encryption\Exception\WrongKeyOrModifiedCiphertextException;

final class SealedValue
{
    private const PREFIX = 'ecotone:enc:v1:';
    private const CIPHER = 'aes-256-gcm';
    private const SALT_BYTES = 16;
    private const NONCE_BYTES = 12;
    private const TAG_BYTES = 16;
    private const KEY_DERIVATION_INFO = 'Ecotone|SealedValue|v1';

    public static function isSealed(mixed $value): bool
    {
        return is_string($value) && str_starts_with($value, self::PREFIX);
    }

    public static function seal(string $plaintext, string $keyName, Key $key): string
    {
        $salt = random_bytes(self::SALT_BYTES);
        $nonce = random_bytes(self::NONCE_BYTES);
        $header = self::PREFIX . self::encode($keyName);
        $tag = '';
        $ciphertext = openssl_encrypt(data: $plaintext, cipher_algo: self::CIPHER, passphrase: self::derive($key, $salt), options: OPENSSL_RAW_DATA, iv: $nonce, tag: $tag, aad: $header, tag_length: self::TAG_BYTES);
        if ($ciphertext === false) {
            throw new WrongKeyOrModifiedCiphertextException(sprintf('Encrypting a value with key `%s` failed: %s', $keyName, (string) openssl_error_string()), DataProtectionErrorCode::EncryptionFailed);
        }

        return $header . ':' . self::encode($salt . $nonce) . ':' . self::encode($ciphertext . $tag);
    }

    public static function keyNameOf(string $sealed): string
    {
        return self::decode(self::segments($sealed)[0], $sealed);
    }

    public static function open(string $sealed, Key $key): string
    {
        [$encodedKeyName, $encodedSaltAndNonce, $encodedCiphertext] = self::segments($sealed);
        $saltAndNonce = self::decode($encodedSaltAndNonce, $sealed);
        $ciphertextAndTag = self::decode($encodedCiphertext, $sealed);
        if (strlen($saltAndNonce) !== self::SALT_BYTES + self::NONCE_BYTES || strlen($ciphertextAndTag) < self::TAG_BYTES) {
            throw self::malformed($sealed);
        }

        $plaintext = openssl_decrypt(
            data: substr($ciphertextAndTag, 0, -self::TAG_BYTES),
            cipher_algo: self::CIPHER,
            passphrase: self::derive($key, substr($saltAndNonce, 0, self::SALT_BYTES)),
            options: OPENSSL_RAW_DATA,
            iv: substr($saltAndNonce, self::SALT_BYTES),
            tag: substr($ciphertextAndTag, -self::TAG_BYTES),
            aad: self::PREFIX . $encodedKeyName,
        );
        if ($plaintext === false) {
            throw new WrongKeyOrModifiedCiphertextException(sprintf(
                'A value encrypted with key `%s` could not be decrypted: the key configured under that name is not the one it was encrypted with, or the value was modified. Configure the original key under the name `%s` in DataProtectionConfiguration.',
                self::decode($encodedKeyName, $sealed),
                self::decode($encodedKeyName, $sealed),
            ), DataProtectionErrorCode::WrongKeyOrModifiedCiphertext);
        }

        return $plaintext;
    }

    /**
     * @return array{string, string, string}
     */
    private static function segments(string $sealed): array
    {
        $segments = explode(':', substr($sealed, strlen(self::PREFIX)));
        if (! self::isSealed($sealed) || count($segments) !== 3) {
            throw self::malformed($sealed);
        }

        return $segments;
    }

    private static function derive(Key $key, string $salt): string
    {
        return hash_hkdf(algo: 'sha256', key: $key->getRawBytes(), length: 32, info: self::KEY_DERIVATION_INFO, salt: $salt);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $encoded, string $sealed): string
    {
        $bytes = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($bytes === false) {
            throw self::malformed($sealed);
        }

        return $bytes;
    }

    private static function malformed(string $sealed): WrongKeyOrModifiedCiphertextException
    {
        return new WrongKeyOrModifiedCiphertextException(sprintf(
            'A value starting with `%s` is not a complete encrypted value: it was truncated or modified after Ecotone encrypted it. Restore the stored value; it cannot be read as it is.',
            substr($sealed, 0, 40),
        ), DataProtectionErrorCode::SealedValueMalformed);
    }
}
