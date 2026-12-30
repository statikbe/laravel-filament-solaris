<?php

namespace Statikbe\FilamentSolaris\Generation;

use Closure;

/**
 * Rows to enrich with one AI call per row (see SourceRows::onePerCall()).
 */
final class PerRowSource extends Rows
{
    protected ?Closure $attachmentsResolver = null;

    /**
     * @param  iterable<mixed>  $source
     * @param  array<int, string>  $context
     * @param  array<string, mixed>  $userInput
     */
    public function __construct(protected iterable $source, protected array $context = [], array $userInput = [])
    {
        $this->userInput = $userInput;
    }

    /**
     * @param  array<int, string>  $columns
     */
    public function context(array $columns): static
    {
        $this->context = $columns;

        return $this;
    }

    /**
     * Resolve the attachments of one row: fn ($row): array<int, File|UploadedFile>.
     */
    public function attachments(Closure $perRow): static
    {
        $this->attachmentsResolver = $perRow;

        return $this;
    }

    /**
     * @return iterable<mixed>
     */
    public function getSource(): iterable
    {
        return $this->source;
    }

    /**
     * @return array<int, string>
     */
    public function getContext(): array
    {
        return $this->context;
    }

    public function getAttachmentsResolver(): ?Closure
    {
        return $this->attachmentsResolver;
    }
}
