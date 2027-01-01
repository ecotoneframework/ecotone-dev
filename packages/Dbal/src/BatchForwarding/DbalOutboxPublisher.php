<?php

declare(strict_types=1);

namespace Ecotone\Dbal\BatchForwarding;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Dbal\Connection\DbalContext;
use Ecotone\Dbal\Connection\DbalType;
use Ecotone\Dbal\Tracing\FlowTrackingScope;
use Ecotone\Enqueue\CachedConnectionFactory;
use Ecotone\Messaging\Channel\BatchSupportingMessageChannel;
use Ecotone\Messaging\Channel\MessageChannelInterceptorAdapter;
use Ecotone\Messaging\Endpoint\PollingConsumer\ConnectionException;
use Ecotone\Messaging\Handler\ChannelResolver;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * Relays outbox rows without deserializing them: body stays an opaque payload in its stored content type,
 * headers are the already storeable scalars written by the producing side. Format conversion belongs to
 * the target channel when its media type differs, and to the final consumer when the handler is invoked.
 *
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
final class DbalOutboxPublisher
{
    private const CLAIM_REDELIVERY_SAFETY_WINDOW_IN_SECONDS = 1200;
    private const MAX_EXPIRED_ROWS_REMOVED_AT_ONCE = 1000;

    public function __construct(
        private CachedConnectionFactory $connectionFactory,
        private string $queueName,
        private ChannelResolver $channelResolver,
        private LoggingGateway $logger,
        private EcotoneClockInterface $clock,
        private int $maxBatchSize,
        private FinalFailureStrategy $finalFailureStrategy,
        private MessageBuilder $messageBuilder,
        private FlowTrackingScope $flowTracking,
    ) {
    }

    public function publishBatch(): int
    {
        return $this->flowTracking->publishingStepsAfterCommit(fn (): int => $this->forwardClaimedBatch());
    }

    private function forwardClaimedBatch(): int
    {
        /** @var DbalContext $context */
        $context = $this->connectionFactory->createContext();
        $connection = $context->getDbalConnection();

        $nowInSeconds = $this->clock->now()->unixTime()->inSeconds();

        $this->removeExpiredRows(context: $context, connection: $connection, nowInSeconds: $nowInSeconds);

        $connection->beginTransaction();
        try {
            $drainedRecords = $this->claimPendingRecords(context: $context, connection: $connection, nowInSeconds: $nowInSeconds);
            if ($drainedRecords === []) {
                $this->markExpiredClaimsForRedelivery(context: $context, connection: $connection, nowInSeconds: $nowInSeconds);
                $drainedRecords = $this->claimPendingRecords(context: $context, connection: $connection, nowInSeconds: $nowInSeconds);
            }
            if ($drainedRecords === []) {
                $connection->commit();

                return 0;
            }

            $deliveredRowIds = [];
            $releasedRowIds = [];
            $this->flowTracking->storingSpansOf(function () use ($drainedRecords, &$deliveredRowIds, &$releasedRowIds): void {
                foreach ($this->groupByTargetChannel($drainedRecords, $releasedRowIds) as $groupTargetChannelName => $groupedRecords) {
                    $this->forwardGroup((string) $groupTargetChannelName, $groupedRecords, $deliveredRowIds, $releasedRowIds);
                }
            });

            $this->deleteRows($context, $connection, $deliveredRowIds);
            $this->releaseRows($context, $connection, $releasedRowIds);
            $connection->commit();

            return count($deliveredRowIds);
        } catch (Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }
    }

    private function removeExpiredRows(DbalContext $context, Connection $connection, int $nowInSeconds): void
    {
        try {
            if ($this->supportsLockedFetch($connection)) {
                $this->removeExpiredRowsWithLock(context: $context, connection: $connection, nowInSeconds: $nowInSeconds);
            } else {
                $this->removeExpiredRowsById(context: $context, connection: $connection, nowInSeconds: $nowInSeconds);
            }
        } catch (RetryableException) {
        }
    }

    private function removeExpiredRowsWithLock(DbalContext $context, Connection $connection, int $nowInSeconds): void
    {
        $connection->executeStatement(
            sprintf('DELETE FROM %s WHERE id IN (%s FOR UPDATE SKIP LOCKED)', $context->getTableName(), $this->expiredRowIdsSql($context)),
            ['queue' => $this->queueName, 'now' => $nowInSeconds, 'redelivered' => false],
            ['now' => DbalType::BIGINT, 'redelivered' => DbalType::BOOLEAN],
        );
    }

