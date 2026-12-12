<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Unit;

use Closure;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\TransactionReconnectProtection;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class DbalConfigurationCopyTest extends TestCase
{
    public function test_dbal_configuration_copy_changes_only_the_named_fields(): void
    {
        $original = DbalConfiguration::createWithDefaults()
            ->withTransactionOnAsynchronousEndpoints(false)
            ->withoutTransactionOnAsynchronousEndpoints(['orders'])
            ->withTransactionOnCommandBus(false)
            ->withDoctrineORMRepositories(true, ['Order'], 'orm_connection')
            ->withTransactionOnConsoleCommands(false)
            ->withClearAndFlushObjectManagerOnAsynchronousEndpoints(false)
            ->withClearAndFlushObjectManagerOnCommandBus(false)
            ->withClearAndFlushObjectManagerOnProjectionBatch(false)
            ->withFlushWhenPersisting(false)
            ->withDefaultConnectionReferenceNames(['main_connection'])
            ->withDeduplication(isDeduplicatedEnabled: false, connectionReference: 'deduplication_connection', expirationTime: 1000, removalBatchSize: 10)
            ->withDeadLetter(false, 'dead_letter_connection')
            ->withConsumerPositionTracking(false, 'position_connection')
            ->withDocumentStore(isDocumentStoreEnabled: false, reference: 'document_store', enableDocumentStoreStateStoredRepository: true, connectionReference: 'document_store_connection', documentStoreRelatedAggregates: ['Basket'])
            ->withTransactionReconnectProtection(TransactionReconnectProtection::WHEN_AVAILABLE);

        self::assertEqualsCanonicalizing(
            [
                'transactionOnAsynchronousEndpoints', 'disableTransactionsOnAsynchronousEndpointNames', 'transactionOnCommandBus', 'transactionOnConsoleCommands',
                'clearObjectManagerOnAsynchronousEndpoints', 'clearAndFlushObjectManagerOnCommandBus', 'clearAndFlushObjectManagerOnProjectionBatch', 'flushDuringPersisting',
                'defaultConnectionReferenceNames', 'deduplicatedEnabled', 'deadLetterEnabled',
                'consumerPositionTrackingEnabled', 'consumerPositionTrackingConnectionReference', 'enableDoctrineORMRepositories', 'doctrineORMRepositoryConnectionReference',
                'doctrineORMClasses', 'enableDbalDocumentStore', 'dbalDocumentStoreReference', 'documentStoreConnectionReference',
                'documentStoreRelatedAggregates', 'enableDocumentStoreStateStoredRepository', 'minimumTimeToRemoveMessageInMilliseconds', 'deduplicationRemovalBatchSize',
                'transactionReconnectProtection',
            ],
            array_keys(get_object_vars($original)),
        );
        self::assertCopyChangesOnly($original, fn (DbalConfiguration $configuration) => $configuration->withTransactionOnAsynchronousEndpoints(true), ['transactionOnAsynchronousEndpoints' => true]);
        self::assertCopyChangesOnly($original, fn (DbalConfiguration $configuration) => $configuration->withoutTransactionOnAsynchronousEndpoints(['payments']), ['disableTransactionsOnAsynchronousEndpointNames' => ['payments']]);
        self::assertCopyChangesOnly($original, fn (DbalConfiguration $configuration) => $configuration->withTransactionOnCommandBus(true), ['transactionOnCommandBus' => true]);
        self::assertCopyChangesOnly($original, fn (DbalConfiguration $configuration) => $configuration->withTransactionReconnectProtection(TransactionReconnectProtection::IGNORE), ['transactionReconnectProtection' => TransactionReconnectProtection::IGNORE]);
        self::assertCopyChangesOnly(
            $original,
            fn (DbalConfiguration $configuration) => $configuration->withDoctrineORMRepositories(false, ['Invoice'], 'other_orm_connection'),
            ['enableDoctrineORMRepositories' => false, 'doctrineORMClasses' => ['Invoice'], 'doctrineORMRepositoryConnectionReference' => 'other_orm_connection'],
        );
        self::assertCopyChangesOnly($original, fn (DbalConfiguration $configuration) => $configuration->withTransactionOnConsoleCommands(true), ['transactionOnConsoleCommands' => true]);
        self::assertCopyChangesOnly($original, fn (DbalConfiguration $configuration) => $configuration->withClearAndFlushObjectManagerOnAsynchronousEndpoints(true), ['clearObjectManagerOnAsynchronousEndpoints' => true]);
        self::assertCopyChangesOnly($original, fn (DbalConfiguration $configuration) => $configuration->withClearAndFlushObjectManagerOnCommandBus(true), ['clearAndFlushObjectManagerOnCommandBus' => true]);
        self::assertCopyChangesOnly($original, fn (DbalConfiguration $configuration) => $configuration->withClearAndFlushObjectManagerOnProjectionBatch(true), ['clearAndFlushObjectManagerOnProjectionBatch' => true]);
        self::assertCopyChangesOnly($original, fn (DbalConfiguration $configuration) => $configuration->withFlushWhenPersisting(true), ['flushDuringPersisting' => true]);
        self::assertCopyChangesOnly($original, fn (DbalConfiguration $configuration) => $configuration->withDefaultConnectionReferenceNames(['other_connection']), ['defaultConnectionReferenceNames' => ['other_connection']]);
        self::assertCopyChangesOnly(
            $original,
            fn (DbalConfiguration $configuration) => $configuration->withDeduplication(isDeduplicatedEnabled: true, connectionReference: 'other_deduplication_connection', expirationTime: 2000, removalBatchSize: 20),
            ['deduplicatedEnabled' => true, 'deduplicationConnectionReference' => 'other_deduplication_connection', 'minimumTimeToRemoveMessageInMilliseconds' => 2000, 'deduplicationRemovalBatchSize' => 20],
        );
        self::assertCopyChangesOnly(
            $original,
            fn (DbalConfiguration $configuration) => $configuration->withDeadLetter(true, 'other_dead_letter_connection'),
            ['deadLetterEnabled' => true, 'deadLetterConnectionReference' => 'other_dead_letter_connection'],
        );
        self::assertCopyChangesOnly(
            $original,
            fn (DbalConfiguration $configuration) => $configuration->withConsumerPositionTracking(true, 'other_position_connection'),
            ['consumerPositionTrackingEnabled' => true, 'consumerPositionTrackingConnectionReference' => 'other_position_connection'],
        );
        self::assertCopyChangesOnly(
            $original,
            fn (DbalConfiguration $configuration) => $configuration->withDocumentStore(isDocumentStoreEnabled: true, reference: 'other_document_store', enableDocumentStoreStateStoredRepository: false, connectionReference: 'other_document_store_connection', documentStoreRelatedAggregates: ['Wallet']),
            [
                'enableDbalDocumentStore' => true, 'dbalDocumentStoreReference' => 'other_document_store',
                'enableDocumentStoreStateStoredRepository' => false, 'documentStoreConnectionReference' => 'other_document_store_connection', 'documentStoreRelatedAggregates' => ['Wallet'],
            ],
        );
    }

    private static function assertCopyChangesOnly(DbalConfiguration $original, Closure $with, array $changedFields): void
    {
        $observe = fn (DbalConfiguration $configuration): array => [
            ...get_object_vars($configuration),
            'deduplicationConnectionReference' => $configuration->getDeduplicationConnectionReference(),
            'deadLetterConnectionReference' => $configuration->getDeadLetterConnectionReference(),
        ];
        $fieldsBefore = $observe($original);

        $copy = $with($original);

        self::assertNotSame($original, $copy);
        self::assertEquals($fieldsBefore, $observe($original));
        self::assertEquals(array_replace($fieldsBefore, $changedFields), $observe($copy));
    }
}
