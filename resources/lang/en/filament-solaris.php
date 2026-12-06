<?php

return [

    'notifications' => [
        'rate_limited' => 'Too many AI requests. Please wait a moment.',
        'overloaded' => 'The AI service is currently overloaded. Please try again.',
        'error' => 'Something went wrong with the AI request. Please try again.',
        'timeout' => 'The AI request timed out. Please try again.',
        'success' => 'AI filled :fields.',
        'partial_failure' => 'Could not fill :fields.|Could not fill :fields.',
        'empty_source_fields' => 'Please fill in :fields first.|Please fill in :fields first.',
        'overwrite_warning' => ':fields already has a value and will be overwritten.|:fields already have values and will be overwritten.',
        'transcription_success' => 'Transcription added to :fields.',
        'transcription_empty' => 'No speech detected in the recording.',
        'transcription_error' => 'Could not transcribe the audio. Please try again.',
        'transcription_rate_limited' => 'Too many transcription requests. Please wait a moment.',
        'transcription_overloaded' => 'The transcription service is currently overloaded. Please try again.',
        'microphone_denied' => 'Microphone access is required for dictation.',
        'image_generation_success' => 'AI image generated for :fields.',
        'image_generation_error' => 'Could not generate the image. Please try again.',
        'image_generation_rate_limited' => 'Too many image generation requests. Please wait a moment.',
        'image_generation_store_failed' => 'Could not store the generated image.',
        'transcription_inserted' => 'Transcription inserted.',
        'handler_error' => 'Something went wrong processing the AI result. Please try again.',
        'batch_completed' => 'Processed :count records.',
        'batch_partial_failure' => 'Processed :count records, :failed failed — check logs.',
        'batch_failed' => 'The batch run failed — :failed of :count records were not processed.',
        'batch_queued' => 'Your batch is processing in the background…',
        'download_failures_csv' => 'Download failures (CSV)',
        'download_failures_xlsx' => 'Download failures (XLSX)',
    ],

    'actions' => [
        'batch_progress' => 'Processing :done / :total — :failed failed',
    ],

    'preview' => [
        'modal_heading' => 'Review AI Results',
        'accept' => 'Accept',
        'discard' => 'Discard',
    ],

    'metadata' => [
        'heading' => 'Field Metadata',
        'prompt' => 'Each target field is an object: put the field\'s content in "value" and fill the other keys as described below.',

        'evidence' => [
            'verbatim' => 'Verbatim',
            'derived' => 'Derived',
        ],
        'confidence' => [
            'high' => 'High',
            'medium' => 'Medium',
            'low' => 'Low',
        ],
    ],

    'conversation' => [
        'heading' => 'Conversation',
        'refine_placeholder' => 'Refine the results...',
        'send' => 'Send',
        'initial_message' => 'Here are the AI-generated results. You can refine them by sending a message.',
        'refined_message' => 'I\'ve updated the results based on your feedback.',
        'ai_label' => 'AI',
        'attach_files' => 'Attach files',
    ],

    'review' => [
        'heading' => 'Review the generated rows',
        'nothing_to_refine' => 'Comment on rows, or select rows and comment on them, before submitting the review.',
        'not_staged' => 'This run is not awaiting review (status: :status).',
        'not_owner' => 'This review belongs to another user.',
        'not_reviewable' => 'This run has no owner, so it cannot be reviewed here.',
        'closed' => 'This review is closed (status: :status).',
        'run_status' => [
            'pending' => 'pending',
            'processing' => 'processing',
            'completed' => 'completed',
            'failed' => 'failed',
            'staged' => 'awaiting review',
            'discarded' => 'discarded',
        ],
        'empty' => 'No rows to show.',
        'search_placeholder' => 'Search the proposed values',
        'changed_tooltip' => 'Changed in the last turn',
        'drafts_pending' => '{0} No commented rows to send yet.|{1} :count commented row will be sent.|[2,*] :count commented rows will be sent.',
        'comment_field' => 'Comment',
        'comment_placeholder' => 'What should the AI change in this row?',
        'bulk_comment_help' => 'Added to the draft comment of every selected row, on a new line.',
        'message_field' => 'Message to the AI',
        'message_placeholder' => 'General guidance for this turn (optional). It is sent with the commented rows.',
        'counts' => [
            'ready' => 'Ready',
            'failed' => 'Failed',
            'excluded' => 'Excluded',
            'commented' => 'Commented',
        ],
        'status' => [
            'ready' => 'Ready',
            'failed' => 'Failed',
            'excluded' => 'Excluded',
        ],
        'columns' => [
            'position' => '#',
            'status' => 'Status',
            'draft' => 'Comment',
            'changed' => 'Changed',
        ],
        'filters' => [
            'state' => 'Show',
            'all' => 'All rows',
            'ready' => 'Ready',
            'failed' => 'Failed',
            'commented' => 'Commented',
            'excluded' => 'Excluded',
        ],
        'actions' => [
            'open' => 'Open',
            'comment' => 'Comment',
            'add_comment' => 'Add comment',
            'exclude' => 'Exclude',
            'include' => 'Include',
            'clear_draft' => 'Clear draft comment',
            'submit' => 'Submit review',
            'approve' => '{1} Approve & write :count row|[0,*] Approve & write :count rows',
            'discard' => 'Discard',
        ],
        'confirm' => [
            'approve_heading' => 'Write the reviewed rows?',
            'approve_description' => '{1} :count row will be written. Failed rows are reported as failures; excluded rows are skipped.|[0,*] :count rows will be written. Failed rows are reported as failures; excluded rows are skipped.',
            'discard_heading' => 'Discard this review?',
            'discard_description' => 'All generated rows are deleted and nothing is written.',
        ],
        'row' => [
            'heading' => 'Row :position',
            'source' => 'Source',
            'proposed' => 'Proposed',
            'reason' => 'Reason',
            'draft' => 'Draft comment',
            'history' => 'Comment history',
            'no_source' => 'Generated from scratch: there is no source row.',
            'no_proposed' => 'No proposed values.',
            'no_history' => 'No comments sent yet.',
            'turn' => 'Turn :turn',
            'changed_fields' => 'Changed: :fields',
            'nothing_changed' => 'Nothing changed',
        ],
        'outcome' => [
            'updated' => 'Updated',
            'failed' => 'Failed',
            'no_response' => 'No answer',
        ],
        'notifications' => [
            'not_found' => 'This review no longer exists.',
            'refined' => 'The AI revised the commented rows.',
            'discarded' => 'Review discarded. Nothing was written.',
            'refine_failed' => 'The AI could not revise the rows.',
            'commit_failed' => 'Writing the rows failed.',
            'discard_failed' => 'Discarding the review failed.',
        ],
    ],

    'dictation' => [
        'modal_heading' => 'Record Audio',
        'submit_label' => 'Transcribe',
        'not_supported' => 'Your browser does not support audio recording.',
        'microphone_denied' => 'Microphone access was denied. Please allow microphone access in your browser settings and try again.',
        'toolbar_button_label' => 'Dictate',
    ],

    'image_generation' => [
        'modal_heading' => 'Generate Image',
        'submit_label' => 'Generate',
    ],

    'user_input' => [
        'additional_instructions' => 'Additional instructions',
    ],

    'presets' => [
        'generate' => [
            'prompt' => 'What would you like to generate?',
            'placeholder' => 'Describe what you want...',
        ],
        'translate' => [
            'label' => 'Translate to',
        ],
    ],

    'languages' => [
        'en' => 'English',
        'nl' => 'Dutch',
        'fr' => 'French',
        'de' => 'German',
        'es' => 'Spanish',
        'it' => 'Italian',
        'pt' => 'Portuguese',
        'ja' => 'Japanese',
        'zh' => 'Chinese',
        'ko' => 'Korean',
        'ar' => 'Arabic',
        'ru' => 'Russian',
        'pl' => 'Polish',
        'sv' => 'Swedish',
        'da' => 'Danish',
        'fi' => 'Finnish',
        'no' => 'Norwegian',
    ],

];
