<?php

declare(strict_types=1);

namespace Test\Ecotone\DataProtection\Integration;

use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Messaging\Support\LicensingException;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
class RequirementsCheckTest extends TestCase
{
    public function test_without_license_module_throws_an_exception(): void
    {
        $this->expectException(LicensingException::class);

        EcotoneLite::bootstrapFlowTesting(extensionObjects: [DataProtectionConfiguration::create('primary', Key::createNewRandomKey())], enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE]);
    }
}
