<?php

declare(strict_types=1);

namespace MyPHP\Native;

use DateTimeImmutable;
use DateTimeInterface;
use MyPHP\I18n;
use ValueError;

/**
 * Dates where PHP has no ext-intl: what MyPHP asks of ICU's IntlDateFormatter, IntlDatePatternGenerator and
 * IntlCalendar, which LocalePolyfill stands in for, answered from CLDR's data for the languages MyPHP is written in
 * (CldrDates). A locale writes as the nearest of its parents the table has; a language it has none of writes as
 * English, which is what a PHP without ICU wrote for every language but Chinese and Japanese before this table.
 *
 * It writes the Gregorian calendar's era, year, month, day, weekday, half of the day, hour, minute, second and a
 * zone's offset from GMT. A quarter, a week of the year or a zone's name is ICU's alone: a skeleton or a pattern that
 * asks for one throws, so that a date is not written wrong where nobody looks.
 *
 * @internal
 */
final class DateTable
{
    /** The field each letter of a pattern is of. */
    private const FIELDS = [
        'G' => 'era',
        'y' => 'year',
        'Y' => 'year',
        'u' => 'year',
        'M' => 'month',
        'L' => 'month',
        'd' => 'day',
        'E' => 'weekday',
        'e' => 'weekday',
        'c' => 'weekday',
        'a' => 'period',
        'b' => 'period',
        'B' => 'period',
        'h' => 'hour',
        'H' => 'hour',
        'K' => 'hour',
        'k' => 'hour',
        'm' => 'minute',
        's' => 'second',
        'S' => 'fraction',
        'z' => 'zone',
        'Z' => 'zone',
        'O' => 'zone',
        'x' => 'zone',
        'X' => 'zone',
    ];
    /** The fields of a time; the others are a date's. */
    private const OF_TIME = ['period', 'hour', 'minute', 'second', 'fraction', 'zone'];
    /** How far the letters of one field are from each other, as ICU's generator weighs them: "h" is nearer to "K" than to "H". */
    private const LETTER_RANK = [
        'M' => 0,
        'L' => 1,
        'E' => 0,
        'e' => 1,
        'c' => 2,
        'y' => 0,
        'Y' => 1,
        'u' => 2,
        'h' => 0,
        'K' => 1,
        'H' => 10,
        'k' => 11,
        'z' => 0,
        'Z' => 1,
        'O' => 2,
        'x' => 3,
        'X' => 4,
    ];
    private const LETTER_APART = 16, KIND_APART = 512;
    /** The first day of a week as ICU numbers the days, Sunday 1: CldrDates::FIRST_DAY names the days. */
    private const DAY_NUMBERS = ['sun' => 1, 'mon' => 2, 'fri' => 6, 'sat' => 7];
    /** The zones named UTC. */
    private const UTC_ZONES = ['UTC', 'Etc/UTC', 'Z'];

    /** @var array<string, ?string> the table's locale for a locale asked */
    private static array $keys = [];

    /** The table's locale $locale writes as: itself, the nearest of its parents (Chinese by its script), or null for a language the table has none of. */
    public static function key(string $locale): ?string
    {
        if (array_key_exists($locale, self::$keys)) {
            return self::$keys[$locale];
        }
        $chain = I18n::chain($locale === '' ? 'en' : $locale);
        $found = null;
        if ($chain !== [] && \Locale::getPrimaryLanguage($chain[0]) === 'zh') {
            $found = I18n::likelyScript($chain[0]) === 'Hant' ? 'zh-Hant' : 'zh'; // "zh-TW" has "zh" for a parent, and writes Traditional
        } else {
            foreach ($chain as $tag) {
                if (isset(CldrDates::LOCALES[$tag])) {
                    $found = $tag;
                    break;
                }
            }
        }
        return self::$keys[$locale] = $found;
    }

    /** CLDR's data of $locale (CldrDates::LOCALES), English's for a language the table has none of. @return array<string, mixed> */
    public static function of(string $locale): array
    {
        return CldrDates::LOCALES[self::key($locale) ?? 'en'];
    }

    /** The day a week starts on in $locale, Sunday 1 to Saturday 7 as ICU's IntlCalendar: its region's, or that of the region it is most likely of; Monday, the world's, for a language the table has none of. */
    public static function firstDayOfWeek(string $locale): int
    {
        $key = self::key($locale);
        $region = \Locale::getRegion(I18n::normalize($locale)) ?: ($key === null ? '001' : CldrDates::REGIONS[$key]);
        foreach (CldrDates::FIRST_DAY as $day => $regions) {
            if (in_array($region, explode(' ', $regions), true)) {
                return self::DAY_NUMBERS[$day];
            }
        }
        return self::DAY_NUMBERS['mon'];
    }

