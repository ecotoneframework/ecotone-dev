<?php

declare(strict_types=1);

namespace Test\Ecotone\Projecting;

use Ecotone\Api\Attribute\Before;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Payload;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Messaging\Support\LicensingException;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class EmittingProjectionHeaderLicenceTest extends TestCase
{
    private const WAYS_OUT = 'which is available only under an Ecotone Enterprise licence, and this application runs without one. '
        . "Either obtain an Enterprise licence (see https://docs.ecotone.tech/enterprise), pass it as the licenceKey of your framework's Ecotone configuration or of EcotoneLite::bootstrap() and take the name with a #[ProjectionName] parameter, ";

    public function test_a_projection_handler_reading_the_emitting_projection_header_is_refused_without_a_licence(): void
    {
        $projection = new #[Projection('reading_its_name'), FromStream('tickets')] class () {
            #[EventHandler('ticket.registered')]
            public function whenRegistered(array $event, #[Header('ecotone_projection_emitting_projection')] string $projectionName): void
            {
            }
        };

        $this->expectException(LicensingException::class);
        $this->expectExceptionMessage(
            "#[Header('ecotone_projection_emitting_projection')] on \$projectionName of " . $projection::class . '::whenRegistered reads the name of the projection the message comes from, '
            . self::WAYS_OUT . 'or remove the parameter.'
        );

        EcotoneLite::bootstrapFlowTesting([], [$projection], enabledModules: []);
    }

    public function test_a_command_handler_reading_the_emitting_projection_header_is_refused_without_a_licence(): void
    {
        $handler = new class () {
            #[CommandHandler('ticket.notify')]
            public function notify(string $ticketId, #[Header('ecotone_projection_emitting_projection')] ?string $projectionName = null): void
            {
            }
        };

        $this->expectException(LicensingException::class);
        $this->expectExceptionMessage(
            "#[Header('ecotone_projection_emitting_projection')] on \$projectionName of " . $handler::class . '::notify reads the name of the projection the message comes from, '
            . self::WAYS_OUT . 'or remove the parameter.'
        );

        EcotoneLite::bootstrapFlowTesting([], [$handler], enabledModules: []);
    }

    public function test_an_interceptor_reading_the_emitting_projection_header_is_refused_without_a_licence(): void
    {
        $handler = new class () {
            #[CommandHandler('ticket.notify')]
            public function notify(string $ticketId): void
            {
            }
        };
        $interceptor = new class () {
            #[Before(pointcut: CommandHandler::class)]
            public function audit(#[Header('ecotone_projection_emitting_projection')] ?string $projectionName = null): void
            {
            }
        };

        $this->expectException(LicensingException::class);
        $this->expectExceptionMessage(
            "#[Header('ecotone_projection_emitting_projection')] on \$projectionName of " . $interceptor::class . '::audit reads the name of the projection the message comes from, '
            . self::WAYS_OUT . 'or remove the parameter.'
        );

        EcotoneLite::bootstrapFlowTesting([], [$handler, $interceptor], enabledModules: []);
    }

    public function test_an_expression_naming_the_emitting_projection_header_is_refused_without_a_licence(): void
    {
        $handler = new class () {
            #[CommandHandler('ticket.notify')]
            public function notify(#[Payload("headers['ecotone_projection_emitting_projection']")] ?string $projectionName): void
            {
            }
        };

        $this->expectException(LicensingException::class);
        $this->expectExceptionMessage(
            '#[Payload] on $projectionName in ' . $handler::class . "::notify names the header 'ecotone_projection_emitting_projection' in its expression, the name of the projection the message comes from, "
            . self::WAYS_OUT . 'or remove the header from the expression.'
        );

        EcotoneLite::bootstrapFlowTesting([], [$handler], enabledModules: []);
    }

    public function test_the_emitting_projection_header_is_read_with_a_licence(): void
    {
        $projection = new #[Projection('reading_its_name'), FromStream('tickets')] class () {
            public array $names = [];

            #[EventHandler('ticket.registered')]
            public function whenRegistered(array $event, #[Header('ecotone_projection_emitting_projection')] string $projectionName, #[Reference] CommandBus $commandBus): void
            {
                $this->names[] = $projectionName;
                $commandBus->sendWithRouting('ticket.notify', $event['ticketId']);
            }
        };
        $handler = new class () {
            public array $names = [];

            #[CommandHandler('ticket.notify')]
            public function notify(string $ticketId, #[Header('ecotone_projection_emitting_projection')] ?string $projectionName = null): void
            {
                $this->names[] = $projectionName;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$projection, $handler], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE);
        $ecotone->withEventStream('tickets', [Event::createWithType('ticket.registered', ['ticketId' => '1'])])->triggerProjection('reading_its_name');

        self::assertSame(['reading_its_name'], $projection->names);
        self::assertSame(['reading_its_name'], $handler->names);
    }
}
