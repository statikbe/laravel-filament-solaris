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

    /** Build the generator with ->forUser(the run's owner). */
    public static bool $forRunOwner = false;

    /** How many times the host built a generator. */
    public static int $built = 0;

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
        $this->openStagedReview($runId);
    }

    protected function stagedReviewGenerator(SolarisBatchRun $run): AiGenerator
    {
        static::$built++;

        $generator = static::generator();

        // A careless host acting as the run's owner — must not bypass the host's own owner check.
        return static::$forRunOwner ? $generator->forUser($run->getUser()) : $generator;
    }

    public function render(): string
    {
        // The review component itself is tested on its own; embedding it here would
        // make every host test depend on the child's mount (and its owner check).
        return '<div></div>';
    }
}
