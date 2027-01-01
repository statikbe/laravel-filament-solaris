<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Laravel\Ai\Events\PromptingAgent;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Prompts\Presets\ClassificationPreset;
use Statikbe\FilamentSolaris\Prompts\Presets\GenerationPreset;
use Statikbe\FilamentSolaris\Prompts\Presets\SummaryPreset;
use Statikbe\FilamentSolaris\Prompts\Presets\TranslationPreset;
use Statikbe\FilamentSolaris\Support\GenerationOptions;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

/* Spec 75: presets on AiGenerateAction and AiGenerator. */

enum PresetLanguage: string
{
    case French = 'fr';
}

const PER_RECORD = 'Apply this to each record separately.';

beforeEach(function () {
    Sleep::fake();

    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->text('description')->nullable();
        $table->timestamps();
    });

    if (! Schema::hasTable('job_batches')) {
        foreach (glob(dirname(__DIR__, 3).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }

    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', config('database.default'));

    $this->calls = [];
    Event::listen(PromptingAgent::class, function (PromptingAgent $event): void {
        $this->calls[] = $event->prompt;
    });
});

afterEach(function () {
    AiGeneratorFake::reset();
    AiGenerateActionFake::reset();
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function presetGenerator(object $rows): AiGenerator
{
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'a'], ['_index' => 1, 'name' => 'b']], 'failed' => []]);

    return AiGenerator::make()->forModel(SeedCategory::class)->only(['name'])->inputRows($rows)->resultsTo(Create::records())
        ->preset(SummaryPreset::make()->maxWords(7)->tone('dry'));
}

function presetRows(): object
{
    return Rows::from([['name' => 'Alpha'], ['name' => 'Beta']])->userInput(['focus' => 'farm animals']);
}

it('gives the instruction once, next to the records and the user input', function (string $method) {
    presetGenerator(presetRows())->{$method}();

    $prompt = test()->calls[0]->prompt;

    expect(substr_count($prompt, 'in at most 7 words. Use a dry tone.'))->toBe(1)
        ->and(substr_count($prompt, PER_RECORD))->toBe(1)
        ->and(substr_count($prompt, 'Alpha'))->toBe(1)
        ->and(substr_count($prompt, 'farm animals'))->toBe(1)
        ->and($prompt)->not->toContain('Source Data');
})->with(['runInline', 'runQueued', 'stageInline', 'stageQueued']);

it('works without source rows, and for a call per row', function (Closure $rows, ?string $extra, bool $many) {
    presetGenerator($rows())->runInline();

    expect(test()->calls[0]->prompt)->toContain('in at most 7 words')->toContain($extra)
        ->and(str_contains(test()->calls[0]->prompt, PER_RECORD))->toBe($many);
})->with([
    'a number of rows' => [fn () => Rows::generate(3), 'Generate 3 records.', true],
    'extracted rows' => [fn () => Rows::extract(), 'for every record found in the input', true],
    'a call per row' => [fn () => Rows::from([['name' => 'Alpha']])->onePerCall(), '## Record', false],
]);

it('works for a single call, headless and on the action', function () {
    AiGenerator::fake(['x' => 'ok']);
    AiGenerator::make()->schema(fn ($s) => ['x' => $s->string()])->preset(ClassificationPreset::make()->context('a tech blog'))->runInline();

    SolarisAgent::fake([['x' => 'ok']]);
    AiGenerateAction::make('test')->preset(SummaryPreset::make()->maxWords(7))->outputSchema(fn ($s) => ['x' => $s->string()])
        ->handleUsing(fn () => null)->execute(['focus' => 'animals']);

    expect(test()->calls[0]->prompt)->toContain('This content is from a tech blog.')->not->toContain(PER_RECORD)
        ->and(test()->calls[1]->prompt)->toContain('at most 7 words')->toContain('"focus": "animals"')->not->toContain(PER_RECORD)
        // From the preset's user input: it stands in the user context already.
        ->and(substr_count(test()->calls[1]->prompt, 'animals'))->toBe(1);
});

it('gives no language by itself, unlike on a form', function () {
    app()->setLocale('nl');
    presetGenerator(presetRows())->runInline();

    expect(test()->calls[0]->prompt)->not->toContain('Respond in')
        ->and(SummaryPreset::make()->build('', [], [], locale: 'nl'))->toContain('Respond in');
});

