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
        'heading' => 'Gegenereerde rijen nakijken',
        'nothing_to_refine' => 'Geef commentaar op rijen, of selecteer rijen en geef er commentaar op, voor u de review verstuurt.',
        'not_staged' => 'Deze run wacht niet op een review (status: :status).',
        'not_owner' => 'Deze review is van een andere gebruiker.',
        'not_reviewable' => 'Deze run heeft geen eigenaar en kan hier dus niet nagekeken worden.',
        'closed' => 'Deze review is afgesloten (status: :status).',
        'run_status' => [
            'pending' => 'in wachtrij',
            'processing' => 'bezig',
            'completed' => 'voltooid',
            'failed' => 'mislukt',
            'staged' => 'wacht op review',
            'discarded' => 'verworpen',
        ],
        'empty' => 'Geen rijen om te tonen.',
        'search_placeholder' => 'Zoek in de voorgestelde waarden',
        'changed_tooltip' => 'Gewijzigd in de laatste beurt',
        'drafts_pending' => '{0} Nog geen rijen met commentaar om te versturen.|{1} :count rij met commentaar wordt verstuurd.|[2,*] :count rijen met commentaar worden verstuurd.',
        'comment_field' => 'Commentaar',
        'comment_placeholder' => 'Wat moet de AI aan deze rij veranderen?',
        'bulk_comment_help' => 'Wordt op een nieuwe regel toegevoegd aan het conceptcommentaar van elke geselecteerde rij.',
        'message_field' => 'Bericht aan de AI',
        'message_placeholder' => 'Algemene richtlijn voor deze beurt (optioneel). Wordt samen met de rijen met commentaar verstuurd.',
        'counts' => [
            'ready' => 'Klaar',
            'failed' => 'Mislukt',
            'excluded' => 'Uitgesloten',
            'commented' => 'Met commentaar',
        ],
        'status' => [
            'ready' => 'Klaar',
            'failed' => 'Mislukt',
            'excluded' => 'Uitgesloten',
        ],
        'columns' => [
            'position' => '#',
            'status' => 'Status',
            'draft' => 'Commentaar',
            'changed' => 'Gewijzigd',
        ],
        'filters' => [
            'state' => 'Toon',
            'all' => 'Alle rijen',
            'ready' => 'Klaar',
            'failed' => 'Mislukt',
            'commented' => 'Met commentaar',
            'excluded' => 'Uitgesloten',
        ],
        'actions' => [
            'open' => 'Openen',
            'comment' => 'Commentaar geven',
            'add_comment' => 'Commentaar toevoegen',
            'exclude' => 'Uitsluiten',
            'include' => 'Opnemen',
            'clear_draft' => 'Conceptcommentaar wissen',
            'submit' => 'Review versturen',
            'approve' => '{1} Goedkeuren & :count rij wegschrijven|[0,*] Goedkeuren & :count rijen wegschrijven',
            'discard' => 'Verwerpen',
        ],
        'confirm' => [
            'approve_heading' => 'De nagekeken rijen wegschrijven?',
            'approve_description' => '{1} :count rij wordt weggeschreven. Mislukte rijen worden als fouten gemeld; uitgesloten rijen worden overgeslagen.|[0,*] :count rijen worden weggeschreven. Mislukte rijen worden als fouten gemeld; uitgesloten rijen worden overgeslagen.',
            'discard_heading' => 'Deze review verwerpen?',
            'discard_description' => 'Alle gegenereerde rijen worden verwijderd en er wordt niets weggeschreven.',
        ],
        'row' => [
            'heading' => 'Rij :position',
            'source' => 'Bron',
            'proposed' => 'Voorstel',
            'reason' => 'Reden',
            'draft' => 'Conceptcommentaar',
            'history' => 'Commentaargeschiedenis',
            'no_source' => 'Vanaf nul gegenereerd: er is geen bronrij.',
            'no_proposed' => 'Geen voorgestelde waarden.',
            'no_history' => 'Nog geen commentaar verstuurd.',
            'turn' => 'Beurt :turn',
            'changed_fields' => 'Gewijzigd: :fields',
            'nothing_changed' => 'Niets gewijzigd',
        ],
        'outcome' => [
            'updated' => 'Bijgewerkt',
            'failed' => 'Mislukt',
            'no_response' => 'Geen antwoord',
        ],
        'notifications' => [
            'not_found' => 'Deze review bestaat niet meer.',
            'refined' => 'De AI heeft de rijen met commentaar herwerkt.',
            'discarded' => 'Review verworpen. Er is niets weggeschreven.',
            'refine_failed' => 'De AI kon de rijen niet herwerken.',
            'commit_failed' => 'Het wegschrijven van de rijen is mislukt.',
            'discard_failed' => 'Het verwerpen van de review is mislukt.',
        ],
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
