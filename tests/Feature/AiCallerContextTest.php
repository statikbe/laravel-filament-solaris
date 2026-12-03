<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Http\UploadedFile;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Image;
use Laravel\Ai\Transcription;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Actions\DictationFieldAction;
use Statikbe\FilamentSolaris\Actions\ImageGenerationAction;
use Statikbe\FilamentSolaris\Agents\ConversationalSolarisAgent;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\AiCallContext;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Tests\Fixtures\ConversationalFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\CustomGeneratorAiFormAction;
use Statikbe\FilamentSolaris\Tests\Fixtures\CustomGeneratorFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\ImageGenerationFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\ProbeGenerateAction;

// Every AI call runs inside AiCallContext with the concrete calling class
// (spec 58), captured here from inside laravel/ai's own fakes.

beforeEach(function () {
    foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }
    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    Schema::dropIfExists('seed_categories');
    foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

/**
 * A laravel/ai text reply that records the caller of each prompt.
 *
 * @param  array<string, mixed>  $reply
 */
function contextCapturingReply(ArrayObject $callers, array $reply): Closure
{
    return function (string $prompt) use ($callers, $reply): array {
        $callers[] = AiCallContext::current();

        return $reply;
    };
}

it('runs a headless call as the generator', function () {
    $callers = new ArrayObject;
    SolarisAgent::fake(contextCapturingReply($callers, ['title' => 'X']));

    AiGenerator::make()
        ->prompt('p')
        ->schema(fn (JsonSchemaTypeFactory $s) => ['title' => $s->string()])
        ->runInline();

    expect($callers->getArrayCopy())->toBe([AiGenerator::class])
        ->and(AiCallContext::current())->toBeNull();
});

it('runs a headless call with a non-action event source as the generator', function () {
    $callers = new ArrayObject;
    SolarisAgent::fake(contextCapturingReply($callers, ['title' => 'X']));

    AiGenerator::make()
        ->prompt('p')
        ->eventSource('import', 'App\\Services\\Importer')
        ->schema(fn (JsonSchemaTypeFactory $s) => ['title' => $s->string()])
        ->runInline();

    expect($callers->getArrayCopy())->toBe([AiGenerator::class]);
});

it('runs an inline structured batch as the concrete action class', function () {
    $callers = new ArrayObject;
    SolarisAgent::fake(contextCapturingReply($callers, [
        'records' => [['_index' => 0, 'verdict' => 'a'], ['_index' => 1, 'verdict' => 'b']],
        'failed' => [],
    ]));

    AiGenerator::make()
        ->prompt('Check.')
        ->eventSource('probe', ProbeGenerateAction::class)
        ->schema(fn (JsonSchemaTypeFactory $s) => ['verdict' => $s->string()->required()])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Handle::using(fn (RowResult $row) => null))
        ->runInline();

    expect($callers->getArrayCopy())->toBe([ProbeGenerateAction::class]);
});

it('runs an AiGenerateAction single call as its concrete class', function () {
    $callers = new ArrayObject;
    SolarisAgent::fake(contextCapturingReply($callers, ['summary' => 'ok']));

    ProbeGenerateAction::make('summarise')
        ->prompt('Summarise this.')
        ->outputSchema(fn (JsonSchemaTypeFactory $s) => ['summary' => $s->string()])
        ->handleUsing(fn (array $data) => null)
        ->execute();

    expect($callers->getArrayCopy())->toBe([ProbeGenerateAction::class]);
});

it('runs a queued worker call as the action class from the run config', function (string $actionClass, string $expected) {
    $callers = new ArrayObject;
    SolarisAgent::fake(contextCapturingReply($callers, [
        'records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']],
        'failed' => [],
    ]));
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    $config = new BatchRunConfig(...[...get_object_vars(makeRunConfig($run->id)), 'actionClass' => $actionClass]);

    (new ProcessChunkJob($config, 'p', [['_index' => 0, 'name' => 'a']]))->handle();

    expect($callers->getArrayCopy())->toBe([$expected])
        ->and(AiCallContext::current())->toBeNull();
})->with([
    'an action' => [ProbeGenerateAction::class, ProbeGenerateAction::class],
    'a headless run' => [AiGenerator::class, AiGenerator::class],
    'a non-action event source' => ['App\\Actions\\ImportCategories', AiGenerator::class],
]);

