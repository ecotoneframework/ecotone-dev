<?php

declare(strict_types=1);

namespace App\Tests\Issuance;

use App\Catalogue\Catalogue;
use App\Catalogue\Concert;
use App\Catalogue\CreateVenue;
use App\Catalogue\DemoSeed;
use App\Catalogue\OpenSales;
use App\Catalogue\ScheduleConcert;
use App\Catalogue\Tier;
use App\Catalogue\Venue;
use App\Infrastructure\EcotoneConfiguration;
use App\Infrastructure\MessagingInfrastructure;
use App\Issuance\BarcodePrinting;
use App\Issuance\IssuedTicketRegistry;
use App\Issuance\IssueTickets;
use App\Issuance\TicketBarcodes;
use App\Issuance\TicketIssuance;
use App\Issuance\TicketIssuanceProcess;
use App\Issuance\TicketIssuanceStart;
use App\Sales\ConcertSalesLedger;
use App\Sales\ConfirmSeats;
use App\Sales\CustomerConcertSeats;
use App\Sales\HoldExpired;
use App\Sales\HoldReleased;
use App\Sales\HoldSeat;
use App\Sales\SeatAvailability;
use App\Sales\SeatHeld;
use App\Sales\SeatSales;
use App\Sales\SeatSold;
use App\Sales\SeatsSoldToOrder;
use App\Sales\SoldSeat;
use DateTimeImmutable;
use Doctrine\Persistence\ManagerRegistry;
use Ecotone\Api\Attribute\Around;
use Ecotone\Api\Attribute\ChannelInterceptor;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Symfony\SymfonyConnectionReference;
use Ecotone\Api\Symfony\SymfonyMessengerMessageChannelBuilder;
use Ecotone\Test\LicenceTesting;
use ErrorException;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Uid\Uuid;
use TicketPrinter\BarcodePrinter;
use TicketPrinter\TicketPrinterUnit;

/**
 * @internal
 */
final class TicketIssuanceTest extends KernelTestCase
{
    private ?array $inMemoryChannels = null;

    private object $storefrontListener;

    private string $ticketFilesDirectory;

    protected function setUp(): void
    {
        $this->ticketFilesDirectory = sys_get_temp_dir() . '/ticketing-tickets-' . Uuid::v7()->toRfc4122();
    }

    protected function tearDown(): void
    {
        if (in_array('racing-worker', stream_get_wrappers(), true)) {
            stream_wrapper_unregister('racing-worker');
        }
        foreach (glob($this->ticketFilesDirectory . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->ticketFilesDirectory)) {
            rmdir($this->ticketFilesDirectory);
        }
        if (is_file($this->ticketFilesDirectory)) {
            unlink($this->ticketFilesDirectory);
        }
        parent::tearDown();
    }

    public function test_confirmed_seats_reach_the_storefront_as_tickets_issued_with_a_ticket_number_and_entry_code_per_seat(): void
    {
        $storefront = $this->storefrontListening();
        $ticketing = $this->ticketing();
        $concertId = $this->concertOnSale($ticketing);
        $orderId = Uuid::v7()->toRfc4122();
        $customerId = Uuid::v7()->toRfc4122();

        $this->buy(ticketing: $ticketing, orderId: $orderId, concertId: $concertId, customerId: $customerId, seatCodes: ['C-1', 'C-2']);
        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup());

