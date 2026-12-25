<?php

declare(strict_types=1);

namespace Ecotone\DataProtection\Encryption;

use Ecotone\Api\DataProtection\ErrorCode\DataProtectionErrorCode;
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

use Throwable;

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

    public static function decrypt(string $ciphertext, Key $key, string $keyName): string
    {
        try {
            $ciphertext = Encoding::hexToBin($ciphertext);
        } catch (BadFormatException $exception) {
            throw self::unreadable(keyName: $keyName, reason: 'it is not hex encoded', previous: $exception);
        }
        if (strlen($ciphertext) < self::MINIMUM_CIPHERTEXT_SIZE) {
            throw self::unreadable($keyName, 'it is too short');
        }

        $version = substr($ciphertext, 0, self::VERSION_BYTE_SIZE);
        if ($version !== self::VERSION) {
            throw self::unreadable($keyName, 'its version header is not the one of Ecotone 1');
        }
        $salt = substr($ciphertext, self::VERSION_BYTE_SIZE, self::SALT_BYTE_SIZE);
        $iv = substr($ciphertext, self::VERSION_BYTE_SIZE + self::SALT_BYTE_SIZE, self::IV_BYTE_SIZE);
        $mac = substr($ciphertext, -self::MAC_BYTE_SIZE);
        $encrypted = substr($ciphertext, self::VERSION_BYTE_SIZE + self::SALT_BYTE_SIZE + self::IV_BYTE_SIZE, strlen($ciphertext) - self::MINIMUM_CIPHERTEXT_SIZE);

        $authenticationKey = hash_hkdf(algo: self::HASH_FUNCTION_NAME, key: $key->getRawBytes(), length: self::KEY_BYTE_SIZE, info: self::AUTHENTICATION_INFO_STRING, salt: $salt);
        $encryptionKey = hash_hkdf(algo: self::HASH_FUNCTION_NAME, key: $key->getRawBytes(), length: self::KEY_BYTE_SIZE, info: self::ENCRYPTION_INFO_STRING, salt: $salt);

        if (! hash_equals(hash_hmac(algo: self::HASH_FUNCTION_NAME, data: $version . $salt . $iv . $encrypted, key: $authenticationKey, binary: true), $mac)) {
            throw self::unreadable($keyName, 'it was encrypted with another key, or was modified');
        }

        $plaintext = openssl_decrypt(data: $encrypted, cipher_algo: self::CIPHER_METHOD, passphrase: $encryptionKey, options: OPENSSL_RAW_DATA, iv: $iv);
        if (! is_string($plaintext)) {
            throw self::unreadable($keyName, 'openssl_decrypt() failed');
        }

        return $plaintext;
    }

    private static function unreadable(string $keyName, string $reason, ?Throwable $previous = null): WrongKeyOrModifiedCiphertextException
    {
        return new WrongKeyOrModifiedCiphertextException(
            message: sprintf(
                'A value encrypted by Ecotone 1 could not be decrypted with key `%s`: %s. Ecotone 1 values are read with the key named by #[WithEncryptionKey] on the message class or by the ChannelProtectionConfiguration of the channel, and otherwise with the key given to DataProtectionConfiguration::withBackwardCompatibilityKeyFor1x() (when it is not called: the first key of DataProtectionConfiguration::create(), or the default key of the EncryptionKeys service). Configure the key Ecotone 1 encrypted with under that name.',
                $keyName,
                $reason,
            ),
            code: DataProtectionErrorCode::Ecotone1ValueUnreadable,
            previous: $previous,
        );
    }
}
