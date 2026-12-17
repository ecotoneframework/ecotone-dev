<?php

declare(strict_types=1);

namespace Test\Ecotone\DataProtection\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\DataProtection\ChannelProtectionConfiguration;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\DataSubjectId;
use Ecotone\Api\DataProtection\DataSubjects;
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
use Test\Ecotone\DataProtection\Integration\AnotherNamespace\WithBillingDetails;

/**
 * licence Apache-2.0
 * @internal
 */
final class ValuesEncryptedByEcotone1Test extends TestCase
{
    private const ECOTONE_1_KEY = 'def0000050557c9085f9e3fadc3a5a88a1ce6d38f32b2ad10d16c449b9337f8664272fcfdf07418b44bcb7fcc149bebdd926f569c52a326dc796e9e671217e799bee8318';
    private const CARD_NUMBER = 'def502002f6a9c28d04b1fd11359abb917a1b0a5223f1488d991182b7127addf9676f3448be3694682f09a6f650b46740ae5941190b6c9557edb623bd1c78a2351ff9611339402061716ae4e813876ef7e895ec79462daef0f26df759d62f4ed8161613b8616c8';
    private const CARD_NUMBER_OF_A_RENAMED_FIELD = 'def50200b27a80ef9d68e3afe0a251cc9a372ce2d914e2eca1af64e8e7dd87cbcce4e0c0c018f673e623ea871b2976b9e40b5a68801057c1d6a574a2a2fdec7a09c1c25341a17968a5733f2e12b00f1949e96862b5666ae77df01ff1471a54cb5f89da924e974331ea';
    private const WHOLE_PAYLOAD = 'def50200794a69af8c90a5761b802b4434455b13360e5a76a55bb8fb765d8969a4b81efd108b6d6b975764b552b371176fb64170f58fb05c5415c7a69a3da3b56e6e02d24ab1851a2bc8c46d65e46b39a428aaf43a6375a93bc3aaf9fc4faa8a30999d9c91023a88c9a0549fda7b827c7ab12ba3f15667a4f5de019788b9ea3df3f86e5622ef6632688e1d83a148cc9a';
    private const MAP_OF_DETAILS = 'def502004ddcea05c1103dfbc658d9578b0d56d5e7ee1f1a38641c3533c596b83041dc2a08f9da2f03e826a430a5b8089c582350f58991a95c373bfd50027c23c7bb5d5918d57ffbaa4f7ec0c3ac07596ee9b871d6bacb3ae44d3fd2f0cc089d0949befb3627a571cc4116f50a';
    private const LIST_OF_LABELS = 'def50200d27c5f72decf4ed021d520ea86a0b16c414cf469ca2ede1b4b49c7429c021edccaa2ebe9c3b382b04e62eaeb04f70a56994b7b9004505ce581cb3e363833f60eda208ffee18e95ce8e8b04fa49ff6bdac108e10f57d53d5685';
    private const PLAIN_TEXT = 'def5020085f17c65f3cb261bea52cadc0902d598cd242062ba6b296a06c858e88b763aa33ed39644779b50a41e0c1efcac6362af8f652b4e3a5bf9785a6894cb33b58b433ec278d4caa5debf2c7222838559b5f3b991028642de4eabe9bff47d';
    private const TEXT_STORED_AS_IT_IS = 'def50200542d893dab6b2a88a3f9cc183ad16379a373ac2429181f18a816cf7370ba1b63e6c895d450cfee36d4d28c49dd32d35308c246ce2607abb5c4edc246f4ac1637c1b3a387175bb8d18acb8dd28f60789408809b38fce01cf758908e68';
    private const NUMERIC_TEXT_STORED_AS_IT_IS = 'def5020046b88c439c97ecb9b13d7e22fe1a83b375cea37eb1d6cf7ed60b2436baa10920b15bb4b97f558021889260c6a4629baa5209237ace29a4ee7535234be37f656bac3a9fe2cfa762eb42327fba8975d9d659c423e3';
    private const EMAIL_HEADER = 'def502003a953cbb4c06550cf1b64f001b337318449a6ad19258e98ed5ae51067539c0a8009093d0ca1fa3e84eed45771a965ebf04ba96c2cd7fea814b9c7204a7dd59b0aa7ec584dbefb457a31b8217ef03d780d6e6b4498623946aed7c553764a156ac';
    private const ARCHIVE_KEY = 'def00000488d126cde407e79651a4d29d0af441fa6da6315d5b4ed65d9e278e435404a370476e57d07f09971ca828c44544a8cda211db22dd3cea3f3e13688dd5d4b3d02';
    private const CARD_NUMBER_WITH_THE_ARCHIVE_KEY = 'def5020020c6a1c8ca9df222e848f6489cb512311c7c25a666956b323e776ad1b122d63bcdb224c9a8b277183031304e051be91c696b18d129f9a9cf6912c69eb5e58265e87aa1e0277fd67a656cf3520b0858b73ba5a8825e06598220e7d8e6e6ce0f6533ce76';
    private const WHOLE_PAYLOAD_WITH_THE_ARCHIVE_KEY = 'def50200a6e7d6984b28152eeb7dca4dcc68dc94a7406c7c3362c6fe547bff797283a254f68dbc869abc15a9119d692a294f1948d823b2dd5d0b95be783dc26907df9c6664421fc8e182bced55e263be93819afb31e476233a31de0c5b5f88241e1b78649ec226f7f87e4a576dcf1cbede071dc88e331065d26d1552ce429ab9f90f83175bb8a7500ad14fb1a7fcbd97';
    private const EMAIL_HEADER_WITH_THE_ARCHIVE_KEY = 'def50200f525d29e29c71aae9b70d89c960686e2df3341fc2a5347164a85866d14f4a48c0c063afe84566167de6cae6cddd2d9454bc370d81f47bcc366327b0fdce3c242e6af6d4bcb56baf02f388e4675857f96ab59c99de016b5fcd775473f35b865af';
    private const HOLDER_IN_XML = 'def50200c245a5e6642e2ac73b985873f6bb0a0e0ad242d01ab2c565838116152b67b010b5c78b60e035dcca2e47a9b39757c23fe09223a4dcbb52cbd08a793904bf2fed7da882a9b3f61e841d3e472e730a77f4467820c99158f3692005';
    private const ROW_IN_XML = 'def502005b7c164ad7ceb065caba57d3fbcaf913f76596c04c4b59fdc5d550ce5c2d42975555d3b99994fb49262a5512d0e55aca4d62d82ce382df57a9197782231da040f3557597b61105a0e931582fa8ef5aaf4175';
    private const WHOLE_PROFILE = '{"customerId":"def5020005a5731db1ba74b55fc7bc6f34ca57dbfe51bfecad371eb8d0e39799a530bae2269087ef1ca85a410f71acbf05eac54c84c7e5e352972e3cfd2864b12841fae1cc2994ae839af9d2635cffbc2a58ebe0cb3e1a0bedd8cf2653a7","email":"def502000e21a647a94cbe487b00d54b69cc2c9b0e6056aaf5b11554f05f83f957d4a5f2b3f12c6a4028dd3659436c4b1882205497f5ce83065fbcb818ba890bce256c02ce5c9433dff87f4ccf4530bb905ccf0030b4379499c863bdcee56c1d048b6ef2","address":"def5020095306157770df524304deeea0f3e0476fcdd865f5d65f109ff32c8eaa0d7dc4c612a499d5e3bb7ed4fa57cc7e87a89eb86379cb2be32abc92d798d7c8728042b22237916e761ab1a951f6576c12cb2b978ba4eb253a9a208451fd071f8d37e553f430c583ad44927c6fd0a817a2728f09a744b05cf7fd9d627"}';
    private const CONVERTED_TIER = 'def5020091ef3d8708e3a704c0345b4ec4ddaf7ba6775c126db7da7f0193b2018c810b7d792fba8a49e7a0beebbcdaf9f6055f62d6fb4fc22db0a27f38d701789f57682e1a39c466a6e1e9a230f7bdf99799e45f94bf13af';
    private const LIST_OF_CONVERTED_TIERS = 'def5020053959b1fd6804bd8432abfba051d6e5d8c114ca2499f361c0a7c6b490d9a8b079fa0099efbaa8941ad017866ed9ede6569b88fbed9faf0e1bd6f93688982dd5a9591951b3d791db9324ad96a116532004a24dc0d56ed607af2bb77';

