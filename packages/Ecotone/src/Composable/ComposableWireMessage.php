<?php

declare(strict_types=1);

namespace Ecotone\Composable;

use Ecotone\Api\ErrorCode\ComposableErrorCode;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Channel\AbstractChannelInterceptor;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ConsoleCommandModule;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Messaging\Support\FrameworkHeaders;
use Ecotone\Modelling\Config\MessageBusChannel;
use Stringable;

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
final class ComposableWireMessage extends AbstractChannelInterceptor
{
    public function __construct(
        private string $queueName,
        private MessageBuilder $messageBuilder,
        private ConversionService $conversionService,
    ) {
    }

    public function preSend(Message $message, MessageChannel $messageChannel): ?Message
    {
        $headers = $message->getHeaders();
        if (! $headers->containsKey(MessageHeaders::ROUTING_SLIP)) {
            throw ComposableRejection::createWithFailedMessage(message: "Message was not sent to queue `{$this->queueName}`: it has no routing slip, and `{$this->queueName}` is a queue of another participant of this service, which reads from the slip which of its handlers to run. Send to a handler of that participant instead of its queue: from the application, name the handler in outputChannelName, in an #[Orchestrator] or send its command; a composable unit only passes on the slip the application wrote.", code: ComposableErrorCode::MessageToParticipantWithoutRoutingSlip, failedMessage: $message);
        }
        foreach (FrameworkHeaders::unsetAllFrameworkHeaders($headers->headers()) as $name => $value) {
            if ($value !== null && ! is_scalar($value) && ! $value instanceof Stringable && ! $this->canBecomeText($value)) {
                throw ComposableRejection::createWithFailedMessage(message: "Message was not sent to queue `{$this->queueName}`: its header `{$name}` holds " . Type::createFromVariable($value)->toString() . ', and headers cross between the participants of a service as text or numbers only. Send the header as a string, register a converter that turns it into a string or into application/json (ecotone/jms-converter does), or remove the header before sending.', code: ComposableErrorCode::HeaderCannotCrossParticipants, failedMessage: $message);
            }
        }
        $builder = $this->messageBuilder->fromMessage($message)
            ->removeHeaders([
                MessageHeaders::TYPE_ID,
                MessageBusChannel::ROUTING_KEY_HEADER,
                MessageBusChannel::COMMAND_CHANNEL_NAME_BY_NAME,
                MessageBusChannel::EVENT_CHANNEL_NAME_BY_NAME,
                MessageBusChannel::QUERY_CHANNEL_NAME_BY_NAME,
                ComposableGatheredReturn::WAY_BACK_HEADER,
                ComposableLocalDelivery::LOCAL_HEADER,
                ...array_filter(array_keys($headers->headers()), static fn (string $name): bool => str_starts_with($name, ConsoleCommandModule::ECOTONE_COMMAND_PARAMETER_PREFIX)),
            ]);

        $payload = $message->getPayload();
        $mediaType = $headers->hasContentType() ? $headers->getContentType() : MediaType::createApplicationXPHP();
        if (is_int($payload) || is_float($payload)) {
            $builder = $builder->setPayload((string) $payload)->setContentType(MediaType::createTextPlain());
        } elseif (! is_string($payload)) {
            $payloadType = Type::createFromVariable($payload);
            if (! $this->conversionService->canConvert($payloadType, MediaType::createApplicationXPHP(), Type::string(), MediaType::createApplicationJson())) {
                throw ComposableRejection::createWithFailedMessage(message: "Message was not sent to queue `{$this->queueName}`: its payload is {$payloadType->toString()} and no converter turns that into application/json. A payload crosses between the participants of a service in a language-neutral media type, never PHP-serialized. Install ecotone/jms-converter, or register a #[MediaTypeConverter] for application/json, or send the payload as a string together with its media type.", code: ComposableErrorCode::PayloadNotConvertibleToJson, failedMessage: $message);
            }
            $builder = $builder
                ->setPayload($this->conversionService->convert($payload, $payloadType, MediaType::createApplicationXPHP(), Type::string(), MediaType::createApplicationJson()))
                ->setContentType(MediaType::createApplicationJson());
        } elseif ($mediaType->isCompatibleWith(MediaType::createApplicationXPHPSerialized())) {
            throw ComposableRejection::createWithFailedMessage(message: "Message was not sent to queue `{$this->queueName}`: its payload is PHP-serialized ({$mediaType->toString()}), and a payload crosses between the participants of a service in a language-neutral media type. Send the object itself with a converter to application/json registered, or a string with its own media type.", code: ComposableErrorCode::PayloadPhpSerialized, failedMessage: $message);
        } elseif ($mediaType->isCompatibleWith(MediaType::createApplicationXPHP())) {
            $builder = $builder->setContentType(MediaType::createTextPlain());
        }

        return $builder->build();
    }

    private function canBecomeText(mixed $value): bool
    {
        $type = Type::createFromVariable($value);

        return $this->conversionService->canConvert($type, MediaType::createApplicationXPHP(), Type::string(), MediaType::createApplicationXPHP())
            || $this->conversionService->canConvert($type, MediaType::createApplicationXPHP(), Type::string(), MediaType::createApplicationJson());
    }
}
