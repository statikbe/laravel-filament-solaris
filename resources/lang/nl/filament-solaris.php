<?php

return [

    'notifications' => [
        'rate_limited' => 'Te veel AI-verzoeken. Wacht even.',
        'overloaded' => 'De AI-dienst is momenteel overbelast. Probeer het opnieuw.',
        'error' => 'Er ging iets mis met het AI-verzoek. Probeer het opnieuw.',
        'timeout' => 'Het AI-verzoek is verlopen. Probeer het opnieuw.',
        'success' => 'AI heeft :fields ingevuld.',
        'partial_failure' => 'Kon :fields niet invullen.|Kon :fields niet invullen.',
        'empty_source_fields' => 'Vul eerst :fields in.|Vul eerst :fields in.',
        'overwrite_warning' => ':fields bevat al een waarde en zal worden overschreven.|:fields bevatten al waarden en zullen worden overschreven.',
        'transcription_success' => 'Transcriptie toegevoegd aan :fields.',
        'transcription_empty' => 'Geen spraak gedetecteerd in de opname.',
        'transcription_error' => 'Kon de audio niet transcriberen. Probeer het opnieuw.',
        'transcription_rate_limited' => 'Te veel transcriptieverzoeken. Wacht even.',
        'transcription_overloaded' => 'De transcriptiedienst is momenteel overbelast. Probeer het opnieuw.',
        'microphone_denied' => 'Microfoontoegang is vereist voor dictatie.',
        'transcription_inserted' => 'Transcriptie ingevoegd.',
        'handler_error' => 'Er ging iets mis bij het verwerken van het AI-resultaat. Probeer het opnieuw.',
        'batch_completed' => ':count records verwerkt.',
        'batch_partial_failure' => ':count records verwerkt, :failed mislukt — zie logs.',
        'batch_failed' => 'De batchverwerking is mislukt — :failed van :count records niet verwerkt.',
        'batch_queued' => 'Je batch wordt op de achtergrond verwerkt…',
        'download_failures_csv' => 'Fouten downloaden (CSV)',
        'download_failures_xlsx' => 'Fouten downloaden (XLSX)',
    ],

    'actions' => [
        'batch_progress' => 'Bezig :done / :total — :failed mislukt',
    ],

    'preview' => [
        'modal_heading' => 'AI-resultaten bekijken',
        'accept' => 'Accepteren',
        'discard' => 'Verwerpen',
    ],

    'metadata' => [
        'heading' => 'Veldmetadata',
        'prompt' => 'Elk doelveld is een object: zet de inhoud van het veld in "value" en vul de andere sleutels in zoals hieronder beschreven.',

        'evidence' => [
            'verbatim' => 'Letterlijk',
            'derived' => 'Afgeleid',
        ],
        'confidence' => [
            'high' => 'Hoog',
            'medium' => 'Gemiddeld',
            'low' => 'Laag',
        ],
    ],

    'conversation' => [
        'heading' => 'Conversatie',
        'refine_placeholder' => 'Verfijn de resultaten...',
        'send' => 'Versturen',
        'initial_message' => 'Hier zijn de AI-gegenereerde resultaten. U kunt ze verfijnen door een bericht te sturen.',
        'refined_message' => 'Ik heb de resultaten bijgewerkt op basis van uw feedback.',
        'ai_label' => 'AI',
        'attach_files' => 'Bestanden toevoegen',
    ],

    'review' => [
        'nothing_to_refine' => 'Geef commentaar op rijen, of selecteer rijen en geef er commentaar op, voor u de review verstuurt.',
        'not_staged' => 'Deze run wacht niet op een review (status: :status).',
        'not_owner' => 'Deze review is van een andere gebruiker.',
    ],

    'dictation' => [
        'modal_heading' => 'Audio opnemen',
        'submit_label' => 'Transcriberen',
        'not_supported' => 'Uw browser ondersteunt geen audio-opname.',
        'microphone_denied' => 'Microfoontoegang is geweigerd. Sta microfoontoegang toe in uw browserinstellingen en probeer het opnieuw.',
        'toolbar_button_label' => 'Dicteren',
    ],

    'user_input' => [
        'additional_instructions' => 'Bijkomende instructies',
    ],

    'presets' => [
        'generate' => [
            'prompt' => 'Wat wilt u genereren?',
            'placeholder' => 'Beschrijf wat u wilt...',
        ],
        'translate' => [
            'label' => 'Vertalen naar',
        ],
    ],

    'languages' => [
        'en' => 'Engels',
        'nl' => 'Nederlands',
        'fr' => 'Frans',
        'de' => 'Duits',
        'es' => 'Spaans',
        'it' => 'Italiaans',
        'pt' => 'Portugees',
        'ja' => 'Japans',
        'zh' => 'Chinees',
        'ko' => 'Koreaans',
        'ar' => 'Arabisch',
        'ru' => 'Russisch',
        'pl' => 'Pools',
        'sv' => 'Zweeds',
        'da' => 'Deens',
        'fi' => 'Fins',
        'no' => 'Noors',
    ],

];
