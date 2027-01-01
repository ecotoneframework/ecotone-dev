<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit;

use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageHeaders;
use Exception;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class MessageFailureTextTest extends TestCase
{
    public function test_a_nested_message_is_identified_without_its_payload_or_headers(): void
    {
        $builder = EcotoneLite::bootstrapFlowTesting([])->getServiceFromContainer(MessageBuilder::class);
        $message = $builder->withPayload('private')->setHeader('recipient', 'private@example.org')->build();

        foreach ([$builder->withPayload(...), $builder->withPayload('outer')->setPayload(...)] as $setPayload) {
            try {
                $setPayload($message);
                self::fail();
            } catch (Exception $exception) {
                self::assertSame('A message cannot contain another message as its payload. Pass the payload of Message with id `' . $message->getHeaders()->getMessageId() . '` using getPayload().', $exception->getMessage());
            }
        }
    }

    public function test_an_invalid_header_name_is_reported_without_its_value(): void
    {
        $builder = EcotoneLite::bootstrapFlowTesting([])->getServiceFromContainer(MessageBuilder::class);

        $this->expectException(Exception::class);
        $this->expectExceptionMessageMatches('/^Header name `42` is an integer. Use a string as the header name\.$/');
        MessageHeaders::create([42 => 'private', MessageHeaders::TIMESTAMP => $builder->withPayload('order')->build()->getHeaders()->getTimestamp()]);
    }
}
