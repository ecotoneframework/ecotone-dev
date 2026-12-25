<?php

declare(strict_types=1);

namespace Ecotone\Api\Dbal\ErrorCode;

use Ecotone\Api\ErrorCode\ErrorCode;

/**
 * licence Apache-2.0
 */
enum DbalTracingErrorCode: int implements ErrorCode
{
    public const GROUP = 81;

    case RemovalBatchSizeNotPositive = 81501;
    case FlowTrackingConfigurationRegisteredMoreThanOnce = 81502;
    case FlowStepSubscriberWithoutFlowTracking = 81503;
    case FlowStepSubscriberWithNotificationsOff = 81504;
    case FlowStepSubscriberParameterTypeMismatch = 81505;
    case AwaitLongerThanFifteenMinutes = 81506;
    case TracingGatewayTenantMissing = 81507;
    case AwaitedEndpointNotRegistered = 81508;
    case AwaitedProjectionIsPolling = 81509;
    case TracingGatewayWithoutFlowTracking = 81510;
    case TracingGatewayTurnedOff = 81511;
}
