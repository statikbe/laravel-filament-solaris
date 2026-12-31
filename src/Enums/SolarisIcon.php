<?php

namespace Statikbe\FilamentSolaris\Enums;

use BackedEnum;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use ReflectionEnumBackedCase;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Support\IconDefinition;

/**
 * Every icon the package renders. Each case is a Filament icon alias (`solaris::<value>`) with a default and a description.
 *
 * Override an icon in `config('filament-solaris.icons')` (keyed by the case value) or with
 * `FilamentIcon::register(['solaris::<value>' => ...])`; the latter wins. `php artisan solaris:icons --json` lists them all.
 * An icon an app sets on one instance (an action's `->icon()`, `DictationRichEditorPlugin::icon()`) still wins over both.
 */
enum SolarisIcon: string
{
    public const string ALIAS_PREFIX = 'solaris::';

    // -- Actions --

    #[IconDefinition(Heroicon::OutlinedSparkles, 'Button of the AI actions (AiFormAction, AiGenerateAction) that generate content with AI.')]
    case ActionAi = 'action.ai';

    #[IconDefinition(Heroicon::OutlinedMicrophone, 'Button of the dictation action next to a field, and the dictation button in the rich editor toolbar.')]
    case ActionDictation = 'action.dictation';

    #[IconDefinition(Heroicon::OutlinedPhoto, 'Button of the image generation action that generates an image with AI.')]
    case ActionImageGeneration = 'action.image-generation';

    // -- Dictation modal --

    #[IconDefinition('heroicon-o-microphone', 'Round record / stop button in the dictation modal, before the recording is uploaded.')]
    case DictationRecord = 'dictation.record';

    #[IconDefinition('heroicon-o-check', 'Round button in the dictation modal once the recording is uploaded and transcribed.')]
    case DictationUploaded = 'dictation.uploaded';

    // -- Preview and conversation --

    #[IconDefinition('heroicon-m-information-circle', 'Marker next to a field in the preview modal whose AI metadata (confidence, reasoning) shows in a tooltip.')]
    case PreviewFieldMetadata = 'preview.field-metadata';

    #[IconDefinition(Heroicon::OutlinedPaperAirplane, 'Send button of the refinement message in the conversational preview modal.')]
    case ConversationSend = 'conversation.send';

    #[IconDefinition(Heroicon::OutlinedPaperClip, 'Attach-files button of the refinement message in the conversational preview modal.')]
    case ConversationAttachment = 'conversation.attachment';

    // -- Navigation --

    #[IconDefinition(Heroicon::OutlinedClipboardDocumentCheck, 'Sidebar navigation item of the Reviews page: the staged AI runs awaiting review.')]
    case NavigationReviews = 'navigation.reviews';

    // -- Unfinished reviews (AiGenerateAction) --

    #[IconDefinition(Heroicon::OutlinedClock, 'Icon of the modal that lists unfinished reviews before a new run starts.')]
    case UnfinishedReviewsModal = 'unfinished-reviews.modal';

    #[IconDefinition(Heroicon::ArrowUturnRight, 'Resume button of an unfinished review in the unfinished-reviews modal.')]
    case UnfinishedReviewsResume = 'unfinished-reviews.resume';

    #[IconDefinition(Heroicon::OutlinedExclamationTriangle, 'Icon of the confirmation asked when closing a review that is still open (keep it or discard it).')]
    case ReviewCloseConfirm = 'review.close.confirm';

    // -- Review: table tabs --

    #[IconDefinition('heroicon-o-queue-list', 'Review table tab "All": every staged row of the run.')]
    case ReviewTabAll = 'review.tab.all';

    #[IconDefinition('heroicon-o-check-circle', 'Review table tab "Ready": rows that will be written on approve.')]
    case ReviewTabReady = 'review.tab.ready';

    #[IconDefinition('heroicon-o-exclamation-triangle', 'Review table tab "Needs attention": rows with a field whose AI metadata asks for a look.')]
    case ReviewTabNeedsAttention = 'review.tab.needs-attention';

    #[IconDefinition('heroicon-o-x-circle', 'Review table tab "Failed": rows the AI could not generate.')]
    case ReviewTabFailed = 'review.tab.failed';

    #[IconDefinition('heroicon-o-chat-bubble-left', 'Review table tab "Commented": rows with a draft comment for the next refine turn.')]
    case ReviewTabCommented = 'review.tab.commented';

    #[IconDefinition('heroicon-o-eye-slash', 'Review table tab "Excluded": rows left out of the write.')]
    case ReviewTabExcluded = 'review.tab.excluded';

    // -- Review: table columns, badges and callouts --

    #[IconDefinition(Heroicon::ChatBubbleLeftEllipsis, 'Review table column marking a row that has a draft comment.')]
    case ReviewColumnDraft = 'review.column.draft';

    #[IconDefinition(Heroicon::Sparkles, 'Review table column marking a row the AI changed in the last refine turn.')]
    case ReviewColumnChanged = 'review.column.changed';

    #[IconDefinition(Heroicon::PencilSquare, 'Badge on a value edited by hand, in the row modal and in the row history.')]
    case ReviewBadgeEdited = 'review.badge.edited';

    #[IconDefinition('heroicon-m-queue-list', 'Badge in the row history on a message that was applied to all rows.')]
    case ReviewBadgeSentToAll = 'review.badge.sent-to-all';

    #[IconDefinition('heroicon-o-exclamation-triangle', 'Callout above the review table telling how many rows failed with an error.')]
    case ReviewErrors = 'review.errors';

    // -- Review: files --

    #[IconDefinition(Heroicon::OutlinedPaperClip, 'Button beside the review table that shows or hides the files the run was generated from.')]
    case ReviewFilesToggle = 'review.files.toggle';

