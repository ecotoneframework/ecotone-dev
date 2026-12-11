<?php

declare(strict_types=1);

namespace Test\Ecotone\DataProtection\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\DataProtection\ChannelProtectionConfiguration;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\DataSubjectId;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\DataProtection\Sensitive;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;
use Test\Ecotone\DataProtection\TestQueueChannel;

/**
 * licence Apache-2.0
 * @internal
 */
final class ProtectionWithoutJmsConverterTest extends TestCase
{
    public function test_a_sensitive_message_serialized_by_php_is_encrypted_as_a_whole(): void
    {
        $patients = $this->patients();
        $channel = TestQueueChannel::create('patients');
        $ecotone = $this->bootstrap($patients, $channel, DataProtectionConfiguration::create('primary', Key::createNewRandomKey()));

        $ecotone->sendCommand($sent = new AdmitPatient(patientId: 'patient-1', diagnosis: 'broken arm'));
        $ecotone->run('patients', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertStringNotContainsString('broken arm', $channel->getLastSentMessage()->getPayload());
        self::assertStringNotContainsString('patient-1', $channel->getLastSentMessage()->getPayload());
        self::assertEquals([$sent], $patients->admitted);
    }

    public function test_a_sensitive_message_serialized_by_php_before_protection_was_switched_on_is_handled_after_it(): void
    {
        $patients = $this->patients();
        $channel = TestQueueChannel::create('patients');
        $withoutDataProtection = $this->bootstrap($patients, $channel);
        $withDataProtection = $this->bootstrap($patients, $channel, DataProtectionConfiguration::create('primary', Key::createNewRandomKey()));

        $withoutDataProtection->sendCommand($sent = new AdmitPatient(patientId: 'patient-1', diagnosis: 'broken arm'));
        $withDataProtection->run('patients', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([$sent], $patients->admitted);
    }

    public function test_a_channel_is_protected_without_the_jms_converter(): void
    {
        $patients = $this->patients();
        $channel = TestQueueChannel::create('patients');
        $ecotone = $this->bootstrap(
            $patients,
            $channel,
            DataProtectionConfiguration::create('primary', Key::createNewRandomKey()),
            ChannelProtectionConfiguration::create('patients'),
        );

        $ecotone->sendCommandWithRouting('patient.discharge', 'patient-1');
        $ecotone->run('patients', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertStringNotContainsString('patient-1', $channel->getLastSentMessage()->getPayload());
        self::assertSame(['patient-1'], $patients->discharged);
    }

    public function test_a_data_subject_message_serialized_by_php_is_refused_as_it_has_no_fields_to_encrypt_for_the_subject(): void
    {
        $patients = $this->patients();
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [TransferPatient::class],
            [$patients],
            [
                DataProtectionConfiguration::create('primary', Key::createNewRandomKey())->withSubjectKeys(inMemory: true),
                SimpleMessageChannelBuilder::create('patients', TestQueueChannel::create('patients')),
            ],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $this->expectExceptionMessage(TransferPatient::class . ' marks a #[DataSubjectId] and was serialized as application/x-php-serialized, a format without fields, so its sensitive fields cannot be encrypted with the key of its data subject. Serialize it as JSON or XML: install ecotone/jms-converter, or register a #[Converter] for it, and send it through a channel whose media type is application/json.');

        $ecotone->sendCommand(new TransferPatient(patientId: 'patient-1', ward: 'cardiology'));
    }

    private function patients(): object
    {
        return new class () {
            public array $admitted = [];
            public array $discharged = [];

            #[Asynchronous('patients')]
            #[CommandHandler(endpointId: 'admitPatient')]
            public function admit(AdmitPatient $command): void
            {
                $this->admitted[] = $command;
            }

            #[Asynchronous('patients')]
            #[CommandHandler(endpointId: 'transferPatient')]
            public function transfer(TransferPatient $command): void
            {
            }

            #[Asynchronous('patients')]
            #[CommandHandler('patient.discharge', endpointId: 'dischargePatient')]
            public function discharge(string $patientId): void
            {
                $this->discharged[] = $patientId;
            }
        };
    }

    private function bootstrap(object $patients, TestQueueChannel $channel, object ...$dataProtection): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [AdmitPatient::class],
            [$patients],
            [...$dataProtection, SimpleMessageChannelBuilder::create('patients', $channel)],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

final class AdmitPatient
{
    public function __construct(public string $patientId, #[Sensitive] public string $diagnosis)
    {
    }
}

final class TransferPatient
{
    public function __construct(#[DataSubjectId] public string $patientId, #[Sensitive] public ?string $ward)
    {
    }
}
