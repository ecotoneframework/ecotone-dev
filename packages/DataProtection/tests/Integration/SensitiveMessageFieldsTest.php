<?php

declare(strict_types=1);

namespace Test\Ecotone\DataProtection\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\DataProtection\Sensitive;
use Ecotone\Api\DataProtection\WithEncryptionKey;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\JMSConverter\JMSConverterConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class SensitiveMessageFieldsTest extends TestCase
{
    public static function serializations(): iterable
    {
        yield 'serialized as JSON' => [MediaType::APPLICATION_JSON];
        yield 'serialized as XML' => [MediaType::APPLICATION_XML];
    }

    #[DataProvider('serializations')]
    public function test_a_command_of_a_class_marked_sensitive_is_handled_as_it_was_sent(string $mediaType): void
    {
        $clinic = $this->clinic();
        $ecotone = $this->bootstrap($clinic, $this->channel($mediaType));

        $ecotone->sendCommand($sent = new RecordDiagnosis(diagnosis: 'migraine', severity: Severity::High, doctor: new Doctor(name: 'Dr Watson', ward: Ward::Neurology)));
        $ecotone->run('clinic', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([$sent], $clinic->handled);
    }

    #[DataProvider('serializations')]
    public function test_no_field_of_a_class_marked_sensitive_is_readable_without_the_key(string $mediaType): void
    {
        $channel = $this->channel($mediaType);
        $ecotone = $this->bootstrap($this->clinic(), $channel);

        $ecotone->sendCommand(new RecordDiagnosis(diagnosis: 'migraine', severity: Severity::High, doctor: new Doctor(name: 'Dr Watson', ward: Ward::Neurology)));

        $seenWithoutTheKey = $this->payloadsSeenWithoutKeysOn($channel);

        self::assertCount(1, $seenWithoutTheKey);
        self::assertSame([], preg_grep('/migraine|high severity|Dr Watson|neurology/', $seenWithoutTheKey));
    }

    #[DataProvider('serializations')]
    public function test_a_command_with_sensitive_properties_is_handled_as_it_was_sent(string $mediaType): void
    {
        $clinic = $this->clinic();
        $ecotone = $this->bootstrap($clinic, $this->channel($mediaType));

        $ecotone->sendCommand($sent = new PrescribeMedicine(prescriptionId: 'prescription-1', medicine: 'sumatriptan', severity: Severity::High, doctor: new Doctor(name: 'Dr Watson', ward: Ward::Neurology)));
        $ecotone->run('clinic', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([$sent], $clinic->handled);
    }

    #[DataProvider('serializations')]
    public function test_only_the_sensitive_properties_are_unreadable_without_the_key(string $mediaType): void
    {
        $channel = $this->channel($mediaType);
        $ecotone = $this->bootstrap($this->clinic(), $channel);

        $ecotone->sendCommand(new PrescribeMedicine(prescriptionId: 'prescription-1', medicine: 'sumatriptan', severity: Severity::High, doctor: new Doctor(name: 'Dr Watson', ward: Ward::Neurology)));
        $seenWithoutTheKey = $this->payloadsSeenWithoutKeysOn($channel);

        self::assertSame([], preg_grep('/sumatriptan|high severity|Dr Watson|neurology/', $seenWithoutTheKey));
        self::assertStringContainsString('prescription-1', $seenWithoutTheKey[0]);
    }

    #[DataProvider('serializations')]
    public function test_an_event_with_sensitive_properties_is_handled_as_it_was_published_and_unreadable_without_the_key(string $mediaType): void
    {
        $clinic = $this->clinic();
        $channel = $this->channel($mediaType);
        $ecotone = $this->bootstrap($clinic, $channel);

        $ecotone->publishEvent($published = new MedicinePrescribed(prescriptionId: 'prescription-1', medicine: 'sumatriptan'));
        $ecotone->run('clinic', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->publishEvent($published);
        $seenWithoutTheKey = $this->payloadsSeenWithoutKeysOn($channel);

        self::assertEquals([$published], $clinic->handled);
        self::assertStringNotContainsString('sumatriptan', $seenWithoutTheKey[0]);
        self::assertStringContainsString('prescription-1', $seenWithoutTheKey[0]);
    }

    #[DataProvider('serializations')]
    public function test_a_class_naming_its_key_is_read_by_an_application_holding_only_that_key(string $mediaType): void
    {
        $clinic = $this->clinic();
        $channel = $this->channel($mediaType);
        $keyOfReferrals = Key::createNewRandomKey();
        $sender = $this->bootstrap($clinic, $channel, DataProtectionConfiguration::create('primary', Key::createNewRandomKey())->withKey('referrals', $keyOfReferrals));
        $receiverHoldingOnlyTheReferralsKey = $this->bootstrap($clinic, $channel, DataProtectionConfiguration::create('referrals', $keyOfReferrals));

        $sender->sendCommand($sent = new ReferPatient(referralId: 'referral-1', reason: 'migraine'));
        $receiverHoldingOnlyTheReferralsKey->run('clinic', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([$sent], $clinic->handled);
    }

    public function test_a_sensitive_property_serialized_under_another_name_by_a_converter_of_the_application_is_encrypted_under_that_name(): void
    {
        $clinic = $this->clinic();
        $channel = $this->channel(MediaType::APPLICATION_JSON);
        $ecotone = $this->bootstrap($clinic, $channel);

        $ecotone->sendCommand($sent = new DischargePatient(dischargeId: 'discharge-1', summary: 'recovered'));
        $ecotone->run('clinic', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->sendCommand($sent);
        $seenWithoutTheKey = json_decode($this->payloadsSeenWithoutKeysOn($channel)[0], true);

        self::assertEquals([$sent], $clinic->handled);
        self::assertSame('discharge-1', $seenWithoutTheKey['id']);
        self::assertStringNotContainsString('recovered', $seenWithoutTheKey['discharge_summary']);
    }

    private function channel(string $mediaType): SimpleMessageChannelBuilder
    {
        return SimpleMessageChannelBuilder::createQueueChannel('clinic', conversionMediaType: $mediaType);
    }

    private function clinic(): object
    {
        return new class () {
            public array $handled = [];

            #[Asynchronous('clinic')]
            #[CommandHandler(endpointId: 'recordDiagnosis')]
            public function record(RecordDiagnosis $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('clinic')]
            #[CommandHandler(endpointId: 'prescribeMedicine')]
            public function prescribe(PrescribeMedicine $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('clinic')]
            #[EventHandler(endpointId: 'whenMedicinePrescribed')]
            public function whenPrescribed(MedicinePrescribed $event): void
            {
                $this->handled[] = $event;
            }

            #[Asynchronous('clinic')]
            #[CommandHandler(endpointId: 'referPatient')]
            public function refer(ReferPatient $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('clinic')]
            #[CommandHandler(endpointId: 'dischargePatient')]
            public function discharge(DischargePatient $command): void
            {
                $this->handled[] = $command;
            }
        };
    }

    private function payloadsSeenWithoutKeysOn(SimpleMessageChannelBuilder $channel): array
    {
        $applicationWithoutKeys = new class () {
            public array $payloads = [];

            #[Asynchronous('clinic')]
            #[CommandHandler('seen.recordDiagnosis', endpointId: 'recordDiagnosis')]
            public function seeDiagnosis(string $payload): void
            {
                $this->payloads[] = $payload;
            }

            #[Asynchronous('clinic')]
            #[CommandHandler('seen.prescribeMedicine', endpointId: 'prescribeMedicine')]
            public function seePrescription(string $payload): void
            {
                $this->payloads[] = $payload;
            }

            #[Asynchronous('clinic')]
            #[CommandHandler('seen.whenMedicinePrescribed', endpointId: 'whenMedicinePrescribed')]
            public function seePrescribed(string $payload): void
            {
                $this->payloads[] = $payload;
            }

            #[Asynchronous('clinic')]
            #[CommandHandler('seen.dischargePatient', endpointId: 'dischargePatient')]
            public function seeDischarge(string $payload): void
            {
                $this->payloads[] = $payload;
            }
        };
        EcotoneLite::bootstrapFlowTesting([], [$applicationWithoutKeys], [$channel], enabledModules: [])
            ->run('clinic', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        return $applicationWithoutKeys->payloads;
    }

    private function bootstrap(object $clinic, SimpleMessageChannelBuilder $channel, ?DataProtectionConfiguration $dataProtection = null): FlowTestSupport
    {
        $dischargePatientConverter = new class () {
            #[Converter]
            public function toArray(DischargePatient $command): array
            {
                return ['id' => $command->dischargeId, 'discharge_summary' => $command->summary];
            }

            #[Converter]
            public function fromArray(array $command): DischargePatient
            {
                return new DischargePatient(dischargeId: $command['id'], summary: $command['discharge_summary']);
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            [RecordDiagnosis::class, PrescribeMedicine::class, MedicinePrescribed::class, ReferPatient::class, DischargePatient::class, $dischargePatientConverter::class],
            [$clinic, $dischargePatientConverter],
            [
                $dataProtection ?? DataProtectionConfiguration::create('primary', Key::createNewRandomKey())->withKey('referrals', Key::createNewRandomKey()),
                $channel,
                JMSConverterConfiguration::createWithDefaults()->withDefaultEnumSupport(true),
            ],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

enum Severity: string
{
    case High = 'high severity';
}

enum Ward: string
{
    case Neurology = 'neurology';
}

final class Doctor
{
    public function __construct(public string $name, public Ward $ward)
    {
    }
}

#[Sensitive]
final class RecordDiagnosis
{
    public function __construct(public string $diagnosis, public Severity $severity, public Doctor $doctor)
    {
    }
}

final class PrescribeMedicine
{
    public function __construct(
        public string $prescriptionId,
        #[Sensitive] public string $medicine,
        #[Sensitive] public Severity $severity,
        #[Sensitive] public Doctor $doctor,
    ) {
    }
}

final class MedicinePrescribed
{
    public function __construct(public string $prescriptionId, #[Sensitive] public string $medicine)
    {
    }
}

#[WithEncryptionKey('referrals')]
final class ReferPatient
{
    public function __construct(public string $referralId, #[Sensitive] public string $reason)
    {
    }
}

final class DischargePatient
{
    public function __construct(public string $dischargeId, #[Sensitive('discharge_summary')] public string $summary)
    {
    }
}
