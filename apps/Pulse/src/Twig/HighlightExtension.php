<?php

declare(strict_types=1);

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class HighlightExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [new TwigFilter('highlighted', $this->highlighted(...), ['is_safe' => ['html']])];
    }

    public function highlighted(string $text, string $query): string
    {
        $words = array_map(static fn (string $word): string => preg_quote($word, '/'), preg_split('/\s+/u', trim($query), flags: PREG_SPLIT_NO_EMPTY) ?: []);
        $escape = static fn (string $part): string => htmlspecialchars($part, ENT_QUOTES | ENT_SUBSTITUTE);
        $parts = $words === [] ? false : preg_split('/(' . implode('|', $words) . ')/iu', $text, flags: PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $escape($text);
        }

        return implode('', array_map(static fn (string $part, int $position): string => $position % 2 === 1 ? '<mark>' . $escape($part) . '</mark>' : $escape($part), $parts, array_keys($parts)));
    }
}
