<?php

declare(strict_types=1);

namespace Ecotone\Tempest;

use function array_merge;
use function array_values;
use function class_uses;
use function get_parent_class;
use function in_array;

use Tempest\Database\IsDatabaseModel;

/**
 * licence Apache-2.0
 */
final class TempestModel
{
    public static function isUsedBy(string $className): bool
    {
        return in_array(IsDatabaseModel::class, self::collectAllTraits($className), true);
    }

    private static function collectAllTraits(string $className): array
    {
        $traits = [];

        $class = $className;
        while ($class !== false) {
            $traits = array_merge($traits, self::collectTraitsRecursively(class_uses($class) ?: []));
            $class = get_parent_class($class);
        }

        return $traits;
    }

    private static function collectTraitsRecursively(array $traits): array
    {
        $collected = array_values($traits);

        foreach ($traits as $trait) {
            $nestedTraits = class_uses($trait) ?: [];
            if ($nestedTraits !== []) {
                $collected = array_merge($collected, self::collectTraitsRecursively($nestedTraits));
            }
        }

        return $collected;
    }
}
