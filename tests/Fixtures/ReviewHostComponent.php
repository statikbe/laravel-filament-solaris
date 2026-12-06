<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Livewire\Component;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Livewire\Concerns\HostsStagedReview;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;

/**
 * A page-like Livewire host of the review component (spec 59): it rebuilds
 * the generator that staged the run on every request.
 */
class ReviewHostComponent extends Component
{
    use HostsStagedReview;

    public string $runId;

    public static function generator(): AiGenerator
    {
        return AiGenerator::make()
            ->prompt('Describe the categories.')
            ->forModel(SeedCategory::class)
            ->only(['name', 'description'])
            ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c'], ['name' => 'd']])->perCall(10))
            ->resultsTo(Create::records());
    }

    public function mount(string $runId): void
    {
        $this->runId = $runId;
    }

    protected function stagedReviewGenerator(SolarisBatchRun $run): AiGenerator
    {
        return static::generator();
    }

    public function render(): string
    {
        return '<div>@livewire(\'filament-solaris.review-staged-run\', [\'runId\' => $runId])</div>';
    }
}
