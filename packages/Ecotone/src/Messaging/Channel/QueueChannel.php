<?php

namespace Ecotone\Messaging\Channel;

use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Messaging\PollableChannel;
use Ecotone\Messaging\Config\Container\DefinedObject;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Support\GenericMessage;
use Ecotone\Messaging\Support\LicensingException;

/**
 * licence Apache-2.0
 */
class QueueChannel implements PollableChannel, DefinedObject
{
    /**
     * @var Message[] $queue
     */
    private array $queue = [];
    /**
     * @var int[] $priorities
     */
    private array $priorities = [];

    public function __construct(private string $name, private bool $batchMessagesSupport = false, private bool $orderedByPriority = false)
    {
    }

    public static function createOrderedByPriority(string $name): self
    {
        return new self($name, orderedByPriority: true);
    }

    public static function create(string $name = 'unknown', bool $batchMessagesSupport = false): self
    {
        return new self($name, $batchMessagesSupport);
    }

    public function enableBatchMessagesSupport(): void
    {
        $this->batchMessagesSupport = true;
    }

    /**
     * @inheritDoc
     */
    public function send(Message $message): void
    {
        $payload = $message->getPayload();
        if ($payload instanceof BatchMessage) {
            if (! $this->batchMessagesSupport) {
                throw LicensingException::create('Sending BatchMessage is available only with Ecotone Enterprise licence. See https://docs.ecotone.tech/enterprise for details.');
            }

            foreach ($payload->entries as $entry) {
                $this->enqueue(GenericMessage::createWithArrayHeaders($entry['payload'], [MessageHeaders::TIMESTAMP => $message->getHeaders()->getTimestamp(), ...$entry['headers']]));
            }

            return;
        }

        $this->enqueue($message);
    }

    public function sendToBeginning(Message $message): void
    {
        $this->priorities = array_merge([$this->priorities[0] ?? 0], $this->priorities);
        $this->queue = array_merge([$message], $this->queue);
    }

    private function enqueue(Message $message): void
    {
        $priority = $this->orderedByPriority ? MessagePriority::of($message) : 0;
        $position = count($this->queue);
        while ($position > 0 && $this->priorities[$position - 1] < $priority) {
            $position--;
        }

        array_splice($this->queue, $position, 0, [$message]);
        array_splice($this->priorities, $position, 0, [$priority]);
    }

    /**
     * @inheritDoc
     */
    public function receive(): ?Message
    {
        array_shift($this->priorities);

        return array_shift($this->queue);
    }

    /**
     * @inheritDoc
     */
    public function receiveWithTimeout(PollingMetadata $pollingMetadata): ?Message
    {
        return $this->receive();
    }

    public function onConsumerStop(): void
    {
        // No cleanup needed for queue channels
    }

    public function __toString()
    {
        return 'in memory queue: ' . $this->name;
    }

    public function getDefinition(): Definition
    {
        return new Definition(self::class, [$this->name, $this->batchMessagesSupport, $this->orderedByPriority]);
    }
}
