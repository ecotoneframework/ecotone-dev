<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Config\Container\Compiler;

use Ecotone\Api\ErrorCode\LicenceErrorCode;
use Ecotone\Messaging\Config\Container\ContainerBuilder;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Handler\ExpressionLocation;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\Converter\HeaderConverter;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\MethodInvoker;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\MethodInvokerStaticObjectResolver;
use Ecotone\Messaging\Support\LicensingException;
use Ecotone\Projecting\ProjectingHeaders;

use function is_array;
use function is_string;
use function str_contains;

/**
 * licence Apache-2.0
 */
final class VerifyEnterpriseLicenceForEmittingProjectionHeader implements CompilerPass
{
    private const WAYS_OUT = 'which is available only under an Ecotone Enterprise licence, and this application runs without one. '
        . "Either obtain an Enterprise licence (see https://docs.ecotone.tech/enterprise), pass it as the licenceKey of your framework's Ecotone configuration or of EcotoneLite::bootstrap() and take the name with a #[ProjectionName] parameter, ";

    public function __construct(private bool $isRunningForEnterpriseLicence)
    {
    }

    public function process(ContainerBuilder $builder): void
    {
        if ($this->isRunningForEnterpriseLicence) {
            return;
        }

        foreach ($builder->getDefinitions() as $definition) {
            $this->verify($definition);
        }
    }

    private function verify(mixed $argument): void
    {
        if ($argument instanceof Definition) {
            if ($argument->getClassName() === MethodInvoker::class) {
                $this->verifyParametersOf($argument);
            }
            if ($argument->getClassName() === ExpressionLocation::class) {
                $this->verifyExpressionAt($argument);
            }

            $this->verify($argument->getArguments());
            foreach ($argument->getMethodCalls() as $methodCall) {
                $this->verify($methodCall->getArguments());
            }
        } elseif (is_array($argument)) {
            foreach ($argument as $value) {
                $this->verify($value);
            }
        }
    }

    private function verifyParametersOf(Definition $methodInvoker): void
    {
        [$objectResolver, $methodName, $parameterConverters, $parameterNames] = $methodInvoker->getArguments();

        foreach ($parameterConverters as $position => $parameterConverter) {
            if (! $parameterConverter instanceof Definition || $parameterConverter->getClassName() !== HeaderConverter::class) {
                continue;
            }
            if ($parameterConverter->getArguments()[2] !== ProjectingHeaders::EMITTING_PROJECTION) {
                continue;
            }

            throw LicensingException::create(
                "#[Header('" . ProjectingHeaders::EMITTING_PROJECTION . "')] on \${$parameterNames[$position]} of " . self::describeMethod($objectResolver, $methodName) . ' reads the name of the projection the message comes from, '
                . self::WAYS_OUT . 'or remove the parameter.',
                LicenceErrorCode::EmittingProjectionHeader
            );
        }
    }

    private function verifyExpressionAt(Definition $expressionLocation): void
    {
        $expression = $expressionLocation->getArguments()[3];
        if (! is_string($expression) || ! str_contains($expression, ProjectingHeaders::EMITTING_PROJECTION)) {
            return;
        }

        throw LicensingException::create(
            (new ExpressionLocation(...$expressionLocation->getArguments()))->describe() . " names the header '" . ProjectingHeaders::EMITTING_PROJECTION . "' in its expression, the name of the projection the message comes from, "
            . self::WAYS_OUT . 'or remove the header from the expression.',
            LicenceErrorCode::EmittingProjectionHeader
        );
    }

    private static function describeMethod(mixed $objectResolver, string $methodName): string
    {
        $object = $objectResolver instanceof Definition && $objectResolver->getClassName() === MethodInvokerStaticObjectResolver::class
            ? $objectResolver->getArguments()[0]
            : $objectResolver;

        return match (true) {
            $object instanceof Reference => $object->getId() . '::' . $methodName,
            $object instanceof Definition => $object->getClassName() . '::' . $methodName,
            is_string($object) => $object . '::' . $methodName,
            default => $methodName . '()',
        };
    }
}