        $received = $this->receivedByStorefront($storefront);
        self::assertCount(1, $received);
        self::assertSame($concertId, $received[0]['concertIdHeader']);
        $event = $received[0]['event'];
        self::assertSame(['orderId', 'concertId', 'customerId', 'tickets'], array_keys($event));
        self::assertSame($orderId, $event['orderId']);
        self::assertSame($concertId, $event['concertId']);
        self::assertSame($customerId, $event['customerId']);
        self::assertSame([$concertId . '/C-1', $concertId . '/C-2'], array_column($event['tickets'], 'seatId'));
        self::assertSame(['standard', 'standard'], array_column($event['tickets'], 'tier'));
        foreach ($event['tickets'] as $ticket) {
            self::assertSame(['ticketNumber', 'seatId', 'tier', 'entryCode'], array_keys($ticket));
            self::assertTrue(Uuid::isValid($ticket['ticketNumber']));
            self::assertMatchesRegularExpression('/^[A-Z0-9]{8}$/', $ticket['entryCode']);
        }
        self::assertNotSame($event['tickets'][0]['ticketNumber'], $event['tickets'][1]['ticketNumber']);
        self::assertNotSame($event['tickets'][0]['entryCode'], $event['tickets'][1]['entryCode']);
    }

    public function test_the_slip_of_an_order_without_vip_seats_is_decided_first_then_allocates_renders_registers_and_announces_carrying_the_concert_id_header(): void
    {
        $recorder = $this->stepRecorder();
        $this->storefrontListening();
        $ticketing = $this->ticketing($recorder);
        $concertId = $this->concertOnSale($ticketing);

        $this->buy(ticketing: $ticketing, orderId: Uuid::v7()->toRfc4122(), concertId: $concertId, customerId: Uuid::v7()->toRfc4122(), seatCodes: ['C-1']);
        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame(['slipFor', 'allocateNumbers', 'renderTickets', 'registerEntryCodes', 'announceIssuedTickets'], array_column($recorder->steps, 'step'));
        self::assertSame([$concertId, $concertId, $concertId, $concertId, $concertId], array_column($recorder->steps, 'concertIdHeader'));
    }

    public function test_the_slip_of_an_order_holding_a_vip_seat_grants_vip_lounge_passes_after_allocating_numbers(): void
    {
        $recorder = $this->stepRecorder();
        $this->storefrontListening();
        $ticketing = $this->ticketing($recorder);
        $concertId = $this->concertOnSale($ticketing);

        $this->buy(ticketing: $ticketing, orderId: Uuid::v7()->toRfc4122(), concertId: $concertId, customerId: Uuid::v7()->toRfc4122(), seatCodes: ['A-1', 'C-1']);
        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame(['slipFor', 'allocateNumbers', 'grantVipLoungePasses', 'renderTickets', 'registerEntryCodes', 'announceIssuedTickets'], array_column($recorder->steps, 'step'));
    }

    public function test_tickets_are_rendered_as_text_files_by_the_consumer_after_their_numbers_are_allocated(): void
    {
        $storefront = $this->storefrontListening();
        $ticketing = $this->ticketing();
        $concertId = $this->concertOnSale($ticketing);
        $orderId = Uuid::v7()->toRfc4122();
        $this->buy(ticketing: $ticketing, orderId: $orderId, concertId: $concertId, customerId: Uuid::v7()->toRfc4122(), seatCodes: ['A-1', 'C-1']);

        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));

        self::assertSame([], glob($this->ticketFilesDirectory . '/*') ?: []);
        self::assertSame([], $this->receivedByStorefront($storefront));

        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup());

        $tickets = array_column($this->receivedByStorefront($storefront)[0]['event']['tickets'], null, 'seatId');
        $vipTicket = file_get_contents($this->ticketFilesDirectory . '/' . $tickets[$concertId . '/A-1']['ticketNumber'] . '.txt');
        self::assertStringContainsString('The Midnight Owls', $vipTicket);
        self::assertStringContainsString('Seat: A-1', $vipTicket);
        self::assertStringContainsString('Tier: vip', $vipTicket);
        self::assertStringContainsString('Entry code: ' . $tickets[$concertId . '/A-1']['entryCode'], $vipTicket);
        self::assertStringContainsString('VIP lounge pass: included', $vipTicket);
        $standardTicket = file_get_contents($this->ticketFilesDirectory . '/' . $tickets[$concertId . '/C-1']['ticketNumber'] . '.txt');
        self::assertStringContainsString('Seat: C-1', $standardTicket);
        self::assertStringContainsString('Tier: standard', $standardTicket);
        self::assertStringNotContainsString('VIP lounge pass', $standardTicket);
    }

    public function test_issuing_an_issued_order_again_announces_the_same_tickets_instead_of_a_second_set(): void
    {
        $storefront = $this->storefrontListening();
        $ticketing = $this->ticketing();
        $concertId = $this->concertOnSale($ticketing);
        $orderId = Uuid::v7()->toRfc4122();
        $customerId = Uuid::v7()->toRfc4122();
        $this->buy(ticketing: $ticketing, orderId: $orderId, concertId: $concertId, customerId: $customerId, seatCodes: ['A-1', 'C-1']);
        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup());
        $firstAnnouncement = $this->receivedByStorefront($storefront)[0]['event'];

        $ticketing->getGateway(TicketIssuanceProcess::class)->issue(
            new IssueTickets(
                orderId: $orderId,
                concertId: $concertId,
                customerId: $customerId,
                seats: [new SoldSeat(seatId: $concertId . '/A-1', tier: Tier::VIP, priceCents: 9500), new SoldSeat(seatId: $concertId . '/C-1', tier: Tier::STANDARD, priceCents: 4500)],
            ),
            $concertId,
        );
        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame([$firstAnnouncement], array_column($this->receivedByStorefront($storefront), 'event'));
        self::assertSame(array_column($firstAnnouncement['tickets'], 'ticketNumber'), array_column($ticketing->sendQueryWithRouting('tickets.of_order', $orderId), 'ticketNumber'));
    }

    public function test_the_tickets_issued_announcement_is_not_published_when_the_registration_rolls_back(): void
    {
        $storefront = $this->storefrontListening();
        $ticketing = $this->ticketing(recorder: $this->registrationRollingBackUntilTheConnectionIsRestored());
        $ticketing->getGateway(DeadLetterGateway::class)->deleteAll();
        $concertId = $this->concertOnSale($ticketing);
        $orderId = Uuid::v7()->toRfc4122();
        $this->buy(ticketing: $ticketing, orderId: $orderId, concertId: $concertId, customerId: Uuid::v7()->toRfc4122(), seatCodes: ['A-1', 'C-1']);

        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));

        self::assertSame([], $ticketing->sendQueryWithRouting('tickets.of_order', $orderId));
        self::assertSame([], $this->receivedByStorefront($storefront));
        self::assertSame(1, $ticketing->getGateway(DeadLetterGateway::class)->count());
    }

    public function test_a_replayed_issuance_announces_the_same_tickets_once(): void
    {
        $storefront = $this->storefrontListening();
        $failingRegistration = $this->registrationRollingBackUntilTheConnectionIsRestored();
        $ticketing = $this->ticketing(recorder: $failingRegistration);
        $ticketing->getGateway(DeadLetterGateway::class)->deleteAll();
        $concertId = $this->concertOnSale($ticketing);
        $orderId = Uuid::v7()->toRfc4122();
        $this->buy(ticketing: $ticketing, orderId: $orderId, concertId: $concertId, customerId: Uuid::v7()->toRfc4122(), seatCodes: ['A-1', 'C-1']);
        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));
        $failingRegistration->connectionRestored = true;

        $ticketing->getGateway(DeadLetterGateway::class)->replayAll();
        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup());

        $received = $this->receivedByStorefront($storefront);
        self::assertCount(1, $received);
        self::assertSame([$concertId . '/A-1', $concertId . '/C-1'], array_column($received[0]['event']['tickets'], 'seatId'));
        self::assertSame(array_column($ticketing->sendQueryWithRouting('tickets.of_order', $orderId), 'ticketNumber'), array_column($received[0]['event']['tickets'], 'ticketNumber'));
        self::assertSame(0, $ticketing->getGateway(DeadLetterGateway::class)->count());
    }

    public function test_the_ticket_detail_query_returns_the_ticket_with_its_seat_tier_entry_code_vip_lounge_pass_and_issue_time(): void
    {
        $storefront = $this->storefrontListening();
        $ticketing = $this->ticketing();
        $concertId = $this->concertOnSale($ticketing);
        $orderId = Uuid::v7()->toRfc4122();
        $this->buy(ticketing: $ticketing, orderId: $orderId, concertId: $concertId, customerId: Uuid::v7()->toRfc4122(), seatCodes: ['A-1']);
        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup());
        $ticket = $this->receivedByStorefront($storefront)[0]['event']['tickets'][0];

        self::assertSame(
            [
                'ticketNumber' => $ticket['ticketNumber'],
                'orderId' => $orderId,
                'concertId' => $concertId,
                'seatId' => $concertId . '/A-1',
                'seatCode' => 'A-1',
                'tier' => 'vip',
                'entryCode' => $ticket['entryCode'],
                'vipLoungePass' => true,
                'issuedAt' => '2026-10-25T12:00:00+00:00',
            ],
            $ticketing->sendQueryWithRouting('ticket.detail', $ticket['ticketNumber']),
        );
        self::assertNull($ticketing->sendQueryWithRouting('ticket.detail', Uuid::v7()->toRfc4122()));
    }

    public function test_tickets_are_rendered_when_the_other_worker_creates_the_ticket_directory_between_the_check_and_the_creation(): void
    {
        $storefront = $this->storefrontListening();
        $otherWorker = new class () {
            public static bool $createdTheDirectory = false;

            public mixed $context;

            private mixed $file;

            public function url_stat(string $path, int $flags): array|false
            {
                return self::$createdTheDirectory ? stat(self::realPathOf($path)) : false;
            }

            public function mkdir(string $path, int $mode, int $options): bool
            {
                mkdir(self::realPathOf($path), $mode, true);
                self::$createdTheDirectory = true;
                if ((error_reporting() & ~(E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR)) !== 0) {
                    throw new ErrorException(message: 'Warning: mkdir(): File exists', code: 0, severity: E_WARNING);
                }

                return false;
            }

            public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
            {
                $this->file = fopen(self::realPathOf($path), $mode);

                return $this->file !== false;
            }

            public function stream_write(string $data): int
            {
                return fwrite($this->file, $data);
            }

            public function stream_close(): void
            {
                fclose($this->file);
            }

            private static function realPathOf(string $path): string
            {
                return substr($path, strlen('racing-worker://'));
            }
        };
        $renders = new class () {
            public int $attempts = 0;

            #[Around(pointcut: TicketIssuance::class . '::renderTickets')]
            public function countTheAttempt(MethodInvocation $invocation): mixed
            {
                ++$this->attempts;

                return $invocation->proceed();
            }
        };
        stream_wrapper_register('racing-worker', $otherWorker::class);
        $ticketing = $this->ticketing(recorder: $renders, ticketFilesDirectory: 'racing-worker://' . $this->ticketFilesDirectory);
        $ticketing->getGateway(DeadLetterGateway::class)->deleteAll();
        $concertId = $this->concertOnSale($ticketing);
        $orderId = Uuid::v7()->toRfc4122();
        $this->buy(ticketing: $ticketing, orderId: $orderId, concertId: $concertId, customerId: Uuid::v7()->toRfc4122(), seatCodes: ['A-1', 'C-1']);

        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));

        $tickets = $this->receivedByStorefront($storefront)[0]['event']['tickets'];
        self::assertSame([true, true], array_map(fn (array $ticket): bool => is_file($this->ticketFilesDirectory . '/' . $ticket['ticketNumber'] . '.txt'), $tickets));
        self::assertSame(1, $renders->attempts);
        self::assertSame(0, $ticketing->getGateway(DeadLetterGateway::class)->count());
    }

    public function test_a_ticket_directory_that_cannot_be_created_dead_letters_the_render_naming_the_directory_and_the_way_out(): void
    {
        $storefront = $this->storefrontListening();
        touch($this->ticketFilesDirectory);
        $ticketing = $this->ticketing(ticketFilesDirectory: $this->ticketFilesDirectory . '/tickets');
        $ticketing->getGateway(DeadLetterGateway::class)->deleteAll();
        $concertId = $this->concertOnSale($ticketing);
        $this->buy(ticketing: $ticketing, orderId: Uuid::v7()->toRfc4122(), concertId: $concertId, customerId: Uuid::v7()->toRfc4122(), seatCodes: ['A-1']);

        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));

        self::assertSame([], $this->receivedByStorefront($storefront));
        $deadLetters = $ticketing->getGateway(DeadLetterGateway::class)->list(10, 0);
        self::assertCount(1, $deadLetters);
        self::assertStringContainsString(
            sprintf('Tickets cannot be rendered, because the ticket directory %s/tickets cannot be created. Make it writable for the worker, or point ticketFilesDirectory in config/services.yaml at a writable directory, then replay this message from the dead letters in Ecotone Pulse or with bin/console ecotone:deadletter:replay %s.', $this->ticketFilesDirectory, $deadLetters[0]->getMessageId()),
            $deadLetters[0]->getMessage(),
        );
    }

    public function test_a_render_failing_for_a_seat_dead_letters_the_slip_and_a_replay_after_unsetting_the_variable_finishes_it_exactly_once(): void
    {
        $storefront = $this->storefrontListening();
        $failingTicketing = $this->ticketing(renderFailsForSeat: 'C-1');
        $failingTicketing->getGateway(DeadLetterGateway::class)->deleteAll();
        $concertId = $this->concertOnSale($failingTicketing);
        $orderId = Uuid::v7()->toRfc4122();
        $this->buy(ticketing: $failingTicketing, orderId: $orderId, concertId: $concertId, customerId: Uuid::v7()->toRfc4122(), seatCodes: ['A-1', 'C-1']);

        $failingTicketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));

        self::assertSame([], $this->receivedByStorefront($storefront));
        self::assertSame([], $failingTicketing->sendQueryWithRouting('tickets.of_order', $orderId));
        $deadLetters = $failingTicketing->getGateway(DeadLetterGateway::class)->list(10, 0);
        self::assertCount(1, $deadLetters);
        self::assertStringContainsString(
            'Ticket of seat C-1 cannot be rendered, because TICKETING_RENDER_FAILS_FOR_SEAT is set to C-1 to simulate a failing render. Unset TICKETING_RENDER_FAILS_FOR_SEAT and recreate the container (docker compose up -d ticketing-worker), because a restart keeps the old environment, then replay this message from the dead letters in Ecotone Pulse or with bin/console ecotone:deadletter:replay ' . $deadLetters[0]->getMessageId() . '.',
            $deadLetters[0]->getMessage(),
        );

        $ticketing = $this->bootstrapTicketing(renderFailsForSeat: '');
        $ticketing->getGateway(DeadLetterGateway::class)->replayAll();
        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup());
        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup());

        $received = $this->receivedByStorefront($storefront);
        self::assertCount(1, $received);
        self::assertSame([$concertId . '/A-1', $concertId . '/C-1'], array_column($received[0]['event']['tickets'], 'seatId'));
        self::assertSame(array_column($received[0]['event']['tickets'], 'ticketNumber'), array_column($ticketing->sendQueryWithRouting('tickets.of_order', $orderId), 'ticketNumber'));
        self::assertSame(0, $ticketing->getGateway(DeadLetterGateway::class)->count());
    }

    public function test_issued_tickets_get_their_barcodes_from_the_ticket_printer_unit_and_ticketing_keeps_them(): void
    {
        $storefront = $this->storefrontListening();
        [$ticketing, $ticketPrinter] = $this->ticketingWithTheTicketPrinterUnit();
        $concertId = $this->concertOnSale($ticketing);
        $this->buy(ticketing: $ticketing, orderId: Uuid::v7()->toRfc4122(), concertId: $concertId, customerId: Uuid::v7()->toRfc4122(), seatCodes: ['A-1', 'C-1']);
        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup());
        $tickets = $this->receivedByStorefront($storefront)[0]['event']['tickets'];
        self::assertSame([null, null], array_map(static fn (array $ticket): ?string => $ticketing->sendQueryWithRouting('ticket.barcode', $ticket['ticketNumber']), $tickets));

        $ticketPrinter->run(MessagingInfrastructure::TICKET_PRINTER_CHANNEL, ExecutionPollingMetadata::createWithTestingSetup());
        self::assertSame([null, null], array_map(static fn (array $ticket): ?string => $ticketing->sendQueryWithRouting('ticket.barcode', $ticket['ticketNumber']), $tickets));
        $ticketing->run(MessagingInfrastructure::PRINTED_BARCODES_CHANNEL, ExecutionPollingMetadata::createWithTestingSetup());

        foreach ($tickets as $ticket) {
            self::assertSame(
                '101' . implode('', array_map(static fn (string $character): string => sprintf('%08b', ord($character)), str_split($ticket['entryCode']))) . '101',
                $ticketing->sendQueryWithRouting('ticket.barcode', $ticket['ticketNumber']),
            );
        }
    }

    public function test_tickets_are_issued_and_announced_before_the_ticket_printer_has_printed_and_have_no_barcode_until_then(): void
    {
        $storefront = $this->storefrontListening();
        [$ticketing] = $this->ticketingWithTheTicketPrinterUnit();
        $concertId = $this->concertOnSale($ticketing);
        $orderId = Uuid::v7()->toRfc4122();
        $this->buy(ticketing: $ticketing, orderId: $orderId, concertId: $concertId, customerId: Uuid::v7()->toRfc4122(), seatCodes: ['A-1']);

        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup());
        $ticketing->run(MessagingInfrastructure::PRINTED_BARCODES_CHANNEL, ExecutionPollingMetadata::createWithTestingSetup());

        $ticket = $this->receivedByStorefront($storefront)[0]['event']['tickets'][0];
        self::assertSame($ticket['ticketNumber'], $ticketing->sendQueryWithRouting('tickets.of_order', $orderId)[0]['ticketNumber']);
        self::assertNull($ticketing->sendQueryWithRouting('ticket.barcode', $ticket['ticketNumber']));
    }

    public function test_of_the_barcodes_arriving_on_the_queue_of_ticketing_only_a_barcode_of_a_ticket_number_is_kept(): void
    {
        [$ticketing] = $this->ticketingWithTheTicketPrinterUnit();
        $ticketNumber = Uuid::v7()->toRfc4122();
        $keptTicketNumber = Uuid::v7()->toRfc4122();
        mkdir($this->ticketFilesDirectory);

        $ticketing->sendDirectToChannel(
            MessagingInfrastructure::PRINTED_BARCODES_CHANNEL,
            json_encode(['orderId' => Uuid::v7()->toRfc4122(), 'barcodes' => [
                ['ticketNumber' => '../outside', 'barcode' => '101'],
                ['ticketNumber' => $ticketNumber, 'barcode' => '<script>'],
                ['ticketNumber' => $keptTicketNumber, 'barcode' => '101'],
            ]], JSON_THROW_ON_ERROR),
            [MessageHeaders::ROUTING_SLIP => TicketBarcodes::KEEP_BARCODES_CHANNEL, MessageHeaders::CONTENT_TYPE => MediaType::APPLICATION_JSON],
        );
        $ticketing->run(MessagingInfrastructure::PRINTED_BARCODES_CHANNEL, ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame('101', $ticketing->sendQueryWithRouting('ticket.barcode', $keptTicketNumber));

        self::assertNull($ticketing->sendQueryWithRouting('ticket.barcode', $ticketNumber));
        self::assertSame([], glob(dirname($this->ticketFilesDirectory) . '/outside*') ?: []);
    }

    public function test_the_demo_seed_sells_its_seats_without_announcing_tickets_to_the_storefront_while_a_real_order_of_the_same_concert_still_gets_them(): void
    {
        $storefront = $this->storefrontListening();
        $ticketing = $this->ticketingWithTheDemoSeed();

        $ticketing->runConsoleCommand('demo:seed', []);
        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame([], $this->receivedByStorefront($storefront));
        $concertId = array_column($ticketing->sendQueryWithRouting('concerts.list'), 'concertId', 'artist')['Neon Harbour'];
        self::assertSame(69, $ticketing->sendQueryWithRouting('concert.sales', $concertId)['seatsSold']);

        $orderId = Uuid::v7()->toRfc4122();
        $lastSeatCode = substr(strrchr(array_column($ticketing->sendQueryWithRouting('concert.detail', metadata: ['aggregate.id' => $concertId])['seats'], 'seatId')[71], '/'), 1);
        $this->buy(ticketing: $ticketing, orderId: $orderId, concertId: $concertId, customerId: Uuid::v7()->toRfc4122(), seatCodes: [$lastSeatCode]);
        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame([$orderId], array_column(array_column($this->receivedByStorefront($storefront), 'event'), 'orderId'));
    }

    private function ticketing(?object $recorder = null, string $renderFailsForSeat = '', ?string $ticketFilesDirectory = null): FlowTestSupport
    {
        $this->bootKernelOnEmptyTables();

        return $this->bootstrapTicketing(renderFailsForSeat: $renderFailsForSeat, applicationHandlers: $recorder === null ? [] : [$recorder], ticketFilesDirectory: $ticketFilesDirectory ?? $this->ticketFilesDirectory);
    }

    /**
     * @return array{FlowTestSupport, FlowTestSupport}
     */
    private function ticketingWithTheTicketPrinterUnit(): array
    {
        $this->bootKernelOnEmptyTables();
        $queueOfTheTicketPrinter = SimpleMessageChannelBuilder::createQueueChannel(MessagingInfrastructure::TICKET_PRINTER_CHANNEL);

        return [
            $this->bootstrapTicketing(renderFailsForSeat: '', applicationHandlers: [new BarcodePrinting()], extensionObjects: [
                $queueOfTheTicketPrinter,
                (new MessagingInfrastructure())->ticketPrinterWithInMemoryTransport(),
            ]),
            EcotoneLite::composableUnitFlowTesting(
                unitName: TicketPrinterUnit::UNIT,
                classesToResolve: [BarcodePrinter::class],
                containerOrAvailableServices: [new BarcodePrinter(millisecondsPerBarcode: 0, narrate: static function (): void {
                })],
                extensionObjects: [
                    ServiceConfiguration::createWithDefaults()->withServiceName(TicketPrinterUnit::SERVICE),
                    $queueOfTheTicketPrinter,
                    $this->inMemoryChannels()[MessagingInfrastructure::PRINTED_BARCODES_CHANNEL],
                ],
                enabledModules: [ModulePackageList::JMS_CONVERTER_PACKAGE],
                licenceKey: LicenceTesting::VALID_LICENCE,
            ),
        ];
    }

    private function ticketingWithTheDemoSeed(): FlowTestSupport
    {
        $this->bootKernelOnEmptyTables();
        /** @var ManagerRegistry $doctrine */
        $doctrine = self::getContainer()->get('doctrine');

        return $this->bootstrapTicketing('', [new DemoSeed(), new ConcertSalesLedger($doctrine->getConnection(), '')]);
    }

    private function bootKernelOnEmptyTables(): void
    {
        self::bootKernel();
        /** @var ManagerRegistry $doctrine */
        $doctrine = self::getContainer()->get('doctrine');
        $doctrine->getConnection()->executeStatement('TRUNCATE concerts, venues, messenger_messages, issued_tickets, concert_sales_ledger');
    }

    private function bootstrapTicketing(string $renderFailsForSeat, array $applicationHandlers = [], ?string $ticketFilesDirectory = null, array $extensionObjects = []): FlowTestSupport
    {
        /** @var ManagerRegistry $doctrine */
        $doctrine = self::getContainer()->get('doctrine');

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [
                EcotoneConfiguration::class,
                Venue::class,
                Concert::class,
                Catalogue::class,
                SeatSales::class,
                SeatAvailability::class,
                CustomerConcertSeats::class,
                SeatHeld::class,
                HoldReleased::class,
                HoldExpired::class,
                SeatSold::class,
                SeatsSoldToOrder::class,
                TicketIssuanceStart::class,
                TicketIssuanceProcess::class,
                TicketIssuance::class,
                IssuedTicketRegistry::class,
                TicketBarcodes::class,
                ...array_map(static fn (object $handler): string => $handler::class, $applicationHandlers),
            ],
            containerOrAvailableServices: [
                new EcotoneConfiguration(),
                new Catalogue($doctrine->getConnection()),
                new SeatSales(),
                new TicketIssuanceStart(),
                new TicketIssuance(new IssuedTicketRegistry($doctrine->getConnection())),
                new IssuedTicketRegistry($doctrine->getConnection()),
                new TicketBarcodes(),
                ...$applicationHandlers,
                'doctrine' => $doctrine,
                'messenger.transport.ticketing_async' => $this->transport(),
            ],
            configurationVariables: [
                'ticketingHoldSeconds' => 600,
                'ticketFilesDirectory' => $ticketFilesDirectory ?? $this->ticketFilesDirectory,
                'ticketingRenderFailsForSeat' => $renderFailsForSeat,
            ],
            extensionObjects: [
                ...array_values($this->inMemoryChannels()),
                SymfonyMessengerMessageChannelBuilder::create('ticketing_async'),
                SimpleMessageChannelBuilder::createQueueChannel('ticketing_batch_completions'),
                SymfonyConnectionReference::defaultManagerRegistry('default'),
                ...$extensionObjects,
            ],
            pathToRootCatalog: dirname(__DIR__, 2),
            testConfiguration: TestConfiguration::createWithDefaults()->withTimeAt(new DateTimeImmutable('2026-10-25 12:00:00')),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function registrationRollingBackUntilTheConnectionIsRestored(): object
    {
        return new class () {
            public bool $connectionRestored = false;

            public bool $registeredInThisAttempt = false;

            #[ChannelInterceptor('ticketing_async')]
            public function dropTheConnectionWhenTheRegistrationQueuesItsNextStep(): void
            {
                if ($this->registeredInThisAttempt && ! $this->connectionRestored) {
                    $this->registeredInThisAttempt = false;
                    throw new RuntimeException('The database connection dropped before the registration of the tickets committed.');
                }
            }

            #[Around(pointcut: TicketIssuance::class . '::registerEntryCodes')]
            public function noticeTheRegistration(MethodInvocation $invocation): mixed
            {
                $this->registeredInThisAttempt = true;

                return $invocation->proceed();
            }
        };
    }

    private function stepRecorder(): object
    {
        return new class () {
            public array $steps = [];

            #[Around(pointcut: TicketIssuance::class)]
            public function record(MethodInvocation $invocation, #[Headers] array $headers): mixed
            {
                $this->steps[] = ['step' => $invocation->getMethodName(), 'concertIdHeader' => $headers['concertId'] ?? null];

                return $invocation->proceed();
            }
        };
    }

    private function storefrontListening(): FlowTestSupport
    {
        $storefront = new class () {
            public array $received = [];

            #[Distributed]
            #[EventHandler('tickets.issued')]
            public function ticketsIssued(array $event, #[Headers] array $headers): void
            {
                $this->received[] = ['concertIdHeader' => $headers['concertId'] ?? null, 'event' => $event];
            }
        };

        $service = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$storefront::class],
            containerOrAvailableServices: [$storefront],
            extensionObjects: [
                $this->inMemoryChannels()['ticketing'],
                $this->inMemoryChannels()['storefront'],
                $this->inMemoryChannels()['ecotone_pulse'],
                ServiceConfiguration::createWithDefaults()->withServiceName('storefront'),
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticketing', channelName: 'ticketing'),
            ],
            enabledModules: [ModulePackageList::JMS_CONVERTER_PACKAGE],
            pathToRootCatalog: dirname(__DIR__, 2),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $this->storefrontListener = $storefront;

        return $service;
    }

    private function receivedByStorefront(FlowTestSupport $storefront): array
    {
        $storefront->run('storefront', ExecutionPollingMetadata::createWithTestingSetup());
        $received = $this->storefrontListener->received;
        $this->storefrontListener->received = [];

        return $received;
    }

    private function inMemoryChannels(): array
    {
        return $this->inMemoryChannels ??= [
            'ticketing' => SimpleMessageChannelBuilder::createQueueChannel('ticketing'),
            'storefront' => SimpleMessageChannelBuilder::createQueueChannel('storefront'),
            'ecotone_pulse' => SimpleMessageChannelBuilder::createQueueChannel('ecotone_pulse'),
            MessagingInfrastructure::PRINTED_BARCODES_CHANNEL => SimpleMessageChannelBuilder::createQueueChannel(MessagingInfrastructure::PRINTED_BARCODES_CHANNEL),
        ];
    }

    private function transport(): TransportInterface
    {
        return self::getContainer()->get('messenger.transport.ticketing_async');
    }

    private function concertOnSale(FlowTestSupport $ticketing): string
    {
        $venueId = $ticketing->getCommandBus()->send(new CreateVenue(name: 'Riverside Hall', sections: ['Stalls', 'Balcony'], rowsPerSection: 3, seatsPerRow: 12, vipRows: ['A', 'B']));
        $concertId = $ticketing->getCommandBus()->send(new ScheduleConcert(
            venueId: $venueId,
            artist: 'The Midnight Owls',
            startsAt: new DateTimeImmutable('2026-11-20 20:00:00'),
            standardPriceCents: 4500,
            vipPriceCents: 9500,
            currency: 'EUR',
        ));
        $ticketing->sendCommand(new OpenSales($concertId));

        return $concertId;
    }

    /**
     * @param list<string> $seatCodes
     */
    private function buy(FlowTestSupport $ticketing, string $orderId, string $concertId, string $customerId, array $seatCodes): void
    {
        foreach ($seatCodes as $seatCode) {
            $ticketing->sendCommand(new HoldSeat(orderId: $orderId, concertId: $concertId, seatId: $concertId . '/' . $seatCode, customerId: $customerId, holdId: 'hold-1'), metadata: ['concertId' => $concertId]);
        }
        $ticketing->sendCommand(
            new ConfirmSeats(orderId: $orderId, concertId: $concertId, customerId: $customerId, seatIds: array_map(static fn (string $seatCode): string => $concertId . '/' . $seatCode, $seatCodes), paymentReference: 'pay-1'),
            metadata: ['concertId' => $concertId],
        );
    }
}
