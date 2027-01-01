<?php

namespace Statikbe\FilamentSolaris\Agents\Concerns;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Statikbe\FilamentSolaris\Support\StrictSchema;

/**
 * Sends the schema the way strict mode accepts it, and gives the answer back as
 * the schema was written ({@see StrictSchema}). The class itself needs laravel/ai's
 * `#[Strict]`: attributes are not inherited.
 */
trait AnswersStrictly
{
    /** @var array<string, Type>|null the schema as written */
    private ?array $writtenSchema = null;

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return StrictSchema::convert($this->writtenSchema = parent::schema($schema));
    }

    public function readAnswer(StructuredAgentResponse $response): StructuredAgentResponse
    {
        $answer = clone $response;
        $answer->structured = StrictSchema::clean(
            $response->structured,
            $this->writtenSchema ?? parent::schema(new JsonSchemaTypeFactory),
        );

        return $answer;
    }
}
