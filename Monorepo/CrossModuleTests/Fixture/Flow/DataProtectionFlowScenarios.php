<?php

declare(strict_types=1);

namespace Monorepo\CrossModuleTests\Fixture\Flow;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\DataProtection\ChannelProtectionConfiguration;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\DataSubjectId;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\DataProtection\Sensitive;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Tracing\SpanAttribute;
use Ecotone\Api\Tracing\SpanKind;
use Ecotone\Test\Flow\ExpectedSpan;
use Ecotone\Test\Flow\FlowScenario;
use Ecotone\Test\Flow\FlowStage;

/**
 * licence Apache-2.0
 */
final class DataProtectionFlowScenarios
{
    /**
     * @return list<FlowScenario>
     */
    public static function all(): array
    {
        return [
            self::commandOfADataSubjectSentThroughAProtectedChannelAndConsumedAfterTheSubjectWasForgotten(),
        ];
    }

    private static function commandOfADataSubjectSentThroughAProtectedChannelAndConsumedAfterTheSubjectWasForgotten(): FlowScenario
    {
        $patients = new class () {
            #[Asynchronous('patients')]
            #[CommandHandler(endpointId: 'patient.admitting')]
            public function admit(AdmitPatientOfTheFlow $command): void
            {
            }
        };

        return new FlowScenario('command of a data subject sent through a protected channel and consumed after the subject was forgotten', [$patients::class, AdmitPatientOfTheFlow::class], [
            $patients,
        ], [
            DataProtectionConfiguration::create('primary', Key::createNewRandomKey()),
            ChannelProtectionConfiguration::create('patients'),
            SimpleMessageChannelBuilder::createQueueChannel('patients', conversionMediaType: MediaType::APPLICATION_JSON),
        ], [
            FlowStage::when(fn (FlowTestSupport $ecotone, array $metadata) => $ecotone->sendCommand(new AdmitPatientOfTheFlow('patient-1', 'migraine'), metadata: $metadata))
                ->expect(ExpectedSpan::named('send command')->asRoot()->containing(
                    ExpectedSpan::named('send patients')->ofKind(SpanKind::Producer),
                ))
                ->leavingWorkPending(),
            FlowStage::when(fn (FlowTestSupport $ecotone) => $ecotone->runConsoleCommand('ecotone:data-protection:forget-subject', ['subjectId' => 'patient-1']))
                ->leavingWorkPending(),
            FlowStage::when(fn (FlowTestSupport $ecotone) => $ecotone->run('patients', ExecutionPollingMetadata::createWithFinishWhenNoMessages()))
                ->expect(ExpectedSpan::named('send command')->asRoot()->containing(
                    ExpectedSpan::named('send patients')->containing(
                        ExpectedSpan::named('receive patients')->ofKind(SpanKind::Consumer)->containing(
                            ExpectedSpan::named('process class@anonymous::admit')->withAttributes([SpanAttribute::ENDPOINT_ID => 'patient.admitting']),
                        ),
                    ),
                )),
        ]);
    }
}

final class AdmitPatientOfTheFlow
{
    public function __construct(#[DataSubjectId] public string $patientId, #[Sensitive] public ?string $reason)
    {
    }
}