it('runs an AiFormAction call as the concrete action class', function () {
    $callers = new ArrayObject;
    SolarisAgent::fake(contextCapturingReply($callers, ['summary' => 'S']));

    Livewire::test(CustomGeneratorFormComponent::class)
        ->fillForm(['title' => 'T', 'body' => 'B'])
        ->callAction('generateCustom')
        ->assertFormSet(['summary' => 'S']);

    expect($callers->getArrayCopy())->toBe([CustomGeneratorAiFormAction::class]);
});

it('runs a refinement turn as the action class', function () {
    if (! Schema::hasTable('agent_conversations')) {
        (require __DIR__.'/../../vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }

    $user = new User;
    $user->id = 1;
    $this->actingAs($user);

    $callers = new ArrayObject;
    ConversationalSolarisAgent::fake(function (string $prompt) use ($callers): array {
        $callers[$prompt] = AiCallContext::current();

        return ['_message' => 'ok', 'summary' => 'S'];
    });

    Livewire::test(ConversationalFormComponent::class)
        ->fillForm(['title' => 'T', 'body' => 'B'])
        ->callAction('generateWithTools')
        ->call('solarisRefinePreview', 'Make it shorter');

    expect($callers)->toHaveCount(2)
        ->and(array_values(array_unique($callers->getArrayCopy())))->toBe([AiFormAction::class])
        ->and($callers['Make it shorter'])->toBe(AiFormAction::class);
});

it('runs image generation as the action class', function () {
    $callers = new ArrayObject;
    Image::fake(function () use ($callers): string {
        $callers[] = AiCallContext::current();

        return base64_encode('png');
    });

    Livewire::test(ImageGenerationFormComponent::class)
        ->callAction('generateImage')
        ->assertHasNoActionErrors();

    expect($callers->getArrayCopy())->toBe([ImageGenerationAction::class]);
});

it('runs a transcription as the action class', function () {
    $callers = new ArrayObject;
    Transcription::fake(function () use ($callers): string {
        $callers[] = AiCallContext::current();

        return 'Hello';
    });

    $action = DictationFieldAction::make('dictate');
    $transcribe = (new ReflectionMethod($action, 'transcribe'))->getClosure($action);

    $text = $transcribe(UploadedFile::fake()->createWithContent('note.webm', 'audio-bytes'));

    expect($text)->toBe('Hello')
        ->and($callers->getArrayCopy())->toBe([DictationFieldAction::class]);
});

it('does not hand the caller to a handler that makes its own AI call', function () {
    $callers = new ArrayObject;
    SolarisAgent::fake(function (string $prompt) use ($callers): array {
        $callers[$prompt] = AiCallContext::current();

        return $prompt === 'inner'
            ? ['answer' => 'x']
            : ['records' => [['_index' => 0, 'verdict' => 'a']], 'failed' => []];
    });
    $inHandler = 'unset';

    AiGenerator::make()
        ->prompt('Check.')
        ->eventSource('probe', ProbeGenerateAction::class)
        ->schema(fn (JsonSchemaTypeFactory $s) => ['verdict' => $s->string()->required()])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(function (RowResult $row) use (&$inHandler): void {
            $inHandler = AiCallContext::current();
            (new SolarisAgent)->prompt('inner');
        }))
        ->runInline();

    expect($inHandler)->toBeNull()
        ->and($callers['inner'])->toBeNull()
        ->and(array_values(array_diff_key($callers->getArrayCopy(), ['inner' => true])))->toBe([ProbeGenerateAction::class]);
});
