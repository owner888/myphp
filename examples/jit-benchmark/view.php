<?php

declare(strict_types=1);

return fn() => Form()(
    Section(header: 'Runtime')(
        LabeledContent('PHP', PHP_VERSION),
        LabeledContent(
            'OPcache',
            $this->report === []
                ? 'Not measured'
                : (
                    $this->report['after']['opcache']
                        ? 'On'
                        : ($this->report['after']['opcache_loaded'] ? 'Off' : 'Unavailable')
                ),
        ),
        LabeledContent(
            'Script cached',
            $this->report === [] ? 'Not measured' : ($this->report['after']['script_cached'] ? 'Yes' : 'No'),
        ),
        LabeledContent(
            'JIT',
            $this->report === []
                ? 'Not measured'
                : (
                    $this->report['after']['jit'] === null
                        ? 'Not reported'
                        : ($this->report['after']['jit']['on'] ? 'On' : 'Off')
                ),
        ),
        Button('Run Benchmark', action: fn() => $this->run())->buttonStyle(ButtonStyle::borderedProminent),
        Button($this->monitoring ? 'Stop Monitor' : 'Start Monitor (30s)', action: fn() => $this->toggleMonitor()),
        $this->error === '' ? null : Text(verbatim: $this->error),
    ),
    $this->sample === []
        ? null
        : Section(header: 'Long-running monitor')(
            LabeledContent('Samples', (string) $this->samples),
            LabeledContent('Elapsed', sprintf('%.0f s', $this->sample['elapsed_s'])),
            LabeledContent('PHP heap', sprintf('%.2f MiB', $this->sample['heap_bytes'] / 1048576)),
            LabeledContent(
                'JIT free',
                isset($this->sample['jit']['buffer_free'])
                    ? sprintf('%.2f MiB', $this->sample['jit']['buffer_free'] / 1048576)
                    : '—',
            ),
            LabeledContent('Total median', sprintf('%.3f ms', $this->sample['median_total_ms'])),
        ),
    $this->report === []
        ? null
        : Section(header: 'Median of five rounds (ms)')(
            Each($this->report['rows'], id: 'id')(fn(array $row) => LabeledContent($row['id'], sprintf(
                '%.3f',
                $row['median_ms'],
            ))),
        ),
);
