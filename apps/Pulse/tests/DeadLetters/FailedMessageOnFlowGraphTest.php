<?php

declare(strict_types=1);

namespace App\Tests\DeadLetters;

use App\Tests\Support\DeadLetterServicesTrait;
use App\Tests\Support\Diagram;
use App\Tests\Support\ReleasingWebTestCase;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Gateway\CommandBus;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
final class FailedMessageOnFlowGraphTest extends ReleasingWebTestCase
{
    use DeadLetterServicesTrait;

    public function test_a_failed_message_outside_a_trace_opens_the_flow_of_the_handler_that_failed_and_marks_that_handler(): void
    {
        $client = $this->pulse();
        $this->failOrder($this->serviceWithDeadLetters('orders'), 'order.place', 7);

        $page = $this->flowGraphOfTheOnlyFailedMessage($client);

        self::assertResponseIsSuccessful();
        self::assertSame(['order.place'], array_column(Diagram::fromPage($page)->nodes, 'name'));
        self::assertSame(['order.place'], $this->failedNodesOn($page));
    }

    public function test_a_failed_message_in_a_trace_marks_the_handler_without_waiting_for_the_trace(): void
    {
        $client = $this->pulse();
        $this->failOrderInTrace($this->serviceWithDeadLetters('orders'), 'order.cancel', 7, '5d7501860754beda3f3d35857d1891d5');

        $page = $this->flowGraphOfTheOnlyFailedMessage($client);

        self::assertSame(['order.cancel'], $this->failedNodesOn($page));
        self::assertCount(0, $page->filter('[data-trace-banner]'));
    }

    public function test_the_handler_that_threw_is_marked_when_another_handler_called_it(): void
    {
        $client = $this->pulse();
        $this->failOrder($this->serviceWithDeadLetters('orders', additionalHandlers: [new PaymentStart(), new PaymentCharge()]), 'payment.start', 7);

        $page = $this->flowGraphOfTheOnlyFailedMessage($client);

        self::assertEqualsCanonicalizing(['payment.start', 'payment.charge'], array_column(Diagram::fromPage($page)->nodes, 'name'));
        self::assertSame(['payment.charge'], $this->failedNodesOn($page));
    }

    public function test_only_the_endpoint_that_failed_is_marked_on_a_method_two_endpoints_share(): void
    {
        $client = $this->pulse();
        $this->failOrder($this->serviceWithDeadLetters('orders', additionalHandlers: [new Refund()]), 'refund.partial', 7);

        $page = $this->flowGraphOfTheOnlyFailedMessage($client);

        self::assertSame(['refund.partial'], $this->failedNodesOn($page));
    }

    public function test_a_failing_static_factory_of_an_aggregate_is_marked(): void
    {
        $client = $this->pulse();
        $this->failOrder($this->serviceWithDeadLetters('orders', additionalHandlers: [new InvoiceStart(), new Invoice()]), 'invoice.start', 7);

        $page = $this->flowGraphOfTheOnlyFailedMessage($client);

        self::assertSame(['invoice.open'], $this->failedNodesOn($page));
    }

    public function test_the_page_says_what_failed_and_leads_back_to_the_failed_message(): void
    {
        $client = $this->pulse();
        $this->failOrder($this->serviceWithDeadLetters('orders'), 'order.place', 7);

        $page = $this->flowGraphOfTheOnlyFailedMessage($client);
        $finding = $page->filter('[data-problem="failed-message"]');

        self::assertStringContainsString('failed in orders while handling order.place: RuntimeException.', $finding->filter('[data-problem-text]')->text());
        $client->click($finding->filter('[data-problem-action]')->link());
        self::assertResponseIsSuccessful();
        self::assertSame('Open the failed message', $finding->filter('[data-problem-action]')->text());
    }

    public function test_the_handler_stays_marked_when_everything_is_shown(): void
    {
        $client = $this->pulse();
        $this->failOrder($this->serviceWithDeadLetters('orders'), 'order.place', 7);
        $page = $this->flowGraphOfTheOnlyFailedMessage($client);

        $everything = $client->click($page->filter('[data-focus-clear]')->link());

        self::assertContains('order.cancel', array_column(Diagram::fromPage($everything)->nodes, 'name'));
        self::assertSame(['order.place'], $this->failedNodesOn($everything));
    }

