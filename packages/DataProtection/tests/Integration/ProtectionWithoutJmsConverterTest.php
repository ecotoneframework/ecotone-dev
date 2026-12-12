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
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\Message;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class ProtectionWithoutJmsConverterTest extends TestCase
{
    public function test_a_sensitive_message_serialized_by_php_is_handled_as_it_was_sent(): void
    {
        $patients = $this->patients();
        $ecotone = $this->bootstrap($patients, $this->channel(), DataProtectionConfiguration::create('primary', Key::createNewRandomKey()));

        $ecotone->sendCommand($sent = new AdmitPatient(patientId: 'patient-1', diagnosis: 'broken arm'));
        $ecotone->run('patients', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([$sent], $patients->admitted);
    }

    public function test_a_sensitive_message_serialized_by_php_is_unreadable_as_a_whole_without_the_key(): void
    {
        $channel = $this->channel();
        $ecotone = $this->bootstrap($this->patients(), $channel, DataProtectionConfiguration::create('primary', Key::createNewRandomKey()));

        $ecotone->sendCommand(new AdmitPatient(patientId: 'patient-1', diagnosis: 'broken arm'));

        $seenWithoutKeys = $this->payloadsSeenWithoutKeysOn($channel);

        self::assertCount(1, $seenWithoutKeys);
        self::assertSame([], preg_grep('/broken arm|patient-1/', $seenWithoutKeys));
    }

    public function test_a_sensitive_message_serialized_by_php_before_protection_was_switched_on_is_handled_after_it(): void
    {
        $patients = $this->patients();
        $channel = $this->channel();
        $withoutDataProtection = $this->bootstrap($patients, $channel);
        $withDataProtection = $this->bootstrap($patients, $channel, DataProtectionConfiguration::create('primary', Key::createNewRandomKey()));

        $withoutDataProtection->sendCommand($sent = new AdmitPatient(patientId: 'patient-1', diagnosis: 'broken arm'));
        $withDataProtection->run('patients', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([$sent], $patients->admitted);
    }

    public function test_a_channel_is_protected_without_the_jms_converter(): void
    {
        $patients = $this->patients();
        $channel = $this->channel();
        $ecotone = $this->bootstrap($patients, $channel, DataProtectionConfiguration::create('primary', Key::createNewRandomKey()), ChannelProtectionConfiguration::create('patients'));

        $ecotone->sendCommandWithRouting('patient.discharge', 'patient-1');
        $ecotone->run('patients', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->sendCommandWithRouting('patient.discharge', 'patient-1');

        $seenWithoutKeys = $this->payloadsSeenWithoutKeysOn($channel);

        self::assertSame(['patient-1'], $patients->discharged);
        self::assertCount(1, $seenWithoutKeys);
        self::assertSame([], preg_grep('/patient-1/', $seenWithoutKeys));
    }

    public function test_a_data_subject_message_serialized_by_php_is_refused_as_it_has_no_fields_to_encrypt_for_the_subject(): void
    {
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [],
            [new class () {
                #[Asynchronous('patients')]
                #[CommandHandler(endpointId: 'transferPatient')]
                public function transfer(TransferPatient $command): void
                {
                }
            }],
            [DataProtectionConfiguration::create('primary', Key::createNewRandomKey()), $this->channel()],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $this->expectExceptionMessage(TransferPatient::class . ' holds a #[DataSubjectId], its own or of a nested object, and was serialized as application/x-php-serialized, a format without fields, so its sensitive fields cannot be encrypted with the key of their data subject. Serialize it as JSON or XML: install ecotone/jms-converter, or register a #[Converter] for it, and send it through a channel whose media type is application/json.');

        $ecotone->sendCommand(new TransferPatient(patientId: 'patient-1', ward: 'cardiology'));
    }

    private function channel(): SimpleMessageChannelBuilder
    {
        return SimpleMessageChannelBuilder::createQueueChannel('patients', conversionMediaType: MediaType::APPLICATION_X_PHP_SERIALIZED);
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
            #[CommandHandler('patient.discharge', endpointId: 'dischargePatient')]
            public function discharge(string $patientId): void
            {
                $this->discharged[] = $patientId;
            }
        };
    }

    /**
     * @return string[]
     */
    private function payloadsSeenWithoutKeysOn(SimpleMessageChannelBuilder $channel): array
    {
        $applicationWithoutKeys = new class () {
            public array $payloads = [];

            #[Asynchronous('patients')]
            #[CommandHandler('seen.admitPatient', endpointId: 'admitPatient')]
            public function seeAdmission(Message $message): void
            {
                $this->payloads[] = $message->getPayload();
            }

            #[Asynchronous('patients')]
            #[CommandHandler('seen.dischargePatient', endpointId: 'dischargePatient')]
            public function seeDischarge(Message $message): void
            {
                $this->payloads[] = $message->getPayload();
            }
        };
        EcotoneLite::bootstrapFlowTesting([], [$applicationWithoutKeys], [$channel], enabledModules: [])
            ->run('patients', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        return $applicationWithoutKeys->payloads;
    }

    private function bootstrap(object $patients, SimpleMessageChannelBuilder $channel, object ...$dataProtection): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [AdmitPatient::class],
            [$patients],
            [...$dataProtection, $channel],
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
