<?php

declare(strict_types=1);

namespace Test\Ecotone\Redis\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollableChannelConfiguration;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Redis\RedisBackedMessageChannelBuilder;
use Ecotone\Api\Redis\RedisConnectionFactory;
use Ecotone\Test\LicenceTesting;
use Predis\Client;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Redis\ConnectionTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class ErrorChannelWithHeaderMappingTest extends ConnectionTestCase
{
    public function test_error_message_of_the_refused_entry_of_a_batch_has_its_own_left_out_headers(): void
    {
        $shop = new class () {
            private array $failed = [];

            #[CommandHandler('order.place')]
            public function place(string $order, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('order.placed', 'accepted order', metadata: ['tenant' => 'acme', 'secret' => 'secret of accepted']);
                $eventBus->publishWithRouting('order.placed', 'refused order', metadata: ['tenant' => 'acme', 'secret' => 'secret of refused', MessageHeaders::DELIVERY_DELAY => 60000]);
            }

            #[Asynchronous('mapped_orders')]
            #[EventHandler('order.placed', endpointId: 'order.placed.endpoint')]
            public function onPlaced(string $order): void
            {
            }

            #[InternalHandler('failed_orders')]
            public function failed(Message $message): void
            {
                $this->failed[] = [...$message->getHeaders()->headers(), 'payload' => $message->getPayload()];
            }

            #[QueryHandler('failed.headers')]
            public function failedHeaders(): array
            {
                return $this->failed;
            }
        };
        $dsn = getenv('REDIS_DSN') ?: 'redis://localhost:6379';
        $administrator = new Client($dsn);
        $user = 'without_delayed_messages_' . Uuid::v7()->toRfc4122();
        $administrator->executeRaw(['ACL', 'SETUSER', $user, 'on', '>secret', '~*', '&*', '+@all', '-zadd']);
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$shop::class],
            containerOrAvailableServices: [$shop, RedisConnectionFactory::class => new RedisConnectionFactory(['dsn' => $dsn, 'password' => 'secret', 'predis_options' => ['parameters' => ['username' => $user]]])],
            extensionObjects: [
                RedisBackedMessageChannelBuilder::create('mapped_orders')->withHeaderMapping('tenant')->withHighThroughputPublishing(),
                PollableChannelConfiguration::create('mapped_orders', RetryTemplateBuilder::fixedBackOff(1)->maxRetries(1))->withErrorChannel('failed_orders'),
            ],
            enabledModules: [ModulePackageList::REDIS_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        try {
            $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: [MessageHeaders::MESSAGE_ID => 'command-id', MessageHeaders::MESSAGE_CORRELATION_ID => 'correlation-id']);
        } finally {
            $administrator->executeRaw(['ACL', 'DELUSER', $user]);
        }

        $failed = $ecotone->sendQueryWithRouting('failed.headers');
        self::assertSame(['secret of refused'], array_column($failed, 'secret'));
        self::assertSame('acme', $failed[0]['tenant']);
        self::assertSame('correlation-id', $failed[0][MessageHeaders::MESSAGE_CORRELATION_ID]);
        self::assertSame('command-id', $failed[0][MessageHeaders::PARENT_MESSAGE_ID]);
    }
}
