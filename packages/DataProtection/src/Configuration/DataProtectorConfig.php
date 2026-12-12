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

namespace Ecotone\DataProtection\Configuration;

use Ecotone\Messaging\Handler\Type;

final readonly class DataProtectorConfig
{
    /**
     * @param array<string, array{isScalar: bool, replacement: mixed, isStoredAsIsByEcotone1: bool}> $sensitiveFields
     * @param array<string, array{class: class-string, isCollection: bool}> $nestedFields
     * @param string[] $fieldsWithoutValueOnceForgotten
     */
    public function __construct(
        public Type $supportedType,
        public ?string $encryptionKey,
        public bool $isWholeClassSensitive,
        public ?string $subjectField,
        public array $sensitiveFields,
        public array $nestedFields,
        public array $fieldsWithoutValueOnceForgotten,
    ) {
    }
}