    /** The pattern of a date's style and a time's in $locale, as IntlDateFormatter counts the styles: 0 full to 3 short, -1 for none. */
    public static function stylePattern(string $locale, int $date, int $time): string
    {
        $t = self::of($locale);
        $day = $date < 0 ? '' : $t['date'][$date];
        $clock = $time < 0 ? '' : $t['time'][$time];
        if ($day === '' || $clock === '') {
            return $day . $clock;
        }
        return strtr(($t['joinAt'] ?? $t['join'])[$date], ['{1}' => $day, '{0}' => $clock]);
    }

    /**
     * The pattern of $locale for the fields of $skeleton, as IntlDatePatternGenerator::getBestPattern: of the patterns
     * CLDR has, the one of the same fields whose widths are nearest, its widths then those asked for ("yMMMMd" of
     * "yMMMd"); a date and a time that have no pattern together are joined as the locale joins them. "j" is the hour
     * as the locale writes it, of 12 or of 24, or as its "hc" extension says.
     */
    public static function bestPattern(string $locale, string $skeleton): string
    {
        $t = self::of($locale);
        $want = [];
        $period = null; // the half of the day comes with the hour's pattern: the skeleton only says how to write it
        // The locale's own hours, or those its extension names ("en-GB-u-hc-h12").
        $hour = ['h11' => 'K', 'h12' => 'h', 'h23' => 'H', 'h24' => 'k'][\Locale::getKeywords(
            $locale,
        )['hours'] ?? ''] ?? self::hourLetter($t['time'][3]);
        foreach (self::runs(str_replace('j', $hour, $skeleton), $skeleton) as [$letter, $length]) {
            if ($letter === null) {
                continue;
            }
            if (self::FIELDS[$letter] === 'period') {
                $period = [$letter, $length];
            } else {
                $want[self::FIELDS[$letter]] = [$letter, $length];
            }
        }
        $want['period'] = $period;
        $whole = self::nearest($t, $want);
        if ($whole !== null) {
            return $whole;
        }
        $date = array_diff_key($want, array_flip(self::OF_TIME));
        $time = array_diff_key(array_intersect_key($want, array_flip(self::OF_TIME)), ['period' => 0]);
        $day = $date === [] ? '' : self::nearest($t, $date);
        $clock = $time === [] ? '' : self::nearest($t, $time + ['period' => $period]);
        if ($day === null || $clock === null || $date === [] || $time === []) {
            throw new ValueError(
                "A PHP without ext-intl has no pattern for the fields of \"$skeleton\" together: CLDR lists none, and only ICU makes one up",
            );
        }
        // The words between a date and a time go by how the month is written, as ICU's: with a weekday and a month in full, the full style's.
        $month = $date['month'][1] ?? 0;
        $style = $month >= 4 ? (isset($date['weekday']) ? 0 : 1) : ($month === 3 ? 2 : 3);
        return strtr(($t['joinAt'] ?? $t['join'])[$style], ['{1}' => $day, '{0}' => $clock]);
    }

    /** $time in the time zone it has, written by $pattern with the names of $locale. */
    public static function format(string $locale, string $pattern, DateTimeInterface $time): string
    {
        $t = self::of($locale);
        $at = DateTimeImmutable::createFromInterface($time);
        // The fields' digits in the locale's numbering system, as ICU writes them ("٥" in ar-EG), but for an offset in ISO's form (Z, x, X; not
        // ZZZZ, which is GMT's), always ASCII; a language the table has none of writes as English, digits too.
        $digits = array_combine(range(0, 9), self::key($locale) === null ? range(0, 9) : NumberTable::of($locale)[0]);
        $out = '';
        foreach (self::runs($pattern, $pattern) as [$letter, $length, $text]) {
            $iso = $letter === 'x' || $letter === 'X' || $letter === 'Z' && $length !== 4;
            $out .= $letter === null
                ? $text
                : (
                    $iso
                        ? self::field($locale, $t, $letter, $length, $at)
                        : strtr(self::field($locale, $t, $letter, $length, $at), $digits)
                );
        }
        return $out;
    }

