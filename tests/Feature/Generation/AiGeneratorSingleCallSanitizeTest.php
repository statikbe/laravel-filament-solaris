<?php

use Illuminate\Support\Facades\Log;
use Statikbe\FilamentSolaris\Agents\ConversationalSolarisAgent;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;

it('sanitizes the single-call data and leaves the response raw', function () {
    SolarisAgent::fake([['body' => '<b>Hi</b><script>x</script>']]);

    $result = AiGenerator::make()->prompt('P')->schema(fn ($s) => ['body' => $s->string()])
        ->sanitize(new StripTagsSanitizer)->runInline();

    expect($result->data['body'])->not->toContain('<')
        ->and($result->response->toArray()['body'])->toContain('<script>');
});

it('applies sanitizeField() only to that field', function () {
    SolarisAgent::fake([['a' => '<b>x</b>', 'b' => '<b>y</b>']]);

    $result = AiGenerator::make()->prompt('P')
        ->schema(fn ($s) => ['a' => $s->string(), 'b' => $s->string()])
        ->sanitizeField('a', new StripTagsSanitizer)->runInline();

    expect($result->data['a'])->toBe('x')->and($result->data['b'])->toBe('<b>y</b>');
});

it('sanitizes under AiGenerator::fake() too', function () {
    AiGenerator::fake(['body' => '<b>x</b>']);

    $result = AiGenerator::make()->prompt('P')->schema(fn ($s) => ['body' => $s->string()])
        ->sanitize(new StripTagsSanitizer)->runInline();

    expect($result->data['body'])->toBe('x')
        ->and($result->response->toArray()['body'])->toBe('<b>x</b>');
});

it('accepts a closure sanitizer on a single call', function () {
    SolarisAgent::fake([['body' => 'abc']]);

    $result = AiGenerator::make()->prompt('P')->schema(fn ($s) => ['body' => $s->string()])
        ->sanitize(fn (string $v) => strtoupper($v))->runInline();

    expect($result->data['body'])->toBe('ABC');
});

it('passes non-string values through a string sanitizer', function () {
    AiGenerator::fake(['n' => 3, 'ok' => true, 'tags' => ['<b>a</b>'], 's' => '<i>z</i>']);

    $result = AiGenerator::make()->prompt('P')->schema(fn ($s) => ['body' => $s->string()])
        ->sanitize(new StripTagsSanitizer)->runInline();

    expect($result->data)->toBe(['n' => 3, 'ok' => true, 'tags' => ['<b>a</b>'], 's' => 'z']);
});

it('ignores sanitizeField() for a key the model did not return', function () {
    AiGenerator::fake(['body' => '<b>x</b>']);

    $result = AiGenerator::make()->prompt('P')->schema(fn ($s) => ['body' => $s->string()])
        ->sanitizeField('missing', new StripTagsSanitizer)->runInline();

    expect($result->data)->toBe(['body' => '<b>x</b>']);
});

it('logs the raw response, not the sanitized data', function () {
    config()->set('filament-solaris.prompt_logging.enabled', true);
    config()->set('filament-solaris.prompt_logging.channel', null);

    $messages = [];
    Log::shouldReceive('channel')->with(null)->andReturnSelf();
    Log::shouldReceive('debug')->withArgs(function (string $m, array $c) use (&$messages) {
        $messages[$m] = $c;

        return true;
    });

    AiGenerator::fake(['body' => '<b>x</b>']);

    AiGenerator::make()->prompt('P')->schema(fn ($s) => ['body' => $s->string()])
        ->sanitize(new StripTagsSanitizer)->runInline();

    expect($messages['Filament Solaris — Response']['response']['body'])->toBe('<b>x</b>');
});

it('sanitizes the conversational _message too', function () {
    ConversationalSolarisAgent::fake([['_message' => '<b>Done</b>', 'body' => '<i>x</i>']]);

    $result = AiGenerator::make()->prompt('P')->schema(fn ($s) => ['body' => $s->string()])
        ->conversational()->sanitize(new StripTagsSanitizer)->runInline();

    expect($result->data['_message'])->toBe('Done')
        ->and($result->data['body'])->toBe('x');
});
