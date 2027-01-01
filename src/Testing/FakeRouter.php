<?php

namespace Statikbe\FilamentSolaris\Testing;

use Closure;
use Filament\Actions\Action;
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
use LogicException;
use PHPUnit\Framework\Assert;
use ReflectionClass;
use RuntimeException;
use Statikbe\FilamentSolaris\Actions\SolarisAction;
use Statikbe\FilamentSolaris\Agents\ConversationalSolarisAgent;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Agents\StrictConversationalSolarisAgent;
use Statikbe\FilamentSolaris\Agents\StrictSolarisAgent;
use Statikbe\FilamentSolaris\Support\AiCallContext;
use Statikbe\FilamentSolaris\Support\HandlerInvocations;

/**
 * Sends each faked AI call to the Solaris fake of the class that started it,
 * and each handler invocation an action reports ({@see HandlerInvocations}) to
 * that action's fake.
 *
 * While any Solaris fake is registered, the router keeps one laravel/ai fake
 * installed for each Solaris agent class, for images and for transcriptions,
 * with stray-call protection on. Each reply reads the caller from
 * {@see AiCallContext} and asks that caller's fake (or the fake of a parent
 * class) for the answer. A caller without a fake gets a RuntimeException, never
 * a real call, and the test fails when the router is reset (the real code may
 * have swallowed the exception into a notification or a failed row).
 *
 * The router does not mix with laravel/ai fakes the app installs itself for
 * the same things (`SolarisAgent::fake()`, `Image::fake()`, …): registering a
 * Solaris fake on top of one throws, and the assertions say so when the app
 * replaced one of the router's fakes afterwards.
 *
 * The state lives in the application container, so it starts empty with every
 * application, just like laravel/ai's own fakes.
 */
final class FakeRouter
{
    /**
     * The Solaris agent classes that are always faked together.
     */
    public const AGENT_CLASSES = [
        SolarisAgent::class,
        ConversationalSolarisAgent::class,
        StrictSolarisAgent::class,
        StrictConversationalSolarisAgent::class,
    ];

    /**
     * The laravel/ai fake state the router reads or clears; laravel/ai has no
     * API for either.
     */
    private const MANAGER_PROPERTIES = ['fakeAgentGateways', 'recordedPrompts', 'fakeImageGateway', 'fakeTranscriptionGateway'];

    /**
     * Calling classes too generic to fake: a fake for them would answer every action.
     */
    private const REFUSED_CALLERS = [Action::class, SolarisAction::class];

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
     * @var array<string, true> the "No Solaris fake for …" messages of calls no fake answered
     */
    private array $unfakedCalls = [];

    /**
     * Answer the AI calls started by the given class (or a subclass) with the fake.
     *
     * @throws LogicException for an abstract or too generic caller, or when the
     *                        app already faked a Solaris agent, images or transcriptions itself
     */
    public static function register(string $callerClass, SolarisFake $fake): void
    {
        self::ensureFakeableCaller($callerClass);

        $router = self::instance();

        $router->install($callerClass);
        $router->fakes[$callerClass] = $fake;
    }

    /**
     * Stop answering the given class's calls. With no fake left, the laravel/ai
     * fakes the router installed are removed again. Fails the test when the
     * fake noticed a test-setup mistake (see SolarisFake::misuse()), or, once
     * no fake is left, when a call came from a class without a fake.
     */
    public static function forget(string $callerClass): void
    {
        $router = self::instance();
        $fake = $router->fakes[$callerClass] ?? null;
        $unfakedCalls = [];

        unset($router->fakes[$callerClass]);

        if ($router->fakes === []) {
            $unfakedCalls = $router->uninstall();
        }

        self::failOnMisuse($fake === null ? [] : [$fake], $unfakedCalls);
    }

    /**
     * Forget every fake and remove the laravel/ai fakes the router installed.
     * Fails the test when a fake noticed a test-setup mistake, or when a call
     * came from a class without a fake.
     */
    public static function reset(): void
    {
        $router = self::instance();
        $fakes = $router->fakes;

        $router->fakes = [];
        $unfakedCalls = $router->uninstall();

        self::failOnMisuse($fakes, $unfakedCalls);
    }

