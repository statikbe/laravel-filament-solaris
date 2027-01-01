<?php

namespace Statikbe\FilamentSolaris\Agents;

use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Promptable;
use Laravel\Ai\Providers\Tools\ProviderTool;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Statikbe\FilamentSolaris\Contracts\ComponentFactory;
use Statikbe\FilamentSolaris\Support\FactorySchema;
use Statikbe\FilamentSolaris\Support\GenerationOptions;

class SolarisAgent implements Agent, HasProviderOptions, HasStructuredOutput, HasTools
{
    use Promptable;

    protected string $systemPrompt = '';

    /**
     * @var array<string, ComponentFactory>
     */
    protected array $factories = [];

    protected ?Closure $schemaResolver = null;

    protected ?float $temperature = null;

    protected ?int $maxTokens = null;

    protected ?int $maxSteps = null;

    protected ?float $topP = null;

    /** @var array<string, array<string, mixed>> by laravel/ai driver name */
    protected array $providerOptions = [];

    /** The agent for a call with these options: the strict one when they ask for it. */
    public static function withOptions(GenerationOptions $options, bool $conversational = false): self
    {
        $agent = match (true) {
            $conversational && $options->strictSchema === true => new StrictConversationalSolarisAgent,
            $conversational => new ConversationalSolarisAgent,
            $options->strictSchema === true => new StrictSolarisAgent,
            default => new self,
        };

        return $options->applyTo($agent);
    }

    /** The response as the caller reads it. */
    public function readAnswer(StructuredAgentResponse $response): StructuredAgentResponse
    {
        return $response;
    }

    /**
     * Configure the agent for a specific AI call.
     *
     * @param  string  $systemPrompt  The composed prompt
     * @param  array<string, ComponentFactory>  $factories  Target field factories (form actions)
     * @param  ?Closure  $schemaResolver  fn(JsonSchema): array<string, Type> — overrides factory-derived schema (AiGenerateAction)
     */
    public function configure(string $systemPrompt, array $factories = [], ?Closure $schemaResolver = null): static
    {
        $this->systemPrompt = $systemPrompt;
        $this->factories = $factories;
        $this->schemaResolver = $schemaResolver;

        return $this;
    }

    /**
     * {@inheritDoc}
     *
     * Declares none: per-call tools go through laravel/ai's runtime override,
     * {@see Promptable::withTools()}. Those runtime tools replace what a subclass
     * declares here, they are not merged with it.
     *
     * @return iterable<Tool|ProviderTool>
     */
    public function tools(): iterable
    {
        return [];
    }

    public function withTemperature(?float $temperature): static
    {
        $this->temperature = $temperature;

        return $this;
    }

    public function withMaxTokens(?int $maxTokens): static
    {
        $this->maxTokens = $maxTokens;

        return $this;
    }

    public function withMaxSteps(?int $maxSteps): static
    {
        $this->maxSteps = $maxSteps;

        return $this;
    }

    public function withTopP(?float $topP): static
    {
        $this->topP = $topP;

        return $this;
    }

    /** @param  array<string, array<string, mixed>>  $options  by laravel/ai driver name */
    public function withProviderOptions(array $options): static
    {
        $this->providerOptions = $options;

        return $this;
    }

    /**
     * {@inheritDoc}
     *
     * Only the called provider's own: after a failover that is another one.
     * laravel/ai asks by driver, except for the drivers that serve any number of
     * APIs: those by the name of the connection.
     */
    public function providerOptions(Lab|string $provider): array
    {
        $name = $provider instanceof Lab ? $provider->value : $provider;

        return $this->providerOptions[$name]
            ?? $this->providerOptions[config("ai.providers.{$name}.driver")]
            ?? [];
    }

    /**
     * Read by laravel/ai's TextGenerationOptions::forAgent() before falling back to #[Temperature].
     */
    public function temperature(): ?float
    {
        return $this->temperature;
    }

    /**
     * Read by laravel/ai's TextGenerationOptions::forAgent() before falling back to #[MaxTokens].
     */
    public function maxTokens(): ?int
    {
        return $this->maxTokens;
    }

    /**
     * Read by laravel/ai's TextGenerationOptions::forAgent() before falling back to #[MaxSteps].
     */
    public function maxSteps(): ?int
    {
        return $this->maxSteps;
    }

    /**
     * Read by laravel/ai's TextGenerationOptions::forAgent() before falling back to #[TopP].
     */
    public function topP(): ?float
    {
        return $this->topP;
    }

    /**
     * {@inheritDoc}
     */
    public function instructions(): string
    {
        return $this->systemPrompt;
    }

    /**
     * {@inheritDoc}
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        assert($schema instanceof JsonSchemaTypeFactory);

        if ($this->schemaResolver !== null) {
            return ($this->schemaResolver)($schema);
        }

        return FactorySchema::resolver($this->factories)($schema);
    }
}