    public function test_enums_ecotone_1_encrypted_as_their_converter_wrote_them_are_read_through_that_converter(): void
    {
        $receiver = $this->bootstrap($payments = $this->payments(), DataProtectionConfiguration::create('2026', $this->keyOfEcotone1()));

        $this->sendWithoutProtection('payment.upgrade', ['paymentId' => 'payment-1', 'tier' => self::CONVERTED_TIER, 'previousTiers' => self::LIST_OF_CONVERTED_TIERS]);
        $receiver->sendCommandWithRouting('payment.upgrade', new UpgradeCard(paymentId: 'payment-2', tier: TierOfCard::Basic, previousTiers: [TierOfCard::Gold]));
        $receiver->run('payments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals(
            [
                new UpgradeCard(paymentId: 'payment-1', tier: TierOfCard::Gold, previousTiers: [TierOfCard::Gold, TierOfCard::Basic]),
                new UpgradeCard(paymentId: 'payment-2', tier: TierOfCard::Basic, previousTiers: [TierOfCard::Gold]),
            ],
            $payments->handled,
        );
    }

    public function test_the_fields_of_a_class_ecotone_1_encrypted_as_a_whole_are_read_as_they_were_written(): void
    {
        $receiver = $this->bootstrap($payments = $this->payments(), DataProtectionConfiguration::create('2026', $this->keyOfEcotone1()));

        $this->sendWithoutProtection('customer.profile', self::WHOLE_PROFILE);
        $receiver->run('payments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new CustomerProfile(customerId: 'customer-1', email: 'anna@example.com', address: new ProfileAddress(street: 'Baker Street', city: 'London'))], $payments->handled);
    }

    public function test_sensitive_fields_ecotone_1_encrypted_in_xml_are_read_as_they_were_written(): void
    {
        $xml = SimpleMessageChannelBuilder::createQueueChannel('payments', conversionMediaType: MediaType::APPLICATION_XML);
        $receiver = $this->bootstrap($payments = $this->payments(), DataProtectionConfiguration::create('2026', $this->keyOfEcotone1()), $xml);

        $this->sendWithoutProtection('seat.reserve', sprintf('<?xml version="1.0"?>' . "\n" . '<result><seatId>seat-1</seatId><holder>%s</holder><row>%s</row></result>', self::HOLDER_IN_XML, self::ROW_IN_XML), channel: $xml);
        $receiver->run('payments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new ReserveSeat(seatId: 'seat-1', holder: 'Anna Nowak', row: 12)], $payments->handled);
    }

    public function test_a_field_of_a_class_naming_a_second_key_is_read_with_that_key_as_ecotone_1_wrote_it(): void
    {
        $receiver = $this->bootstrap($payments = $this->archives(), DataProtectionConfiguration::create('2026', $this->keyOfEcotone1())->withKey('archive', Key::loadFromAsciiSafeString(self::ARCHIVE_KEY)));

        $this->sendWithoutProtection('card.archive', ['paymentId' => 'payment-1', 'cardNumber' => self::CARD_NUMBER_WITH_THE_ARCHIVE_KEY]);
        $receiver->run('payments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new ArchiveCard(paymentId: 'payment-1', cardNumber: '4111-1111-1111-1111')], $payments->handled);
    }

    public function test_a_payload_and_a_header_ecotone_1_encrypted_on_a_channel_naming_a_second_key_are_read_with_that_key(): void
    {
        $receiver = $this->bootstrap(
            $payments = $this->payments(),
            DataProtectionConfiguration::create('2026', $this->keyOfEcotone1())->withKey('archive', Key::loadFromAsciiSafeString(self::ARCHIVE_KEY)),
            ChannelProtectionConfiguration::create('payments', encryptionKey: 'archive')->withSensitiveHeader('customerEmail'),
        );

        $this->sendWithoutProtection('payment.settle', self::WHOLE_PAYLOAD_WITH_THE_ARCHIVE_KEY, ['customerEmail' => self::EMAIL_HEADER_WITH_THE_ARCHIVE_KEY]);
        $receiver->run('payments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new SettlePayment(paymentId: 'payment-1', cardNumber: '4111-1111-1111-1111')], $payments->handled);
        self::assertSame(['anna@example.com'], $payments->emails);
    }

    public function test_a_renamed_sensitive_field_encrypted_by_ecotone_1_is_read_as_it_was_written(): void
    {
        $receiver = $this->bootstrap($payments = $this->payments(), DataProtectionConfiguration::create('2026', $this->keyOfEcotone1()));

        $this->sendWithoutProtection('payment.authorize', ['paymentId' => 'payment-1', 'card_no' => self::CARD_NUMBER_OF_A_RENAMED_FIELD]);
        $receiver->run('payments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new AuthorizeCard(paymentId: 'payment-1', cardNumber: '4111-1111-1111-1111')], $payments->handled);
    }

    public function test_a_field_ecotone_1_did_not_see_as_a_scalar_is_read_as_it_was_written_also_when_the_constructor_documents_it_as_one(): void
    {
        $receiver = $this->bootstrap($payments = $this->payments(), DataProtectionConfiguration::create('2026', $this->keyOfEcotone1()));

        $this->sendWithoutProtection('payment.reserve', ['paymentId' => 'payment-1', 'cardNumber' => self::CARD_NUMBER_OF_A_RENAMED_FIELD]);
        $receiver->run('payments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new ReserveCard(paymentId: 'payment-1', cardNumber: '4111-1111-1111-1111')], $payments->handled);
    }

    public static function valuesOfFieldsDocumentedAsACollectionOrAString(): iterable
    {
        yield 'collections' => [self::MAP_OF_DETAILS, self::LIST_OF_LABELS, ['street' => 'Baker Street'], ['a', 'b']];
        yield 'strings' => [self::PLAIN_TEXT, self::PLAIN_TEXT, 'plain text', 'plain text'];
    }

    #[DataProvider('valuesOfFieldsDocumentedAsACollectionOrAString')]
    public function test_a_field_documented_as_a_collection_or_a_string_is_read_as_ecotone_1_wrote_it(string $encryptedDetails, string $encryptedLabels, array|string $details, array|string $labels): void
    {
        $receiver = $this->bootstrap($payments = $this->payments(), DataProtectionConfiguration::create('2026', $this->keyOfEcotone1()));

        $this->sendWithoutProtection('payment.describe', ['paymentId' => 'payment-1', 'details' => $encryptedDetails, 'labels' => $encryptedLabels]);
        $receiver->run('payments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new DescribeCard(paymentId: 'payment-1', details: $details, labels: $labels)], $payments->handled);
    }

    public static function textsOfFieldsDocumentedAsAClassOrAString(): iterable
    {
        yield 'a text' => [self::TEXT_STORED_AS_IT_IS, 'Baker Street'];
        yield 'a numeric text' => [self::NUMERIC_TEXT_STORED_AS_IT_IS, '4111'];
    }

    #[DataProvider('textsOfFieldsDocumentedAsAClassOrAString')]
    public function test_a_text_in_a_field_documented_as_a_class_or_an_enum_or_a_string_also_by_a_trait_of_another_namespace_is_read_as_ecotone_1_wrote_it(string $encryptedText, string $text): void
    {
        $receiver = $this->bootstrap($payments = $this->payments(), DataProtectionConfiguration::create('2026', $this->keyOfEcotone1()));

        $this->sendWithoutProtection('payment.locate', ['paymentId' => 'payment-1', 'street' => $encryptedText, 'status' => $encryptedText, 'billing' => $encryptedText]);
        $receiver->run('payments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new LocateCard(paymentId: 'payment-1', street: $text, status: $text, billing: $text)], $payments->handled);
    }

    public function test_a_value_encrypted_by_ecotone_1_is_read_with_the_key_named_for_ecotone_1_values_when_that_key_is_not_the_first_one(): void
    {
        $receiver = $this->bootstrap(
            $payments = $this->payments(),
            DataProtectionConfiguration::create('2027', Key::createNewRandomKey())->withKey('2026', $this->keyOfEcotone1())->withBackwardCompatibilityKeyFor1x('2026'),
        );

        $this->sendWithoutProtection('payment.capture', ['paymentId' => 'payment-1', 'cardNumber' => self::CARD_NUMBER]);
        $receiver->run('payments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new CaptureCard(paymentId: 'payment-1', cardNumber: '4111-1111-1111-1111')], $payments->handled);
    }

    public function test_a_value_encrypted_by_ecotone_1_read_with_another_key_is_refused_naming_the_key_and_where_it_is_chosen(): void
    {
        $receiver = $this->bootstrap($this->payments(), DataProtectionConfiguration::create('2027', Key::createNewRandomKey())->withKey('2026', $this->keyOfEcotone1()));
        $this->sendWithoutProtection('payment.capture', ['paymentId' => 'payment-1', 'cardNumber' => self::CARD_NUMBER]);

        $this->expectExceptionMessage('A value encrypted by Ecotone 1 could not be decrypted with key `2027`: it was encrypted with another key, or was modified. Ecotone 1 values are read with the key named by #[WithEncryptionKey] on the message class or by the ChannelProtectionConfiguration of the channel, and otherwise with the key given to DataProtectionConfiguration::withBackwardCompatibilityKeyFor1x() (when it is not called: the first key of DataProtectionConfiguration::create(), or the default key of the EncryptionKeys service). Configure the key Ecotone 1 encrypted with under that name.');

        $receiver->run('payments', ExecutionPollingMetadata::createWithTestingSetup());
    }

    public function test_naming_a_key_for_ecotone_1_values_that_is_not_configured_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage("DataProtectionConfiguration::withBackwardCompatibilityKeyFor1x() names the encryption key `2025`, which is not configured (configured keys: 2026). Add it with DataProtectionConfiguration::withKey('2025', ...), or name one of the configured keys.");

        $this->bootstrap($this->payments(), DataProtectionConfiguration::create('2026', Key::createNewRandomKey())->withBackwardCompatibilityKeyFor1x('2025'));
    }

    public function test_a_payload_encrypted_by_ecotone_1_on_a_protected_channel_is_handled_after_the_default_key_was_rotated(): void
    {
        $receiver = $this->bootstrap(
            $payments = $this->payments(),
            DataProtectionConfiguration::create('2026', $this->keyOfEcotone1())->withKey('2027', Key::createNewRandomKey(), asDefault: true),
            ChannelProtectionConfiguration::create('payments'),
        );

        $this->sendWithoutProtection('payment.settle', self::WHOLE_PAYLOAD);
        $receiver->run('payments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new SettlePayment(paymentId: 'payment-1', cardNumber: '4111-1111-1111-1111')], $payments->handled);
    }

    public function test_a_payload_and_a_header_encrypted_by_ecotone_1_on_a_protected_channel_are_read_with_the_key_named_for_ecotone_1_values(): void
    {
        $receiver = $this->bootstrap(
            $payments = $this->payments(),
            DataProtectionConfiguration::create('2027', Key::createNewRandomKey())->withKey('2026', $this->keyOfEcotone1())->withBackwardCompatibilityKeyFor1x('2026'),
            ChannelProtectionConfiguration::create('payments')->withSensitiveHeader('customerEmail'),
        );

        $this->sendWithoutProtection('payment.settle', self::WHOLE_PAYLOAD, ['customerEmail' => self::EMAIL_HEADER]);
        $receiver->run('payments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new SettlePayment(paymentId: 'payment-1', cardNumber: '4111-1111-1111-1111')], $payments->handled);
        self::assertSame(['anna@example.com'], $payments->emails);
    }

    public function test_a_data_subject_class_naming_a_key_reads_its_ecotone_1_values_with_that_key_and_encrypts_new_ones_for_the_subject(): void
    {
        $receiver = $this->bootstrap(
            $payments = $this->tokenization(),
            DataProtectionConfiguration::create('2027', Key::createNewRandomKey())->withKey('cards', $this->keyOfEcotone1()),
        );

        $this->sendWithoutProtection('payment.tokenize', ['customerId' => 'customer-7', 'cardNumber' => self::CARD_NUMBER]);
        $receiver->sendCommandWithRouting('payment.tokenize', new TokenizeCard(customerId: 'customer-7', cardNumber: '5500-0000-0000-0004'));
        $receiver->getGateway(DataSubjects::class)->forget('customer-7');
        $receiver->run('payments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals(
            [new TokenizeCard(customerId: 'customer-7', cardNumber: '4111-1111-1111-1111'), new TokenizeCard(customerId: 'customer-7', cardNumber: null)],
            $payments->handled,
        );
    }

    private function keyOfEcotone1(): Key
    {
        return Key::loadFromAsciiSafeString(self::ECOTONE_1_KEY);
    }

    private function sendWithoutProtection(string $routingKey, array|string $payload, array $headers = [], ?SimpleMessageChannelBuilder $channel = null): void
    {
        $sender = new class () {
            #[Asynchronous('payments')]
            #[CommandHandler('payment.authorize', endpointId: 'authorize')]
            public function authorize(string $payload): void
            {
            }

            #[Asynchronous('payments')]
            #[CommandHandler('payment.reserve', endpointId: 'reserve')]
            public function reserve(string $payload): void
            {
            }

            #[Asynchronous('payments')]
            #[CommandHandler('payment.describe', endpointId: 'describe')]
            public function describe(string $payload): void
            {
            }

            #[Asynchronous('payments')]
            #[CommandHandler('payment.locate', endpointId: 'locate')]
            public function locate(string $payload): void
            {
            }

            #[Asynchronous('payments')]
            #[CommandHandler('payment.capture', endpointId: 'capture')]
            public function capture(string $payload): void
            {
            }

            #[Asynchronous('payments')]
            #[CommandHandler('payment.settle', endpointId: 'settle')]
            public function settle(string $payload): void
            {
            }

            #[Asynchronous('payments')]
            #[CommandHandler('payment.upgrade', endpointId: 'upgrade')]
            public function upgrade(string $payload): void
            {
            }

            #[Asynchronous('payments')]
            #[CommandHandler('customer.profile', endpointId: 'profile')]
            public function profile(string $payload): void
            {
            }

            #[Asynchronous('payments')]
            #[CommandHandler('seat.reserve', endpointId: 'reserveSeat')]
            public function reserveSeat(string $payload): void
            {
            }

            #[Asynchronous('payments')]
            #[CommandHandler('card.archive', endpointId: 'archive')]
            public function archive(string $payload): void
            {
            }

            #[Asynchronous('payments')]
            #[CommandHandler('payment.tokenize', endpointId: 'tokenize')]
            public function tokenize(string $payload): void
            {
            }
        };

        $channel ??= $this->channel();
        EcotoneLite::bootstrapFlowTesting([], [$sender], [$channel], enabledModules: [])
            ->sendCommandWithRouting(routingKey: $routingKey, command: is_array($payload) ? json_encode($payload) : $payload, commandMediaType: $channel === $this->channel() ? MediaType::APPLICATION_JSON : MediaType::APPLICATION_XML, metadata: $headers);
    }

    private function payments(): object
    {
        return new class () {
            public array $handled = [];
            public array $emails = [];

            #[Asynchronous('payments')]
            #[CommandHandler('payment.authorize', endpointId: 'authorize')]
            public function authorize(AuthorizeCard $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('payments')]
            #[CommandHandler('payment.reserve', endpointId: 'reserve')]
            public function reserve(ReserveCard $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('payments')]
            #[CommandHandler('payment.describe', endpointId: 'describe')]
            public function describe(DescribeCard $command): void
            {
                $this->handled[] = $command;
            }

            #[Converter]
            public function describeCardFrom(array $command): DescribeCard
            {
                return new DescribeCard(paymentId: $command['paymentId'], details: $command['details'], labels: $command['labels']);
            }

            #[Asynchronous('payments')]
            #[CommandHandler('payment.locate', endpointId: 'locate')]
            public function locate(LocateCard $command): void
            {
                $this->handled[] = $command;
            }

            #[Converter]
            public function locateCardFrom(array $command): LocateCard
            {
                return new LocateCard(paymentId: $command['paymentId'], street: $command['street'], status: $command['status'], billing: $command['billing']);
            }

            #[Asynchronous('payments')]
            #[CommandHandler('payment.capture', endpointId: 'capture')]
            public function capture(CaptureCard $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('payments')]
            #[CommandHandler('payment.settle', endpointId: 'settle')]
            public function settle(SettlePayment $command, #[Header('customerEmail')] ?string $customerEmail = null): void
            {
                $this->handled[] = $command;
                $this->emails[] = $customerEmail;
            }

            #[Asynchronous('payments')]
            #[CommandHandler('payment.upgrade', endpointId: 'upgrade')]
            public function upgrade(UpgradeCard $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('payments')]
            #[CommandHandler('customer.profile', endpointId: 'profile')]
            public function profile(CustomerProfile $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('payments')]
            #[CommandHandler('seat.reserve', endpointId: 'reserveSeat')]
            public function reserveSeat(ReserveSeat $command): void
            {
                $this->handled[] = $command;
            }

            #[Converter]
            public function codeOfTier(TierOfCard $tier): string
            {
                return $tier === TierOfCard::Gold ? 'A1' : 'B1';
            }

            #[Converter]
            public function tierOfCode(string $code): TierOfCard
            {
                return $code === 'A1' ? TierOfCard::Gold : TierOfCard::Basic;
            }

            #[Converter]
            public function authorizeCardFrom(array $command): AuthorizeCard
            {
                return new AuthorizeCard(paymentId: $command['paymentId'], cardNumber: $command['card_no']);
            }
        };
    }

    private function archives(): object
    {
        return new class () {
            public array $handled = [];

            #[Asynchronous('payments')]
            #[CommandHandler('card.archive', endpointId: 'archive')]
            public function archive(ArchiveCard $command): void
            {
                $this->handled[] = $command;
            }
        };
    }

    private function tokenization(): object
    {
        return new class () {
            public array $handled = [];

            #[Asynchronous('payments')]
            #[CommandHandler('payment.tokenize', endpointId: 'tokenize')]
            public function tokenize(TokenizeCard $command): void
            {
                $this->handled[] = $command;
            }
        };
    }

    private function channel(): SimpleMessageChannelBuilder
    {
        return $this->channel ??= SimpleMessageChannelBuilder::createQueueChannel('payments', conversionMediaType: MediaType::APPLICATION_JSON);
    }

    private function bootstrap(object $handlers, object ...$extensions): FlowTestSupport
    {
        $channels = array_filter($extensions, static fn (object $extension): bool => $extension instanceof SimpleMessageChannelBuilder);

        return EcotoneLite::bootstrapFlowTesting(
            [$handlers::class],
            [$handlers],
            [...$extensions, ...($channels === [] ? [$this->channel()] : []), JMSConverterConfiguration::createWithDefaults()],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private ?SimpleMessageChannelBuilder $channel = null;
}

final class AuthorizeCard
{
    public function __construct(public string $paymentId, #[Sensitive('card_no')] public string $cardNumber)
    {
    }
}

final class ReserveCard
{
    /**
     * @param string $cardNumber
     */
    public function __construct(public string $paymentId, #[Sensitive] public mixed $cardNumber)
    {
    }
}

final class DescribeCard
{
    public function __construct(
        public string $paymentId,
        /** @var array<string, string>|string */
        #[Sensitive]
        public mixed $details,
        /** @var list<string>|string */
        #[Sensitive]
        public mixed $labels,
    ) {
    }
}

final class StreetOfCard
{
    public function __construct(public string $name)
    {
    }
}

enum StatusOfCard: string
{
    case Paid = 'paid';
}

final class LocateCard
{
    use WithBillingDetails;

    public function __construct(
        public string $paymentId,
        /** @var StreetOfCard|string */
        #[Sensitive]
        public mixed $street,
        /** @var StatusOfCard|string */
        #[Sensitive]
        public mixed $status,
        mixed $billing,
    ) {
        $this->billing = $billing;
    }
}

#[Sensitive]
final class CustomerProfile
{
    public function __construct(public string $customerId, public string $email, public ProfileAddress $address)
    {
    }
}

final class ProfileAddress
{
    public function __construct(public string $street, public string $city)
    {
    }
}

final class ReserveSeat
{
    public function __construct(public string $seatId, #[Sensitive] public string $holder, #[Sensitive] public int $row)
    {
    }
}

#[WithEncryptionKey('archive')]
final class ArchiveCard
{
    public function __construct(public string $paymentId, #[Sensitive] public string $cardNumber)
    {
    }
}

enum TierOfCard: string
{
    case Gold = 'gold';
    case Basic = 'basic';
}

final class UpgradeCard
{
    /**
     * @param TierOfCard[] $previousTiers
     */
    public function __construct(public string $paymentId, #[Sensitive] public TierOfCard $tier, #[Sensitive] public array $previousTiers)
    {
    }
}

final class CaptureCard
{
    public function __construct(public string $paymentId, #[Sensitive] public string $cardNumber)
    {
    }
}

final class SettlePayment
{
    public function __construct(public string $paymentId, public string $cardNumber)
    {
    }
}

#[WithEncryptionKey('cards')]
final class TokenizeCard
{
    public function __construct(#[DataSubjectId] public string $customerId, #[Sensitive] public ?string $cardNumber)
    {
    }
}