    /**
     * Fail the test when a forgotten fake noticed a test-setup mistake, or a
     * call came from a class without a fake.
     *
     * @param  array<SolarisFake>  $fakes
     * @param  list<string>  $unfakedCalls
     */
    private static function failOnMisuse(array $fakes, array $unfakedCalls = []): void
    {
        $misuses = [];

        foreach ($fakes as $fake) {
            $misuses[] = $fake->misuse();
        }

        $misuses = array_filter([...$misuses, ...$unfakedCalls]);

        if ($misuses !== []) {
            Assert::fail(implode(' ', array_unique($misuses)));
        }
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

    /**
     * Why the router may not be seeing calls: the fakes it installed that the
     * app replaced since (e.g. `SolarisAgent::fake()` after a Solaris fake was
     * activated). Null when nothing was replaced.
     */
    public static function replacedFakesHint(): ?string
    {
        $replaced = self::instance()->replacedFakes();

        if ($replaced === []) {
            return null;
        }

        return implode(', ', $replaced).' faked directly after a Solaris fake was activated, so those calls no longer '
            .'reach the Solaris fakes. Don\'t mix laravel/ai fakes of these with Solaris fakes: use the action\'s '
            .'fake() and assertPrompted() instead.';
    }

    private static function instance(): self
    {
        $container = Container::getInstance();

        if (! $container->bound(self::class)) {
            $container->instance(self::class, new self);
        }

        return $container->make(self::class);
    }

    private static function ensureFakeableCaller(string $callerClass): void
    {
        if (! class_exists($callerClass)) {
            throw new LogicException("A Solaris fake needs an existing calling class, [{$callerClass}] is not one.");
        }

        if (in_array($callerClass, self::REFUSED_CALLERS, true) || (new ReflectionClass($callerClass))->isAbstract()) {
            throw new LogicException(
                "A Solaris fake can't answer [{$callerClass}]: fake a concrete action (or the generator), not a base class."
            );
        }
    }

    private static function fakeForCurrentCaller(): SolarisFake
    {
        $caller = AiCallContext::current();

        $fake = self::fakeFor($caller);

        if ($fake === null) {
            $message = 'No Solaris fake for '.($caller ?? 'an unknown caller');
            self::instance()->unfakedCalls[$message] = true;

            throw new RuntimeException($message);
        }

        return $fake;
    }

    /**
     * Install the routing fakes, all of them or none: refuses when the app
     * already faked any of them itself.
     */
    private function install(string $callerClass): void
    {
        $manager = $this->manager();
        $label = class_basename($callerClass);

        foreach (self::AGENT_CLASSES as $agentClass) {
            if (! isset($this->textGateways[$agentClass]) && $manager->hasFakeGatewayFor($agentClass)) {
                throw $this->alreadyFaked(class_basename($agentClass), class_basename($agentClass).'::fake()', $label);
            }
        }

        if ($this->imageGateway === null && $manager->imagesAreFaked()) {
            throw $this->alreadyFaked('Image generation', 'Image::fake()', $label);
        }

        if ($this->transcriptionGateway === null && $manager->transcriptionsAreFaked()) {
            throw $this->alreadyFaked('Transcription', 'Transcription::fake()', $label);
        }

        foreach (self::AGENT_CLASSES as $agentClass) {
            $this->textGateways[$agentClass] ??= $agentClass::fake($this->textReply($agentClass))->preventStrayPrompts();
        }

        $this->imageGateway ??= $manager
            ->fakeImages(fn (ImagePrompt $prompt): mixed => self::fakeForCurrentCaller()->replyToImage($prompt))
            ->preventStrayImages();

        $this->transcriptionGateway ??= $manager
            ->fakeTranscriptions(fn (TranscriptionPrompt $prompt): mixed => self::fakeForCurrentCaller()->replyToTranscription($prompt))
            ->preventStrayTranscriptions();

        HandlerInvocations::observe(static function (string $callerClass, mixed $payload): void {
            self::fakeFor($callerClass)?->recordHandlerCall($payload);
        });
    }

    private function alreadyFaked(string $what, string $call, string $callerLabel): LogicException
    {
        return new LogicException(
            "{$what} is already faked directly ({$call}); don't mix that with Solaris fakes. "
            ."Use {$callerLabel}::fake() and assertPrompted() instead."
        );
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
     * @return list<string>
     */
    private function replacedFakes(): array
    {
        if (! Container::getInstance()->resolved(AiManager::class)) {
            return [];
        }

        $gateways = Closure::bind(fn (): array => $this->fakeAgentGateways, $this->internalsOfManager(), AiManager::class)();
        $replaced = [];

        foreach ($this->textGateways as $agentClass => $gateway) {
            if (($gateways[$agentClass] ?? null) !== $gateway) {
                $replaced[] = class_basename($agentClass);
            }
        }

        $manager = $this->manager();

        if ($this->imageGateway !== null && $manager->fakeImageGateway() !== $this->imageGateway) {
            $replaced[] = 'Image generation';
        }

        if ($this->transcriptionGateway !== null && $manager->fakeTranscriptionGateway() !== $this->transcriptionGateway) {
            $replaced[] = 'Transcription';
        }

        return $replaced;
    }

    /**
     * Remove the laravel/ai fakes this router installed, leaving any fake the
     * app installed itself. laravel/ai has no API to remove a fake, so this
     * reaches into the manager's fake state. Returns (and clears) the messages
     * of the calls no fake answered.
     *
     * @return list<string>
     */
    private function uninstall(): array
    {
        if (Container::getInstance()->resolved(AiManager::class)) {
            $textGateways = $this->textGateways;
            $image = $this->imageGateway;
            $transcription = $this->transcriptionGateway;

            Closure::bind(function () use ($textGateways, $image, $transcription): void {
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
            }, $this->internalsOfManager(), AiManager::class)();
        }

        $this->textGateways = [];
        $this->imageGateway = null;
        $this->transcriptionGateway = null;

        HandlerInvocations::observe(null);

        $unfakedCalls = array_keys($this->unfakedCalls);
        $this->unfakedCalls = [];

        return $unfakedCalls;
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
            $this->internalsOfManager(),
            AiManager::class,
        )();

        $last = end($prompts);

        return $last instanceof AgentPrompt ? $last : null;
    }

    /**
     * laravel/ai's manager, for binding into its protected fake state (it has
     * no API to read recorded prompts or remove a fake). Fails loudly when
     * laravel/ai's internals changed.
     */
    private function internalsOfManager(): AiManager
    {
        foreach (self::MANAGER_PROPERTIES as $property) {
            if (! property_exists(AiManager::class, $property)) {
                throw new LogicException(
                    "laravel/ai's internals changed: AiManager has no [{$property}] property, which the Solaris fakes rely on."
                );
            }
        }

        return $this->manager();
    }

    private function manager(): AiManager
    {
        return Container::getInstance()->make(AiManager::class);
    }
}
