<?php

declare(strict_types=1);

namespace Test\Ecotone\DataProtection\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\EncryptionKeys;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\DataProtection\Sensitive;
use Ecotone\Api\DataProtection\WithEncryptionKey;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\JMSConverter\JMSConverterConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;
use Test\Ecotone\DataProtection\TestQueueChannel;

/**
 * licence Apache-2.0
 * @internal
 */
final class EncryptionKeysFromApplicationServiceTest extends TestCase
{
    public function test_keys_come_from_a_service_of_the_application(): void
    {
        $vault = new Vault(['2026' => Key::createNewRandomKey()], '2026');
        $salaries = $this->salaries();
        $ecotone = $this->bootstrap($salaries, $channel = TestQueueChannel::create('salaries'), $vault);

        $ecotone->sendCommand($sent = new RaiseSalary('employee-1', 9000));
        $ecotone->run('salaries', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertStringNotContainsString('9000', $channel->getLastSentMessage()->getPayload());
        self::assertSame(['2026', '2026'], $vault->askedFor);
        self::assertEquals([$sent], $salaries->handled);
    }

    public function test_the_default_key_of_the_service_is_rotated_while_the_application_runs(): void
    {
        $vault = new Vault(['2026' => Key::createNewRandomKey(), '2027' => Key::createNewRandomKey()], '2026');
        $salaries = $this->salaries();
        $ecotone = $this->bootstrap($salaries, TestQueueChannel::create('salaries'), $vault);

        $ecotone->sendCommand($beforeRotation = new RaiseSalary('employee-1', 9000));
        $vault->defaultKeyId = '2027';
        $ecotone->sendCommand($afterRotation = new RaiseSalary('employee-2', 9500));
        $vault->askedFor = [];
        $ecotone->run('salaries', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['2026', '2027'], $vault->askedFor);
        self::assertEquals([$beforeRotation, $afterRotation], $salaries->handled);
    }

    public function test_a_key_named_by_a_message_class_is_asked_from_the_service(): void
    {
        $vault = new Vault(['2026' => Key::createNewRandomKey(), 'bonuses' => Key::createNewRandomKey()], '2026');
        $salaries = $this->salaries();
        $ecotone = $this->bootstrap($salaries, TestQueueChannel::create('salaries'), $vault);

        $ecotone->sendCommand($sent = new GrantBonus('employee-1', 500));
        $ecotone->run('salaries', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['bonuses', 'bonuses'], $vault->askedFor);
        self::assertEquals([$sent], $salaries->handled);
    }

    public function test_a_key_cannot_be_added_to_a_configuration_that_takes_its_keys_from_a_service(): void
    {
        $this->expectExceptionMessage("DataProtectionConfiguration::withKey('2027', ...) was called on a configuration that takes its keys from the service `" . Vault::class . "`. Return the key `2027` from that service's key() method, or configure every key here with DataProtectionConfiguration::create().");

        DataProtectionConfiguration::createWithKeysFrom(Vault::class)->withKey('2027', Key::createNewRandomKey());
    }

    private function salaries(): object
    {
        return new class () {
            public array $handled = [];

            #[Asynchronous('salaries')]
            #[CommandHandler(endpointId: 'raiseSalary')]
            public function raise(RaiseSalary $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('salaries')]
            #[CommandHandler(endpointId: 'grantBonus')]
            public function grant(GrantBonus $command): void
            {
                $this->handled[] = $command;
            }
        };
    }

    private function bootstrap(object $salaries, TestQueueChannel $channel, Vault $vault): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [RaiseSalary::class, GrantBonus::class],
            [$salaries, Vault::class => $vault],
            [
                DataProtectionConfiguration::createWithKeysFrom(Vault::class),
                SimpleMessageChannelBuilder::create('salaries', $channel),
                JMSConverterConfiguration::createWithDefaults(),
            ],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

final class Vault implements EncryptionKeys
{
    /** @var string[] */
    public array $askedFor = [];

    /**
     * @param array<string, Key> $keys
     */
    public function __construct(private array $keys, public string $defaultKeyId)
    {
    }

    public function defaultKeyId(): string
    {
        return $this->defaultKeyId;
    }

    public function key(string $keyId): Key
    {
        $this->askedFor[] = $keyId;

        return $this->keys[$keyId];
    }
}

final class RaiseSalary
{
    public function __construct(public string $employeeId, #[Sensitive] public int $salary)
    {
    }
}

#[WithEncryptionKey('bonuses')]
final class GrantBonus
{
    public function __construct(public string $employeeId, #[Sensitive] public int $bonus)
    {
    }
}
