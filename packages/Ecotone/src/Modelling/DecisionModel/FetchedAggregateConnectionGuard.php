<?php

declare(strict_types=1);

namespace Ecotone\Modelling\DecisionModel;

use Ecotone\Api\ErrorCode\DecisionModelErrorCode;
use Ecotone\EventSourcing\Tagging\TagConnections;
use Ecotone\Messaging\Config\ConfigurationException;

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
final class FetchedAggregateConnectionGuard
{
    public static function assertEveryFetchedAggregateIsCountedWhereTheHandlerAppends(DecisionModelHandlers $handlers, TagConnections $tagConnections): void
    {
        foreach ($handlers->all() as $handler) {
            foreach ($handler->fetchedAggregateClasses() as $aggregateClass) {
                $streamCountingSaves = $tagConnections->streamCountingSavesOf($aggregateClass);
                if ($tagConnections->connectionOfStream($streamCountingSaves) !== $tagConnections->connectionOfStream($handler->streamName())) {
                    throw self::refusalOf(handler: $handler, aggregateClass: $aggregateClass, tagConnections: $tagConnections);
                }
            }
        }
    }

    /**
     * @param class-string $aggregateClass
     */
    private static function refusalOf(DecisionModelHandler $handler, string $aggregateClass, TagConnections $tagConnections): ConfigurationException
    {
        return ConfigurationException::create(sprintf(
            "%1\$s is fetched into %2\$s, which appends to stream '%3\$s' on %4\$s, but changes of %1\$s are tracked %5\$s, "
            . 'so a change saved while the handler decides would not be noticed. '
            . "Let %2\$s append on the connection of the aggregate, with #[Stream('<stream>')] on it and StreamConfiguration::create('<stream>')->withConnection('%6\$s')%7\$s, "
            . 'or fetch the aggregate in a separate handler. '
            . 'Changing the connection of a stream leaves the events it already holds on the old connection: move them first, otherwise the next decision reads an empty history. '
            . 'Two reference names count as two connections, also when they lead to one database.',
            $aggregateClass,
            $handler->key(),
            $handler->streamName(),
            $tagConnections->describeConnectionOfStream($handler->streamName()),
            $tagConnections->describePlaceCountingSavesOf($aggregateClass),
            $tagConnections->connectionOfStream($tagConnections->streamCountingSavesOf($aggregateClass)),
            $tagConnections->countsSavesBesideTheStreamOf($aggregateClass)
                ? ", or store the aggregate on the connection of the handler, with #[Stream('<stream>')] on {$aggregateClass} and StreamConfiguration::create('<stream>')->withConnection('{$tagConnections->connectionOfStream($handler->streamName())}')"
                : '',
        ), DecisionModelErrorCode::FetchedAggregateOnOtherConnection);
    }
}
