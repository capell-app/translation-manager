<?php

declare(strict_types=1);

namespace Capell\TranslationManager\Support;

use Illuminate\Translation\MessageSelector;

final class PluralForms
{
    /** How many plural forms Laravel chooses from in this language: two in English, three in Polish, one in Japanese. */
    public static function count(string $locale): int
    {
        $selector = new MessageSelector;

        return max(array_map(
            static fn (int $number): int => $selector->getPluralIndex(str_replace('-', '_', $locale), $number),
            range(0, 200),
        )) + 1;
    }
}
