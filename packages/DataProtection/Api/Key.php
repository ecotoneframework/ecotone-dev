<?php

namespace Ecotone\Api\DataProtection;

use Ecotone\Api\DataProtection\ErrorCode\DataProtectionErrorCode;
use Ecotone\DataProtection\Encryption\Encoding;
use Ecotone\DataProtection\Encryption\Exception\BadFormatException;
use SensitiveParameter;

/**
 * licence Apache-2.0
 */
final class Key
{
    public const KEY_CURRENT_VERSION = "\xDE\xF0\x00\x00";
    public const KEY_BYTE_SIZE = 32;

    private string $key_bytes;

    private function __construct(#[SensitiveParameter] string $bytes)
    {
        if (strlen($bytes) !== self::KEY_BYTE_SIZE) {
            throw new BadFormatException('Bad key length.', DataProtectionErrorCode::BadKeyLength);
        }

        $this->key_bytes = $bytes;
    }

    public static function createNewRandomKey(): self
    {
        return new Key(random_bytes(self::KEY_BYTE_SIZE));
    }

    public static function loadFromAsciiSafeString(#[SensitiveParameter] string $saved_key_string, bool $do_not_trim = false): self
    {
        if (! $do_not_trim) {
            $saved_key_string = Encoding::trimTrailingWhitespace($saved_key_string);
        }
        $key_bytes = Encoding::loadBytesFromChecksummedAsciiSafeString(self::KEY_CURRENT_VERSION, $saved_key_string);

        return new Key($key_bytes);
    }

    public function saveToAsciiSafeString(): string
    {
        return Encoding::saveBytesToChecksummedAsciiSafeString(self::KEY_CURRENT_VERSION, $this->key_bytes);
    }

    public function getRawBytes(): string
    {
        return $this->key_bytes;
    }
}
