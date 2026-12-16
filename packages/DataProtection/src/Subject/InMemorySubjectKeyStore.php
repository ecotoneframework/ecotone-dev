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

use Ecotone\Api\Messaging\ConcurrencyException;
use Ecotone\Messaging\DataProtection\SubjectKeyStore;

final class InMemorySubjectKeyStore implements SubjectKeyStore
{
    /** @var array<string, string|null> */
    private array $wrappedKeys = [];

    public function wrappedKeyOf(string $subjectId): ?string
    {
        return $this->wrappedKeys[$subjectId] ?? null;
    }

    public function isForgotten(string $subjectId): bool
    {
        return array_key_exists($subjectId, $this->wrappedKeys) && $this->wrappedKeys[$subjectId] === null;
    }

    public function add(string $subjectId, string $wrappedKey): void
    {
        if (array_key_exists($subjectId, $this->wrappedKeys)) {
            throw ConcurrencyException::forDataSubjectKey($subjectId);
        }

        $this->wrappedKeys[$subjectId] = $wrappedKey;
    }

    public function forget(string $subjectId): void
    {
        $this->wrappedKeys[$subjectId] = null;
    }
}
