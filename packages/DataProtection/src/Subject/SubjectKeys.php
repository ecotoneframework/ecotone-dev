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
use Ecotone\Api\DataProtection\Key;
use Ecotone\DataProtection\Protection\SealedValue;
use Ecotone\Messaging\DataProtection\SubjectKeyStore;

final class SubjectKeys implements DataSubjects
{
    public function __construct(private SubjectKeyStore $store, private EncryptionKeys $keys)
    {
    }

    public function issueKeyOf(string $subjectId): Key
    {
        $existingKey = $this->keyOf($subjectId);
        if ($existingKey !== null) {
            return $existingKey;
        }

        $key = Key::createNewRandomKey();
        if (! $this->store->isForgotten($subjectId)) {
            $wrappingKeyName = $this->keys->defaultKeyName();
            $this->store->add($subjectId, SealedValue::seal($key->saveToAsciiSafeString(), $wrappingKeyName, $this->keys->key($wrappingKeyName)));
        }

        return $key;
    }

    public function keyOf(string $subjectId): ?Key
    {
        $wrappedKey = $this->store->wrappedKeyOf($subjectId);
        if ($wrappedKey === null) {
            return null;
        }

        return Key::loadFromAsciiSafeString(SealedValue::open($wrappedKey, $this->keys->key(SealedValue::keyNameOf($wrappedKey))));
    }

    public function forget(string $subjectId): void
    {
        $this->store->forget($subjectId);
    }
}