it('runs the batches of an action', function () {
    SolarisAgent::fake([['records' => [['_index' => 0, 'name' => 'A!'], ['_index' => 1, 'name' => 'B!']], 'failed' => []]]);

    AiGenerateAction::make('test')->forModel(SeedCategory::class)->only(['name'])
        ->sourceRecords([['name' => 'Alpha'], ['name' => 'Beta']])
        ->prompt('Not this.')->preset(SummaryPreset::make()->maxWords(7)->provider('openai', 'small')->maxTokens(99))
        ->createRecords()->execute();

    expect(SeedCategory::query()->pluck('name')->all())->toBe(['A!', 'B!'])
        ->and(test()->calls[0]->prompt)->toContain('at most 7 words')->not->toContain('Not this.')
        ->and(test()->calls[0]->model)->toBe('small');
});

it('uses the last one set', function () {
    AiGenerator::fake(['x' => 'ok']);
    $generator = fn (): AiGenerator => AiGenerator::make()->schema(fn ($s) => ['x' => $s->string()]);
    $generator()->prompt('Plain.')->preset(SummaryPreset::make())->runInline();
    $generator()->preset(SummaryPreset::make()->provider('openai', 'small'))->prompt('Plain.')->provider('anthropic', 'own')->runInline();

    expect(test()->calls[0]->prompt)->toContain('Summarize')->not->toContain('Plain.')
        ->and(test()->calls[1]->prompt)->toBe('Plain.')
        ->and(test()->calls[1]->model)->toBe('own');
});

it('evaluates a closure on a preset once per run, and stores its text for the review', function () {
    $times = 0;
    $generator = presetGenerator(presetRows())->preset(ClassificationPreset::make()->context(function () use (&$times): string {
        $times++;

        return 'version '.$times;
    }));

    $run = $generator->stageInline();
    $rebuilt = AiGenerator::fromStagedRun(SolarisBatchRun::query()->findOrFail($run->id));
    $text = (new ReflectionMethod($rebuilt, 'storablePrompt'))->invoke($rebuilt);

    expect($times)->toBe(1)->and($text)->toContain('This content is from version 1.')->toContain(PER_RECORD);
});

it('goes on in a review with the text of the staging, whatever the preset says now', function () {
    $stage = fn (string $context, array $input = []): AiGenerator => presetGenerator(Rows::from($input === [] ? [] : [['name' => 'Alpha'], ['name' => 'Beta']])->userInput($input))
        ->preset(ClassificationPreset::make()->context($context));
    $run = $stage('the first', ['a' => 'b'])->stageInline();
    $run->stagedRecords()->first()->update(['draft_comment' => 'Shorter.']);

    AiGenerator::fake(['records' => [], 'failed' => []]);
    $stage('the second')->refine($run->refresh(), 'Shorter.');

    expect(test()->calls)->toHaveCount(2)
        ->and((string) test()->calls[1]->agent->instructions())->toContain('from the first.')->not->toContain('the second');
});

it('takes the user input of the run when a review cannot read the text back', function () {
    $generator = fn (array $input): AiGenerator => presetGenerator(Rows::from($input === [] ? [] : [['name' => 'Alpha'], ['name' => 'Beta']])->userInput($input))
        ->preset(TranslationPreset::make()->language('nl'));
    $run = $generator(['language' => 'fr'])->stageInline();
    $run->update(['meta' => [...$run->meta, 'review' => [...$run->meta['review'], 'config' => null]]]);
    $run->stagedRecords()->first()->update(['draft_comment' => 'Shorter.']);

    AiGenerator::fake(['records' => [], 'failed' => []]);
    $generator([])->refine($run->refresh(), 'Shorter.');

    expect((string) test()->calls[1]->agent->instructions())->toContain('into French')->not->toContain('into Dutch');
});

it('renders the preset again for the next run of the same generator', function () {
    AiGenerator::fake(['x' => 'ok']);
    $context = 'one';
    $generator = AiGenerator::make()->schema(fn ($s) => ['x' => $s->string()])->preset(ClassificationPreset::make()->context(function () use (&$context): string {
        return $context;
    }));
    $generator->runInline();
    $context = 'two';
    $generator->runInline();

    expect(test()->calls[0]->prompt)->toContain('from one.')->and(test()->calls[1]->prompt)->toContain('from two.');
});

