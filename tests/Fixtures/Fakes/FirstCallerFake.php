<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures\Fakes;

class FirstCallerFake extends ScriptedFake
{
    public static function callerClass(): string
    {
        return FirstCaller::class;
    }
}
