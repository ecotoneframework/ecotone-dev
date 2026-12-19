<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Pulse\DelayedMessages;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Dbal\Connection\DbalContext;
use Ecotone\Dbal\Connection\DbalType;
use Ecotone\Dbal\Database\EnqueueTableManager;
use Ecotone\Dbal\Database\MissingTableFailure;
use Interop\Queue\ConnectionFactory;
use Throwable;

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
 *
 * @internal
 */
final class DbalDelayedMessages
{
    private const LIKE_ESCAPE = '!';

    public function __construct(
        private ConnectionFactory $connectionFactory,
        private EnqueueTableManager $tableManager,
        private EcotoneClockInterface $clock,
    ) {
    }

    /**
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    public function pageOf(string $queue, ?string $search, int $page, int $perPage): array
    {
        $context = $this->connectionFactory->createContext();
        assert($context instanceof DbalContext);
        $connection = $context->getDbalConnection();

        try {
            return [
                'total' => (int) $this->delayedIn(connection: $connection, table: $context->getTableName(), queue: $queue, search: $search)->select('COUNT(*)')->executeQuery()->fetchOne(),
                'rows' => $this->delayedIn(connection: $connection, table: $context->getTableName(), queue: $queue, search: $search)
                    ->select('id', 'published_at', 'body', 'headers', 'properties', 'priority', 'delayed_until', 'time_to_live')
                    ->orderBy('delayed_until', 'ASC')
                    ->addOrderBy('published_at', 'ASC')
                    ->addOrderBy('id', 'ASC')
                    ->setFirstResult(($page - 1) * $perPage)
                    ->setMaxResults($perPage)
                    ->executeQuery()
                    ->fetchAllAssociative(),
            ];
        } catch (Throwable $failure) {
            throw MissingTableFailure::explained($failure, $this->tableManager);
        }
    }

    private function delayedIn(Connection $connection, string $table, string $queue, ?string $search): QueryBuilder
    {
        $delayed = $connection->createQueryBuilder()
            ->from($table)
            ->andWhere('queue = :queue')
            ->andWhere('delayed_until > :now')
            ->andWhere('delivery_id IS NULL')
            ->setParameter('queue', $queue, DbalType::STRING)
            ->setParameter('now', $this->clock->now()->getTimestamp(), DbalType::BIGINT);
        if ($search === null) {
            return $delayed;
        }

        $escape = self::LIKE_ESCAPE;
        $lowered = $connection->getDatabasePlatform() instanceof SQLitePlatform ? strtolower($search) : mb_strtolower($search);

        return $delayed
            ->andWhere("(LOWER(body) LIKE :inBody ESCAPE '{$escape}' OR LOWER(properties) LIKE :inProperties ESCAPE '{$escape}' OR LOWER(headers) LIKE :inHeaders ESCAPE '{$escape}')")
            ->setParameter('inBody', self::containing($lowered), DbalType::STRING)
            ->setParameter('inProperties', self::containing(self::asWrittenInJson($lowered)), DbalType::STRING)
            ->setParameter('inHeaders', self::containing(self::asWrittenInJson($lowered)), DbalType::STRING);
    }

    private static function containing(string $text): string
    {
        return '%' . str_replace([self::LIKE_ESCAPE, '%', '_'], [self::LIKE_ESCAPE . self::LIKE_ESCAPE, self::LIKE_ESCAPE . '%', self::LIKE_ESCAPE . '_'], $text) . '%';
    }

    private static function asWrittenInJson(string $text): string
    {
        return substr(json_encode($text, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 1, -1);
    }
}
