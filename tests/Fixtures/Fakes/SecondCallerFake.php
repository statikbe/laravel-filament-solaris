<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures\Fakes;

class SecondCallerFake extends ScriptedFake
{
    public static function callerClass(): string
    {
        return SecondCaller::class;
    }
}
