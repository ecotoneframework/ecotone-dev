<?php

declare(strict_types=1);

namespace Test\Ecotone\DataProtection\Unit;

use Ecotone\Api\DataProtection\Key;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class KeyTest extends TestCase
{
    public function test_a_new_key_holds_32_random_bytes(): void
    {
        self::assertSame(32, strlen(Key::createNewRandomKey()->getRawBytes()));
        self::assertNotSame(Key::createNewRandomKey()->getRawBytes(), Key::createNewRandomKey()->getRawBytes());
    }

    public function test_a_saved_key_is_loaded_back_also_with_trailing_whitespace(): void
    {
        $key = Key::createNewRandomKey();

        self::assertSame($key->getRawBytes(), Key::loadFromAsciiSafeString($key->saveToAsciiSafeString() . "\n")->getRawBytes());
    }

    public function test_a_key_string_that_was_changed_is_refused(): void
    {
        $saved = Key::createNewRandomKey()->saveToAsciiSafeString();
        $saved[20] = $saved[20] === 'a' ? 'b' : 'a';

        $this->expectExceptionMessage("Data is corrupted, the checksum doesn't match");

        Key::loadFromAsciiSafeString($saved);
    }
}
