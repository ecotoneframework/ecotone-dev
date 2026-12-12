<?php

use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Amqp\AmqpConnectionFactory;
use Ecotone\Api\Amqp\AmqpExtConnectionFactory;
use Ramsey\Uuid\Uuid;

require __DIR__ . "/vendor/autoload.php";

// Command class - same definition must exist in consumer.php
class PlaceOrder
{
    public function __construct(
        public string $orderId,
        public string $product
    ) {}
}

// Handler class - same definition must exist in consumer.php
class OrderHandler
{
    #[Asynchronous('orders')]
    #[CommandHandler(endpointId: 'orderHandler')]
    public function handle(PlaceOrder $command): void
    {
        // This runs asynchronously when consumer processes the message
        echo "Processing order {$command->orderId}: {$command->product}\n";
    }
}

$channelName = 'orders';

$ecotone = EcotoneLite::bootstrap(
    classesToResolve: [PlaceOrder::class, OrderHandler::class],
    containerOrAvailableServices: [
        new OrderHandler(),
        AmqpConnectionFactory::class => new AmqpExtConnectionFactory([
            'dsn' => getenv('RABBIT_HOST') ?: 'amqp://guest:guest@localhost:5672/%2f'
        ]),
    ],
    extensionObjects: [AmqpBackedMessageChannelBuilder::create($channelName)],
);

$ecotone->getCommandBus()->send(new PlaceOrder(Uuid::uuid4()->toString(), 'Milk'));

echo "Message sent to queue '{$channelName}'\n";