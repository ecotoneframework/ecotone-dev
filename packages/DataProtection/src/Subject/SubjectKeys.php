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

namespace Ecotone\DataProtection\Subject;

use Ecotone\Api\DataProtection\DataSubjects;
use Ecotone\Api\DataProtection\EncryptionKeys;
use Ecotone\Api\DataProtection\ErrorCode\DataProtectionErrorCode;
use Ecotone\Api\DataProtection\Key;
use Ecotone\DataProtection\Protection\SealedValue;
use Ecotone\Messaging\DataProtection\SubjectKeyStore;
use Ecotone\Messaging\Support\InvalidArgumentException;

final class SubjectKeys implements DataSubjects
{
    public function __construct(private SubjectKeyStore $store, private EncryptionKeys $keys)
    {
    }

    public function issueKeyOf(string $subjectId): Key
    {
        $wrappedKey = $this->store->wrappedKeyOf($subjectId);
        if ($wrappedKey !== null) {
            return $this->unwrap($wrappedKey);
        }

        $key = Key::createNewRandomKey();
        if (! $this->store->isForgotten($subjectId)) {
            $wrappingKeyName = $this->keys->defaultKeyName();
            $this->store->add($subjectId, SealedValue::seal(plaintext: $key->saveToAsciiSafeString(), keyName: $wrappingKeyName, key: $this->keys->key($wrappingKeyName)));
        }

        return $key;
    }

    public function keyOf(string $subjectId): ?Key
    {
        $wrappedKey = $this->store->wrappedKeyOf($subjectId);
        if ($wrappedKey !== null) {
            return $this->unwrap($wrappedKey);
        }
        if ($this->store->isForgotten($subjectId)) {
            return null;
        }

        throw InvalidArgumentException::create(sprintf(
            'A value was encrypted for the data subject `%s`, who was not forgotten and whose key is not among the stored subject keys, so the value cannot be read. Either the key was never stored, because the transaction that created it was rolled back after its message was already sent, or this application reads the subject keys of another database than the sender wrote them to: check the connection, and with multi-tenancy the tenant header of the message.',
            $subjectId,
        ), DataProtectionErrorCode::SubjectKeyNotStored);
    }

    public function forget(string $subjectId): void
    {
        $this->store->forget($subjectId);
    }

    private function unwrap(string $wrappedKey): Key
    {
        return Key::loadFromAsciiSafeString(SealedValue::open($wrappedKey, $this->keys->key(SealedValue::keyNameOf($wrappedKey))));
    }
}
