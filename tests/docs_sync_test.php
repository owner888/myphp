<?php

// Enforces AGENTS.md Rule 17 ("Every feature change updates both GitHub and smart-book docs"):
// 1. No public-facing docs in `docs/` or `README.md` regress to "PHP 8.3" requirements.
// 2. When the sibling `agc-server` (formerly `smart-book`) checkout exists,
//    every public markdown guide matches its app/Views/myphp/docs/ byte-for-byte,
//    and its zh-cn/ has all core Chinese translations. The internal records (the
//    architecture notebook, the development log, the browser roadmap, the manual
//    checks) are repository-only: not on the website, and no public guide links them.
//    The public native-architecture guide replaces the notebook online.
declare(strict_types=1);

namespace MyPHP\Tests;

$root = dirname(__DIR__);
$docsDir = "$root/docs";
// The repository's own engineering records, not guides for people who use MyPHP (AGENTS.md Rule 17).
$internal = [
    'architecture.md',
    'development-log.md',
    'browser-roadmap.md',
    'manual-checks.md',
    'cef-codecs-build.md',
    'device-performance-handoff.md',
];

// 1. Check that no public user-facing doc regresses to "Install PHP 8.3" or "PHP ≥ 8.3"
$readme = (string) file_get_contents("$root/README.md");
check(!str_contains($readme, 'PHP ≥ 8.3'), 'README.md does not advertise PHP ≥ 8.3');

$gs = (string) file_get_contents("$docsDir/getting-started.md");
check(!str_contains($gs, 'Install PHP 8.3'), 'docs/getting-started.md does not advertise PHP 8.3');

$cli = (string) file_get_contents("$docsDir/cli.md");
check(!str_contains($cli, 'PHP 8.3 or'), 'docs/cli.md does not advertise PHP 8.3');

// 2. Check that bundled skill matches ~/.claude/skills/myphp-app/SKILL.md when present
$home = getenv('HOME') ?: getenv('USERPROFILE') ?: '';
$claudeSkill = "$home/.claude/skills/myphp-app/SKILL.md";
if ($home !== '' && is_file($claudeSkill)) {
    same(
        file_get_contents("$root/bin/skills/myphp-app/SKILL.md"),
        file_get_contents($claudeSkill),
        'bin/skills/myphp-app/SKILL.md is synced with ~/.claude/skills/myphp-app/SKILL.md',
    );
}

// 3. Check that GitHub's public guides and AGC Server's docs are in sync when the sibling repo is present.
$sbDocs = dirname($root) . '/agc-server/app/Views/myphp/docs';
if (!is_dir($sbDocs)) {
    $sbDocs = dirname($root) . '/smart-book/app/Views/myphp/docs';
}
if (is_dir($sbDocs)) {
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($docsDir, \FilesystemIterator::SKIP_DOTS));
    $outOfSync = [];
    foreach ($it as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'md') {
            continue;
        }
        $rel = substr($file->getPathname(), strlen($docsDir) + 1);
        if (in_array($rel, $internal, true)) {
            continue;
        }
        $published = $rel === 'native-architecture.md' ? 'architecture.md' : $rel;
        $target = "$sbDocs/$published";
        if (!is_file($target) || file_get_contents($file->getPathname()) !== file_get_contents($target)) {
            $outOfSync[] = $rel;
        }
    }
    same([], $outOfSync, 'All public guides are synced with AGC Server app/Views/myphp/docs/');
    check(
        is_file("$docsDir/native-architecture.md"),
        'Current native architecture guide exists alongside the historical engineering notebook',
    );

    // Verify every user-facing doc (excluding internal manual-checks & upstream-deviations) has a Chinese translation under zh-cn/
    $missingZh = [];
    foreach ($it as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'md') {
            continue;
        }
        $rel = substr($file->getPathname(), strlen($docsDir) + 1);
        if (in_array($rel, $internal, true)) {
            continue;
        }
        $published = $rel === 'native-architecture.md' ? 'architecture.md' : $rel;
        if (!is_file("$sbDocs/zh-cn/$published")) {
            $missingZh[] = $rel;
        }
    }
    same(
        [],
        $missingZh,
        'Every user-facing doc in docs/ has a matching Chinese translation in AGC Server app/Views/myphp/docs/zh-cn/',
    );

    // The internal records are not on the website, in either language, and no page there links to one.
    $records = array_values(array_filter($internal, static fn(string $r): bool => $r !== 'architecture.md')); // the website's architecture.md is the public guide
    $published = array_values(array_filter(
        $records,
        static fn(string $r): bool => is_file("$sbDocs/$r") || is_file("$sbDocs/zh-cn/$r"),
    ));
    same([], $published, 'No internal record is published in AGC Server app/Views/myphp/docs/');
    $linking = [];
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
        $sbDocs,
        \FilesystemIterator::SKIP_DOTS,
    )) as $page) {
        if ($page->getExtension() !== 'md') {
            continue;
        }
        $text = (string) file_get_contents($page->getPathname());
        foreach ($records as $r) {
            if (preg_match('~\]\((?:\.\./)*' . preg_quote($r, '~') . '[)#]~', $text)) {
                $linking[] = substr($page->getPathname(), strlen($sbDocs) + 1) . " → $r";
            }
        }
    }
    same([], $linking, 'No website page links to an internal record');
}