    public function test_the_handler_stays_marked_when_another_node_is_followed(): void
    {
        $client = $this->pulse();
        $this->failOrder($this->serviceWithDeadLetters('orders', additionalHandlers: [new PaymentStart(), new PaymentCharge()]), 'payment.start', 7);
        $page = $this->flowGraphOfTheOnlyFailedMessage($client);

        $followed = $client->click($page->filter('a[data-diagram-node]:not([data-failed-message])')->link());

        self::assertSame(['payment.start'], $followed->filter('[data-diagram-node][data-focused]')->each(static fn (Crawler $node): string => $node->filter('[data-diagram-label]')->text()));
        self::assertSame(['payment.charge'], $this->failedNodesOn($followed));
    }

    public function test_the_service_of_the_failed_message_is_marked_on_the_service_overview(): void
    {
        $client = $this->pulse();
        $this->failOrder($this->serviceWithDeadLetters('orders'), 'order.place', 7);
        $this->flowGraphOfTheOnlyFailedMessage($client);

        $overview = $client->request('GET', '/flow?view=overview&failed=' . $client->getRequest()->query->getString('failed'));

        self::assertResponseIsSuccessful();
        self::assertSame(['orders'], $this->failedNodesOn($overview));
    }

    public function test_a_failed_message_pulse_no_longer_lists_marks_nothing_and_says_why(): void
    {
        $client = $this->pulse();
        $this->serviceWithDeadLetters('orders');

        $page = $this->freshView($client, '/flow?failed=orders:gone');

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->failedNodesOn($page));
        self::assertStringContainsString('Failed message "gone" of orders is not among the latest 100 Pulse lists, so no handler is marked: it was replayed or deleted, or newer failures pushed it out.', $page->filter('main')->text());
    }

    public function test_a_failed_parameter_without_a_message_id_is_refused_naming_its_shape(): void
    {
        $client = $this->pulse();

        $client->request('GET', '/flow?failed=orders');

        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('failed takes {service}:{message id}', (string) $client->getResponse()->getContent());
    }

    private function pulse(): KernelBrowser
    {
        $this->configurePulseWithServices('orders');
        $client = static::createClient();
        $client->disableReboot();
        $this->setUpPulseDatabase($client->getKernel());

        return $client;
    }

    private function flowGraphOfTheOnlyFailedMessage(KernelBrowser $client): Crawler
    {
        $list = $this->freshView($client, '/dead-letters?view=groups');
        $detail = $client->click($list->filter('[data-dead-letter] a')->link());

        return $client->click($detail->filter('a[data-view-graph]')->link());
    }

    /**
     * @return list<string>
     */
    private function failedNodesOn(Crawler $page): array
    {
        return $page->filter('[data-diagram-node][data-failed-message]')->each(static fn (Crawler $node): string => $node->filter('[data-diagram-label]')->text());
    }

    private function freshView(KernelBrowser $client, string $uri): Crawler
    {
        $client->request('POST', '/refresh');
        $this->runAllServices();
        $this->runPulseWorker($client->getKernel());

        return $client->request('GET', $uri);
    }
}

/**
 * @internal
 */
final class PaymentStart
{
    #[Asynchronous('pulse_dead_letter_work')]
    #[CommandHandler('payment.start', endpointId: 'payment.start.endpoint')]
    public function start(array $order, CommandBus $commandBus): void
    {
        $commandBus->sendWithRouting('payment.charge', $order);
    }
}

/**
 * @internal
 */
final class PaymentCharge
{
    #[CommandHandler('payment.charge', endpointId: 'payment.charge.endpoint')]
    public function charge(array $order): void
    {
        throw new RuntimeException('charge failed for order ' . $order['orderId']);
    }
}

/**
 * @internal
 */
final class Refund
{
    #[Asynchronous('pulse_dead_letter_work')]
    #[CommandHandler('refund.full', endpointId: 'refund.full.endpoint')]
    #[CommandHandler('refund.partial', endpointId: 'refund.partial.endpoint')]
    public function refund(array $order): void
    {
        throw new RuntimeException('refund failed for order ' . $order['orderId']);
    }
}

/**
 * @internal
 */
final class InvoiceStart
{
    #[Asynchronous('pulse_dead_letter_work')]
    #[CommandHandler('invoice.start', endpointId: 'invoice.start.endpoint')]
    public function start(array $order, CommandBus $commandBus): void
    {
        $commandBus->sendWithRouting('invoice.open', $order);
    }
}

/**
 * @internal
 */
#[Aggregate]
final class Invoice
{
    #[Identifier]
    public string $invoiceId = '';

    #[CommandHandler('invoice.open')]
    public static function open(array $order): self
    {
        throw new RuntimeException('opening the invoice failed for order ' . $order['orderId']);
    }
}
