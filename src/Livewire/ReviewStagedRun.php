<?php

namespace Statikbe\FilamentSolaris\Livewire;

use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use LogicException;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\ReviewOperation;
use Statikbe\FilamentSolaris\Enums\SolarisIcon;
use Statikbe\FilamentSolaris\Enums\StagedRecordStatus;
use Statikbe\FilamentSolaris\Exceptions\StagedRunException;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Support\Batch\ReviewFile;
use Statikbe\FilamentSolaris\Support\Batch\StagedRowEditor;
use Statikbe\FilamentSolaris\Support\Metadata\FieldMetadata;
use Statikbe\FilamentSolaris\Support\Metadata\MetadataBadgeRenderer;
use Throwable;

/**
 * Review the rows of a Staged run before they are written (spec 59): a table
 * of the staged rows with row and bulk actions for draft comments and
 * exclusion, a general message, and Submit review / Approve / Discard.
 *
 * Row edits go straight to the staged rows. Refine, approve and discard need
 * the generator that staged the run, which this component never holds: it
 * dispatches {@see self::REQUESTED} (runId, operation, message) for its host to
 * handle — see {@see Concerns\HostsStagedReview} and {@see ReviewOperation} —
 * and refreshes when the host answers with {@see self::UPDATED} (runId,
 * operation, ok). Only the run id survives between requests.
 *
 * Access ({@see SolarisBatchRun::ensureReviewer()}: the run's owner, or whom
 * its configurator's canReview() allows) is checked on mount and on every
 * later request.
 */
