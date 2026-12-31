<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

/**
 * Stand-in parent for InteractsWithSolarisPreview's unmountAction() override:
 * records the exact arguments it receives.
 */
class UnmountRecordingBase
{
    /** @var array<int, array<int, mixed>> */
    public array $forwarded = [];

    public function unmountAction(bool|string|null $cancelParentActions = null): void
    {
        $this->forwarded[] = func_get_args();
    }
}
