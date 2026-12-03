<?php

namespace Statikbe\FilamentSolaris\Testing;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Laravel\Ai\AiManager;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Gateway\FakeImageGateway;
use Laravel\Ai\Gateway\FakeTextGateway;
use Laravel\Ai\Gateway\FakeTranscriptionGateway;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Prompts\ImagePrompt;
use Laravel\Ai\Prompts\TranscriptionPrompt;
use RuntimeException;
use Statikbe\FilamentSolaris\Agents\ConversationalSolarisAgent;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Support\AiCallContext;

/**
 * Sends each faked AI call to the Solaris fake of the class that started it.
 *
 * While any Solaris fake is registered, the router keeps one laravel/ai fake
 * installed for each Solaris agent class, for images and for transcriptions,
 * with stray-call protection on. Each reply reads the caller from
 * {@see AiCallContext} and asks that caller's fake (or the fake of a parent
 * class) for the answer. A caller without a fake gets a RuntimeException, never
 * a real call. A laravel/ai fake the app installed itself is never replaced
 * or removed.
 *
 * The state lives in the application container, so it starts empty with every
 * application, just like laravel/ai's own fakes.
 */
final class FakeRouter
{
    /**
     * The Solaris agent classes that are always faked together.
     */
    public const AGENT_CLASSES = [SolarisAgent::class, ConversationalSolarisAgent::class];

    /**
     * @var array<string, SolarisFake> calling class => fake
     */
    private array $fakes = [];

    /**
     * @var array<class-string, FakeTextGateway> agent class => the gateway the router installed
     */
    private array $textGateways = [];

    private ?FakeImageGateway $imageGateway = null;

    private ?FakeTranscriptionGateway $transcriptionGateway = null;

    /**
     * Answer the AI calls started by the given class (or a subclass) with the fake.
     */
    public static function register(string $callerClass, SolarisFake $fake): void
    {
        $router = self::instance();

        $router->fakes[$callerClass] = $fake;
        $router->install();
    }

    /**
     * Stop answering the given class's calls. With no fake left, the laravel/ai
     * fakes the router installed are removed again.
     */
    public static function forget(string $callerClass): void
    {
        $router = self::instance();

        unset($router->fakes[$callerClass]);

        if ($router->fakes === []) {
            $router->uninstall();
        }
    }

    /**
     * Forget every fake and remove the laravel/ai fakes the router installed.
     */
    public static function reset(): void
    {
        $router = self::instance();

        $router->fakes = [];
        $router->uninstall();
    }

    /**
     * Whether any Solaris fake is registered.
     */
    public static function isActive(): bool
    {
        return self::instance()->fakes !== [];
    }

    /**
     * The fake registered for exactly this calling class.
     */
    public static function registered(string $callerClass): ?SolarisFake
    {
        return self::instance()->fakes[$callerClass] ?? null;
    }

    /**
     * The fake that answers calls started by this class: its own, else the
     * fake of the nearest registered parent class.
     */
    public static function fakeFor(?string $callerClass): ?SolarisFake
    {
        if ($callerClass === null) {
            return null;
        }

        $fakes = self::instance()->fakes;

        if (isset($fakes[$callerClass])) {
            return $fakes[$callerClass];
        }

        foreach (class_parents($callerClass) ?: [] as $parent) {
            if (isset($fakes[$parent])) {
                return $fakes[$parent];
            }
        }

        return null;
    }

    private static function instance(): self
    {
        $container = Container::getInstance();

        if (! $container->bound(self::class)) {
            $container->instance(self::class, new self);
        }

        return $container->make(self::class);
    }

    private static function fakeForCurrentCaller(): SolarisFake
    {
        $caller = AiCallContext::current();

        return self::fakeFor($caller)
            ?? throw new RuntimeException('No Solaris fake for '.($caller ?? 'an unknown caller'));
    }

    /**
     * Install the routing fakes that are not installed yet. A laravel/ai fake
     * the app installed itself (e.g. its own Image::fake()) is left in place
     * and keeps answering.
     */
    private function install(): void
    {
        $manager = $this->manager();

        foreach (self::AGENT_CLASSES as $agentClass) {
            if (! isset($this->textGateways[$agentClass]) && ! $manager->hasFakeGatewayFor($agentClass)) {
                $this->textGateways[$agentClass] = $agentClass::fake($this->textReply($agentClass))->preventStrayPrompts();
            }
        }

        if ($this->imageGateway === null && ! $manager->imagesAreFaked()) {
            $this->imageGateway = $manager
                ->fakeImages(fn (ImagePrompt $prompt): mixed => self::fakeForCurrentCaller()->replyToImage($prompt))
                ->preventStrayImages();
        }

        if ($this->transcriptionGateway === null && ! $manager->transcriptionsAreFaked()) {
            $this->transcriptionGateway = $manager
                ->fakeTranscriptions(fn (TranscriptionPrompt $prompt): mixed => self::fakeForCurrentCaller()->replyToTranscription($prompt))
                ->preventStrayTranscriptions();
        }
    }

    /**
     * @param  class-string<SolarisAgent>  $agentClass
     */
    private function textReply(string $agentClass): Closure
    {
        return function (string $prompt, Collection $attachments, TextProvider $provider, string $model) use ($agentClass): mixed {
            $fake = self::fakeForCurrentCaller();

            if (($agentPrompt = $this->lastRecordedPrompt($agentClass)) !== null) {
                $fake->recordPrompt($agentPrompt);
            }

            return $fake->reply($prompt, $attachments, $provider, $model);
        };
    }

    /**
     * Remove the laravel/ai fakes this router installed, leaving any fake the
     * app installed itself. laravel/ai has no API to remove a fake, so this
     * reaches into the manager's fake state.
     */
    private function uninstall(): void
    {
        $container = Container::getInstance();

        if ($container->resolved(AiManager::class)) {
            Closure::bind(function (array $textGateways, ?FakeImageGateway $image, ?FakeTranscriptionGateway $transcription): void {
                foreach ($textGateways as $agentClass => $gateway) {
                    if (($this->fakeAgentGateways[$agentClass] ?? null) === $gateway) {
                        unset($this->fakeAgentGateways[$agentClass], $this->recordedPrompts[$agentClass]);
                    }
                }

                if ($image !== null && $this->fakeImageGateway === $image) {
                    $this->fakeImageGateway = null;
                }

                if ($transcription !== null && $this->fakeTranscriptionGateway === $transcription) {
                    $this->fakeTranscriptionGateway = null;
                }
            }, $this->manager(), AiManager::class)($this->textGateways, $this->imageGateway, $this->transcriptionGateway);
        }

        $this->textGateways = [];
        $this->imageGateway = null;
        $this->transcriptionGateway = null;
    }

    /**
     * The prompt laravel/ai recorded for the call being answered: its fake
     * middleware records each prompt right before the gateway asks for a reply.
     * laravel/ai exposes no getter for the recorded prompts.
     */
    private function lastRecordedPrompt(string $agentClass): ?AgentPrompt
    {
        $prompts = Closure::bind(
            fn (): array => $this->recordedPrompts[$agentClass] ?? [],
            $this->manager(),
            AiManager::class,
        )();

        $last = end($prompts);

        return $last instanceof AgentPrompt ? $last : null;
    }

    private function manager(): AiManager
    {
        return Container::getInstance()->make(AiManager::class);
    }
}