class ReviewStagedRun extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;
    use WithoutUrlPagination;

    /** Dispatched to the host: refine / commit / discard this run. Params: runId, operation, message, rows (the row keys of a refine_all, else null). */
    public const REQUESTED = 'solaris-review-requested';

    /** Dispatched by the host when it handled a request. Params: runId, operation, ok. */
    public const UPDATED = 'solaris-review-updated';

    /** Values longer than this are truncated in the table, the full value in a tooltip. */
    public const TRUNCATE_AT = 60;

    /**
     * Longest row comment. Every commented row goes into the refine prompt with
     * its comment, so this bounds the prompt per row (a few paragraphs is plenty
     * for "what to change"); a bulk comment appends to drafts, so a draft built
     * from several comments can exceed it.
     */
    public const COMMENT_MAX_LENGTH = 2000;

    /** Longest general message of a turn — sent once per refine call, so it may be longer than a comment. */
    public const MESSAGE_MAX_LENGTH = 5000;

    /** The buttons stay disabled while a request awaits its host, at most this long (a missing host can't lock the UI). */
    /** The tab of rows with a field to look at (spec 61). */
    public const NEEDS_ATTENTION = 'needs_attention';

    /** The table's tabs: icon (resolved by {@see tabs()}) and badge colour. */
    public const TABS = [
        'all' => ['icon' => SolarisIcon::ReviewTabAll, 'color' => 'gray'],
        'ready' => ['icon' => SolarisIcon::ReviewTabReady, 'color' => 'success'],
        // Only on a run with field metadata (spec 61): rows with a field whose metadata needsAttention().
        self::NEEDS_ATTENTION => ['icon' => SolarisIcon::ReviewTabNeedsAttention, 'color' => 'warning'],
        'failed' => ['icon' => SolarisIcon::ReviewTabFailed, 'color' => 'danger'],
        'commented' => ['icon' => SolarisIcon::ReviewTabCommented, 'color' => 'primary'],
        'excluded' => ['icon' => SolarisIcon::ReviewTabExcluded, 'color' => 'gray'],
    ];

    public const PENDING_TIMEOUT_MS = 60000;

    /**
     * The key of the row modal's Proposed section, which holds Edit / Save
     * changes / Cancel edit (spec 63). The same as its state path in edit
     * mode, so its fields keep `values.<field>` as their key.
     */
    public const PROPOSED_SECTION = 'values';

    /** The row modal's argument that makes its submit Save changes (spec 63). */
    protected const SAVE_ARGUMENT = 'save';

    /** Selected row keys per bulk update query (stays below every database's bound-parameter limit). */
    protected const BULK_CHUNK = 500;

    #[Locked]
    public string $runId;

    /**
     * The files the run was generated from (spec 69), without the links to
     * them: {@see fileLinks()} adds those. Described once, on mount, as that
     * asks the disk about every file.
     *
     * @var list<array{index: int, name: string, kind: string, url: ?string}>
     */
    #[Locked]
    public array $files = [];

    /** The general message of the next refine turn. */
    public ?string $message = null;

    /** The table tab: all, or one of {@see TABS}' states. */
    public string $activeTab = 'all';

    /** The run, loaded and authorised once per request — never kept between requests. */
    protected ?SolarisBatchRun $loadedRun = null;

    /** @var array{ready: int, failed: int, excluded: int, commented: int, drafts: int}|null per request, reset by edits */
    protected ?array $loadedCounts = null;

    /** @var list<string>|null the table's row keys, in its order, for the row modal's previous / next */
    protected ?array $loadedRowKeys = null;

    /** The run's field metadata, per request; false = not loaded yet. */
    protected FieldMetadata|false|null $loadedFieldMetadata = false;

    /** The key of the row the row modal shows in edit mode (spec 63); null = read-only. */
    #[Locked]
    public ?string $editingRowKey = null;

    /** The hand editor of the run's rows (spec 63), per request; false = not loaded yet. */
    protected StagedRowEditor|false|null $loadedRowEditor = false;

    /** @var list<string>|null the keys of the rows Apply to all rows sends (spec 64), per request, reset by edits */
    protected ?array $loadedGuidanceRowKeys = null;

    /** @var list<int>|null the keys of the rows on the Needs attention tab, per request, reset by edits */
    protected ?array $loadedAttentionKeys = null;

    /** Whether the run has the Needs attention tab, per request; reset when the host answers. */
    protected ?bool $loadedShowsNeedsAttention = null;

    public function mount(string $runId): void
    {
        $this->runId = $runId;

        $this->authorizeRun();

        $this->files = ReviewFile::describe($this->run());
    }

    public function hydrate(): void
    {
        $this->authorizeRun();
    }

    #[On(self::UPDATED)]
    public function hostUpdated(string $runId, string $operation, bool $ok): void
    {
        if ($runId !== $this->runId) {
            return;
        }

        if ($ok && in_array($operation, [ReviewOperation::Refine->value, ReviewOperation::RefineAll->value], true)) {
            $this->message = null;
        }

        $this->loadedRun = null;
        $this->loadedCounts = null;
        $this->loadedGuidanceRowKeys = null;
        $this->loadedAttentionKeys = null;
        $this->loadedShowsNeedsAttention = null;
        $this->deselectAllTableRecords();
    }

    #[Unexposed]
    public function run(): SolarisBatchRun
    {
        return $this->loadedRun ??= SolarisBatchRun::query()->findOrFail($this->runId);
    }

    #[Unexposed]
    public function isOpen(): bool
    {
        return $this->run()->status === BatchRunStatus::Staged;
    }

    /**
     * The run's files with their links (spec 69), for the panel beside the
     * table and the row modal. `open` shows the file in the browser, `download`
     * saves it; null where the file has no such link. Empty once the review is
     * closed: its files are then deleted.
     *
     * The links are for the reviewer, on the guard this component checked them
     * on: a panel makes its own guard the default one, and outside a panel
     * there may be no panel to ask.
     *
     * @return list<array{index: int, name: string, kind: string, open: ?string, download: ?string}>
     */
    #[Unexposed]
    public function fileLinks(): array
    {
        if (! $this->isOpen()) {
            return [];
        }

        $link = fn (int $index, bool $download = false): string => ReviewFile::url($this->run(), $index, auth()->getDefaultDriver(), $download);

        return array_map(fn (array $file): array => [
            'index' => $file['index'],
            'name' => $file['name'],
            'kind' => $file['kind'],
            'open' => match ($file['kind']) {
                ReviewFile::IMAGE, ReviewFile::PDF, ReviewFile::AUDIO => $link($file['index']),
                ReviewFile::LINK => $file['url'],
                default => null,
            },
            'download' => match ($file['kind']) {
                ReviewFile::IMAGE, ReviewFile::PDF, ReviewFile::AUDIO, ReviewFile::DOWNLOAD => $link($file['index'], download: true),
                default => null,
            },
        ], $this->files);
    }

    /**
     * Rows per status, rows with a comment (draft or sent) and rows whose
     * draft the next refine turn sends.
     *
     * @return array{ready: int, failed: int, excluded: int, commented: int, drafts: int}
     */
    #[Unexposed]
    public function counts(): array
    {
        return $this->loadedCounts ??= $this->run()->stagedRowCounts();
    }

    /**
     * The table's tabs with their icon, badge colour and the run's count
     * (unaffected by the search).
     *
     * @return array<string, array{icon: string|BackedEnum|Htmlable, color: string, count: int}>
     */
    #[Unexposed]
    public function tabs(): array
    {
        $counts = $this->counts();
        $counts['all'] = $counts['ready'] + $counts['failed'] + $counts['excluded'];

        $attention = $this->showsNeedsAttention();

        if ($attention) {
            $counts[self::NEEDS_ATTENTION] = count($this->attentionKeys());
        }

        $tabs = [];

        foreach (self::TABS as $key => $tab) {
            if ($key === self::NEEDS_ATTENTION && ! $attention) {
                continue;
            }

            $tabs[$key] = [...$tab, 'icon' => $tab['icon']->resolve(), 'count' => $counts[$key]];
        }

        return $tabs;
    }

    /**
     * The field metadata the run was staged with (spec 61), as stored in its
     * config; null without, for a closure metadata, or when it cannot be read.
     */
    #[Unexposed]
    public function fieldMetadata(): ?FieldMetadata
    {
        if ($this->loadedFieldMetadata === false) {
            $this->loadedFieldMetadata = AiGenerator::stagedFieldMetadata($this->run());
        }

        return $this->loadedFieldMetadata;
    }

    /**
     * The hand editor of the run's rows (spec 63): the response schema and the
     * sanitizers the run was staged with, from its stored config — the same
     * on the review page and in the action's overlay. Null without a readable
     * config or schema: the row modal then offers no editing.
     */
    #[Unexposed]
    public function rowEditor(): ?StagedRowEditor
    {
        if ($this->loadedRowEditor === false) {
            $this->loadedRowEditor = AiGenerator::stagedRowEditor($this->run());
        }

        return $this->loadedRowEditor;
    }

    /** Whether the run has the Needs attention tab: staged with a field metadata, and some row has metadata. */
    #[Unexposed]
    public function showsNeedsAttention(): bool
    {
        return $this->loadedShowsNeedsAttention ??= $this->fieldMetadata() !== null && $this->rows()->whereNotNull('metadata')->exists();
    }

    /**
     * The badge of one field of a row, from the run's field metadata, with its
     * `reasoning` (when there is one) as the tooltip; null without metadata.
     */
    #[Unexposed]
    public function metadataBadge(SolarisStagedRecord $record, string $field): ?Htmlable
    {
        // A value set by hand (spec 63) has no AI metadata to show: it is marked Edited instead.
        if (in_array($field, $record->edited_fields ?? [], true)) {
            $badge = Text::make((string) filament_solaris_trans('review.edited'))
                ->badge()
                ->color('gray')
                ->icon(SolarisIcon::ReviewBadgeEdited->resolve());

            return new HtmlString('<span style="margin-inline-start: 0.5rem; display: inline-flex; vertical-align: middle;">'.MetadataBadgeRenderer::render($badge, $this)->toHtml().'</span>');
        }

        $metadata = $record->metadata[$field] ?? null;
        $badge = is_array($metadata) ? $this->fieldMetadata()?->badge($metadata) : null;

        if ($badge === null) {
            return null;
        }

        $reasoning = $metadata['reasoning'] ?? null;
        $title = is_string($reasoning) && $reasoning !== '' ? ' title="'.e($reasoning).'"' : '';

        // Inline style: the app's theme build doesn't scan this PHP for Tailwind classes, so `ms-2` would be missing.
        return new HtmlString('<span style="margin-inline-start: 0.5rem; display: inline-flex; vertical-align: middle;"'.$title.'>'.MetadataBadgeRenderer::render($badge, $this)->toHtml().'</span>');
    }

    /**
     * Every field's badge of a row (spec 61), by field; fields without one are left out.
     *
     * @return array<string, Htmlable>
     */
    protected function metadataBadges(SolarisStagedRecord $record): array
    {
        $badges = [];

        foreach (array_unique([...array_keys($record->metadata ?? []), ...($record->edited_fields ?? [])]) as $field) {
            $badge = $this->metadataBadge($record, (string) $field);

            if ($badge !== null) {
                $badges[(string) $field] = $badge;
            }
        }

        return $badges;
    }

    /**
     * The keys of the rows that need attention: not excluded, with a field whose
     * metadata needsAttention(). Computed in PHP from the run's rows with metadata.
     *
     * @return list<int>
     */
    protected function attentionKeys(): array
    {
        if ($this->loadedAttentionKeys !== null) {
            return $this->loadedAttentionKeys;
        }

        $fieldMetadata = $this->fieldMetadata();
        $keys = [];

        if ($fieldMetadata !== null) {
            $this->rows()
                ->whereNotNull('metadata')
                ->where('status', '!=', StagedRecordStatus::Excluded)
                ->select(['id', 'metadata', 'edited_fields'])
                ->lazyById()
                ->each(function (SolarisStagedRecord $row) use ($fieldMetadata, &$keys): void {
                    // A field set by hand (spec 63) needs no attention, whatever metadata it had.
                    foreach (array_diff_key($row->metadata ?? [], array_flip($row->edited_fields ?? [])) as $metadata) {
                        if ($fieldMetadata->needsAttention($metadata)) {
                            $keys[] = (int) $row->getKey();

                            return;
                        }
                    }
                });
        }

        return $this->loadedAttentionKeys = $keys;
    }

    public function updatedActiveTab(): void
    {
        $this->loadedGuidanceRowKeys = null;
        $this->resetPage();
        $this->deselectAllTableRecords();
    }

    /**
     * The rows that failed with an error, for the callout above the table.
     *
     * @return array{count: int, reason: string}|null
     */
    #[Unexposed]
    public function errorSummary(): ?array
    {
        return $this->run()->stagedErrorSummary(auth()->user());
    }

    /** @return list<string> */
    #[Unexposed]
    public function columns(): array
    {
        return array_values(array_map('strval', $this->run()->meta['staging']['columns'] ?? []));
    }

    #[Unexposed]
    public function table(Table $table): Table
    {
        $turn = $this->run()->meta['staging']['turn'] ?? null;

        return $table
            ->query(fn (): Builder => $this->rowsOnTab($this->rows()))
            ->defaultSort('position')
            // Row-less failures staged by concurrent queue jobs may share a position: the key keeps ties stable.
            ->defaultKeySort()
            ->columns([
                TextColumn::make('position')
                    ->label((string) filament_solaris_trans('review.columns.position'))
                    ->formatStateUsing(fn (int $state): string => (string) ($state + 1))
                    ->sortable(),
                ...array_map(fn (string $column): TextColumn => $this->proposedColumn($column), $this->columns()),
                TextColumn::make('status')
                    ->label((string) filament_solaris_trans('review.columns.status'))
                    ->badge()
                    ->formatStateUsing(fn (StagedRecordStatus $state): string => (string) filament_solaris_trans('review.status.'.$state->value))
                    ->color(fn (StagedRecordStatus $state): string => match ($state) {
                        StagedRecordStatus::Ready => 'success',
                        StagedRecordStatus::Failed => 'danger',
                        StagedRecordStatus::Excluded => 'gray',
                    })
                    ->tooltip(fn (SolarisStagedRecord $record): ?string => $record->displayReason()),
                IconColumn::make('draft')
                    ->label((string) filament_solaris_trans('review.columns.draft'))
                    ->state(fn (SolarisStagedRecord $record): bool => $record->hasDraftComment())
                    ->icon(fn (bool $state): string|BackedEnum|Htmlable|null => $state ? SolarisIcon::ReviewColumnDraft->resolve() : null)
                    ->color('primary')
                    ->tooltip(fn (SolarisStagedRecord $record): ?string => $record->draft_comment),
                IconColumn::make('changed')
                    ->label((string) filament_solaris_trans('review.columns.changed'))
                    ->state(fn (SolarisStagedRecord $record): bool => $turn !== null && $record->changed_in_turn === (int) $turn)
                    ->icon(fn (bool $state): string|BackedEnum|Htmlable|null => $state ? SolarisIcon::ReviewColumnChanged->resolve() : null)
                    ->color('info')
                    ->tooltip(fn (bool $state): ?string => $state ? (string) filament_solaris_trans('review.changed_tooltip') : null),
            ])
            ->searchPlaceholder((string) filament_solaris_trans('review.search_placeholder'))
            ->recordAction('review')
            ->recordActions([
                $this->reviewRowAction(),
                $this->excludeRowAction('exclude'),
                $this->includeRowAction('include'),
            ])
            ->toolbarActions([
                BulkAction::make('comment')
                    ->label((string) filament_solaris_trans('review.actions.comment'))
                    ->icon(SolarisIcon::ReviewBulkComment->resolve())
                    ->schema([
                        Textarea::make('comment')
                            ->label((string) filament_solaris_trans('review.comment_field'))
                            ->helperText((string) filament_solaris_trans('review.bulk_comment_help'))
                            ->required()
                            ->maxLength(self::COMMENT_MAX_LENGTH)
                            ->rows(3),
                    ])
                    ->action(fn (Collection $records, array $data) => $this->eachRow($records, fn (SolarisStagedRecord $r) => $r->addDraftComment((string) ($data['comment'] ?? ''))))
                    ->deselectRecordsAfterCompletion()
                    ->visible(fn (): bool => $this->isOpen()),
                BulkAction::make('exclude')
                    ->label((string) filament_solaris_trans('review.actions.exclude'))
                    ->icon(SolarisIcon::ReviewRowExclude->resolve())
                    ->color('gray')
                    ->action(fn (Collection $records) => $this->updateSelected($records, fn (Builder $rows) => $rows
                        ->where('status', '!=', StagedRecordStatus::Excluded)
                        ->update(['status' => StagedRecordStatus::Excluded])))
                    ->deselectRecordsAfterCompletion()
                    ->visible(fn (): bool => $this->isOpen()),
                BulkAction::make('include')
                    ->label((string) filament_solaris_trans('review.actions.include'))
                    ->icon(SolarisIcon::ReviewRowInclude->resolve())
                    ->color('gray')
                    // Same rule as SolarisStagedRecord::include(): only failed rows carry a reason.
                    ->action(fn (Collection $records) => $this->updateSelected($records, function (Builder $rows): void {
                        $rows->clone()->where('status', StagedRecordStatus::Excluded)->whereNull('reason')->update(['status' => StagedRecordStatus::Ready]);
                        $rows->where('status', StagedRecordStatus::Excluded)->whereNotNull('reason')->update(['status' => StagedRecordStatus::Failed]);
                    }))
                    ->deselectRecordsAfterCompletion()
                    ->visible(fn (): bool => $this->isOpen()),
                BulkAction::make('clearDraft')
                    ->label((string) filament_solaris_trans('review.actions.clear_draft'))
                    ->icon(SolarisIcon::ReviewBulkClearDraft->resolve())
                    ->color('gray')
                    ->action(fn (Collection $records) => $this->updateSelected($records, fn (Builder $rows) => $rows->update(['draft_comment' => null])))
                    ->deselectRecordsAfterCompletion()
                    ->visible(fn (): bool => $this->isOpen()),
            ])
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading((string) filament_solaris_trans('review.empty'))
            ->persistFiltersInSession(false);
    }

    #[Unexposed]
    public function messageForm(Schema $schema): Schema
    {
        return $schema->components([
            Textarea::make('message')
                ->label((string) filament_solaris_trans('review.message_field'))
                ->placeholder((string) filament_solaris_trans('review.message_placeholder'))
                ->maxLength(self::MESSAGE_MAX_LENGTH)
                ->rows(3)
                // Apply to all rows is enabled only with a message (spec 64): it follows the typing.
                ->live(debounce: 500),
        ]);
    }

    public function submitReviewAction(): Action
    {
        return Action::make('submitReview')
            ->label((string) filament_solaris_trans('review.actions.submit'))
            ->icon(SolarisIcon::ReviewRunSubmit->resolve())
            ->visible(fn (): bool => $this->isOpen())
            ->action(function (): void {
                $this->getSchema('messageForm')?->getState(); // validates the max length

                if ($this->counts()['drafts'] === 0) {
                    Notification::make()->warning()->title(StagedRunException::nothingToRefine()->getMessage())->send();

                    return;
                }

                $this->requestHost(ReviewOperation::Refine, $this->message);
            });
    }

    /**
     * Apply to all rows (spec 64): send the general message to every
     * non-excluded row the table shows (its tab and search) as a refine turn,
     * the message being each row's comment (after its draft, if any). Asks to
     * confirm with the number of rows and AI calls.
     */
    public function applyToAllAction(): Action
    {
        return Action::make('applyToAll')
            ->label(fn (): string => $this->applyToAllLabel())
            ->icon(SolarisIcon::ReviewRunApplyToAll->resolve())
            ->color('gray')
            ->requiresConfirmation()
            ->modalIcon(SolarisIcon::ReviewRunApplyToAllConfirm->resolve())
            ->modalHeading((string) filament_solaris_trans('review.confirm.apply_heading'))
            ->modalDescription(fn (): string => $this->applyToAllDescription())
            ->visible(fn (): bool => $this->isOpen())
            ->disabled(fn (): bool => ! $this->hasMessage() || $this->guidanceRowKeys() === [])
            ->action(function (): void {
                $this->getSchema('messageForm')?->getState(); // validates the max length

                $rows = $this->guidanceRowKeys();

                if (! $this->hasMessage() || $rows === []) {
                    Notification::make()->warning()->title(StagedRunException::nothingToApply()->getMessage())->send();

                    return;
                }

                $this->requestHost(ReviewOperation::RefineAll, $this->message, $rows);
            });
    }

    /**
     * The keys of the rows Apply to all rows sends: every row the table shows
     * (tab and search, across pages, in its order) that is not excluded.
     *
     * @return list<string>
     */
    #[Unexposed]
    public function guidanceRowKeys(): array
    {
        if ($this->loadedGuidanceRowKeys !== null) {
            return $this->loadedGuidanceRowKeys;
        }

        $query = ($this->getFilteredSortedTableQuery() ?? $this->rowsOnTab($this->rows())->orderBy('position'))
            ->where('status', '!=', StagedRecordStatus::Excluded);

        return $this->loadedGuidanceRowKeys = $query->pluck($query->getModel()->getQualifiedKeyName())
            ->map(fn (mixed $key): string => (string) $key)
            ->values()
            ->all();
    }

    protected function hasMessage(): bool
    {
        return trim((string) $this->message) !== '';
    }

    /** "Apply to all 6 rows", or "Apply to 6 rows on Failed" on another tab. */
    protected function applyToAllLabel(): string
    {
        $count = count($this->guidanceRowKeys());

        if (! array_key_exists($this->activeTab, self::TABS) || $this->activeTab === 'all') {
            return filament_solaris_trans_choice('review.actions.apply_to_all', $count, ['count' => $count]);
        }

        return filament_solaris_trans_choice('review.actions.apply_to_tab', $count, [
            'count' => $count,
            'tab' => (string) filament_solaris_trans('review.tabs.'.$this->activeTab),
        ]);
    }

    /** "This sends 6 rows to the AI in 2 calls", the calls from the run's rows per call. */
    protected function applyToAllDescription(): string
    {
        $count = count($this->guidanceRowKeys());
        $rows = filament_solaris_trans_choice('review.confirm.apply_rows', $count, ['count' => $count]);
        $calls = AiGenerator::stagedRefineCalls($this->run(), $count);

        return $calls === null
            ? (string) filament_solaris_trans('review.confirm.apply_description_without_calls', ['rows' => $rows])
            : (string) filament_solaris_trans('review.confirm.apply_description', [
                'rows' => $rows,
                'calls' => filament_solaris_trans_choice('review.confirm.apply_calls', $calls, ['count' => $calls]),
            ]);
    }

    public function approveAction(): Action
    {
        return Action::make('approve')
            ->label(fn (): string => filament_solaris_trans_choice('review.actions.approve', $this->counts()['ready'], ['count' => $this->counts()['ready']]))
            ->icon(SolarisIcon::ReviewRunApprove->resolve())
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading((string) filament_solaris_trans('review.confirm.approve_heading'))
            ->modalDescription(fn (): string => filament_solaris_trans_choice('review.confirm.approve_description', $this->counts()['ready'], ['count' => $this->counts()['ready']]))
            ->visible(fn (): bool => $this->isOpen())
            ->action(fn () => $this->requestHost(ReviewOperation::Commit));
    }

    public function discardAction(): Action
    {
        return Action::make('discard')
            ->label((string) filament_solaris_trans('review.actions.discard'))
            ->icon(SolarisIcon::ReviewRunDiscard->resolve())
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading((string) filament_solaris_trans('review.confirm.discard_heading'))
            ->modalDescription((string) filament_solaris_trans('review.confirm.discard_description'))
            ->visible(fn (): bool => $this->isOpen())
            ->action(fn () => $this->requestHost(ReviewOperation::Discard));
    }

    #[Unexposed]
    public function render(): View
    {
        return view('filament-solaris::review.staged-run');
    }

    /**
     * The format a proposed value has in the table and the row modal: scalars
     * as text, booleans as true / false, lists and objects as JSON.
     */
    public static function displayValue(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        };
    }

    /** Narrow the rows to the active tab; an unknown tab shows them all. */
    protected function rowsOnTab(Builder $query): Builder
    {
        return match ($this->activeTab) {
            'ready' => $query->where('status', StagedRecordStatus::Ready),
            'failed' => $query->where('status', StagedRecordStatus::Failed),
            'excluded' => $query->where('status', StagedRecordStatus::Excluded),
            'commented' => $query->where(fn (Builder $q) => SolarisStagedRecord::whereCommented($q)),
            self::NEEDS_ATTENTION => $this->showsNeedsAttention()
                ? $query->whereIntegerInRaw($query->qualifyColumn('id'), $this->attentionKeys())
                : $query,
            default => $query,
        };
    }

    /**
     * The run's staged rows — the table query, scoped to the run.
     *
     * @return Builder<SolarisStagedRecord>
     */
    protected function rows(): Builder
    {
        return SolarisStagedRecord::query()->where('batch_run_id', $this->runId);
    }

    protected function authorizeRun(): void
    {
        $run = SolarisBatchRun::query()->find($this->runId);

        abort_if($run === null, 404);

        try {
            $run->ensureReviewer(auth()->user());
        } catch (StagedRunException $e) {
            abort(403, $e->getMessage());
        }

        $this->loadedRun = $run;
    }

    /**
     * Run a row edit only while the run is still in review, showing the
     * refusal otherwise. Reloads the run, so a review closed in another tab
     * or request is noticed.
     */
    protected function whileOpen(Closure $edit): void
    {
        $this->loadedRun = null;

        if (! $this->isOpen()) {
            Notification::make()->warning()->title(StagedRunException::notStaged($this->run())->getMessage())->send();

            return;
        }

        $edit();

        $this->loadedCounts = null;
        $this->loadedAttentionKeys = null;
        $this->loadedGuidanceRowKeys = null;
    }

    /**
     * Apply an edit to each selected row, touching the run once instead of
     * once per row (staged pruning keys on the run's updated_at).
     *
     * @param  Collection<int, SolarisStagedRecord>  $records
     */
    protected function eachRow(Collection $records, Closure $edit): void
    {
        $this->whileOpen(function () use ($records, $edit): void {
            Model::withoutTouchingOn([SolarisBatchRun::class], fn () => $records->each($edit));

            $this->run()->touch();
        });
    }

    /**
     * Apply one query-builder update to the selected rows (scoped to this run,
     * in chunks of keys), then touch the run once. Mass updates skip `$touches`.
     *
     * @param  Collection<int, SolarisStagedRecord>  $records
     * @param  Closure(Builder): mixed  $update
     */
    protected function updateSelected(Collection $records, Closure $update): void
    {
        $this->whileOpen(function () use ($records, $update): void {
            foreach (array_chunk($records->modelKeys(), self::BULK_CHUNK) as $keys) {
                // Conditional on the run in the same statement: an approve claimed meanwhile is not changed under it.
                $update(SolarisStagedRecord::whereRunStaged($this->rows()->whereKey($keys)));
            }

            $this->run()->touch();
        });
    }

    /**
     * @param  list<string>|null  $rows  the row keys of a {@see ReviewOperation::RefineAll}
     */
    protected function requestHost(ReviewOperation $operation, ?string $message = null, ?array $rows = null): void
    {
        $this->whileOpen(fn () => $this->dispatch(
            self::REQUESTED,
            runId: $this->runId,
            operation: $operation->value,
            message: filled($message) ? $message : null,
            rows: $rows,
        ));
    }

    protected function proposedColumn(string $column): TextColumn
    {
        return TextColumn::make('proposed.'.$column)
            ->label($this->run()->fieldLabel($column))
            ->state(fn (SolarisStagedRecord $record): ?string => static::displayValue($record->proposed[$column] ?? null))
            ->limit(self::TRUNCATE_AT)
            ->tooltip(function (TextColumn $component): ?string {
                $state = $component->getState();

                return is_string($state) && mb_strlen($state) > self::TRUNCATE_AT ? $state : null;
            })
            ->suffix(fn (SolarisStagedRecord $record): ?Htmlable => $this->metadataBadge($record, $column))
            ->placeholder('—')
            ->searchable(query: fn (Builder $query, string $search): Builder => $this->whereProposedLike($query, $column, $search));
    }

    /**
     * Case-insensitive search in one proposed field. The JSON path goes through
     * Laravel's grammar (json_extract on SQLite, json_unquote(json_extract())
     * on MySQL / MariaDB, ->> on PostgreSQL), so values are compared unescaped.
     */
    protected function whereProposedLike(Builder $query, string $column, string $search): Builder
    {
        $path = $query->getQuery()->getGrammar()->wrap($query->qualifyColumn('proposed').'->'.$column);
        // `!` escapes the LIKE wildcards: unlike a backslash it needs no escaping
        // in the SQL string literal on any of these databases.
        $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%';

        return $query->whereRaw("lower({$path}) like ? escape '!'", [$term]);
    }

    protected function reviewRowAction(): Action
    {
        return Action::make('review')
            ->label((string) filament_solaris_trans('review.actions.open'))
            ->icon(SolarisIcon::ReviewRowOpen->resolve())
            ->iconButton()
            ->modalHeading(fn (SolarisStagedRecord $record): string => $this->rowHeading($record))
            ->modalWidth(Width::FiveExtraLarge)
            ->schema(fn (?SolarisStagedRecord $record, Action $action): array => $record === null ? [] : $this->rowSchema($record, $action))
            // A row always opens read-only (spec 63 follow-up): from the table, and on Previous / Next.
            ->beforeFormFilled(function (): void {
                $this->editingRowKey = null;
            })
            ->fillForm(fn (SolarisStagedRecord $record): array => ['values' => $this->editValues($record)])
            ->modalSubmitActionLabel((string) filament_solaris_trans('review.actions.add_comment'))
            ->modalSubmitAction(fn (Action $action): Action => $action->visible($this->isOpen()))
            // No footer Cancel: it read like cancelling an edit. The header ✕ closes the modal.
            ->modalCancelAction(false)
            // Filament builds these once per request, bound to the record the modal had then; after
            // Previous / Next the same modal shows another row, so they follow its current record.
            // Add comment and Exclude / Include on the left, Previous / Next on the right.
            ->extraModalFooterActions(fn (Action $action): array => array_map(
                fn (Action $footerAction): Action => $footerAction->record(fn (): ?Model => $action->getRecord()),
                [
                    $this->moveOnAfter($this->excludeRowAction('excludeInModal')),
                    $this->moveOnAfter($this->includeRowAction('includeInModal')),
                    // Inline style: the app's theme build doesn't scan this PHP for Tailwind classes.
                    $this->navigateRowAction('previousRow', -1)->extraAttributes(['style' => 'margin-inline-start: auto']),
                    $this->navigateRowAction('nextRow', 1),
                ],
            ))
            ->action(function (SolarisStagedRecord $record, array $data, array $arguments, Action $action): void {
                if ($arguments[self::SAVE_ARGUMENT] ?? false) {
                    if ($this->isEditing($record)) {
                        $this->saveRowEdits($record, (array) ($data['values'] ?? []), $action);
                    }

                    // Save keeps the modal open: Previous / Next and the comment box still work.
                    $action->halt();
                }

                $this->whileOpen(fn () => $record->addDraftComment((string) ($data['comment'] ?? '')));
            });
    }

    /**
     * Save changes (spec 63): submits the row modal's form with the save
     * argument, so its fields are validated as usual — required fields only
     * then ({@see savingEdits()}), so adding a comment never trips on them.
     */
    protected function saveRowAction(Action $review): Action
    {
        return $review->makeModalSubmitAction('saveRow', [self::SAVE_ARGUMENT => true])
            ->label((string) filament_solaris_trans('review.actions.save_changes'))
            ->icon(SolarisIcon::ReviewRowSave->resolve())
            ->color('primary');
    }

    /**
     * Edit (spec 63 follow-ups): in the Proposed section's header, switches
     * the row modal into edit mode — the Proposed values make way for their
     * inputs, filled from the stored values. Only on a row that can be edited
     * here; the section only offers it in the read-only view.
     */
    protected function editRowAction(SolarisStagedRecord $record, Action $review): Action
    {
        return Action::make('editRow')
            ->label((string) filament_solaris_trans('review.actions.edit'))
            ->icon(SolarisIcon::ReviewRowEdit->resolve())
            ->color('gray')
            ->size(Size::Small)
            ->visible(fn (): bool => $this->canEditRows())
            ->action(function () use ($record, $review): void {
                if ($this->canEditRows()) {
                    $this->switchEditMode($record, $review, editing: true);
                }
            });
    }

    /** Cancel edit, under the inputs: drop the unsaved input and go back to the read-only view. */
    protected function cancelEditAction(SolarisStagedRecord $record, Action $review): Action
    {
        return Action::make('cancelEdit')
            ->label((string) filament_solaris_trans('review.actions.cancel_edit'))
            ->color('gray')
            ->action(fn () => $this->switchEditMode($record, $review, editing: false));
    }

    /** Whether rows can be edited here: the run is in review and its sanitizers can run (spec 63). */
    protected function canEditRows(): bool
    {
        return $this->isOpen() && ($this->rowEditor()?->canSave() ?? false);
    }

    /** Whether the row modal shows this row in edit mode. */
    protected function isEditing(SolarisStagedRecord $record): bool
    {
        return $this->editingRowKey !== null && $this->editingRowKey === (string) $record->getKey() && $this->canEditRows();
    }

    /**
     * Enter or leave edit mode on the row modal's row, (re)filling its inputs
     * with the stored values — leaving drops unsaved input — and rebuilding
     * the modal's schema for the new mode.
     */
    protected function switchEditMode(SolarisStagedRecord $record, Action $review, bool $editing): void
    {
        $this->editingRowKey = $editing ? (string) $record->getKey() : null;

        $index = $review->getNestingIndex();

        data_set($this->mountedActions, $index.'.data.values', $this->editValues($record));

        // The modal's schema is cached for the request: rebuild it for the new mode.
        $this->forgetCachedMountedActionSchemas(fromNestingIndex: $index);
        $this->cacheSchema("mountedActionSchema{$index}", $this->getMountedActionSchema($index, $review));
    }

    /**
     * The row modal: the row's status and reason, its source (with the run's
     * files) next to the AI's proposed values (their inputs in edit mode, in the
     * same place), its draft, the comment box and the history.
     *
     * @return array<int, \Filament\Schemas\Components\Component>
     */
    protected function rowSchema(SolarisStagedRecord $record, Action $review): array
    {
        $part = fn (string $part): ViewComponent => ViewComponent::make('filament-solaris::review.row')
            ->viewData(fn (): array => [
                'part' => $part,
                'record' => $record,
                'run' => $this->run(),
                'columns' => $this->columns(),
                'badges' => $this->metadataBadges($record),
                'files' => $part === 'source' ? $this->fileLinks() : [],
                // In a section, which has the heading.
                'withHeading' => false,
            ]);

        $proposed = $this->isEditing($record)
            ? $this->editSection($record)->footerActions([
                $this->saveRowAction($review),
                $this->cancelEditAction($record, $review),
            ])
            : Section::make((string) filament_solaris_trans('review.row.proposed'))
                ->compact()
                ->headerActions([$this->editRowAction($record, $review)])
                ->schema([$part('proposed')]);

        return [
            $part('summary'),
            Grid::make(['default' => 1, 'md' => 2])->schema([
                Section::make((string) filament_solaris_trans('review.row.source'))->compact()->schema([$part('source')]),
                $proposed->key(self::PROPOSED_SECTION),
            ]),
            $part('draft')->visible($record->hasDraftComment()),
            ...($this->isOpen() ? [
                Textarea::make('comment')
                    ->label((string) filament_solaris_trans('review.comment_field'))
                    ->placeholder((string) filament_solaris_trans('review.comment_placeholder'))
                    ->maxLength(self::COMMENT_MAX_LENGTH)
                    ->rows(3),
            ] : []),
            $part('history')->visible($record->history() !== []),
        ];
    }

    /** Whether the row modal is being submitted by Save changes (not Add comment). */
    protected function savingEdits(): bool
    {
        return ($this->getMountedAction()?->getArguments()[self::SAVE_ARGUMENT] ?? false) === true;
    }

    /**
     * The row modal's edit mode in place of the Proposed values: an input per
     * schema field (spec 63 decision 2), and the proposed values the schema
     * doesn't describe read-only. A failed row's required fields are marked
     * but not enforced: a partial fix is saved and the row stays Failed until
     * its values are complete.
     */
    protected function editSection(SolarisStagedRecord $record): Section
    {
        $editor = $this->rowEditor() ?? throw new LogicException('Edit mode needs the run\'s row editor.');

        $proposed = $record->proposed ?? [];
        $fields = [];

        foreach ($this->editFieldNames($editor, $proposed) as $field) {
            $fields[] = $this->editField($editor, $field, $proposed[$field] ?? null, enforceRequired: $record->reason === null);
        }

        return Section::make((string) filament_solaris_trans('review.row.proposed'))
            ->statePath('values')
            ->columns(2)
            ->compact()
            ->schema($fields);
    }

    /**
     * The row modal's edit fields, in order: the schema's, then the proposed
     * values it doesn't describe.
     *
     * @param  array<string, mixed>  $proposed
     * @return array<int, string>
     */
    protected function editFieldNames(StagedRowEditor $editor, array $proposed): array
    {
        return array_values(array_unique([...$editor->fields(), ...array_map('strval', array_keys($proposed))]));
    }

    protected function editField(StagedRowEditor $editor, string $field, mixed $value, bool $enforceRequired): Field
    {
        $kind = $editor->kind($field, $value);

        $component = match ($kind) {
            StagedRowEditor::TEXT => TextInput::make($field)
                ->minLength(fn (): ?int => $this->intConstraint($editor, $field, 'minLength'))
                ->maxLength(fn (): ?int => $this->intConstraint($editor, $field, 'maxLength')),
            StagedRowEditor::TEXTAREA => Textarea::make($field)
                ->rows(4)
                ->columnSpanFull()
                ->minLength(fn (): ?int => $this->intConstraint($editor, $field, 'minLength'))
                ->maxLength(fn (): ?int => $this->intConstraint($editor, $field, 'maxLength')),
            StagedRowEditor::NUMBER, StagedRowEditor::INTEGER => TextInput::make($field)
                ->numeric()
                ->integer($kind === StagedRowEditor::INTEGER)
                ->minValue($editor->constraint($field, 'minimum'))
                ->maxValue($editor->constraint($field, 'maximum')),
            StagedRowEditor::BOOLEAN => Toggle::make($field),
            StagedRowEditor::ENUM => Select::make($field)
                ->options(array_combine(
                    $editor->enumValues($field),
                    array_map(fn (mixed $v): string => (string) $v, $editor->enumValues($field)),
                )),
            default => $this->readOnlyField($field, $value),
        };

        $component->label($this->run()->fieldLabel($field));

        if ($kind !== null && $kind !== StagedRowEditor::BOOLEAN && $editor->isRequired($field)) {
            $component->markAsRequired()->required(fn (): bool => $enforceRequired && $this->savingEdits());
        }

        return $component;
    }

    /** Lists, objects and fields the schema doesn't describe: shown, never sent back. */
    protected function readOnlyField(string $field, mixed $value): Field
    {
        $isLong = is_array($value) || (is_string($value) && mb_strlen($value) > StagedRowEditor::LONG_TEXT_VALUE_LENGTH);

        $component = $isLong
            ? Textarea::make($field)->rows(3)->columnSpanFull()
            : TextInput::make($field);

        return $component->disabled()->dehydrated(false);
    }

    protected function intConstraint(StagedRowEditor $editor, string $field, string $key): ?int
    {
        $value = $editor->constraint($field, $key);

        return is_int($value) ? $value : null;
    }

    /**
     * The edit fields' values: the proposed values as their inputs show them,
     * read-only ones as the table shows them.
     *
     * @return array<string, mixed>
     */
    protected function editValues(SolarisStagedRecord $record): array
    {
        $editor = $this->rowEditor();

        if ($editor === null) {
            return [];
        }

        $proposed = $record->proposed ?? [];
        $values = [];

        foreach ($this->editFieldNames($editor, $proposed) as $field) {
            $value = $proposed[$field] ?? null;

            $values[$field] = $editor->kind($field, $value) === null
                ? static::displayValue($value)
                : $editor->formValue($field, $value);
        }

        return $values;
    }

    /**
     * Save the row modal's edits while the review is open, then show the
     * stored (sanitized) values in its fields.
     *
     * @param  array<string, mixed>  $values
     */
    protected function saveRowEdits(SolarisStagedRecord $record, array $values, Action $review): void
    {
        $this->whileOpen(function () use ($record, $values, $review): void {
            $editor = $this->rowEditor();

            if ($editor === null || ! $editor->canSave()) {
                return;
            }

            try {
                $saved = $editor->save($record, $values, auth()->user());
            } catch (Throwable $e) {
                report($e);

                Notification::make()->danger()->title((string) filament_solaris_trans('review.notifications.edit_failed'))->send();

                return;
            }

            if (! $saved) {
                Notification::make()->info()->title((string) filament_solaris_trans('review.notifications.edit_unchanged'))->send();

                return;
            }

            // Back to the read-only view, which shows the stored values with their Edited badges.
            $this->switchEditMode($record, $review, editing: false);

            Notification::make()->success()->title((string) filament_solaris_trans('review.notifications.edit_saved'))->send();
        });
    }

    /**
     * Previous / next in the row modal: the neighbour in the table as it is
     * shown (filters, search, sort, across pages). A comment typed but not
     * added is kept as the row's draft first — drafts only reach the AI on
     * Submit review.
     */
    protected function navigateRowAction(string $name, int $step): Action
    {
        return Action::make($name)
            ->label((string) filament_solaris_trans('review.actions.'.($step < 0 ? 'previous' : 'next')))
            ->icon(($step < 0 ? SolarisIcon::ReviewRowPrevious : SolarisIcon::ReviewRowNext)->resolve())
            ->color('gray')
            ->disabled(fn (SolarisStagedRecord $record): bool => $this->neighbourKey($record, $step) === null)
            ->action(function (SolarisStagedRecord $record) use ($step): void {
                $key = $this->neighbourKey($record, $step);

                if ($key === null) {
                    return;
                }

                $this->keepTypedComment($record);
                $this->openRow($key);
            });
    }

    /**
     * After excluding / including in the modal: on to the next row in the
     * table, or close the modal on the last one. The neighbour is taken
     * before the change, so a filter the row no longer matches does not lose
     * the place.
     */
    protected function moveOnAfter(Action $action): Action
    {
        $next = null;

        return $action
            ->before(function (SolarisStagedRecord $record) use (&$next): void {
                $next = $this->neighbourKey($record, 1);
            })
            ->after(function () use (&$next): void {
                $next === null ? $this->unmountAction(cancelParentActions: true) : $this->openRow($next);
            });
    }

    protected function openRow(string $key): void
    {
        $this->replaceMountedAction('review', context: ['table' => true, 'recordKey' => $key]);
    }

    /** Save the row modal's typed comment (if any) as the row's draft, while the review is open. */
    protected function keepTypedComment(SolarisStagedRecord $record): void
    {
        $comment = trim((string) (collect($this->mountedActions)->firstWhere('name', 'review')['data']['comment'] ?? ''));

        if ($comment !== '' && $this->isOpen()) {
            $record->addDraftComment($comment);
        }
    }

    /** "Row 3 · 1 of 2": the row's number, and where it is in the table as shown. */
    protected function rowHeading(SolarisStagedRecord $record): string
    {
        $keys = $this->tableRowKeys();
        $index = array_search((string) $record->getKey(), $keys, true);

        return $index === false
            ? (string) filament_solaris_trans('review.row.heading', ['position' => $record->position + 1])
            : (string) filament_solaris_trans('review.row.heading_in_table', [
                'position' => $record->position + 1,
                'index' => $index + 1,
                'total' => count($keys),
            ]);
    }

    /** The key of the row $step places from $record in the table as shown; null past either end, or when the row is not in it. */
    protected function neighbourKey(SolarisStagedRecord $record, int $step): ?string
    {
        $keys = $this->tableRowKeys();
        $index = array_search((string) $record->getKey(), $keys, true);

        return $index === false ? null : ($keys[$index + $step] ?? null);
    }

    /**
     * The keys of every row the table shows, in its order (filters, search,
     * sort), across pages; once per request.
     *
     * @return list<string>
     */
    protected function tableRowKeys(): array
    {
        if ($this->loadedRowKeys !== null) {
            return $this->loadedRowKeys;
        }

        $query = $this->getFilteredSortedTableQuery() ?? $this->rows()->orderBy('position');

        return $this->loadedRowKeys = $query->pluck($query->getModel()->getQualifiedKeyName())
            ->map(fn (mixed $key): string => (string) $key)
            ->values()
            ->all();
    }

    protected function excludeRowAction(string $name): Action
    {
        return Action::make($name)
            ->label((string) filament_solaris_trans('review.actions.exclude'))
            ->icon(SolarisIcon::ReviewRowExclude->resolve())
            ->color('gray')
            ->visible(fn (SolarisStagedRecord $record): bool => $this->isOpen() && ! $record->isExcluded())
            ->action(fn (SolarisStagedRecord $record) => $this->whileOpen(fn () => $record->exclude()));
    }

    protected function includeRowAction(string $name): Action
    {
        return Action::make($name)
            ->label((string) filament_solaris_trans('review.actions.include'))
            ->icon(SolarisIcon::ReviewRowInclude->resolve())
            ->color('gray')
            ->visible(fn (SolarisStagedRecord $record): bool => $this->isOpen() && $record->isExcluded())
            ->action(fn (SolarisStagedRecord $record) => $this->whileOpen(fn () => $record->include()));
    }
}
