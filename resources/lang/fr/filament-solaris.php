<?php

return [

    'notifications' => [
        'rate_limited' => 'Trop de demandes IA. Veuillez patienter un instant.',
        'overloaded' => 'Le service IA est actuellement surchargé. Veuillez réessayer.',
        'error' => "Une erreur s'est produite avec la demande IA. Veuillez réessayer.",
        'timeout' => 'La demande IA a expiré. Veuillez réessayer.',
        'success' => "L'IA a rempli :fields.",
        'partial_failure' => 'Impossible de remplir :fields.|Impossible de remplir :fields.',
        'empty_source_fields' => "Veuillez d'abord remplir :fields.|Veuillez d'abord remplir :fields.",
        'overwrite_warning' => ':fields contient déjà une valeur et sera écrasé.|:fields contiennent déjà des valeurs et seront écrasés.',
        'transcription_success' => 'Transcription ajoutée à :fields.',
        'transcription_empty' => "Aucune parole détectée dans l'enregistrement.",
        'transcription_error' => "Impossible de transcrire l'audio. Veuillez réessayer.",
        'transcription_rate_limited' => 'Trop de demandes de transcription. Veuillez patienter un instant.',
        'transcription_overloaded' => 'Le service de transcription est actuellement surchargé. Veuillez réessayer.',
        'microphone_denied' => 'L\'accès au microphone est requis pour la dictée.',
        'transcription_inserted' => 'Transcription insérée.',
        'handler_error' => 'Une erreur est survenue lors du traitement du résultat de l\'IA. Veuillez réessayer.',
        'batch_completed' => ':count enregistrements traités.',
        'batch_partial_failure' => ':count enregistrements traités, :failed en échec — voir les logs.',
        'batch_failed' => 'Le traitement par lot a échoué — :failed sur :count enregistrements non traités.',
        'batch_queued' => 'Votre lot est en cours de traitement en arrière-plan…',
        'download_failures_csv' => 'Télécharger les échecs (CSV)',
        'download_failures_xlsx' => 'Télécharger les échecs (XLSX)',
    ],

    'actions' => [
        'batch_progress' => 'Traitement :done / :total — :failed en échec',
    ],

    'preview' => [
        'modal_heading' => 'Vérifier les résultats IA',
        'accept' => 'Accepter',
        'discard' => 'Rejeter',
    ],

    'metadata' => [
        'heading' => 'Métadonnées des champs',
        'prompt' => 'Chaque champ cible est un objet : placez le contenu du champ dans "value" et remplissez les autres clés comme décrit ci-dessous.',

        'evidence' => [
            'verbatim' => 'Littéral',
            'derived' => 'Dérivé',
        ],
        'confidence' => [
            'high' => 'Élevée',
            'medium' => 'Moyenne',
            'low' => 'Faible',
        ],
    ],

    'conversation' => [
        'heading' => 'Conversation',
        'refine_placeholder' => 'Affiner les résultats...',
        'send' => 'Envoyer',
        'initial_message' => 'Voici les résultats générés par l\'IA. Vous pouvez les affiner en envoyant un message.',
        'refined_message' => 'J\'ai mis à jour les résultats en fonction de vos commentaires.',
        'ai_label' => 'IA',
        'attach_files' => 'Joindre des fichiers',
    ],

    'review' => [
        'nothing_to_refine' => 'Commentez des lignes, ou sélectionnez des lignes et commentez-les, avant d\'envoyer la revue.',
        'not_staged' => 'Cette exécution n\'attend pas de revue (statut : :status).',
        'not_owner' => 'Cette revue appartient à un autre utilisateur.',
    ],

    'dictation' => [
        'modal_heading' => 'Enregistrer l\'audio',
        'submit_label' => 'Transcrire',
        'not_supported' => 'Votre navigateur ne prend pas en charge l\'enregistrement audio.',
        'microphone_denied' => 'L\'accès au microphone a été refusé. Veuillez autoriser l\'accès au microphone dans les paramètres de votre navigateur et réessayer.',
        'toolbar_button_label' => 'Dicter',
    ],

    'user_input' => [
        'additional_instructions' => 'Instructions supplémentaires',
    ],

    'presets' => [
        'generate' => [
            'prompt' => 'Que souhaitez-vous générer ?',
            'placeholder' => 'Décrivez ce que vous voulez...',
        ],
        'translate' => [
            'label' => 'Traduire en',
        ],
    ],

    'languages' => [
        'en' => 'Anglais',
        'nl' => 'Néerlandais',
        'fr' => 'Français',
        'de' => 'Allemand',
        'es' => 'Espagnol',
        'it' => 'Italien',
        'pt' => 'Portugais',
        'ja' => 'Japonais',
        'zh' => 'Chinois',
        'ko' => 'Coréen',
        'ar' => 'Arabe',
        'ru' => 'Russe',
        'pl' => 'Polonais',
        'sv' => 'Suédois',
        'da' => 'Danois',
        'fi' => 'Finnois',
        'no' => 'Norvégien',
    ],

];
