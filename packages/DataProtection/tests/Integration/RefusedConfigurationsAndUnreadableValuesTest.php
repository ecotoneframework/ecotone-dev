<?php

declare(strict_types=1);

namespace Test\Ecotone\DataProtection\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\DataProtection\ChannelProtectionConfiguration;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\DataSubjectId;
use Ecotone\Api\DataProtection\DataSubjects;
use Ecotone\Api\DataProtection\EncryptionKeys;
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
final class RefusedConfigurationsAndUnreadableValuesTest extends TestCase
{
    public function test_taking_keys_from_a_service_that_is_not_registered_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage("DataProtectionConfiguration::createWithKeysFrom('vault') takes the encryption keys from the service `vault`, which is not registered. Register a service implementing " . EncryptionKeys::class . ' under that id in your container, or configure the keys with DataProtectionConfiguration::create().');

        EcotoneLite::bootstrap(
            [PinNote::class],
            [],
            [DataProtectionConfiguration::createWithKeysFrom('vault')],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    public function test_a_data_subject_class_without_data_protection_configured_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage(WriteNote::class . " marks \$authorId with #[DataSubjectId], and no DataProtectionConfiguration is registered, so its sensitive fields would be stored unencrypted and could not be forgotten. Return DataProtectionConfiguration::create('primary', \$key) or DataProtectionConfiguration::createWithKeysFrom(...) from a #[ServiceContext] method, or remove #[DataSubjectId].");

        $this->bootstrap($this->notes(), $this->channel());
    }

    public function test_a_replacement_on_a_class_marked_sensitive_as_a_whole_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage(ReplacedAsAWhole::class . ' is marked #[Sensitive(replacement: ...)] as a whole class, where a replacement has no field to stand in for. Put #[Sensitive(replacement: ...)] on the properties that need one, and keep #[Sensitive] without a replacement on the class.');

