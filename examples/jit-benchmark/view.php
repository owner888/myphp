<?php
declare(strict_types=1);

return fn() => Form()(
    Section(header: 'Runtime')(
        LabeledContent('PHP', PHP_VERSION),
        LabeledContent('OPcache', ($this->report['after']['opcache'] ?? false) ? 'On' : 'Not measured / off'),
        LabeledContent('JIT', ($this->report['after']['jit']['on'] ?? false) ? 'On' : 'Not measured / off'),
        Button('Run Benchmark', action: fn() => $this->run())->buttonStyle(ButtonStyle::borderedProminent),
        $this->error === '' ? null : Text(verbatim: $this->error),
    ),
    $this->report === [] ? null : Section(header: 'Median of five rounds (ms)')(
        Each($this->report['rows'], id: 'id')(fn(array $row) => LabeledContent($row['id'], sprintf('%.3f', $row['median_ms']))),
    ),
);
