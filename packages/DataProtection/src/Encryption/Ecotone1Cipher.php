<?php

declare(strict_types=1);

namespace Ecotone\DataProtection\Encryption;

use Ecotone\Api\DataProtection\Key;
use Ecotone\DataProtection\Encryption\Exception\BadFormatException;
use Ecotone\DataProtection\Encryption\Exception\WrongKeyOrModifiedCiphertextException;

use function hash_equals;
use function hash_hkdf;
use function hash_hmac;
use function is_string;
use function openssl_decrypt;
use function strlen;
use function substr;

/**
 * licence Apache-2.0
 */
final class Ecotone1Cipher
{
    private const VERSION = "\xDE\xF5\x02\x00";
    private const VERSION_BYTE_SIZE = 4;
    private const SALT_BYTE_SIZE = 32;
    private const IV_BYTE_SIZE = 16;
    private const MAC_BYTE_SIZE = 32;
    private const KEY_BYTE_SIZE = 32;
    private const MINIMUM_CIPHERTEXT_SIZE = self::VERSION_BYTE_SIZE + self::SALT_BYTE_SIZE + self::IV_BYTE_SIZE + self::MAC_BYTE_SIZE;
    private const CIPHER_METHOD = 'aes-256-ctr';
    private const HASH_FUNCTION_NAME = 'sha256';
    private const ENCRYPTION_INFO_STRING = 'Ecotone|KeyForEncryption';
    private const AUTHENTICATION_INFO_STRING = 'Ecotone|KeyForAuthentication';

    public static function decrypt(string $ciphertext, Key $key): string
    {
        try {
            $ciphertext = Encoding::hexToBin($ciphertext);
        } catch (BadFormatException $exception) {
            throw new WrongKeyOrModifiedCiphertextException(message: 'Ciphertext has invalid hex encoding.', previous: $exception);
        }
        if (strlen($ciphertext) < self::MINIMUM_CIPHERTEXT_SIZE) {
            throw new WrongKeyOrModifiedCiphertextException('Ciphertext is too short.');
        }

        $version = substr($ciphertext, 0, self::VERSION_BYTE_SIZE);
        if ($version !== self::VERSION) {
            throw new WrongKeyOrModifiedCiphertextException('Bad version header.');
        }
        $salt = substr($ciphertext, self::VERSION_BYTE_SIZE, self::SALT_BYTE_SIZE);
        $iv = substr($ciphertext, self::VERSION_BYTE_SIZE + self::SALT_BYTE_SIZE, self::IV_BYTE_SIZE);
        $mac = substr($ciphertext, -self::MAC_BYTE_SIZE);
        $encrypted = substr($ciphertext, self::VERSION_BYTE_SIZE + self::SALT_BYTE_SIZE + self::IV_BYTE_SIZE, strlen($ciphertext) - self::MINIMUM_CIPHERTEXT_SIZE);

        $authenticationKey = hash_hkdf(self::HASH_FUNCTION_NAME, $key->getRawBytes(), self::KEY_BYTE_SIZE, self::AUTHENTICATION_INFO_STRING, $salt);
        $encryptionKey = hash_hkdf(self::HASH_FUNCTION_NAME, $key->getRawBytes(), self::KEY_BYTE_SIZE, self::ENCRYPTION_INFO_STRING, $salt);

        if (! hash_equals(hash_hmac(self::HASH_FUNCTION_NAME, $version . $salt . $iv . $encrypted, $authenticationKey, true), $mac)) {
            throw new WrongKeyOrModifiedCiphertextException('Integrity check failed.');
        }

        $plaintext = openssl_decrypt($encrypted, self::CIPHER_METHOD, $encryptionKey, OPENSSL_RAW_DATA, $iv);
        if (! is_string($plaintext)) {
            throw new WrongKeyOrModifiedCiphertextException('openssl_decrypt() failed.');
        }

        return $plaintext;
    }
}
