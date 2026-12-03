<?php

namespace Statikbe\FilamentSolaris\Testing;

/**
 * Resets the DictationFieldActionFake after each test, and fails the test when a test-setup
 * mistake was noticed (e.g. an exhausted fakeEach() queue, or an AI call from
 * a class without a fake).
 *
 * Laravel's and Testbench's test cases call `tearDown<TraitName>()` for every
 * trait a test uses, while the application still exists (PHPUnit 11 and 12, Pest).
 */
trait WithDictationFieldActionFake
{
    protected function tearDownWithDictationFieldActionFake(): void
    {
        DictationFieldActionFake::reset();
    }
}