    private function removeExpiredRowsById(DbalContext $context, Connection $connection, int $nowInSeconds): void
    {
        $expiredRowIds = $connection->executeQuery(
            $this->expiredRowIdsSql($context),
            ['queue' => $this->queueName, 'now' => $nowInSeconds, 'redelivered' => false],
            ['now' => DbalType::BIGINT, 'redelivered' => DbalType::BOOLEAN],
        )->fetchFirstColumn();
        if ($expiredRowIds === []) {
            return;
        }

        $connection->executeStatement(
            sprintf('%s WHERE id IN (:rowIds) AND (redelivered = :redelivered OR redelivered IS NULL)', $this->deleteThroughPrimaryKeySql($context, $connection)),
            ['rowIds' => $expiredRowIds, 'redelivered' => false],
            ['rowIds' => $this->arrayOfStringsParameterType(), 'redelivered' => DbalType::BOOLEAN],
        );
    }

    private function deleteThroughPrimaryKeySql(DbalContext $context, Connection $connection): string
    {
        return $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform
            ? sprintf('DELETE expired FROM %s AS expired FORCE INDEX (PRIMARY)', $context->getTableName())
            : sprintf('DELETE FROM %s', $context->getTableName());
    }

    private function expiredRowIdsSql(DbalContext $context): string
    {
        return sprintf(
            'SELECT id FROM %s WHERE queue = :queue AND delivery_id IS NULL AND time_to_live <= :now AND (redelivered = :redelivered OR redelivered IS NULL) ORDER BY time_to_live ASC LIMIT %d',
            $context->getTableName(),
            self::MAX_EXPIRED_ROWS_REMOVED_AT_ONCE,
        );
    }

    private function markExpiredClaimsForRedelivery(DbalContext $context, Connection $connection, int $nowInSeconds): void
    {
        $connection->createQueryBuilder()
            ->update($context->getTableName())
            ->set('delivery_id', ':deliveryId')
            ->set('redelivered', ':redelivered')
            ->andWhere('queue = :queue')
            ->andWhere('redeliver_after < :now')
            ->andWhere('delivery_id IS NOT NULL')
            ->setParameter('queue', $this->queueName)
            ->setParameter('now', $nowInSeconds, DbalType::BIGINT)
            ->setParameter('deliveryId', null, DbalType::GUID)
            ->setParameter('redelivered', true, DbalType::BOOLEAN)
            ->executeStatement();
    }

    /**
     * @return array<int, array{rowId: string, targetChannelName: string|null, payload: string, headers: array<string, mixed>}>
     */
    private function claimPendingRecords(DbalContext $context, Connection $connection, int $nowInSeconds): array
    {
        $claimedRows = $this->supportsLockedFetch($connection)
            ? $this->fetchPendingRowsWithLock($context, $connection, $nowInSeconds)
            : $this->fetchPendingRowsWithClaimMarker($context, $connection, $nowInSeconds);

        return array_map($this->convertRowToForwardableRecord(...), $claimedRows);
    }

