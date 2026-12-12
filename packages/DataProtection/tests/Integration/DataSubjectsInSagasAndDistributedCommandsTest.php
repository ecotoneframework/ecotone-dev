<?php

declare(strict_types=1);

namespace Test\Ecotone\DataProtection\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Saga;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\DataSubjectId;
use Ecotone\Api\DataProtection\DataSubjects;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\DataProtection\Sensitive;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\JMSConverter\JMSConverterConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class DataSubjectsInSagasAndDistributedCommandsTest extends TestCase
{
    public function test_a_saga_started_by_an_event_of_a_forgotten_data_subject_holds_the_replacement(): void
    {
        $ecotone = $this->bootstrap([CareOfPatient::class], []);

        $ecotone->publishEvent(new PatientAdmitted(patientId: 'patient-7', name: 'Anna'));
        $ecotone->publishEvent(new PatientAdmitted(patientId: 'patient-8', name: 'Ben'));
        $ecotone->getGateway(DataSubjects::class)->forget('patient-7');
        $ecotone->run('care', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame('forgotten', $ecotone->sendQueryWithRouting('care.patientName', metadata: ['aggregate.id' => 'patient-7']));
        self::assertSame('Ben', $ecotone->sendQueryWithRouting('care.patientName', metadata: ['aggregate.id' => 'patient-8']));
    }

    public function test_a_command_sent_to_another_service_through_the_distributed_bus_is_read_with_the_replacement_once_its_data_subject_is_forgotten(): void
    {
        $ward = new class () {
            public array $admitted = [];

            #[Distributed]
            #[CommandHandler('patient.admit', endpointId: 'admitPatient')]
            public function admit(PatientAdmitted $command): void
            {
                $this->admitted[] = $command->name;
            }
        };
        $ecotone = $this->bootstrap(
            [],
            [$ward],
            ServiceConfiguration::createWithDefaults()->withServiceName('ward'),
            DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ward', channelName: 'care'),
        );

        $ecotone->getDistributedBus()->convertAndSendCommand(targetServiceName: 'ward', routingKey: 'patient.admit', command: new PatientAdmitted(patientId: 'patient-7', name: 'Anna'));
        $ecotone->getDistributedBus()->convertAndSendCommand(targetServiceName: 'ward', routingKey: 'patient.admit', command: new PatientAdmitted(patientId: 'patient-8', name: 'Ben'));
        $ecotone->getGateway(DataSubjects::class)->forget('patient-7');
        $ecotone->run('care', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['forgotten', 'Ben'], $ward->admitted);
    }

    private function bootstrap(array $classes, array $services, object ...$extensions): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            $classes,
            $services,
            [
                DataProtectionConfiguration::create('primary', Key::createNewRandomKey()),
                SimpleMessageChannelBuilder::createQueueChannel('care', conversionMediaType: MediaType::APPLICATION_JSON),
                JMSConverterConfiguration::createWithDefaults(),
                ...$extensions,
            ],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

final class PatientAdmitted
{
    public function __construct(#[DataSubjectId] public string $patientId, #[Sensitive(replacement: 'forgotten')] public string $name)
    {
    }
}

#[Saga]
final class CareOfPatient
{
    #[Identifier]
    private string $patientId;
    private string $patientName;

    #[Asynchronous('care')]
    #[EventHandler(endpointId: 'startCare')]
    public static function start(PatientAdmitted $event): self
    {
        $care = new self();
        $care->patientId = $event->patientId;
        $care->patientName = $event->name;

        return $care;
    }

    #[QueryHandler('care.patientName')]
    public function patientName(): string
    {
        return $this->patientName;
    }
}
