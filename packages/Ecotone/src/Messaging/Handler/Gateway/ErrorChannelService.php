<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Handler\Gateway;

use Ecotone\Api\Messaging\ErrorMessage;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\MessageWithLeftOutHeaders;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\OutboundMessageConverter;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Modelling\MessageHandling\MetadataPropagator\MessageHeadersPropagatorInterceptor;
use Throwable;

/**
 * licence Apache-2.0
 */
final class ErrorChannelService
{
    public function __construct(
        private LoggingGateway $loggingGateway,
        private OutboundMessageConverter $outboundMessageConverter,
        private ConversionService $conversionService,
        private MessageHeadersPropagatorInterceptor $messageHeadersPropagator,
        private MessageBuilder $messageBuilder,
    ) {
    }

    public function handle(
        Message        $requestMessage,
        Throwable     $cause,
        MessageChannel $errorChannel,
        ?string        $relatedPolledChannelName,
        ?string $routingSlip = null,
    ) {
        $this->loggingGateway->error(
            'Error occurred during handling message. Sending Message to handle it in predefined Error Channel.',
            $requestMessage,
            ['exception' => $cause],
        );

        $this->forward(requestMessage: $requestMessage, cause: $cause, errorChannel: $errorChannel, relatedPolledChannelName: $relatedPolledChannelName, routingSlip: $routingSlip);

        $this->loggingGateway->info(
            'Message was sent to Error Channel successfully.',
            $requestMessage,
            ['exception' => $cause],
        );
    }

    public function forward(
        Message $requestMessage,
        Throwable $cause,
        MessageChannel $errorChannel,
        ?string $relatedPolledChannelName,
        ?string $routingSlip = null,
    ): void {
        $outboundMessage = $this->outboundMessageConverter->prepareFailedMessage($requestMessage, $this->conversionService);
        $messageBuilder = $this->messageBuilder->withPayload($outboundMessage->getPayload())
            ->setMultipleHeaders($outboundMessage->getHeaders())
            ->setMultipleHeaders($this->convertLeftOutHeadersOf($requestMessage, $relatedPolledChannelName));

        if ($relatedPolledChannelName) {
            $messageBuilder = $messageBuilder->setHeader(MessageHeaders::POLLED_CHANNEL_NAME, $relatedPolledChannelName);
        }

        if ($routingSlip) {
            $messageBuilder = $messageBuilder->prependRoutingSlip([$routingSlip]);
        }

        $failedMessage = $messageBuilder->build();
        $this->messageHeadersPropagator->storeHeaders(
            fn () => $errorChannel->send(ErrorMessage::create($failedMessage, $cause)),
            MessageWithLeftOutHeaders::withLeftOutHeadersLaidBack($requestMessage, $this->messageBuilder),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function convertLeftOutHeadersOf(Message $message, ?string $channelName): array
    {
        $convertedHeaders = [];
        foreach (MessageWithLeftOutHeaders::leftOutHeadersOf($message) as $name => $value) {
            $converted = $this->convertToStorableHeader((string) $name, $value);
            if ($converted === []) {
                $this->loggingGateway->error(
                    "Header `{$name}`, which the header mapping of the channel `{$channelName}` left out, could not be converted to a value that can be stored. The failed Message is sent to the Error Channel without this header.",
                    $message,
                );
            }
            $convertedHeaders = array_replace($convertedHeaders, $converted);
        }

        return $convertedHeaders;
    }

    /**
     * @return array<string, mixed>
     */
    private function convertToStorableHeader(string $name, mixed $value): array
    {
        try {
            $converted = $this->outboundMessageConverter->convertHeader(name: $name, value: $value, conversionService: $this->conversionService);
            json_encode($converted, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_IGNORE);

            return $converted;
        } catch (Throwable) {
            return [];
        }
    }
}
