<?php

declare(strict_types=1);

namespace MyPHP\Native;

use MyPHP\I18n;
use ValueError;

/**
 * How a locale writes numbers where PHP has no ext-intl: what MyPHP asks of ICU's NumberFormatter, which LocalePolyfill
 * stands in for, answered from CLDR's data (CldrNumbers) as CLDR inherits it, a locale's own data first, then its
 * parents' (I18n::chain), then the root's. Its numbering system is the locale's, or the one "-u-nu-" names, by name
 * ("latn", "arab") or by keyword ("native", "traditio", "finance"); a system that writes no decimal digits (Roman numerals, Chinese ones)
 * throws, as one CLDR does not know does, rather than being written in another.
 *
 * @internal
 */
final class NumberTable
{
    /** @var array<string, array{0: list<string>, 1: list<string>}> of()'s answers, by locale */
    private static array $of = [];

    /**
     * The digits, 0 to 9, a locale writes numbers in, and its symbols for them: [decimal, group, percent, plus, minus,
     * infinity, NaN, the decimal pattern, the percent pattern]. A system the locale has no symbols of takes its Latin ones.
     * @return array{0: list<string>, 1: list<string>}
     * @throws ValueError for a system of "-u-nu-" that writes no decimal digits
     */
    public static function of(string $locale): array
    {
        return self::$of[$locale] ??= (function () use ($locale): array {
            $from = self::inherits($locale);
            $system = self::first($from, CldrNumbers::SYSTEMS);
            if (
                preg_match('/-u-(?:[a-z0-9]{2,8}-)*?nu-([a-z0-9]{3,8})(?:-|$)/', I18n::normalize($locale), $m) === 1
                && $m[1] !== 'default'
            ) {
                // A keyword names one of the locale's other systems; "traditio" is BCP 47's "traditional", cut to eight letters.
                $keyword = ['native' => 'native', 'traditio' => 'traditional', 'finance' => 'finance'][$m[1]] ?? null;
                $system = $keyword === null ? $m[1] : self::first($from, CldrNumbers::OTHER)[$keyword] ?? $system;
            }
            $digits = CldrNumbers::DIGITS[$system] ?? throw new ValueError(
                "NumberTable: \"$system\", the numbering system of $locale, writes no decimal digits",
            );
            $symbols = self::first($from, CldrNumbers::SYMBOLS, "/$system") ?? self::first(
                $from,
                CldrNumbers::SYMBOLS,
                '/latn',
            );
            return [mb_str_split($digits), $symbols];
        })();
    }

    /** How many digits a number has before a locale groups them: 1 for most, 2 where "1234" stays as it is (Spanish, Polish). */
    public static function minGrouping(string $locale): int
    {
        return self::first(self::inherits($locale), CldrNumbers::GROUPING);
    }

    /** @return list<string> the locales a locale inherits from, itself first and the root last */
    private static function inherits(string $locale): array
    {
        return [...I18n::chain($locale), 'und'];
    }

    /** The first of $of's values that one of $tags (with $suffix) has. */
    private static function first(array $tags, array $of, string $suffix = ''): mixed
    {
        foreach ($tags as $t) {
            if (isset($of[$t . $suffix])) {
                return $of[$t . $suffix];
            }
        }
        return null;
    }
}
