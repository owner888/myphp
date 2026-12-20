<?php

// Compare the actual source-texel coefficients, not just the sum. A half-size destination
// starts between texel centres, so pairing the original Gaussian taps directly would be wrong.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\D3dShader;
use MyPHP\Native\GlShader;
use MyPHP\Native\Metal;

(function (): void {
    foreach ([0.125, 0.5, 1.0, 1.25, 2.94, 4.0, 9.5, 15.0] as $sigma) {
        $radius = (int) ceil(3 * $sigma);
        $g = static fn(int $i): float => exp((-$i * $i) / (2 * $sigma * $sigma));
        foreach ([0.0, 0.5] as $phase) {
            $original = $paired = array_fill(0, (2 * $radius) + 4, 0.0);
            $sample = static function (array &$dest, float $at, float $weight) use ($phase, $radius): void {
                $u = $radius + 1 + $at + $phase;
                $i = (int) floor($u);
                $dest[$i] += $weight * (1 - ($u - $i));
                $dest[$i + 1] += $weight * ($u - $i);
            };
            for ($i = -$radius; $i <= $radius; ++$i) {
                $sample($original, $i, $g($i));
            }
            $prev = 0.0;
            $reads = 0;
            for ($i = $radius; $i > 0; $i -= 2) {
                $outer = $phase ? ($prev + $g($i)) / 2 : $g($i);
                $inner = $phase ? ($g($i) + $g($i - 1)) / 2 : ($i === 1 ? 0.5 : $g($i - 1));
                $weight = $outer + $inner;
                $offset = $i + $phase - ($inner / $weight);
                $sample($paired, $offset, $weight);
                $sample($paired, -$offset, $weight);
                $reads += 2;
                $prev = $g($i - 1);
            }
            if (($radius % 2) === 0) {
                $sample($paired, 0, $phase ? 1 + $prev : 1);
                ++$reads;
            }
            $error = max(array_map(static fn($a, $b) => abs($a - $b), $original, $paired));
            check(
                $error < 1e-12 && $reads === ($radius + 1),
                "sigma $sigma, phase $phase: $reads reads instead of " . ((2 * $radius) + 1) . ", max error $error",
            );
        }
    }

    // As in gradient_test, make a backend changing the weight formula alone visible to headless CI.
    $metal = new \ReflectionClassConstant(Metal::class, 'SHADER')->getValue();
    $kernels = [];
    foreach ([$metal, GlShader::BLUR_FRAGMENT, D3dShader::BLUR] as $shader) {
        check(
            str_contains($shader, 'if (halfStep && size.x != 2.0 * '),
            'preserve the varying sample phase of odd-width downsampling',
        );
        preg_match('/float prev = 0\.0;.*?(?:float2|vec2) d = stepUV \* offset;/s', $shader, $m);
        $kernels[] = str_replace('vec2', 'float2', $m[0] ?? '');
    }
    check(
        $kernels[0] !== '' && count(array_unique($kernels)) === 1,
        'Metal, GL and D3D use the same pair weights and offsets',
    );
})();