        $this->bootstrapWith(ReplacedAsAWhole::class);
    }

    public function test_a_replacement_that_does_not_fit_the_type_of_its_property_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage(ReplacedByAnotherType::class . '::$age is int, and its #[Sensitive(replacement: ...)] is string, which cannot be put in it once the data subject is forgotten. Give a replacement of the type of the property.');

        $this->bootstrapWith(ReplacedByAnotherType::class);
    }

    public function test_a_value_read_with_another_key_under_the_same_name_is_refused_naming_the_key(): void
    {
        $channel = $this->channel();
        $sender = $this->bootstrap($this->notes(), $channel, DataProtectionConfiguration::create('primary', Key::createNewRandomKey()));
        $receiver = $this->bootstrap($this->notes(), $channel, DataProtectionConfiguration::create('primary', Key::createNewRandomKey()));
        $sender->sendCommand(new PinNote(noteId: 'note-1', text: 'a secret'));

        $this->expectExceptionMessage('A value encrypted with key `primary` could not be decrypted: the key configured under that name is not the one it was encrypted with, or the value was modified. Configure the original key under the name `primary` in DataProtectionConfiguration.');

        $receiver->run('notes', ExecutionPollingMetadata::createWithTestingSetup());
    }

    public function test_a_truncated_encrypted_value_is_refused_showing_how_it_starts(): void
    {
        $channel = $this->channel();
        $receiver = $this->bootstrap($this->notes(), $channel, DataProtectionConfiguration::create('primary', Key::createNewRandomKey()));
        $this->applicationWithoutKeys($channel)->sendCommandWithRouting('seen.writeNote', '{"authorId":"author-7","text":"ecotone:enc:v1:cHJpbWFyeQ"}', MediaType::APPLICATION_JSON);

        $this->expectExceptionMessage('A value starting with `ecotone:enc:v1:cHJpbWFyeQ` is not a complete encrypted value: it was truncated or modified after Ecotone encrypted it. Restore the stored value; it cannot be read as it is.');

        $receiver->run('notes', ExecutionPollingMetadata::createWithTestingSetup());
    }

    public function test_a_value_of_a_forgotten_data_subject_found_where_no_replacement_exists_is_refused_naming_the_subject(): void
    {
        $channel = $this->channel();
        $ecotone = $this->bootstrap(
            $this->notes(),
            $channel,
            DataProtectionConfiguration::create('primary', Key::createNewRandomKey()),
            ChannelProtectionConfiguration::create('notes', isPayloadSensitive: false)->withSensitiveHeader('quote'),
        );
        $ecotone->sendCommand(new WriteNote(authorId: 'author-7', text: 'a secret'));
        $applicationWithoutKeys = $this->applicationWithoutKeys($channel);
        $applicationWithoutKeys->run('notes', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $textEncryptedForTheAuthor = json_decode($applicationWithoutKeys->getGateway(SeenNotes::class)->payloads()[0], true)['text'];
        $applicationWithoutKeys->sendCommandWithRouting('seen.quoteNote', 'note-1', metadata: ['quote' => $textEncryptedForTheAuthor]);
        $ecotone->getGateway(DataSubjects::class)->forget('author-7');

        $this->expectExceptionMessage('A value was encrypted for the data subject `author-7`, who was forgotten since, so it cannot be read. Only fields marked #[Sensitive] have a replacement to read in its place.');

        $ecotone->run('notes', ExecutionPollingMetadata::createWithTestingSetup());
    }

    private function channel(): SimpleMessageChannelBuilder
    {
        return SimpleMessageChannelBuilder::createQueueChannel('notes', conversionMediaType: MediaType::APPLICATION_JSON);
    }

    private function applicationWithoutKeys(SimpleMessageChannelBuilder $channel): FlowTestSupport
    {
        $seenNotes = new class () implements SeenNotes {
            private array $payloads = [];

            #[Asynchronous('notes')]
            #[CommandHandler('seen.writeNote', endpointId: 'writeNote')]
            public function seeWriteNote(string $payload): void
            {
                $this->payloads[] = $payload;
            }

            #[Asynchronous('notes')]
            #[CommandHandler('seen.quoteNote', endpointId: 'quoteNote')]
            public function seeQuoteNote(string $payload): void
            {
            }

            public function payloads(): array
            {
                return $this->payloads;
            }
        };

        return EcotoneLite::bootstrapFlowTesting([], [SeenNotes::class => $seenNotes, $seenNotes], [$channel], enabledModules: []);
    }

    private function notes(): object
    {
        return new class () {
            #[Asynchronous('notes')]
            #[CommandHandler(endpointId: 'writeNote')]
            public function write(WriteNote $command): void
            {
            }

            #[Asynchronous('notes')]
            #[CommandHandler(endpointId: 'pinNote')]
            public function pin(PinNote $command): void
            {
            }

            #[Asynchronous('notes')]
            #[CommandHandler('note.quote', endpointId: 'quoteNote')]
            public function quote(string $noteId): void
            {
            }
        };
    }

    private function bootstrap(object $notes, SimpleMessageChannelBuilder $channel, object ...$dataProtection): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [],
            [$notes],
            [...$dataProtection, $channel, JMSConverterConfiguration::createWithDefaults()],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function bootstrapWith(string $class): void
    {
        EcotoneLite::bootstrapFlowTesting(
            [$class],
            [],
            [DataProtectionConfiguration::create('primary', Key::createNewRandomKey())],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

interface SeenNotes
{
    public function payloads(): array;
}

final class WriteNote
{
    public function __construct(#[DataSubjectId] public string $authorId, #[Sensitive] public ?string $text)
    {
    }
}

final class PinNote
{
    public function __construct(public string $noteId, #[Sensitive] public string $text)
    {
    }
}

#[Sensitive(replacement: 'gone')]
final class ReplacedAsAWhole
{
    public function __construct(public ?string $name)
    {
    }
}

final class ReplacedByAnotherType
{
    public function __construct(#[DataSubjectId] public string $personId, #[Sensitive(replacement: 'gone')] public int $age)
    {
    }
}
