<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Handler\Logger;

use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\Messaging\Message;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\Handler\Type;

/**
 * licence Apache-2.0
 * @internal
 */
final class LoggedPayload implements FailureLogPayload
{
    public function __construct(private ConversionService $conversionService)
    {
    }

    public function contextFor(Message $message): array
    {
        return ['payload' => $this->asString($message)];
    }

    public function asString(Message $message): string
    {
        $data = $message->getPayload();
        $sourceMediaType = $message->getHeaders()->hasContentType() ? $message->getHeaders()->getContentType() : MediaType::createApplicationXPHP();
        $sourceTypeDescriptor = $sourceMediaType->hasTypeParameter() ? Type::create($sourceMediaType->getParameter(MediaType::TYPE_PARAMETER)) : Type::createFromVariable($message->getPayload());

        if (is_object($data) && method_exists($data, '__toString')) {
            $data = (string)$data;
        } elseif (! Type::createFromVariable($data)->isScalar()) {
            if ($this->conversionService->canConvert(sourceType: $sourceTypeDescriptor, sourceMediaType: $sourceMediaType, targetType: Type::string(), targetMediaType: MediaType::createApplicationJson())) {
                $data = $this->conversionService->convert(source: $data, sourcePHPType: $sourceTypeDescriptor, sourceMediaType: $sourceMediaType, targetPHPType: Type::string(), targetMediaType: MediaType::createApplicationJson());
            } else {
                $data = $this->conversionService->convert(source: $data, sourcePHPType: $sourceTypeDescriptor, sourceMediaType: $sourceMediaType, targetPHPType: Type::string(), targetMediaType: MediaType::createApplicationXPHPSerialized());
            }
        }

        return (string) $data;
    }
}
