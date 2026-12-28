<?php

declare(strict_types=1);

namespace Test\Ecotone\Amqp\Integration;

use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Amqp\AmqpMessagePublisherConfiguration;
use Ecotone\Api\Amqp\AmqpQueue as EcotoneAmqpQueue;
use Ecotone\Api\Amqp\RabbitConsumer;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Composable\ApplicationCommands;
use Ecotone\Api\Composable\ComposableUnit;
use Ecotone\Api\Composable\ExposedCommandHandler;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use Interop\Amqp\Impl\AmqpQueue;
use PHPUnit\Framework\Attributes\RequiresMethod;
use Swoole\Coroutine;
use Test\Ecotone\Amqp\AmqpMessagingTestCase;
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
 * @internal
 */
#[RequiresMethod(Coroutine::class, 'create')]
final class ComposableOnCoroutinesTest extends AmqpMessagingTestCase
{
    private const LETTERS = ['letter-1', 'letter-2', 'letter-3', 'letter-4', 'letter-5', 'letter-6'];

    public function setUp(): void
    {
        parent::setUp();
        foreach (['coroutine_shop', 'coroutine_mailer', 'coroutine_feed'] as $queueName) {
            try {
                self::getRabbitConnectionFactory()->createContext()->deleteQueue(new AmqpQueue($queueName));
            } catch (Throwable) {
            }
        }
    }

    public function test_unit_handles_events_of_the_application_several_at_once_on_coroutines(): void
    {
        $mailing = new class () {
            private array $sent = [];
            private int $sendingAtOnce = 0;
            private int $mostSentAtOnce = 0;

            #[Asynchronous('coroutine_mailer')]
            #[EventHandler('letter.was_written', endpointId: 'mailer.whenLetterWasWritten')]
            public function send(string $letter): void
            {
                $this->sendingAtOnce++;
                $this->mostSentAtOnce = max($this->mostSentAtOnce, $this->sendingAtOnce);
                usleep(50_000);
                $this->sent[] = $letter;
                $this->sendingAtOnce--;
            }

            #[QueryHandler('mailer.sent')]
            public function sent(): array
            {
                sort($this->sent);

                return $this->sent;
            }

            #[QueryHandler('mailer.mostSentAtOnce')]
            public function mostSentAtOnce(): int
            {
                return $this->mostSentAtOnce;
            }
        };
        $mailer = $this->unit('mailer', $mailing, [AmqpBackedMessageChannelBuilder::create('coroutine_mailer')]);
        $mailer->run('coroutine_mailer', ExecutionPollingMetadata::createWithTestingSetup());
        $mailer->runConsoleCommand('ecotone:composable:config', []);
        $shop = $this->application(null, [
            AmqpBackedMessageChannelBuilder::create('coroutine_mailer'),
            ComposableUnit::fromJson($mailer->getInMemoryConsoleWriter()->getWrittenContent()),
        ]);

        foreach (self::LETTERS as $letter) {
            $shop->publishEventWithRouting('letter.was_written', $letter, MediaType::TEXT_PLAIN);
        }
        $mailer->run('coroutine_mailer', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withCoroutines(3));

        self::assertSame(self::LETTERS, $mailer->sendQueryWithRouting('mailer.sent'));
        self::assertGreaterThan(1, $mailer->sendQueryWithRouting('mailer.mostSentAtOnce'));
    }

    public function test_unit_consuming_a_queue_on_coroutines_triggers_a_synchronous_handler_of_the_application_only_when_needed(): void
    {
        $archive = new class () {
            private array $archived = [];

            #[CommandHandler('letter.archive', endpointId: 'letter.archiving')]
            public function archive(string $letter): void
            {
                $this->archived[] = $letter;
            }

            #[QueryHandler('letter.archived')]
            public function archived(): array
            {
                sort($this->archived);

                return $this->archived;
            }
        };
        $feed = new class () {
            private int $readingAtOnce = 0;
            private int $mostReadAtOnce = 0;

            #[RabbitConsumer('letter.feed', 'coroutine_feed')]
            public function read(string $letter, CommandBus $commandBus): void
            {
                $this->readingAtOnce++;
                $this->mostReadAtOnce = max($this->mostReadAtOnce, $this->readingAtOnce);
                usleep(50_000);
                if (in_array($letter, ['letter-2', 'letter-5'], true)) {
                    $commandBus->sendWithRouting('letter.archive', $letter, MediaType::TEXT_PLAIN);
                }
                $this->readingAtOnce--;
            }

            #[QueryHandler('feed.mostReadAtOnce')]
            public function mostReadAtOnce(): int
            {
                return $this->mostReadAtOnce;
            }
        };
        $shop = $this->application($archive, [
            AmqpBackedMessageChannelBuilder::create('coroutine_shop'),
            ExposedCommandHandler::create('letter.archiving', 'coroutine_shop'),
        ]);
        $shop->run('coroutine_shop', ExecutionPollingMetadata::createWithTestingSetup());
        $shop->runConsoleCommand('ecotone:composable:config', []);
        $reader = $this->unit('reader', $feed, [
            EcotoneAmqpQueue::createWith('coroutine_feed'),
            AmqpMessagePublisherConfiguration::create()->withDefaultRoutingKey('coroutine_feed'),
            AmqpBackedMessageChannelBuilder::create('coroutine_shop'),
            ApplicationCommands::fromJson($shop->getInMemoryConsoleWriter()->getWrittenContent()),
        ]);
        foreach (self::LETTERS as $letter) {
            $reader->getMessagePublisher()->send($letter);
        }

        $reader->run('letter.feed', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withCoroutines(3));
        self::assertSame([], $shop->sendQueryWithRouting('letter.archived'));
        $shop->run('coroutine_shop', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['letter-2', 'letter-5'], $shop->sendQueryWithRouting('letter.archived'));
        self::assertGreaterThan(1, $reader->sendQueryWithRouting('feed.mostReadAtOnce'));
    }

    private function unit(string $name, object $handlers, array $extensionObjects): FlowTestSupport
    {
        return EcotoneLite::composableUnitFlowTesting(
            $name,
            [$handlers::class],
            [$handlers, ...$this->getConnectionFactoryReferences()],
            extensionObjects: [ServiceConfiguration::createWithDefaults()->withServiceName('coroutine_service'), ...$extensionObjects],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function application(?object $handlers, array $extensionObjects): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            $handlers === null ? [] : [$handlers::class],
            [...($handlers === null ? [] : [$handlers]), ...$this->getConnectionFactoryReferences()],
            extensionObjects: [ServiceConfiguration::createWithDefaults()->withServiceName('coroutine_service'), ...$extensionObjects],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