    /**
     * A pattern or a skeleton as its runs: [letter, length, ''] for a field, [null, 0, text] for what is written as it is,
     * a quoted text without its quotes. @return list<array{0: ?string, 1: int, 2: string}>
     * @throws ValueError for a letter that is no field this table writes
     */
    private static function runs(string $pattern, string $asked): array
    {
        $runs = [];
        preg_match_all("/'((?:[^']|'')*)'|([A-Za-z])\\2*|[^'A-Za-z]+/u", $pattern, $found, PREG_SET_ORDER);
        foreach ($found as $m) {
            if (($m[2] ?? '') === '') {
                $runs[] = [null, 0, $m[0][0] === "'" ? ($m[1] === '' ? "'" : str_replace("''", "'", $m[1])) : $m[0]];
                continue;
            }
            if (!isset(self::FIELDS[$m[2]])) {
                throw new ValueError(
                    "A PHP without ext-intl writes no \"$m[2]\" of a date (asked for in \"$asked\"): its table of CLDR has the day's fields and the time's, not a quarter, a week or a zone's name",
                );
            }
            $runs[] = [$m[2], strlen($m[0]), ''];
        }
        return $runs;
    }

    /** The hour letter of a pattern, outside its quoted texts: the cycle a locale writes its hours in. */
    private static function hourLetter(string $pattern): string
    {
        foreach (self::runs($pattern, $pattern) as [$letter]) {
            if ($letter !== null && self::FIELDS[$letter] === 'hour') {
                return $letter;
            }
        }
        throw new ValueError("The time pattern \"$pattern\" has no hour");
    }

    /** Whether a field of $letter and $length is written in digits: a month or a day of the week of one or two letters, and the fields that have no names. */
    private static function numeric(string $letter, int $length): bool
    {
        return match (self::FIELDS[$letter]) {
            'month' => $length <= 2,
            'weekday' => $letter !== 'E' && $length <= 2,
            'era', 'period', 'zone' => false,
            default => true,
        };
    }

    /**
     * The pattern CLDR has for exactly the fields of $want, the nearest in letters and widths, its widths made those
     * asked for; null when it has no pattern of those fields. @param array<string, array{0: string, 1: int}> $want by field
     */
    private static function nearest(array $t, array $want): ?string
    {
        $period = $want['period'] ?? null;
        unset($want['period']);
        $best = null;
        $bestApart = PHP_INT_MAX;
        // The patterns in the order ICU's generator takes them in, the first of the nearest winning: the styles' own, each a pattern
        // for its fields ("yMMMMd" is the long date) unless a style before it has those fields in those kinds of width, then CLDR's.
        $candidates = [];
        $kinds = [];
        foreach ([...$t['date'], ...$t['time']] as $pattern) {
            $have = self::fieldsOf($pattern, $pattern);
            $kind = implode(' ', array_map(
                fn(string $field, array $f): string => (
                    $field . $f[0] . (self::numeric($f[0], $f[1]) ? '' : max(3, $f[1]))
                ),
                array_keys($have),
                $have,
            ));
            if (!isset($kinds[$kind])) {
                $kinds[$kind] = true;
                $candidates[] = [$pattern, $have];
            }
        }
        foreach ($t['formats'] as $skeleton => $pattern) {
            $have = self::fieldsOf((string) $skeleton, $pattern);
            $same = array_search($have, array_column($candidates, 1), true); // CLDR's pattern for a skeleton takes the place of a style's of that very skeleton
            if ($same === false) {
                $candidates[] = [$pattern, $have];
            } else {
                $candidates[$same][0] = $pattern;
            }
        }
        foreach ($candidates as [$pattern, $have]) {
            if (array_diff_key($have, $want) !== [] || array_diff_key($want, $have) !== []) {
                continue;
            }
            $apart = 0;
            foreach ($want as $field => [$letter, $length]) {
                [$hasLetter, $hasLength] = $have[$field];
                // "E" of one to three letters is one width, the abbreviated.
                $width = fn(string $l, int $n): int => $l === 'E' && $n < 3 ? 3 : $n;
                $apart +=
                    (self::numeric($letter, $length) !== self::numeric($hasLetter, $hasLength) ? self::KIND_APART : 0)
                    + abs($width($letter, $length) - $width($hasLetter, $hasLength))
                    + (
                        self::LETTER_APART
                        * abs((self::LETTER_RANK[$letter] ?? 0) - (self::LETTER_RANK[$hasLetter] ?? 0))
                    );
            }
            if ($apart < $bestApart) {
                [$best, $bestApart] = [[$pattern, $have], $apart];
            }
        }
        return $best === null ? null : self::widened($best[0], $best[1], $want, $period);
    }

