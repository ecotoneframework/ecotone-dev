<?php

namespace Test\Ecotone\Messaging\Unit\Support;

use Ecotone\Api\ErrorCode\MessagingErrorCode;
use Ecotone\Messaging\Support\Assert;
use Ecotone\Messaging\Support\InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Class AssertTest
 * @package Ecotone\Messaging\Support
 * @author Dariusz Gafka <support@simplycodedsoftware.com>
 *
 * @internal
 */
/**
 * licence Apache-2.0
 * @internal
 */
class AssertTest extends TestCase
{
    public function test_throwing_exception_if_empty()
    {
        $this->expectException(InvalidArgumentException::class);

        Assert::notNullAndEmpty([], '', MessagingErrorCode::BatchPublishingNotEnabled);
    }

    public function test_throwing_exception_if_null()
    {
        $this->expectException(InvalidArgumentException::class);

        Assert::notNullAndEmpty(null, '', MessagingErrorCode::BatchPublishingNotEnabled);
    }

    public function test_throwing_exception_if_wrong_type_in_array_passed()
    {
        $this->expectException(InvalidArgumentException::class);

        Assert::allInstanceOfType([new stdClass()], Assert::class, MessagingErrorCode::BatchPublishingNotEnabled);
    }

    public function test_not_throwing_exception_if_type_is_sub_class()
    {
        Assert::allInstanceOfType([new ExtendedStdClass()], stdClass::class, MessagingErrorCode::BatchPublishingNotEnabled);

        $this->assertTrue(true);
    }

    public function test_throwing_exception_if_no_object_passed()
    {
        $this->expectException(InvalidArgumentException::class);

        Assert::isObject('test', '', MessagingErrorCode::BatchPublishingNotEnabled);
    }

    public function test_throwing_exception_if_instead_of_object_passed_array()
    {
        $this->expectException(InvalidArgumentException::class);

        Assert::isObject([new stdClass()], '', MessagingErrorCode::BatchPublishingNotEnabled);
    }

    public function test_testing_if_subclass_of()
    {
        Assert::isSubclassOf(new stdClass(), stdClass::class, '', MessagingErrorCode::BatchPublishingNotEnabled);
        Assert::isSubclassOf(new ExtendedStdClass(), stdClass::class, '', MessagingErrorCode::BatchPublishingNotEnabled);

        $this->assertTrue(true);
    }

    public function test_throwing_exception_if_wrong_subclass_passed()
    {
        $this->expectException(InvalidArgumentException::class);

        Assert::isSubclassOf(new stdClass(), Assert::class, '', MessagingErrorCode::BatchPublishingNotEnabled);
    }
}

/**
 * licence Apache-2.0
 */
class ExtendedStdClass extends stdClass
{
}
