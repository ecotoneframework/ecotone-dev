<?php

declare(strict_types=1);

namespace Test\Ecotone\DataProtection\Integration;

use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class RequirementsCheckTest extends TestCase
{
    public function test_data_protection_is_refused_without_an_enterprise_licence(): void
    {
        $this->expectExceptionMessage('Data Protection module is available only with Ecotone Enterprise Licence. See https://docs.ecotone.tech/enterprise for details.');

        EcotoneLite::bootstrapFlowTesting(extensionObjects: [DataProtectionConfiguration::create('primary', Key::createNewRandomKey())], enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE]);
    }
}
