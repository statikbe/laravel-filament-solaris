<?php

use Symfony\Component\Process\Process;

// The With…Fake reset traits must fail an app's test on their own, without the
// package's tests/TestCase reset: ResetTraitCase is a plain Testbench test case
// run in a subprocess under PHPUnit (no configuration, so nothing else resets).

function runResetTraitCase(string $test): Process
{
    $root = dirname(__DIR__, 3);

    $process = new Process([
        PHP_BINARY,
        $root.'/vendor/bin/phpunit',
        '--no-configuration',
        '--bootstrap', $root.'/vendor/autoload.php',
        '--filter', '/::'.$test.'$/',
        $root.'/tests/Fixtures/ResetTraits/ResetTraitCase.php',
    ], $root);

    $process->setTimeout(60)->run();

    return $process;
}

it('fails an app test with an exhausted fakeEach() queue through the reset trait', function () {
    $process = runResetTraitCase('test_exhausted_fake_each');

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getOutput())->toContain('Failures: 1')
        ->and($process->getOutput())->toContain('AiGenerator fakeEach queue exhausted');
});

it('fails an app test with an un-faked AI call through the reset trait', function () {
    $process = runResetTraitCase('test_unfaked_generator');

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getOutput())->toContain('Failures: 1')
        ->and($process->getOutput())->toContain('No Solaris fake for Statikbe\FilamentSolaris\Generation\AiGenerator');
});

it('passes an app test that used its fakeEach() queue up exactly', function () {
    $process = runResetTraitCase('test_used_up_fake_each');

    expect($process->getOutput())->toContain('OK (1 test, 1 assertion)')
        ->and($process->getExitCode())->toBe(0);
});