    /** The fields of a skeleton, or of a pattern taken as its own skeleton, but the half of the day: [letter, length] by field, in the canonical order of the fields. @return array<string, array{0: string, 1: int}> */
    private static function fieldsOf(string $skeleton, string $asked): array
    {
        $fields = [];
        foreach (self::runs($skeleton, $asked) as [$letter, $length]) {
            if ($letter !== null && self::FIELDS[$letter] !== 'period') {
                $fields[self::FIELDS[$letter]] ??= [$letter, $length];
            }
        }
        return array_replace(array_intersect_key(array_flip(array_unique(self::FIELDS)), $fields), $fields);
    }

    /**
     * $pattern, found for the skeleton $have, with the widths of $want, as ICU's generator adjusts them: a date's field
     * takes the width asked for, unless the skeleton asked for that width already or the pattern writes digits where
     * its skeleton has a name (Chinese's "M月" for "MMMM"); the hour, the minute and the second keep the pattern's.
     * The half of the day is written as $period asks, a letter and a length, and with "a" when the skeleton asks for none:
     * a pattern's part of the day ("B") is for a skeleton that has one.
     */
    private static function widened(string $pattern, array $have, array $want, ?array $period): string
    {
        $out = '';
        preg_match_all("/'(?:[^']|'')*'|([A-Za-z])\\1*|[^'A-Za-z]+/u", $pattern, $found, PREG_SET_ORDER);
        foreach ($found as $m) {
            $letter = $m[1] ?? '';
            $field = $letter === '' ? null : self::FIELDS[$letter];
            if ($field === 'period') {
                $out .= $period === null ? str_repeat('a', strlen($m[0])) : str_repeat($period[0], $period[1]);
                continue;
            }
            if ($field === null || !isset($want[$field]) || in_array($field, self::OF_TIME, true)) {
                $out .= $m[0];
                continue;
            }
            [$asked, $length] = $want[$field];
            if ($asked === 'E' && $length < 3) {
                $length = 3;
            }
            [$hasLetter, $hasLength] = $have[$field];
            if (
                $hasLength === $length
                || self::numeric($letter, strlen($m[0])) !== self::numeric($hasLetter, $hasLength)
            ) {
                $length = strlen($m[0]);
            }
            $keepsLetter = $field === 'month' || $field === 'weekday' || $field === 'year' && $asked !== 'Y';
            $out .= str_repeat($keepsLetter ? $letter : $asked, $length);
        }
        return $out;
    }

    /** One field of a date as text. @param array<string, mixed> $t */
    private static function field(string $locale, array $t, string $letter, int $length, DateTimeImmutable $at): string
    {
        $pad = fn(int $n): string => str_pad((string) $n, $length, '0', STR_PAD_LEFT);
        $hour = (int) $at->format('G');
        $weekday = (int) $at->format('w');
        // The widths of a name: three letters or fewer abbreviated, four wide, five narrow; six a day's short name.
        $monthWidth = [0, 1, 1, 1, 0, 2][$length] ?? 0;
        $dayWidth = [0, 1, 1, 1, 0, 3, 2][$length] ?? 0;
        return match ($letter) {
            'G' => $t['eras'][(int) $at->format('Y') > 0 ? 1 : 0],
            'y', 'Y', 'u' => $length === 2
                ? substr($at->format('Y'), -2)
                : str_pad($at->format('Y'), $length, '0', STR_PAD_LEFT),
            'M' => $length <= 2 ? $pad((int) $at->format('n')) : $t['months'][$monthWidth][(int) $at->format('n') - 1],
            'L' => $length <= 2
                ? $pad((int) $at->format('n'))
                : ($t['monthsAlone'] ?? $t['months'])[$monthWidth][(int) $at->format('n') - 1],
            'd' => $pad((int) $at->format('j')),
            'E' => $t['days'][$dayWidth][$weekday],
            // The number of a day in its week, which starts where the locale starts it.
            'e', 'c' => $length <= 2
                ? $pad((($weekday + 1 - self::firstDayOfWeek($locale) + 7) % 7) + 1)
                : ($letter === 'c' ? $t['daysAlone'] ?? $t['days'] : $t['days'])[$dayWidth][$weekday],
            'a', 'b' => $t['periods'][$length >= 5 ? 1 : 0][$hour < 12 ? 0 : 1], // the wide names but for five letters, as ICU writes them
            'B' => self::partOfDay($t, [0, 0, 0, 0, 1, 2][$length] ?? 0, $at),
            'h' => $pad((($hour + 11) % 12) + 1),
            'H' => $pad($hour),
            'K' => $pad($hour % 12),
            'k' => $pad($hour === 0 ? 24 : $hour),
            'm' => $pad((int) $at->format('i')),
            's' => $pad((int) $at->format('s')),
            'S' => substr(str_pad($at->format('u'), $length, '0'), 0, $length),
            // "z" asks for the zone's name, which this table has for one zone: UTC.
            'z' => in_array($at->getTimezone()->getName(), self::UTC_ZONES, true)
                ? 'UTC'
                : self::offset($t['gmt'], $at, $length >= 4),
            'O' => self::offset($t['gmt'], $at, $length >= 4),
            'Z' => $length <= 3
                ? $at->format('O')
                : ($length === 4 ? self::offset($t['gmt'], $at, true) : self::iso($at, 3, true)),
            'x' => self::iso($at, $length, false),
            'X' => self::iso($at, $length, true),
        };
    }

