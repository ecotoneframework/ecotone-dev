<?php

declare(strict_types=1);

namespace Test\Ecotone\DataProtection\Integration;

use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\LogAfter;
use Ecotone\Api\Attribute\LogBefore;
use Ecotone\Api\Attribute\LogError;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\DataSubjectId;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\DataProtection\Sensitive;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\JMSConverter\JMSConverterConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

/**
 * licence Apache-2.0
 * @internal
 */
final class SensitiveValuesInLogsTest extends TestCase
{
    public function test_a_logged_message_shows_its_sensitive_fields_redacted_and_its_other_fields_as_they_are(): void
    {
        $logger = $this->logger();
        $ecotone = $this->bootstrap($logger, [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE], JMSConverterConfiguration::createWithDefaults());

        $ecotone->sendCommand(new BookAppointment(patientId: 'patient-1', reason: 'migraine', doctor: 'Dr Watson', contact: new PatientContact(phone: '+44 20 7946 0000', city: 'London')));

        self::assertContains('{"patientId":"patient-1","reason":"[sensitive]","doctor":"Dr Watson","contact":{"phone":"[sensitive]","city":"London"}}', $logger->messages);
        self::assertSame([], preg_grep('/migraine|7946 0000|ecotone:enc/', $logger->messages));
    }

    public function test_the_logged_payload_of_a_failed_handler_shows_its_sensitive_fields_redacted(): void
    {
        $logger = $this->logger();
        $ecotone = $this->bootstrap($logger, [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE], JMSConverterConfiguration::createWithDefaults());

        try {
            $ecotone->sendCommandWithRouting('appointment.cancel', new BookAppointment(patientId: 'patient-1', reason: 'migraine', doctor: 'Dr Watson', contact: null));
        } catch (RuntimeException) {
        }

        self::assertSame(['{"patientId":"patient-1","reason":"[sensitive]","doctor":"Dr Watson","contact":null}'], $logger->payloadsInContext);
    }

    public function test_what_a_handler_returned_is_logged_with_its_sensitive_fields_redacted(): void
    {
        $logger = $this->logger();
        $ecotone = $this->bootstrap($logger, [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE], JMSConverterConfiguration::createWithDefaults());

        $ecotone->sendCommandWithRouting('appointment.confirm', new BookAppointment(patientId: 'patient-1', reason: 'migraine', doctor: 'Dr Watson', contact: null));

        self::assertContains('{"patientId":"patient-1","reason":"[sensitive]","doctor":"Dr Watson","contact":null}', $logger->messages);
        self::assertSame([], preg_grep('/migraine|ecotone:enc/', $logger->messages));
    }

    public function test_a_logged_message_without_any_marker_shows_the_sensitive_fields_of_the_object_it_holds_redacted(): void
    {
        $logger = $this->logger();
        $ecotone = $this->bootstrap($logger, [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE], JMSConverterConfiguration::createWithDefaults());

        $ecotone->sendCommand(new RescheduleAppointment(appointmentId: 'appointment-1', contact: new PatientContact(phone: '+44 20 7946 0000', city: 'London')));

        self::assertContains('{"appointmentId":"appointment-1","contact":{"phone":"[sensitive]","city":"London"}}', $logger->messages);
        self::assertSame([], preg_grep('/7946 0000|ecotone:enc/', $logger->messages));
    }

    public function test_a_logged_query_without_any_marker_shows_the_sensitive_fields_of_the_object_it_holds_redacted(): void
    {
        $logger = $this->logger();
        $ecotone = $this->bootstrap($logger, [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE], JMSConverterConfiguration::createWithDefaults());

        $ecotone->sendQuery(new FindAppointments(city: 'London', contact: new PatientContact(phone: '+44 20 7946 0000', city: 'London')));

        self::assertContains('{"city":"London","contact":{"phone":"[sensitive]","city":"London"}}', $logger->messages);
        self::assertSame([], preg_grep('/7946 0000|ecotone:enc/', $logger->messages));
    }

    public function test_a_logged_message_serialized_without_fields_is_redacted_as_a_whole(): void
    {
        $logger = $this->logger();
        $ecotone = $this->bootstrap($logger, [ModulePackageList::DATA_PROTECTION_PACKAGE]);

        $ecotone->sendCommand(new BookAppointment(patientId: 'patient-1', reason: 'migraine', doctor: 'Dr Watson', contact: null));

        self::assertContains('[sensitive ' . BookAppointment::class . ']', $logger->messages);
        self::assertSame([], preg_grep('/migraine|ecotone:enc/', $logger->messages));
    }

    private function logger(): AbstractLogger
    {
        return new class () extends AbstractLogger {
            public array $messages = [];
            public array $payloadsInContext = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (isset($context['payload'])) {
                    $this->payloadsInContext[] = $context['payload'];

                    return;
                }
                $this->messages[] = (string) $message;
            }
        };
    }

    private function bootstrap(AbstractLogger $logger, array $enabledModules, object ...$extensionObjects): FlowTestSupport
    {
        $appointments = new class () {
            #[LogBefore]
            #[CommandHandler]
            public function book(BookAppointment $command): void
            {
            }

            #[LogAfter]
            #[CommandHandler('appointment.confirm')]
            public function confirm(BookAppointment $command): BookAppointment
            {
                return $command;
            }

            #[LogBefore]
            #[CommandHandler]
            public function reschedule(RescheduleAppointment $command): void
            {
            }

            #[LogBefore]
            #[QueryHandler]
            public function find(FindAppointments $query): array
            {
                return [];
            }

            #[LogError]
            #[CommandHandler('appointment.cancel')]
            public function cancel(BookAppointment $command): void
            {
                throw new RuntimeException('The appointment already took place');
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            [BookAppointment::class, PatientContact::class],
            [$appointments, 'logger' => $logger],
            [DataProtectionConfiguration::create('primary', Key::createNewRandomKey()), ...$extensionObjects],
            enabledModules: $enabledModules,
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

final class BookAppointment
{
    public function __construct(
        #[DataSubjectId] public string $patientId,
        #[Sensitive] public ?string $reason,
        public string $doctor,
        public ?PatientContact $contact,
    ) {
    }
}

final class RescheduleAppointment
{
    public function __construct(public string $appointmentId, public PatientContact $contact)
    {
    }
}

final class FindAppointments
{
    public function __construct(public string $city, public PatientContact $contact)
    {
    }
}

final class PatientContact
{
    public function __construct(#[Sensitive] public ?string $phone, public string $city)
    {
    }
}
