<?php

namespace Statikbe\FilamentSolaris\Generation;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Input of a generator run: rows to enrich (SourceRows), rows to
 * invent (GeneratedRows) or records to read from the input (ExtractedRows).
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
     * Read every record in the input (an attachment, or text in the prompt) when
     * only the input knows how many there are. generate() asks for a fixed number.
     */
    public static function extract(): ExtractedRows
    {
        return new ExtractedRows;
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
