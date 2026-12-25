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

namespace Ecotone\Dbal\DataProtection;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode;
use Ecotone\Api\Messaging\ConcurrencyException;
use Ecotone\Dbal\Connection\DbalContext;
use Ecotone\Enqueue\CachedConnectionFactory;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\DataProtection\SubjectKeyStore;

final class DbalSubjectKeyStore implements SubjectKeyStore
{
    public function __construct(private CachedConnectionFactory $connectionFactory, private SubjectKeysTableManager $tableManager)
    {
    }

    public function wrappedKeyOf(string $subjectId): ?string
    {
        $row = $this->rowOf($subjectId);

        return $row === false ? null : $row['wrapped_key'];
    }

    public function isForgotten(string $subjectId): bool
    {
        $row = $this->rowOf($subjectId);

        return $row !== false && $row['wrapped_key'] === null;
    }

    public function add(string $subjectId, string $wrappedKey): void
    {
        try {
            $this->connection()->insert(SubjectKeysTableManager::TABLE_NAME, ['subject_id' => $subjectId, 'wrapped_key' => $wrappedKey]);
        } catch (UniqueConstraintViolationException) {
            throw ConcurrencyException::forDataSubjectKey($subjectId);
        } catch (TableNotFoundException) {
            throw ConfigurationException::create($this->tableManager->getMissingTableInstructions(), DatabaseErrorCode::MissingTable);
        }
    }

    public function forget(string $subjectId): void
    {
        try {
            $forgotten = $this->connection()->update(SubjectKeysTableManager::TABLE_NAME, ['wrapped_key' => null], ['subject_id' => $subjectId]);
            if ($forgotten === 0 && $this->rowOf($subjectId) === false) {
                $this->connection()->insert(SubjectKeysTableManager::TABLE_NAME, ['subject_id' => $subjectId, 'wrapped_key' => null]);
            }
        } catch (UniqueConstraintViolationException) {
            throw ConcurrencyException::forDataSubjectKey($subjectId);
        } catch (TableNotFoundException) {
            throw ConfigurationException::create($this->tableManager->getMissingTableInstructions(), DatabaseErrorCode::MissingTable);
        }
    }

    /**
     * @return array{wrapped_key: ?string}|false
     */
    private function rowOf(string $subjectId): array|false
    {
        try {
            return $this->connection()->fetchAssociative('SELECT wrapped_key FROM ' . SubjectKeysTableManager::TABLE_NAME . ' WHERE subject_id = :subjectId', ['subjectId' => $subjectId]);
        } catch (TableNotFoundException) {
            throw ConfigurationException::create($this->tableManager->getMissingTableInstructions(), DatabaseErrorCode::MissingTable);
        }
    }

    private function connection(): Connection
    {
        $context = $this->connectionFactory->createContext();
        assert($context instanceof DbalContext);

        return $context->getDbalConnection();
    }
}