    /** The part of the day $at is in, as the languages that write those in their times name it (CldrDates' "flexible"). @param array<string, mixed> $t */
    private static function partOfDay(array $t, int $width, DateTimeImmutable $at): string
    {
        $minute = ((int) $at->format('G') * 60) + (int) $at->format('i');
        foreach ($t['flexible'] ?? throw new ValueError(
            'A PHP without ext-intl writes the parts of a day ("B") in the languages whose own times have them, which this one\'s have not',
        ) as [$from, $before, $abbreviated, $wide, $narrow]) {
            if ($minute >= $from && $minute < $before) {
                return [$abbreviated, $wide, $narrow][$width];
            }
        }
        throw new ValueError("CLDR's parts of the day leave out minute $minute");
    }

    /**
     * A zone's offset as the locale writes it, "GMT+8" and, $long, "GMT+08:00", by CLDR's gmtFormat and hourFormat
     * ("UTC+8" in French), and its word for no offset. ICU writes a zone's own name for "z" where the language has
     * one ("PST", "Japan Standard Time"), which this table has none of. @param array{0: string, 1: string, 2: string} $gmt
     */
    private static function offset(array $gmt, DateTimeImmutable $at, bool $long): string
    {
        $seconds = $at->getOffset();
        if ($seconds === 0) {
            return $gmt[1];
        }
        // hourFormat is the pattern of an offset ahead of GMT and, after the semicolon, of one behind: "+HH:mm;-HH:mm".
        $form = explode(';', $gmt[2])[$seconds < 0 ? 1 : 0];
        $minutes = intdiv(abs($seconds), 60);
        // What stands before the hours, the sign and in Hebrew a mark of direction, between them and the minutes, and after the minutes where those are written.
        [$before, $between, $after] = [
            substr($form, 0, (int) strpos($form, 'H')),
            substr($form, (int) strrpos($form, 'H') + 1, strpos($form, 'm') - (int) strrpos($form, 'H') - 1),
            substr($form, (int) strrpos($form, 'm') + 1),
        ];
        $hours = $long ? sprintf('%02d', intdiv($minutes, 60)) : (string) intdiv($minutes, 60);
        return str_replace(
            '{0}',
            $before
            . $hours
            . ($long || ($minutes % 60) !== 0 ? $between . sprintf('%02d', $minutes % 60) . $after : ''),
            $gmt[0],
        );
    }

    /** A zone's offset as ISO 8601 writes it, by the count of "x" or "X": "+08", "+0800", "+08:00"; "Z" for none where $zulu. */
    private static function iso(DateTimeImmutable $at, int $length, bool $zulu): string
    {
        if ($zulu && $at->getOffset() === 0) {
            return 'Z';
        }
        [$sign, $hours, $minutes] = [
            $at->format('O')[0],
            substr($at->format('O'), 1, 2),
            substr($at->format('O'), 3, 2),
        ];
        return match (true) {
            $length === 1 => $sign . $hours . ($minutes === '00' ? '' : $minutes),
            $length === 2 || $length === 4 => $sign . $hours . $minutes,
            default => "$sign$hours:$minutes",
        };
    }
}