    /**
     * @param array<string, mixed> $claimedRow
     * @return array{rowId: string, targetChannelName: string|null, payload: string, headers: array<string, mixed>}
     */
    private function convertRowToForwardableRecord(array $claimedRow): array
    {
        $headers = $claimedRow['properties'] ? json_decode((string) $claimedRow['properties'], true, 512, JSON_THROW_ON_ERROR) : [];
        unset($headers[MessageHeaders::POLLED_CHANNEL_NAME], $headers[MessageHeaders::CONSUMER_POLLING_METADATA], $headers[MessageHeaders::CONSUMER_ACK_HEADER_LOCATION]);

        $routingSlipChannels = array_filter(explode(',', (string) ($headers[MessageHeaders::ROUTING_SLIP] ?? '')));
        $targetChannelName = array_shift($routingSlipChannels);
        if ($routingSlipChannels === []) {
            unset($headers[MessageHeaders::ROUTING_SLIP]);
        } else {
            $headers[MessageHeaders::ROUTING_SLIP] = implode(',', $routingSlipChannels);
        }

        return [
            'rowId' => $claimedRow['id'],
            'targetChannelName' => $targetChannelName,
            'payload' => (string) $claimedRow['body'],
            'headers' => $headers,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchPendingRowsWithLock(DbalContext $context, Connection $connection, int $nowInSeconds): array
    {
        $lockedFetchSql = sprintf(
            'SELECT * FROM %s WHERE queue = :queue AND (delayed_until IS NULL OR delayed_until <= :now) AND delivery_id IS NULL AND (time_to_live IS NULL OR time_to_live > :now OR redelivered = :redelivered) ORDER BY priority ASC, published_at ASC LIMIT %d FOR UPDATE SKIP LOCKED',
            $context->getTableName(),
            $this->maxBatchSize,
        );

        return $connection->executeQuery(
            $lockedFetchSql,
            ['queue' => $this->queueName, 'now' => $nowInSeconds, 'redelivered' => true],
            ['now' => DbalType::INTEGER, 'redelivered' => DbalType::BOOLEAN],
        )->fetchAllAssociative();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchPendingRowsWithClaimMarker(DbalContext $context, Connection $connection, int $nowInSeconds): array
    {
        $selectedRows = $connection->createQueryBuilder()
            ->select('*')
            ->from($context->getTableName())
            ->andWhere('queue = :queue')
            ->andWhere('delayed_until IS NULL OR delayed_until <= :now')
            ->andWhere('delivery_id IS NULL')
            ->andWhere('time_to_live IS NULL OR time_to_live > :now OR redelivered = :redelivered')
            ->addOrderBy('priority', 'asc')
            ->addOrderBy('published_at', 'asc')
            ->setMaxResults($this->maxBatchSize)
            ->setParameter('queue', $this->queueName)
            ->setParameter('now', $nowInSeconds, DbalType::INTEGER)
            ->setParameter('redelivered', true, DbalType::BOOLEAN)
            ->executeQuery()
            ->fetchAllAssociative();
        if ($selectedRows === []) {
            return [];
        }

        $batchDeliveryId = Uuid::v7()->toRfc4122();
        $claimedAmount = $connection->createQueryBuilder()
            ->update($context->getTableName())
            ->set('delivery_id', ':deliveryId')
            ->set('redeliver_after', ':redeliverAfter')
            ->andWhere('id IN (:rowIds)')
            ->andWhere('delivery_id IS NULL')
            ->setParameter('deliveryId', $batchDeliveryId, DbalType::GUID)
            ->setParameter('redeliverAfter', $nowInSeconds + self::CLAIM_REDELIVERY_SAFETY_WINDOW_IN_SECONDS, DbalType::BIGINT)
            ->setParameter('rowIds', array_column($selectedRows, 'id'), $this->arrayOfStringsParameterType())
            ->executeStatement();
        if ($claimedAmount === 0) {
            return [];
        }
        if ($claimedAmount === count($selectedRows)) {
            return $selectedRows;
        }

        return $connection->createQueryBuilder()
            ->select('*')
            ->from($context->getTableName())
            ->andWhere('delivery_id = :deliveryId')
            ->addOrderBy('priority', 'asc')
            ->addOrderBy('published_at', 'asc')
            ->setParameter('deliveryId', $batchDeliveryId, DbalType::GUID)
            ->executeQuery()
            ->fetchAllAssociative();
    }

    private function supportsLockedFetch(Connection $connection): bool
    {
        return $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
    }

    /**
     * @param array<int, array{rowId: string, targetChannelName: string|null, payload: string, headers: array<string, mixed>}> $drainedRecords
     * @param string[] $releasedRowIds
     * @return array<string, array<int, array{rowId: string, targetChannelName: string|null, payload: string, headers: array<string, mixed>}>>
     */
    private function groupByTargetChannel(array $drainedRecords, array &$releasedRowIds): array
    {
        $groups = [];
        foreach ($drainedRecords as $drainedRecord) {
            $targetChannelName = $drainedRecord['targetChannelName'];
            if ($targetChannelName === null) {
                $releasedRowIds[] = $drainedRecord['rowId'];
                $this->logger->error(
                    sprintf('Message with id `%s` inside outbox Channel `%s` has no routing slip to determine the forwarding target. It was released for redelivery.', $drainedRecord['headers'][MessageHeaders::MESSAGE_ID] ?? 'unknown', $this->queueName),
                );

                continue;
            }
            $groups[$targetChannelName][] = $drainedRecord;
        }

        return $groups;
    }

    /**
     * @param array<int, array{rowId: string, targetChannelName: string|null, payload: string, headers: array<string, mixed>}> $groupedRecords
     * @param string[] $deliveredRowIds
     * @param string[] $releasedRowIds
     */
    private function forwardGroup(string $targetChannelName, array $groupedRecords, array &$deliveredRowIds, array &$releasedRowIds): void
    {
        $targetChannel = $this->channelResolver->resolve($targetChannelName);

        if ($this->supportsBatchMessages($targetChannel)) {
            try {
                $targetChannel->send(
                    $this->messageBuilder->withPayload(
                        BatchMessage::fromEntries(array_map(
                            fn (array $groupedRecord) => ['payload' => $groupedRecord['payload'], 'headers' => $groupedRecord['headers']],
                            $groupedRecords,
                        )),
                    )->build(),
                );
            } catch (Throwable $exception) {
                $this->handleFailedDelivery($groupedRecords, $targetChannelName, $exception, $deliveredRowIds, $releasedRowIds);

                return;
            }
            foreach ($groupedRecords as $groupedRecord) {
                $deliveredRowIds[] = $groupedRecord['rowId'];
            }

            return;
        }

        foreach ($groupedRecords as $groupedRecord) {
            try {
                $targetChannel->send(
                    $this->messageBuilder->withPayload($groupedRecord['payload'])
                        ->setMultipleHeaders($groupedRecord['headers'])
                        ->build(),
                );
            } catch (Throwable $exception) {
                $this->handleFailedDelivery([$groupedRecord], $targetChannelName, $exception, $deliveredRowIds, $releasedRowIds);

                continue;
            }
            $deliveredRowIds[] = $groupedRecord['rowId'];
        }
    }

    /**
     * @param array<int, array{rowId: string, targetChannelName: string|null, payload: string, headers: array<string, mixed>}> $failedRecords
     * @param string[] $deliveredRowIds
     * @param string[] $releasedRowIds
     */
    private function handleFailedDelivery(array $failedRecords, string $targetChannelName, Throwable $exception, array &$deliveredRowIds, array &$releasedRowIds): void
    {
        if ($exception instanceof ConnectionException || $this->finalFailureStrategy === FinalFailureStrategy::STOP) {
            throw $exception;
        }

        foreach ($failedRecords as $failedRecord) {
            if ($this->finalFailureStrategy === FinalFailureStrategy::IGNORE) {
                $deliveredRowIds[] = $failedRecord['rowId'];
            } else {
                $releasedRowIds[] = $failedRecord['rowId'];
            }
            $this->logger->info(
                sprintf('Message with id `%s` handled with `%s` failure strategy, as delivery to `%s` failed. Due to %s', $failedRecord['headers'][MessageHeaders::MESSAGE_ID] ?? 'unknown', $this->finalFailureStrategy->value, $targetChannelName, $exception->getMessage()),
                ['exception' => $exception],
            );
        }
    }

    /**
     * @param string[] $rowIds
     */
    private function deleteRows(DbalContext $context, Connection $connection, array $rowIds): void
    {
        if ($rowIds === []) {
            return;
        }

        $connection->createQueryBuilder()
            ->delete($context->getTableName())
            ->andWhere('id IN (:rowIds)')
            ->setParameter('rowIds', $rowIds, $this->arrayOfStringsParameterType())
            ->executeStatement();
    }

    /**
     * @param string[] $rowIds
     */
    private function releaseRows(DbalContext $context, Connection $connection, array $rowIds): void
    {
        if ($rowIds === []) {
            return;
        }

        $connection->createQueryBuilder()
            ->update($context->getTableName())
            ->set('delivery_id', ':deliveryId')
            ->set('redelivered', ':redelivered')
            ->andWhere('id IN (:rowIds)')
            ->setParameter('deliveryId', null, DbalType::GUID)
            ->setParameter('redelivered', true, DbalType::BOOLEAN)
            ->setParameter('rowIds', $rowIds, $this->arrayOfStringsParameterType())
            ->executeStatement();
    }

    private function supportsBatchMessages(MessageChannel $channel): bool
    {
        $unwrappedChannel = $channel instanceof MessageChannelInterceptorAdapter ? $channel->getInternalMessageChannel() : $channel;

        return $unwrappedChannel instanceof BatchSupportingMessageChannel && $unwrappedChannel->supportsBatchMessages();
    }

    private function arrayOfStringsParameterType(): ArrayParameterType
    {
        return ArrayParameterType::STRING;
    }
}
