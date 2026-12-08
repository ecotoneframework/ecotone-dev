<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalDeadLetterBuilder;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Test\LicenceTesting;
use RuntimeException;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class DistributedPayloadConversionFailureDeadLetterTest extends DbalMessagingTestCase
{
    public function test_a_distributed_command_whose_payload_cannot_be_converted_is_stored_in_the_dead_letter_once_and_replays_to_the_handler(): void
    {
        $sharedChannel = SimpleMessageChannelBuilder::createQueueChannel('distributed_tickets');
        $sender = EcotoneLite::bootstrapFlowTesting(
            extensionObjects: [
                $sharedChannel,
                ServiceConfiguration::createWithDefaults()->withServiceName('user_service'),
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'distributed_tickets'),
            ],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $receiver = new class () {
            public bool $converterIsBroken = true;
            private array $ticketIds = [];

            #[Distributed]
            #[CommandHandler('ticket.register')]
            public function register(RegisterTicketForDeadLetterOfConversionFailureTest $command): void
            {
                $this->ticketIds[] = $command->ticketId;
            }

            #[Converter]
            public function toCommand(array $payload): RegisterTicketForDeadLetterOfConversionFailureTest
            {
                if ($this->converterIsBroken) {
                    throw new RuntimeException('The ticket payload cannot be read');
                }

                return new RegisterTicketForDeadLetterOfConversionFailureTest($payload['ticketId']);
            }

            #[QueryHandler('ticket.registered')]
            public function registered(): array
            {
                return $this->ticketIds;
            }
        };
        $ticketService = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$receiver::class],
            containerOrAvailableServices: [$receiver, DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [
                $sharedChannel,
                DbalConfiguration::createWithDefaults(),
                ServiceConfiguration::createWithDefaults()->withServiceName('ticket_service')->withDefaultErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $deadLetter = $ticketService->getGateway(DeadLetterGateway::class);
        $deadLetter->deleteAll();

        $sender->getDistributedBus()->convertAndSendCommand('ticket_service', 'ticket.register', ['ticketId' => 'ticket-1']);
        $ticketService->run('distributed_tickets', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));
        $ticketService->run('distributed_tickets', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));

        self::assertSame([], $ticketService->sendQueryWithRouting('ticket.registered'));
        self::assertSame(1, $deadLetter->count());

        $receiver->converterIsBroken = false;
        $deadLetter->replayAll();
        $ticketService->run('distributed_tickets', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));

        self::assertSame(['ticket-1'], $ticketService->sendQueryWithRouting('ticket.registered'));
        self::assertSame(0, $deadLetter->count());
    }
}

final readonly class RegisterTicketForDeadLetterOfConversionFailureTest
{
    public function __construct(public string $ticketId)
    {
    }
}
