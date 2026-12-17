<?php

declare(strict_types=1);

namespace App\Graph;

final class ShortLabel
{
    private const MAX_LENGTH = 40;

    public static function of(string $label): string
    {
        return self::truncated(self::whole($label));
    }

    public static function whole(string $label): string
    {
        if (! str_contains($label, '::')) {
            return $label;
        }
        [$class, $method] = explode('::', $label, 2);

        return (str_contains($class, '@anonymous') ? 'class@anonymous' : (string) preg_replace('#^.*[\\\\/]#', '', $class)) . '::' . $method;
    }

    public static function ofClass(string $class): string
    {
        return self::truncated(str_contains($class, '@anonymous') ? 'class@anonymous' : (string) preg_replace('#^.*[\\\\/]#', '', $class));
    }

    private static function truncated(string $label): string
    {
        return mb_strlen($label) <= self::MAX_LENGTH ? $label : mb_substr($label, 0, self::MAX_LENGTH - 1) . '…';
    }
}