    #[IconDefinition(Heroicon::OutlinedArrowDownTray, 'Download link of a file the run was generated from, beside the review table and in the row modal.')]
    case ReviewFilesDownload = 'review.files.download';

    // -- Review: row and bulk actions --

    #[IconDefinition(Heroicon::Eye, 'Icon button that opens a row: in the review table and in the problems table.')]
    case ReviewRowOpen = 'review.row.open';

    #[IconDefinition(Heroicon::EyeSlash, 'Exclude action on a review row (table, row modal and bulk action): leaves the row out of the write.')]
    case ReviewRowExclude = 'review.row.exclude';

    #[IconDefinition(Heroicon::Eye, 'Include action on an excluded review row (table, row modal and bulk action): puts the row back.')]
    case ReviewRowInclude = 'review.row.include';

    #[IconDefinition(Heroicon::ChevronLeft, 'Previous button in the review row modal: opens the row above in the table.')]
    case ReviewRowPrevious = 'review.row.previous';

    #[IconDefinition(Heroicon::ChevronRight, 'Next button in the review row modal: opens the row below in the table.')]
    case ReviewRowNext = 'review.row.next';

    #[IconDefinition(Heroicon::PencilSquare, 'Edit button in the review row modal: switches the proposed values to inputs.')]
    case ReviewRowEdit = 'review.row.edit';

    #[IconDefinition(Heroicon::Check, 'Save changes button in the review row modal: stores the values edited by hand.')]
    case ReviewRowSave = 'review.row.save';

    #[IconDefinition(Heroicon::ChatBubbleLeftEllipsis, 'Bulk action on the review table that adds a comment to the selected rows.')]
    case ReviewBulkComment = 'review.bulk.comment';

    #[IconDefinition(Heroicon::XMark, 'Bulk action on the review table that clears the draft comments of the selected rows.')]
    case ReviewBulkClearDraft = 'review.bulk.clear-draft';

    // -- Review: run actions --

    #[IconDefinition(Heroicon::PaperAirplane, 'Submit review button: sends the commented rows to the AI for a refine turn.')]
    case ReviewRunSubmit = 'review.run.submit';

    #[IconDefinition(Heroicon::QueueList, 'Apply to all rows button: sends the general message to every row of the tab.')]
    case ReviewRunApplyToAll = 'review.run.apply-to-all';

    #[IconDefinition(Heroicon::PaperAirplane, 'Icon of the confirmation asked before applying the general message to all rows.')]
    case ReviewRunApplyToAllConfirm = 'review.run.apply-to-all-confirm';

    #[IconDefinition(Heroicon::Check, 'Approve button: writes the ready rows of the run.')]
    case ReviewRunApprove = 'review.run.approve';

    #[IconDefinition(Heroicon::Trash, 'Discard button of a staged run: on the review and in the unfinished-reviews modal.')]
    case ReviewRunDiscard = 'review.run.discard';

    #[IconDefinition('heroicon-o-arrow-left', 'Back link on the review page of a closed run, to the Reviews list.')]
    case ReviewRunBack = 'review.run.back';

    // -- Review: problems table --

    #[IconDefinition('heroicon-o-queue-list', 'Problems table tab "All": every problem of the run.')]
    case ProblemsTabAll = 'problems.tab.all';

    #[IconDefinition('heroicon-o-x-circle', 'Problems table tab "Failed": rows the AI could not generate.')]
    case ProblemsKindFailure = 'problems.kind.failure';

    #[IconDefinition('heroicon-o-minus-circle', 'Problems table tab "Discarded": AI output that was dropped (e.g. an unknown identifier).')]
    case ProblemsKindDiscard = 'problems.kind.discard';

    #[IconDefinition('heroicon-o-exclamation-triangle', 'Problems table tab "Hook error": rows whose after-written hook threw.')]
    case ProblemsKindHookError = 'problems.kind.hook-error';

    #[IconDefinition('heroicon-m-exclamation-triangle', 'Marker on a problem caused by an error (an exception) rather than an AI answer.')]
    case ProblemsError = 'problems.error';

    #[IconDefinition(Heroicon::OutlinedArrowDownTray, 'Download buttons of the failure report (CSV, XLSX) above the problems table.')]
    case ProblemsDownload = 'problems.download';

    /**
     * The Filament icon alias, e.g. "solaris::review.tab.ready".
     */
    public function alias(): string
    {
        return self::ALIAS_PREFIX.$this->value;
    }

    /**
     * The icon to render: a registered Filament alias override, else the default.
     */
    public function resolve(): string|BackedEnum|Htmlable
    {
        return FilamentIcon::resolve($this->alias()) ?? $this->default();
    }

    public function isOverridden(): bool
    {
        return FilamentIcon::resolve($this->alias()) !== null;
    }

    public function default(): string|BackedEnum
    {
        return $this->definition()->default;
    }

    public function description(): string
    {
        return $this->definition()->description;
    }

    /**
     * The config overrides as Filament icon aliases; keys that match no case are ignored.
     *
     * @return array<string, string|BackedEnum|Htmlable>
     */
    public static function configOverrides(): array
    {
        $overrides = [];

        foreach (FilamentSolaris::config()->getIconOverrides() as $value => $icon) {
            $case = self::tryFrom((string) $value);

            if ($case !== null) {
                $overrides[$case->alias()] = $icon;
            }
        }

        return $overrides;
    }

    private function definition(): IconDefinition
    {
        /** @var array<string, IconDefinition> $definitions */
        static $definitions = [];

        return $definitions[$this->name] ??= (new ReflectionEnumBackedCase(self::class, $this->name))
            ->getAttributes(IconDefinition::class)[0]
            ->newInstance();
    }
}
