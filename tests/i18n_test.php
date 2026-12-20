<?php

// Languages and regional formats: tags normalized and matched, the locale
// model without a running app, MyPHP's own strings in the languages they
// are in, and the date, calendar and time controls writing a locale's
// formats (ICU's, through ext-intl).
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\App;
use MyPHP\Catalog;
use MyPHP\DateFormatter;
use MyPHP\DateOptions;
use MyPHP\Dir;
use MyPHP\I18n;
use MyPHP\L10n;
use MyPHP\Locales;
use MyPHP\Message;
use MyPHP\Native\CldrDates;
use MyPHP\Native\CldrNames;
use MyPHP\Native\CldrNumbers;
use MyPHP\Native\CldrScripts;
use MyPHP\Native\CldrTables;
use MyPHP\Native\DateTable;
use MyPHP\Native\NumberTable;
use MyPHP\NumberOptions;
use MyPHP\Plural;
use MyPHP\Region;
use MyPHP\Style;
use MyPHP\UI\Context;
use MyPHP\UI\Node;
use MyPHP\Width;

same(
    ['zh-CN', 'en-GB', '', 'zh-Hans', 'en-US'],
    [
        I18n::normalize('zh_CN.UTF-8'),
        I18n::normalize('EN-gb'),
        I18n::normalize('xx!'),
        I18n::normalize('zh-Hans'),
        I18n::normalize('en_US@rg=gbzzzz'),
    ],
    'tags normalized, POSIX locales read',
);
same(
    ['zh-Hans', 'zh-Hant', '', 'en', 'zh-Hans'],
    [
        I18n::match(['zh-Hans-CN', 'en-GB'], ['en', 'zh-Hans']),
        I18n::match(['zh-TW'], ['en', 'zh-Hans', 'zh-Hant']),
        I18n::match(['fr'], ['en', 'de']),
        I18n::match(['en-GB'], ['en', 'de']),
        I18n::match(['zh-CN'], ['en', 'zh-Hans']),
    ],
    'the best match: a region finds its script, a stranger none',
);
same(
    [Dir::RightToLeft, Dir::RightToLeft, Dir::RightToLeft, Dir::LeftToRight, Dir::LeftToRight],
    [
        I18n::direction('ar'),
        I18n::direction('he-IL'),
        I18n::direction('ar-XB'),
        I18n::direction('en'),
        I18n::direction('!!'),
    ],
    'the direction of a language, its script\'s',
);
same(
    [
        CldrTables::VERSION,
        'Guru',
        'Arab',
        'Cyrl',
        'Latn',
        'Grek',
        'Hant',
        'Hans',
        'Latn',
        Dir::RightToLeft,
        Dir::LeftToRight,
    ],
    [
        CldrScripts::VERSION,
        I18n::likelyScript('pa'),
        I18n::likelyScript('pa-PK'),
        I18n::likelyScript('sr'),
        I18n::likelyScript('sr-ME'),
        I18n::likelyScript('el-GR'),
        I18n::likelyScript('zh-HK'),
        I18n::likelyScript('zh-SG'),
        I18n::likelyScript('sw'),
        I18n::direction('ku-IQ'),
        I18n::direction('sd-IN'),
    ],
    'the script a language is likely written in, CLDR\'s, which a region changes; with it the direction',
);
same(
    ['zh', 'he', '', 'en-001', 'en', 'zh-Hant-HK', 'no', 'de', '', '', 'es-419', ''],
    [
        I18n::base('zh-Hant-TW'),
        I18n::base('iw'),
        I18n::base('!!'),
        I18n::parent('en-AU'),
        I18n::parent('en-001'),
        I18n::parent('zh-Hant-MO'),
        I18n::parent('nb'),
        I18n::parent('de-CH-u-ca-buddhist'),
        I18n::parent('zh-Hant'),
        I18n::parent('sr-Latn'),
        I18n::parent('es-MX'),
        I18n::parent('de'),
    ],
    'the language of a tag; CLDR\'s parents, nonlikely scripts the root\'s',
);
same(
    ['sr-Cyrl', 'sr', 'en-US-u-hc-h23'],
    [I18n::parent('sr-Cyrl-RS'), I18n::parent('sr-Cyrl'), I18n::normalize('en_us-U-HC-H23')],
    'a likely script keeps its parent (Serbian is Cyrillic); extensions kept',
);
same(
    [true, true, false],
    [I18n::isPseudo('en-XA'), I18n::isPseudo('ar-XB-u-nu-latn'), I18n::isPseudo('en-US')],
    'the pseudo locales',
);
same(
    [
        'English',
        'British English',
        'Deutsch',
        'español latinoamericano',
        '繁體中文',
        '日本語',
        'français',
        'português (Brasil)',
        'en-XA',
    ],
    array_map(I18n::autonym(...), ['en', 'en-GB', 'de', 'es-419', 'zh-Hant', 'ja', 'fr', 'pt-BR', 'en-XA']),
    'languages named in themselves',
);
check(
    in_array('ar-AE', I18n::formatLocales(), true) && !in_array('root', I18n::formatLocales(), true),
    'the locales of formats',
);
same(
    ['中文（台灣）', 'Schweizer Hochdeutsch', 'srpski (Crna Gora)', 'العربية (مصر)', CldrTables::VERSION],
    [
        I18n::autonym('zh-TW'),
        I18n::autonym('de-CH'),
        I18n::autonym('sr-ME'),
        I18n::autonym('ar-EG-u-nu-latn'),
        CldrNames::VERSION,
    ],
    'a locale\'s own name from CLDR, with ICU and without: a region\'s script put in for its words ("zh-TW" in Traditional Chinese), a name of its own, a language and its region',
);
same(
    ['English', '日本語', '英文', 'allemand', 'Norwegian Bokmål', 'フィリピノ語', 'en', 'de-DE', 'ja'],
    [
        \Locale::getDisplayLanguage('eng', 'en'),
        \Locale::getDisplayLanguage('jpn', 'ja'),
        \Locale::getDisplayLanguage('en', 'zh-TW'),
        \Locale::getDisplayLanguage('de', 'fr'),
        \Locale::getDisplayLanguage('nb', 'en'),
        \Locale::getDisplayLanguage('fil', 'ja'),
        \Locale::canonicalize('eng'),
        I18n::normalize('deu-DE'),
        \MyPHP\Media\Track::primaryLanguage('jpn'),
    ],
    'a language named in another, from CLDR without ICU (Native\\CldrNames); a code of three letters in its two, as ICU writes it',
);
same(
    [5, 0, 1, null],
    [grapheme_strlen("e\u{301}👨‍👩‍👧🇨🇳F1"), grapheme_strlen(''), grapheme_strlen('ก่'), grapheme_strlen("\xff")],
    'characters as a reader sees them, with intl and without',
);
same(
    ['be-tarask', 'ca-ES-valencia', 'de-DE-1996', 'be', 'de-DE', 'ca-ES'],
    [
        I18n::normalize('be-tarask'),
        I18n::normalize('ca_ES_VALENCIA'),
        I18n::normalize('de-DE-1996'),
        I18n::parent('be-tarask'),
        I18n::parent('de-DE-1996'),
        I18n::parent('ca-ES-valencia'),
    ],
    'a variant in BCP 47\'s form, lower case and after the region, with ICU and without; its parent the tag without it',
);

