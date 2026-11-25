<?php

namespace Statikbe\FilamentSolaris\Generation;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Input of a generator run: rows to enrich (SourceRows) or rows to invent (GeneratedRows).
 */
abstract class Rows
{
    /** @var array<string, mixed> */
    protected array $userInput = [];

    /**
     * A Builder is materialised eagerly with ->get().
     *
     * @param  iterable<mixed>|Builder<Model>  $source
     */
    public static function from(iterable|Builder $source): SourceRows
    {
        return new SourceRows($source instanceof Builder ? $source->get() : $source);
    }

    public static function generate(int $count): GeneratedRows
    {
        return new GeneratedRows($count);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function userInput(array $input): static
    {
        $this->userInput = $input;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getUserInput(): array
    {
        return $this->userInput;
    }
}