it('leaves no run behind when the preset cannot be rendered', function (string $method, array $options) {
    $generator = presetGenerator(presetRows())->preset(TranslationPreset::make());

    expect(fn () => $generator->{$method}(...$options))->toThrow(RuntimeException::class, 'requires a target language')
        ->and(SolarisBatchRun::query()->count())->toBe(0);
})->with([['runInline', [Inline::make()->track()]], ['runQueued', []], ['stageInline', []], ['stageQueued', []]]);

it('lets its own settings win over the preset, that over the config', function () {
    config()->set('filament-solaris.ai.default_provider', 'groq');
    config()->set('filament-solaris.ai.default_model', 'default');
    config()->set('filament-solaris.preset_providers', [SummaryPreset::class => ['provider' => 'mistral', 'model' => 'config', 'timeout' => 11, 'temperature' => 0.1, 'max_tokens' => 10]]);

    $settings = function (AiGenerator $generator): array {
        $get = fn (string $method): mixed => (new ReflectionMethod($generator, $method))->invoke($generator);
        $options = $get('callOptions');

        return [$get('resolveProvider'), $get('resolveModel'), $get('resolveTimeout'), $options->temperature, $options->maxTokens];
    };
    $preset = SummaryPreset::make()->provider('openai', 'preset')->temperature(0.2);

    expect($settings(AiGenerator::make()->preset(SummaryPreset::make())))->toBe(['mistral', 'config', 11, 0.1, 10])
        ->and($settings(AiGenerator::make()->preset($preset)))->toBe(['openai', 'preset', 11, 0.2, 10])
        // A model of its own is not mixed in with a provider of the preset.
        ->and($settings(AiGenerator::make()->preset($preset)->provider('anthropic', 'own')->timeout(5)->options(new GenerationOptions(maxTokens: 1))))->toBe(['anthropic', 'own', 5, 0.2, 1])
        ->and($settings(AiGenerator::make()->preset(ClassificationPreset::make())))->toBe(['groq', 'default', null, null, null]);
});

it('resolves the settings of a preset the same on both actions', function (string $action) {
    config()->set('filament-solaris.preset_providers', [SummaryPreset::class => ['provider' => 'mistral', 'model' => 'config', 'timeout' => 11]]);
    $get = fn (object $action, string $method): mixed => (new ReflectionMethod($action, $method))->invoke($action);

    $plain = $action::make('a')->preset(SummaryPreset::make());
    $own = $action::make('a')->preset(SummaryPreset::make()->provider('openai', 'preset'))->timeout(5);

    expect($get($plain, 'resolveProviderAndModel'))->toBe(['provider' => 'mistral', 'model' => 'config'])
        ->and($get($plain, 'resolveTimeout'))->toBe(11)
        ->and($get($own, 'resolveProviderAndModel'))->toBe(['provider' => 'openai', 'model' => 'preset'])
        ->and($get($own, 'resolveTimeout'))->toBe(5);
})->with([[AiGenerateAction::class], [AiFormAction::class]]);

it('translates into the language the user picked, and else into that of the preset', function () {
    $preset = TranslationPreset::make()->language('nl');

    expect($preset->build('', ['body' => 'x'], [], userInput: ['language' => 'fr']))->toContain('into French')->not->toContain('into Dutch')
        ->and($preset->build('', ['body' => 'x'], [], userInput: ['language' => '']))->toContain('into Dutch')
        // A select with an enum.
        ->and($preset->renderInstruction(['language' => PresetLanguage::French]))->toContain('into French')
        ->and($preset->renderInstruction(['language' => ['fr']]))->toContain('into Dutch')
        // The choice of one run doesn't stay for the next.
        ->and($preset->renderInstruction(['language' => 'fr']))->toContain('into French')
        ->and($preset->renderInstruction())->toContain('into Dutch')
        ->and(TranslationPreset::make()->renderInstruction(['language' => 'fr']))->toContain('into French')
        ->and(fn () => TranslationPreset::make()->renderInstruction())->toThrow(RuntimeException::class, 'requires a target language');
});

it('renders every preset without source data', function (string $preset) {
    expect($preset::make()->renderInstruction())->not->toBe('')->not->toContain('Source Data')->not->toContain('User Instructions');
})->with([SummaryPreset::class, ClassificationPreset::class, GenerationPreset::class]);
