<?php

declare(strict_types=1);

namespace Test\Ecotone\DataProtection\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\DataSubjectId;
use Ecotone\Api\DataProtection\DataSubjects;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\DataProtection\Sensitive;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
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
final class ForgettingDataSubjectTest extends TestCase
{
    public function test_the_sensitive_fields_of_a_data_subject_are_encrypted_and_the_subject_id_stays_readable(): void
    {
        $customers = $this->customers();
        $ecotone = $this->bootstrap($customers, $channel = $this->channel());

        $ecotone->sendCommand($sent = $this->registerCustomer('customer-7', 'anna@example.com'));
        $ecotone->run('customers', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->sendCommand($sent);
        $seenWithoutKeys = $this->payloadsSeenWithoutKeysOn($channel);

        self::assertEquals([$sent], $customers->registered);
        self::assertSame('customer-7', json_decode($seenWithoutKeys[0], true)['customerId']);
        self::assertSame('PL', json_decode($seenWithoutKeys[0], true)['country']);
        self::assertSame([], preg_grep('/anna@example.com|600 100 200|Baker Street/', $seenWithoutKeys));
    }

    public function test_after_a_data_subject_is_forgotten_their_stored_fields_read_as_the_replacement_and_other_subjects_are_untouched(): void
    {
        $customers = $this->customers();
        $ecotone = $this->bootstrap($customers, $this->channel());

        $ecotone->sendCommand($this->registerCustomer('customer-7', 'anna@example.com'));
        $ecotone->sendCommand($other = $this->registerCustomer('customer-8', 'ben@example.com'));
        $ecotone->getGateway(DataSubjects::class)->forget('customer-7');
        $ecotone->run('customers', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals(
            [
                new RegisterCustomer(customerId: 'customer-7', email: 'forgotten@example.com', phone: null, country: 'PL', homeAddress: new HomeAddress(street: 'forgotten', city: 'London')),
                $other,
            ],
            $customers->registered,
        );
    }

    public function test_what_is_recorded_for_an_already_forgotten_data_subject_stays_unreadable(): void
    {
        $customers = $this->customers();
        $ecotone = $this->bootstrap($customers, $channel = $this->channel());

        $ecotone->getGateway(DataSubjects::class)->forget('customer-7');
        $ecotone->sendCommand($this->registerCustomer('customer-7', 'anna@example.com'));
        $ecotone->run('customers', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->sendCommand($this->registerCustomer('customer-7', 'anna@example.com'));

        self::assertSame('forgotten@example.com', $customers->registered[0]->email);
        self::assertSame([], preg_grep('/anna@example.com/', $this->payloadsSeenWithoutKeysOn($channel)));
    }

    public function test_a_data_subject_class_is_refused_outside_flow_testing_when_subject_keys_would_be_kept_in_memory(): void
    {
        $this->expectExceptionMessage(RegisterCustomer::class . " marks \$customerId with #[DataSubjectId], so its sensitive fields are encrypted with a key kept per data subject, and those keys need durable storage outside flow testing: a key lost with the process leaves everything encrypted with it unreadable. Install ecotone/dbal and enable its module: add ModulePackageList::DBAL_PACKAGE to EcotoneLite::bootstrap(..., enabledModules: [...]), or 'dbal' to enabledModulePackageNames (the Symfony bundle option, config/ecotone.php key in Laravel, or EcotoneConfig argument in Tempest). Before the first message, run ecotone:migration:database:setup --initialize --feature=data_subject_keys, or generate SQL for your migrations with ecotone:migration:database:setup --sql --feature=data_subject_keys. Use EcotoneLite::bootstrapFlowTesting() for in-memory flow tests, or remove #[DataSubjectId].");

        EcotoneLite::bootstrap(
            [RegisterCustomer::class, HomeAddress::class],
            [],
            [DataProtectionConfiguration::create('primary', Key::createNewRandomKey())],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    public function test_a_class_with_two_data_subject_ids_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage(TransferBetweenCustomers::class . ' marks both $fromCustomerId and $toCustomerId with #[DataSubjectId]. A class has one data subject, whose key encrypts all of its sensitive fields: keep #[DataSubjectId] on one property, and move the fields of the other subject to a nested class with its own #[DataSubjectId].');

        $this->bootstrapWith([TransferBetweenCustomers::class]);
    }

    public function test_a_data_subject_id_marked_sensitive_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage(EncryptedSubjectId::class . ' marks $customerId with both #[DataSubjectId] and #[Sensitive]. The id of a data subject has to stay readable, as it says which key decrypts the other fields: remove #[Sensitive] from $customerId, and use an id that is not personal data itself.');

        $this->bootstrapWith([EncryptedSubjectId::class]);
    }

    public function test_a_data_subject_class_without_sensitive_fields_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage(NothingSensitive::class . ' marks $customerId with #[DataSubjectId] and has no sensitive field to encrypt with the key of that data subject. Mark the properties holding personal data with #[Sensitive], or remove #[DataSubjectId].');

        $this->bootstrapWith([NothingSensitive::class]);
    }

    public function test_a_sensitive_field_of_a_data_subject_that_cannot_be_null_and_has_no_replacement_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage(NoReplacement::class . '::$email is a sensitive field of a data subject and cannot be null, so there is nothing to put in it once the data subject is forgotten. Give it a replacement with #[Sensitive(replacement: ...)], or make the property nullable.');

        $this->bootstrapWith([NoReplacement::class]);
    }

    private function channel(): SimpleMessageChannelBuilder
    {
        return SimpleMessageChannelBuilder::createQueueChannel('customers', conversionMediaType: MediaType::APPLICATION_JSON);
    }

    /**
     * @return string[]
     */
    private function payloadsSeenWithoutKeysOn(SimpleMessageChannelBuilder $channel): array
    {
        $applicationWithoutKeys = new class () {
            public array $payloads = [];

            #[Asynchronous('customers')]
            #[CommandHandler('seen.registerCustomer', endpointId: 'registerCustomer')]
            public function seeRegisterCustomer(string $payload): void
            {
                $this->payloads[] = $payload;
            }
        };
        EcotoneLite::bootstrapFlowTesting([], [$applicationWithoutKeys], [$channel], enabledModules: [])
            ->run('customers', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        return $applicationWithoutKeys->payloads;
    }

    private function registerCustomer(string $customerId, string $email): RegisterCustomer
    {
        return new RegisterCustomer(customerId: $customerId, email: $email, phone: '+48 600 100 200', country: 'PL', homeAddress: new HomeAddress(street: 'Baker Street 221b', city: 'London'));
    }

    private function customers(): object
    {
        return new class () {
            public array $registered = [];

            #[Asynchronous('customers')]
            #[CommandHandler(endpointId: 'registerCustomer')]
            public function register(RegisterCustomer $command): void
            {
                $this->registered[] = $command;
            }
        };
    }

    private function bootstrap(object $customers, SimpleMessageChannelBuilder $channel): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [RegisterCustomer::class, HomeAddress::class],
            [$customers],
            [
                DataProtectionConfiguration::create('primary', Key::createNewRandomKey()),
                $channel,
                JMSConverterConfiguration::createWithDefaults(),
            ],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function bootstrapWith(array $classes): void
    {
        EcotoneLite::bootstrapFlowTesting(
            $classes,
            [],
            [DataProtectionConfiguration::create('primary', Key::createNewRandomKey())],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

final class RegisterCustomer
{
    public function __construct(
        #[DataSubjectId] public string $customerId,
        #[Sensitive(replacement: 'forgotten@example.com')] public string $email,
        #[Sensitive] public ?string $phone,
        public string $country,
        public HomeAddress $homeAddress,
    ) {
    }
}

final class HomeAddress
{
    public function __construct(#[Sensitive(replacement: 'forgotten')] public string $street, public string $city)
    {
    }
}

final class TransferBetweenCustomers
{
    public function __construct(#[DataSubjectId] public string $fromCustomerId, #[DataSubjectId] public string $toCustomerId, #[Sensitive] public ?string $note)
    {
    }
}

final class EncryptedSubjectId
{
    public function __construct(#[DataSubjectId] #[Sensitive] public string $customerId, #[Sensitive] public ?string $email)
    {
    }
}

final class NothingSensitive
{
    public function __construct(#[DataSubjectId] public string $customerId, public string $country)
    {
    }
}

final class NoReplacement
{
    public function __construct(#[DataSubjectId] public string $customerId, #[Sensitive] public string $email)
    {
    }
}