// How a locale writes numbers where PHP has no ICU (NumberTable): CLDR 48.2.0's, which a test run with ICU checks too.
$digits = fn(string $l): string => implode('', NumberTable::of($l)[0]);
same(
    [
        CldrTables::VERSION,
        '٠١٢٣٤٥٦٧٨٩',
        '0123456789',
        '0123456789',
        '۰۱۲۳۴۵۶۷۸۹',
        '०१२३४५६७८९',
        '०१२३४५६७८९',
        '0123456789',
        '๐๑๒๓๔๕๖๗๘๙',
    ],
    [
        CldrNumbers::VERSION,
        ...array_map($digits, [
            'ar-EG',
            'ar',
            'ar-EG-u-nu-latn',
            'fa',
            'hi-u-nu-native',
            'hi-u-nu-deva',
            'hi',
            'th-u-nu-thai',
        ]),
    ],
    'a locale\'s digits: its numbering system\'s, or those "-u-nu-" names by name or by keyword',
);
same(
    [['.', "'"], [',', "\u{202F}"], ['٫', '٬'], 2, 1, '#,##,##0.###', '%#,##0'],
    [
        array_slice(NumberTable::of('de-CH')[1], 0, 2),
        array_slice(NumberTable::of('fr')[1], 0, 2),
        array_slice(NumberTable::of('ar-EG')[1], 0, 2),
        NumberTable::minGrouping('es'),
        NumberTable::minGrouping('de'),
        NumberTable::of('en-IN')[1][7],
        NumberTable::of('tr')[1][8],
    ],
    'separators, as a region has them; the digits a number has before it is grouped; India\'s grouping and Turkish\'s percent first',
);
same('〇一二三四五六七八九', $digits('zh-u-nu-native'), 'a keyword of BCP 47 for another system of the locale');
try {
    NumberTable::of('zh-u-nu-traditio');
    check(false, 'Chinese numerals, which are no decimal digits');
} catch (\ValueError) {
    check(true, 'a numbering system of no decimal digits ("traditio": 一千二百) throws');
}
$kolkata = new \DateTimeImmutable('2026-01-05 15:07', new \DateTimeZone('Asia/Kolkata'));
same(
    ['٥ يناير ٢٠٢٦ +05:30', '٥ غرينتش+٠٥:٣٠', 'Jan 5, 2026'],
    [
        DateTable::format('ar-EG', 'd MMMM y xxx', $kolkata),
        DateTable::format('ar-EG', 'd OOOO', $kolkata),
        DateTable::format('fa', 'MMM d, y', $kolkata),
    ],
    'a date in the locale\'s digits but an offset in ISO\'s form, as ICU writes them; a language the date table has none of in English, digits too',
);
same(
    [3, 9, 0, 9, -1],
    [
        \IntlChar::charDigitValue('٣'),
        \IntlChar::charDigitValue('۹'),
        \IntlChar::charDigitValue('𝟘'),
        \IntlChar::charDigitValue('𝟡'),
        \IntlChar::charDigitValue('½'),
    ],
    'the value of a decimal digit of any script',
);
same(
    [0, 1, 12, 24, 12],
    [
        I18n::firstWeekday('en-US'),
        I18n::firstWeekday('de-DE'),
        I18n::hourCycle('en-US'),
        I18n::hourCycle('de-DE'),
        I18n::hourCycle('en-GB-u-hc-h12'),
    ],
    'CLDR\'s first weekday and hour cycle, or the extension\'s',
);
same(
    ["h:mm\u{202f}a", 'HH:mm', 'ah:mm', 'ah:mm', 'MMM d, y', 'EEEE, MMMM d, y \'at\' HH:mm'],
    [
        new DateFormatter('en-US', new DateOptions(skeleton: 'jmm'))->pattern(),
        new DateFormatter('en-US', new DateOptions(skeleton: 'jmm', hourCycle: 24))->pattern(),
        new DateFormatter('zh-Hans-CN', new DateOptions(skeleton: 'jmm', hourCycle: 12))->pattern(),
        new DateFormatter('ja', new DateOptions(skeleton: 'hm'))->pattern(),
        new DateFormatter('en-US', new DateOptions(Style::Medium))->pattern(),
        new DateFormatter('en-US', new DateOptions(Style::Full, Style::Short, hourCycle: 24))->pattern(),
    ],
    'the pattern of a skeleton or of styles, in an hour cycle; an hour letter of the skeleton is one',
);
$d = new \DateTimeImmutable('2026-01-05 15:07', new \DateTimeZone('Asia/Singapore'));
same(
    ['1/5/2026', '05/01/2026', 'Januar 2026', '2026年1月5日'],
    [
        I18n::formatDate('en-US', $d),
        I18n::formatDate('en-GB', $d),
        I18n::formatDate('de-DE', $d, new DateOptions(skeleton: 'yMMMM')),
        I18n::formatDate('zh-Hans-CN', $d, new DateOptions(skeleton: 'yMMMMd')),
    ],
    'dates in a locale',
);
same(
    ['Monday, January 5', '1月5日星期一', 'January 5, 2026', '2026年1月5日'],
    [
        I18n::formatDate('en', $d, new DateOptions(skeleton: 'MMMMEEEEd')),
        I18n::formatDate('zh-Hans', $d, new DateOptions(skeleton: 'MMMMEEEEd')),
        I18n::formatDate('en', $d, new DateOptions(date: Style::Long)),
        I18n::formatDate('zh-Hans', $d, new DateOptions(date: Style::Long)),
    ],
    'a weekday with a month and a day, and a long date: written the same by a PHP that has no ICU (LocalePolyfill)',
);
// Dates where PHP has no ICU: Native\DateTable answers what LocalePolyfill's classes are asked, from CLDR's own data (CldrDates), so the
// checks below hold with ext-intl and without. The values are CLDR 48.2.0's; `php bin/cldr-dates` writes the table.
$at = new \DateTimeImmutable('2026-01-05 15:07:09', new \DateTimeZone('Asia/Singapore'));
$plain = fn(string $s): string => str_replace("\u{202F}", ' ', $s); // CLDR's narrow no-break space, before "PM" and before Russian's "г."
same(
    [
        '5. Januar 2026',
        '5 janvier 2026',
        '5 de enero de 2026',
        '5 января 2026 г.',
        '2026년 1월 5일',
        '5 يناير 2026',
        '5 בינואר 2026',
        '5 de janeiro de 2026',
        '5. januar 2026',
        '2026年1月5日',
        'January 5, 2026',
    ],
    array_map(
        fn(string $l) => $plain(DateTable::format(
            $l,
            DateTable::stylePattern($l, \IntlDateFormatter::LONG, \IntlDateFormatter::NONE),
            $at,
        )),
        ['de', 'fr', 'es', 'ru', 'ko', 'ar', 'he', 'pt-BR', 'nb', 'zh-TW', 'sw'],
    ),
    'the table of dates: a long date in its languages, Norwegian Bokmål CLDR\'s "no", Chinese of Taiwan the Traditional, and English for a language it has none of',
);
same(
    [
        'Monday, January 5',
        '1月5日星期一',
        '1月5日月曜日',
        'Montag, 5. Januar',
        'понедельник, 5 января',
        'Thứ Hai, 5 tháng 1',
    ],
    array_map(fn(string $l) => DateTable::format($l, DateTable::bestPattern($l, 'MMMMEEEEd'), $at), [
        'en',
        'zh-Hans',
        'ja',
        'de',
        'ru',
        'vi',
    ]),
    'a skeleton CLDR lists in other widths takes the widths asked for',
);
same(
    [
        'MMMM d, y',
        'y/M/d',
        "d MMM 'del' y",
        'dd. MM. yy',
        'd. MMM y, HH:mm',
        'Bh:mm',
        'ah:mm',
        'h:mm a',
        'HH:mm',
        "HH 'h' mm",
    ],
    array_map(fn(array $of) => $plain(DateTable::bestPattern(...$of)), [
        ['en',             'yMMMMd'],
        ['ja',             'yMd'],
        ['ca',             'yMMMd'],
        ['cs',             'yyMMdd'],
        ['de',             'yMMMdjm'],
        ['zh-Hant',        'Bhm'],
        ['zh-Hant',        'jm'],
        ['en-GB-u-hc-h12', 'jm'],
        ['de',             'jm'],
        ['fr-CA',          'jmm'],
    ]),
    'the pattern of a skeleton as ICU\'s generator finds it: a style\'s own, CLDR\'s in its place, a date joined to a time, the part of the day for a skeleton that has one, the hours of an extension, of a region',
);
same(
    [
        "EEEE, MMMM d, y 'at' h:mm a",
        'd MMM y, HH:mm:ss',
        'UTC+8',
        'GMT+08:00',
        '+08:00',
        'UTC',
        '下午3:07',
        '오후 3:07',
    ],
    [
        $plain(DateTable::stylePattern('en', \IntlDateFormatter::FULL, \IntlDateFormatter::SHORT)),
        DateTable::stylePattern('fr', \IntlDateFormatter::MEDIUM, \IntlDateFormatter::MEDIUM),
        DateTable::format('fr', 'O', $at),
        DateTable::format('en', 'zzzz', $at),
        DateTable::format('he', 'xxx', $at),
        DateTable::format('de', 'z', $at->setTimezone(new \DateTimeZone('UTC'))),
        DateTable::format('zh-Hant', 'Bh:mm', $at),
        DateTable::format('ko', 'a h:mm', $at),
    ],
    'two styles joined with the language\'s word; a zone by its offset as the language writes one, UTC by its name; the part of the day; the half of the day in its wide name, as ICU writes it',
);
same([1, 2, 2, 7, 1, 1, 2], array_map(DateTable::firstDayOfWeek(...), [
    'en-US',
    'en-GB',
    'de',
    'ar',
    'he',
    'zh-TW',
    'sw',
]), 'the first day of a week by the region, the likely one of a language, Monday for a language the table has none of');
$refused = [];
foreach (['yQQQ', 'yd'] as $skeleton) {
    try {
        DateTable::bestPattern('en', $skeleton);
    } catch (\ValueError $e) {
        $refused[] = $skeleton;
    }
}
same(
    ['yQQQ', 'yd'],
    $refused,
    'a field the table does not write, and fields CLDR has no pattern for together, throw: no date written wrong in silence',
);
same(
    [CldrTables::VERSION, []],
    [
        CldrDates::VERSION,
        array_values(array_filter(
            array_map(fn(string $f) => basename($f, '.json'), glob(__DIR__ . '/../src/l10n/*.json')),
            fn(string $tag) => DateTable::key($tag) === null,
        )),
    ],
    'the dates are of the CLDR the plurals are of, and every language MyPHP is written in has its dates',
);
same(
    ['3:07 PM', 'Jan 5, 2026, 3:07 PM'],
    [
        I18n::formatDate('en-US', $d, new DateOptions(time: Style::Short)),
        I18n::formatDate('en-US', $d, new DateOptions(Style::Medium, Style::Short)),
    ],
    'by style, the narrow no-break space a space',
);
same(
    ['January', 'Jan', 'J', 'января', 'январь'],
    [
        I18n::months('en')[0],
        I18n::months('en', Width::Short)[0],
        I18n::months('en', Width::Narrow)[0],
        I18n::months('ru')[0],
        I18n::months('ru', Width::Wide, true)[0],
    ],
    'months, in a date or standing alone',
);
same(
    ['07', '٧', ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'], ['上午', '下午']],
    [
        I18n::formatNumber('en', 7, new NumberOptions(minIntegerDigits: 2)),
        I18n::formatNumber('ar-EG', 7),
        I18n::weekdays('en', Width::Short, true),
        I18n::dayPeriods('zh-Hans'),
    ],
    'numbers in the locale\'s digits, weekdays, day periods',
);
// Numbers as the reference implementation writes them (number_test.go): grouping, the minimum of grouping, the Indian groups, exact decimals, rounding, percents.
same(
    [
        '1,234.5',
        '1234',
        '12.345',
        '12,34,567',
        '1.50',
        '1.01',
        '2',
        '3',
        '25%',
        "25\u{a0}%",
        '%25',
        '-1,234',
        '123456789012345678901.123',
        '07',
        '12345',
        'NaN',
        '-∞',
        '۱۲٫۵',
    ],
    [
        I18n::formatNumber('en', 1234.5),
        I18n::formatNumber('es', 1234),
        I18n::formatNumber('es', 12345),
        I18n::formatNumber('hi', 1234567),
        I18n::formatNumber('en', '1.50', new NumberOptions(minFractionDigits: 2)),
        I18n::formatNumber('en', 1.005, new NumberOptions(maxFractionDigits: 2)),
        I18n::formatNumber('en', 2.5, new NumberOptions(integer: true, halfEven: true)),
        I18n::formatNumber('en', 2.5, new NumberOptions(integer: true)),
        I18n::formatNumber('en', 0.25, new NumberOptions(percent: true)),
        I18n::formatNumber('de', 0.25, new NumberOptions(percent: true)),
        I18n::formatNumber('tr', 0.25, new NumberOptions(percent: true)),
        I18n::formatNumber('en', -1234),
        I18n::formatNumber('en', '123456789012345678901.123', new NumberOptions(noGrouping: true)),
        I18n::formatNumber('en', 7, new NumberOptions(minIntegerDigits: 2)),
        I18n::formatNumber('en', 12345, new NumberOptions(noGrouping: true)),
        I18n::formatNumber('en', NAN),
        I18n::formatNumber('en', -INF),
        I18n::formatNumber('fa', '12.5'),
    ],
    'numbers in a locale',
);
same(
    'en-GB-u-fw-mon-hc-h23',
    new Region('en-GB', 1, 24)->formatLocale('en'),
    'the format locale: the language with the region of the formats and their keys',
);
same(
    'zh-Hans-GB-u-fw-mon-hc-h23',
    new Region('en-GB', 1, 24)->formatLocale('zh-Hans'),
    'another language with the same formats',
);
same(
    ['de', 'zh-Hant-DE', 'en-u-fw-mon-hc-h12'],
    [
        new Region()->formatLocale('de'),
        new Region('de-DE')->formatLocale('zh-HK'),
        new Region('', 1, 12)->formatLocale('en-XA'),
    ],
    'the zero region: the language alone; the script a region implied kept; the pseudo locales\' formats English',
);

// the reference implementation's i18n_test.go and parent_test.go: tags normalized, matched, their directions, languages and parents.
$bad = [];
foreach ([
    'en-us' => 'en-US',
    'zh_CN.UTF-8' => 'zh-CN',
    'zh_TW' => 'zh-TW',
    'sr_RS@latin' => 'sr-Latn-RS',
    'sr_RS@euro' => 'sr-RS',
    'de_DE.utf8@euro' => 'de-DE',
    'iw' => 'he',
    'in' => 'id',
    'nb' => 'nb',
    'zh-Hant-HK' => 'zh-Hant-HK',
    'es-419' => 'es-419',
    'C' => '',
    'POSIX' => '',
    'C.UTF-8' => '',
    '' => '',
    'und' => '',
    'x' => '',
    ' en ' => 'en',
] as $in => $w)
    if (($g = I18n::normalize((string) $in)) !== $w)
        $bad[] = "normalize $in = $g want $w";
foreach ([
    [['zh-TW'], ['en', 'zh-Hans', 'zh-Hant'], 'zh-Hant'],
    [['zh-HK'], ['en', 'zh-TW'], 'zh-TW'],
    [['zh-TW'], ['en', 'zh-Hans'], ''],
    [['zh'], ['en', 'zh-Hant', 'zh-Hans'], 'zh-Hans'],
    [['zh_CN.UTF-8'], ['en', 'zh-Hans'], 'zh-Hans'],
    [['es-MX'], ['en', 'es-ES'], 'es-ES'],
    [['es-MX'], ['en', 'es-ES', 'es-419'], 'es-419'],
    [['pt-PT'], ['en', 'pt-BR'], 'pt-BR'],
    [['en-AU'], ['zh-Hans', 'en-US', 'en-GB'], 'en-GB'],
    [['fr-CA', 'de'], ['en', 'de', 'fr'], 'fr'],
    [['fr-CA', 'de'], ['en', 'de'], 'de'],
    [['ja'], ['en', 'zh-Hans'], ''],
    [['ja', 'zh-Hans'], ['en', 'zh-Hans'], 'zh-Hans'],
    [['nb-NO'], ['en', 'no'], 'no'],
    [['no'], ['en', 'nb'], 'nb'],
    [['iw'], ['en', 'he'], 'he'],
    [['sr-Cyrl'], ['en', 'sr-Latn'], ''],
    [['sr_RS@latin'], ['en', 'sr-Latn'], 'sr-Latn'],
    [['en-XA'], ['en', 'en-XA'], 'en-XA'],
    [['C'], ['en'], ''],
    [[], ['en'], ''],
    [['en'], [], ''],
    [['en-gb'], ['zh-hans', 'en-gb'], 'en-gb'],
] as [$p, $s, $w])
    if (($g = I18n::match($p, $s)) !== $w)
        $bad[] = 'match ' . json_encode($p) . json_encode($s) . " = $g want $w";
$rtl = [];
foreach ([
    'en',
    'ar',
    'ar-EG',
    'he',
    'iw',
    'fa',
    'ur',
    'ps',
    'yi',
    'dv',
    'ug',
    'ckb',
    'zh',
    'ja',
    'az-Arab',
    'az',
    'ku',
    'ar-XB',
    'en-XA',
    '',
    'C',
    'pa-Arab',
    'nqo',
] as $t)
    if (I18n::direction($t) === Dir::RightToLeft)
        $rtl[] = $t;
if (
    $rtl !== [
        'ar',
        'ar-EG',
        'he',
        'iw',
        'fa',
        'ur',
        'ps',
        'yi',
        'dv',
        'ug',
        'ckb',
        'az-Arab',
        'ar-XB',
        'pa-Arab',
        'nqo',
    ]
)
    $bad[] = 'rtl ' . json_encode($rtl);
foreach (['zh-Hant-TW' => 'zh', 'iw' => 'he', 'en' => 'en', '' => '', 'sr_RS@latin' => 'sr'] as $in => $w)
    if (($g = I18n::base((string) $in)) !== $w)
        $bad[] = "base $in = $g";
foreach ([
    'en-AU' => 'en-001',
    'en-001' => 'en',
    'en-GB' => 'en-001',
    'en-CH' => 'en-150',
    'en-150' => 'en-001',
    'en' => '',
    'en-US' => 'en',
    'de-CH' => 'de',
    'zh-Hant-MO' => 'zh-Hant-HK',
    'zh-Hant-HK' => 'zh-Hant',
    'zh-Hant' => '',
    'zh-Hans' => 'zh',
    'zh-Hans-CN' => 'zh-Hans',
    'sr-Latn' => '',
    'sr-Latn-RS' => 'sr-Latn',
    'sr-Cyrl' => 'sr',
    'ja-Latn' => '',
    'nb' => 'no',
    'pt-AO' => 'pt-PT',
    'pt-PT' => 'pt',
    'es-MX' => 'es-419',
    'es-419' => 'es',
    'ca-ES-valencia' => 'ca-ES',
    'de-DE-u-co-phonebk' => 'de',
    'en-XA' => 'en',
    'ar-XB' => 'ar',
    '' => '',
    'C' => '',
] as $in => $w)
    if (($g = I18n::parent((string) $in)) !== $w)
        $bad[] = "parent $in = $g want $w";
foreach ([
    'en-AU' => ['en-AU', 'en-001', 'en'],
    'zh-Hant-MO' => ['zh-Hant-MO', 'zh-Hant-HK', 'zh-Hant'],
    'de' => ['de'],
    'x' => [],
] as $in => $w)
    if (($g = I18n::chain($in)) !== $w)
        $bad[] = "chain $in = " . json_encode($g);
same([], $bad, 'Normalize, Match, Direction, Base, Parent and chain as the reference implementation tests them');

// MyPHP's own strings: the languages they are in, formatted messages, what an app adds.
same(
    ['myphp', 'myphp'],
    [L10n::CATALOG_NAMESPACE, L10n::catalog()->namespace()],
    'the public constant and the library retain the myphp namespace',
);
same(
    [
        'en',
        'ar',
        'ca',
        'cs',
        'da',
        'de',
        'el',
        'es',
        'fi',
        'fr',
        'he',
        'hi',
        'hr',
        'hu',
        'id',
        'it',
        'ja',
        'ko',
        'ms',
        'nb',
        'nl',
        'pl',
        'pt-BR',
        'pt-PT',
        'ro',
        'ru',
        'sk',
        'sv',
        'th',
        'tr',
        'uk',
        'vi',
        'zh-Hans',
        'zh-Hant',
    ],
    L10n::languages(),
    'the languages of the catalogs',
);
same(
    ['尋找', '3 of 12', '移除php', 'Search', '[Šéåŕçĥ one]'],
    [
        L10n::in('zh-TW')->get('find'),
        L10n::in('en')->get('matches', ['current' => 3, 'total' => 12]),
        L10n::in('zh-Hans')->get('removeToken', ['token' => 'php']),
        L10n::in('bg')->get('search'),
        L10n::in('en-XA')->get('search'),
    ],
    'a reader of zh-TW gets zh-Hant, of Bulgarian English, of en-XA English transformed',
);
same(
    ['Rechercher', 'Volume: 5', 'Ficheiro', 'Arquivo', 'Avbryt', 'ביטול', 'Cancelar'],
    [
        L10n::in('fr-CA')->get('search'),
        L10n::in('fr')->get('iinaMenuVolume', ['volume' => 5]),
        L10n::in('pt-AO')->get('menuFile'),
        L10n::in('pt')->get('menuFile'),
        L10n::in('no')->get('cancel'),
        L10n::in('iw')->get('cancel'),
        L10n::in('es-MX')->get('cancel'),
    ],
    'a language that has the strings of every app but not the player\'s says those in English; Portuguese outside Brazil is Portugal\'s, Norwegian Bokmål, Hebrew by its old code',
);
// Every language has the strings English, Chinese and Japanese share with it, each a message that formats with its placeholders and, where it counts, with exactly its language's plural categories.
$strings = fn(string $tag): array => array_filter(
    json_decode(file_get_contents(__DIR__ . "/../src/l10n/$tag.json"), true, 16, JSON_THROW_ON_ERROR),
    fn(string $k) => $k[0] !== '@',
    ARRAY_FILTER_USE_KEY,
);
$english = json_decode(file_get_contents(__DIR__ . '/../src/l10n/en.json'), true, 16, JSON_THROW_ON_ERROR);
$shared = array_keys($strings('de'));
$bad = [];
foreach (L10n::languages() as $tag) {
    $own = $strings($tag);
    if (array_diff($shared, array_keys($own)) !== [] || array_diff(array_keys($own), array_keys($english)) !== []) {
        $bad[] = "$tag: its keys";
        continue;
    }
    // The romance languages' "many" is for a million written compactly, which no string here counts to.
    $categories = array_values(array_diff(
        array_map(fn(Plural $c) => strtolower($c->name), I18n::pluralCategories($tag)),
        in_array(I18n::base($tag), ['ca', 'es', 'fr', 'it', 'pt'], true) ? ['many'] : [],
    ));
    sort($categories);
    foreach ($shared as $key) {
        $args = array_map(fn(array $p) => (
            ($p['type'] ?? '') === 'int' ? 3 : (($p['type'] ?? '') === 'double' ? 0.5 : 'X')
        ), $english["@$key"]['placeholders'] ?? []);
        $said = Message::parse($own[$key])->format($tag, $args);
        if (trim($said) === '' || str_contains($said, '{')) {
            $bad[] = "$tag: $key says \"$said\"";
        }
        if (preg_match('/^\{\w+, plural,(.*)\}$/su', $own[$key], $m) === 1) {
            preg_match_all('/(?:^|\s)(zero|one|two|few|many|other) \{/u', $m[1], $have);
            sort($have[1]);
            if ($have[1] !== $categories) {
                $bad[] = "$tag: $key has the plural categories " . implode(' ', $have[1]);
            }
        }
    }
}
same([242, []], [count($shared), $bad], 'the strings every language has, and their messages');
try {
    L10n::in('en')->get('noSuchString');
    check(false, 'a string MyPHP has not');
} catch (\RuntimeException) {
    check(true, 'a key MyPHP has no string of throws');
}
$tmp = sys_get_temp_dir() . '/myphp-l10n-' . getmypid();
@mkdir($tmp);
file_put_contents("$tmp/en.json", '{"title": "Notes"}');
file_put_contents("$tmp/bg.json", '{"title": "Бележки", "myphp.search": "Търсене"}');
Catalog::resetRegistry();
I18n::register($app = new Catalog($tmp, 'en'));
same(
    ['Търсене', 'Find', ['en', 'bg']],
    [L10n::in('bg')->get('search'), L10n::in('bg')->get('find'), I18n::languages()],
    'an app\'s catalog translates a string; the rest stay English',
);
Catalog::resetRegistry();
unlink("$tmp/en.json");
unlink("$tmp/bg.json");
rmdir($tmp);

// The locale model without an app: English alone, then the languages the app is written in, the one it chose, the listeners.
same(
    ['en', ['en'], [], '', 0],
    [App::locale(), App::languages(), App::preferredLanguages(), App::region()->locale, App::region()->hourCycle],
    'without an app: English, no preferred languages, the zero region',
);
$heard = [];
$off = App::onLocaleChanged(function (string $l) use (&$heard) {
    $heard[] = $l;
});
App::setLanguages('en', 'zh-Hans', 'zh-Hant');
App::setLocale('zh-TW');
same(
    ['zh-Hant', ['zh-Hant']],
    [App::locale(), $heard],
    'setLocale picks the language written in that matches, and tells',
);
App::setLocale('fr');
same('en', App::locale(), 'a language the app is not written in: its own');
try {
    App::setLocale('!!');
    check(false, 'a tag that names no language');
} catch (\RuntimeException $e) {
    check(true, 'a tag that names no language is refused');
}
$off();
App::setLocale('zh-Hans');
same(['zh-Hant', 'en'], $heard, 'the listener stopped hears no more');

// The controls in zh-Hans: the date as 2026/10/16, the calendar's title and weekdays, the time in 24 hours.
$date = new \DateTimeImmutable('2026-10-16 09:30');
$n = [];
$h = new Headless(
    function (Context $c) use (&$n, &$date) {
        $c->column(0, 8);
        $n['d'] = $c->dateInput($date);
        $n['t'] = $c->timeInput($date);
        $n['c'] = $c->calendar($date);
        $c->end();
    },
    400,
    500,
);
$h->frame();
same('2026/10/16', $n['d']->kids[0]->plainText(), 'the date input in zh-Hans');
same(
    ['09', ':', '30'],
    [
        $n['t']->kids[0]->kids[0]->plainText(),
        $n['t']->kids[1]->kids[0]->text,
        $n['t']->kids[2]->kids[0]->plainText(),
    ] /* the digits laid out as rich text, tabular */,
    '24 hours: two digits, no half of the day',
);
same(2, count(array_filter($n['t']->kids, fn($k) => $k->focusable)), 'two segments');
same(
    ['2026年10月', '周一', '周日'],
    [
        $n['c']->kids[0]->kids[1]->kids[0]->text,
        $n['c']->kids[1]->kids[0]->kids[0]->text,
        $n['c']->kids[1]->kids[6]->kids[0]->text,
    ],
    'the calendar\'s title and weekdays, Monday first',
);
same(
    '搜索',
    (function () {
        $n = null;
        $h = new Headless(
            function (Context $c) use (&$n) {
                $n = $c->searchField(new \MyPHP\UI\TextState());
            },
            300,
            100,
        );
        $h->frame();
        return $n->text;
    })(),
    'a search field\'s placeholder',
);
App::setLocale('');
App::setLanguages();
same('en', App::locale(), 'back to English');
// A language asked for before the app runs is English, the saved one and the user's not read yet; when the app starts with
// another, what was said in English hears of it (a menu bar set before App::run builds itself again).
App::setLanguages('en', 'zh-Hans');
same('en', App::locale(), 'before the app runs: its own language');
$heard = [];
$off = App::onLocaleChanged(function (string $l) use (&$heard) {
    $heard[] = $l;
});
new \ReflectionProperty(\MyPHP\Locales::class, 'chosen')->setValue(null, false);
putenv('MYPHP_LOCALE=zh-Hans');
\MyPHP\Locales::start();
putenv('MYPHP_LOCALE');
same(
    ['zh-Hans', ['zh-Hans']],
    [App::locale(), $heard],
    'the language the app starts in is told to those who asked before',
);
$off();
new \ReflectionProperty(\MyPHP\Locales::class, 'chosen')->setValue(null, false);
\MyPHP\Locales::start();
App::setLanguages();
same('en', App::locale(), 'and back to English');
