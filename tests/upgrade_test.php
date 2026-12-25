<?php

// myphp upgrade, as flutter upgrade: MyPHP brought to its latest release the way it was installed (bin/myphp's
// upgrade()). Test the command against an isolated global installation with no network or real Composer writes.
declare(strict_types=1);

namespace MyPHP\Tests;

$bin = (string) file_get_contents(dirname(__DIR__) . '/bin/myphp');
check(str_contains($bin, "'upgrade' => upgrade(\$args),"), 'myphp upgrade is a command');
check(preg_match('/^\tupgrade \[--check\]\s+upgrade MyPHP to its latest release/m', $bin) === 1, 'myphp help lists it');
check(
    str_contains($bin, "'https://api.github.com/repos/owner888/myphp/releases/latest'"),
    'the latest release is GitHub\'s latest, prereleases left out',
);
$composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true);
same(
    ['bin/myphp'],
    $composer['bin'] ?? null,
    'composer.json declares bin/myphp: Composer\'s global install (install.sh\'s) puts myphp in its bin',
);
check(
    str_contains($bin, "Cmd::output(['git', '-C', \$root, 'status', '--porcelain'])")
    && str_contains($bin, "'pull', '--ff-only'"),
    'a checkout pulls, never over changes of yours',
);
check(
    str_contains($bin, "['composer', 'global', 'update', 'owner888/myphp']")
    && str_contains($bin, "['composer', 'global', 'require', \"owner888/myphp:^\$major.0\"]"),
    'only a major upgrade needs a new Composer requirement',
);
check(
    str_contains(
        $bin,
        "fail(\"MyPHP here is a project's dependency (\$root): in that project, composer update owner888/myphp\")",
    ),
    'a project\'s dependency is the project\'s to update',
);
check(str_contains($bin, "\$section('MyPHP', ["), 'myphp doctor says when a newer MyPHP is out');
check(
    str_contains((string) file_get_contents(dirname(__DIR__) . '/docs/cli.md'), '## myphp upgrade'),
    'docs/cli.md has myphp upgrade',
);
check(
    !str_contains($bin, "sh(['git', '-C', \$root, 'pull'"),
    'git pull captures output instead of printing duplicate raw git stdout',
);
check(
    str_contains($bin, "trim(\$before) === trim(\$after)"),
    'checkout upgrade distinguishes up-to-date from actual fast-forward',
);

if (PHP_OS_FAMILY !== 'Windows') {
    $tmp = sys_get_temp_dir() . '/myphp-upgrade-' . bin2hex(random_bytes(6));
    $sdk = "$tmp/vendor/owner888/myphp";
    mkdir("$sdk/bin", 0700, true);
    mkdir("$sdk/src");
    mkdir("$sdk/.git"); // Composer --prefer-source must not turn into git pull
    file_put_contents("$sdk/src/autoload.php", "<?php require " . var_export(dirname(__DIR__) . '/src/autoload.php', true) . ';');
    file_put_contents("$tmp/curl", <<<'SH'
#!/bin/sh
printf '{"tag_name":"v%s"}\n' "$RELEASE"
SH);
    file_put_contents("$tmp/composer", <<<'SH'
#!/bin/sh
case "$*" in
  'global config vendor-dir --absolute') echo "$GLOBAL_VENDOR" ;;
  'global update owner888/myphp'|'global require owner888/myphp:^'*)
    echo "$*" >> "$HOME/actions"
    case "$RESULT" in
      unchanged) ;;
      failure) exit 2 ;;
      missing) : > "$ENTRY" ;;
      *) printf "const VERSION = '%s';\r\n" "$RESULT" > "$ENTRY" ;;
    esac ;;
  *) exit 3 ;;
esac
SH);
    chmod("$tmp/curl", 0755);
    chmod("$tmp/composer", 0755);
    $runUpgrade = static function (string $result, string $latest = '2.0.1', bool $global = true, bool $check = false) use ($tmp, $sdk, $bin): array {
        $entry = "$sdk/bin/myphp";
        file_put_contents($entry, preg_replace('/^const VERSION = .*;$/m', "const VERSION = '1.220.0';", $bin, 1));
        file_put_contents("$tmp/actions", '');
        $cmd = [PHP_BINARY, $entry, 'upgrade'];
        if ($check) {
            $cmd[] = '--check';
        }
        $env = [
            'HOME' => $tmp, 'PATH' => $tmp, 'ENTRY' => $entry,
            'GLOBAL_VENDOR' => $global ? "$tmp/vendor" : $tmp,
            'RELEASE' => $latest, 'RESULT' => $result,
        ];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $tmp, $env);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return [proc_close($proc), $out, trim(file_get_contents("$tmp/actions"))];
    };
    try {
        [$code, $out, $actions] = $runUpgrade('unchanged');
        same([1, 'global require owner888/myphp:^2.0'], [$code, $actions], "switch majors but reject a Composer no-op: $out");
        check(
            str_contains($out, 'still at 1.220.0') && str_contains($out, 'why-not owner888/myphp 2.0.1')
            && !str_contains($out, 'upgraded myphp'),
            "report the actual version, not a false success: $out",
        );
        [$code, $out, $actions] = $runUpgrade('3.0.1', '3.1.0');
        same('global require owner888/myphp:^3.0', $actions, 'skip directly to the latest major');
        check($code === 1 && str_contains($out, 'now at 3.0.1') && str_contains($out, 'latest is 3.1.0'), "partial update: $out");
        [$code, $out, $actions] = $runUpgrade('unchanged', '1.221.0');
        same('global update owner888/myphp', $actions, 'within one major leave the existing requirement in place');
        check($code === 1 && str_contains($out, 'why-not owner888/myphp 1.221.0'), "same-major constraint: $out");
        [$code, $out, $actions] = $runUpgrade('2.0.1');
        same('global require owner888/myphp:^2.0', $actions, 'major upgrade runs one targeted global require');
        check($code === 0 && str_contains($out, 'upgraded myphp 1.220.0 to 2.0.1'), "confirmed upgrade: $out");
        [$code, $out] = $runUpgrade('2.0.2');
        check($code === 0 && str_contains($out, 'to 2.0.2'), "report the installed version even if newer than the release check: $out");
        foreach (['missing', 'failure'] as $result) {
            [$code, $out] = $runUpgrade($result);
            check($code === 1 && !str_contains($out, 'upgraded myphp'), "$result cannot report success: $out");
        }
        [$code, $out, $actions] = $runUpgrade('unchanged', '1.220.0');
        same([0, ''], [$code, $actions], "current release needs no Composer write: $out");
        [$code, $out, $actions] = $runUpgrade('unchanged', global: false);
        same([1, '', true], [$code, $actions, str_contains($out, "project's dependency")], "do not upgrade a project dependency: $out");
        [$code, $out, $actions] = $runUpgrade('unchanged', check: true);
        same([0, '', true], [$code, $actions, str_contains($out, '2.0.1 is out')], "--check never installs anything: $out");
    } finally {
        removeTree($tmp);
    }
}
