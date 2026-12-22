<?php

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

it('sorts website directory and tailscale tables with blank values last', function () {
    if ((new ExecutableFinder)->find('node') === null) {
        $this->markTestSkipped('Needs node.');
    }

    $process = new Process(['node', '--no-warnings', '--test', dirname(__DIR__).'/js/websites-tailscale-sort.test.mjs']);
    $process->setTimeout(120);
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getOutput().$process->getErrorOutput());
});
