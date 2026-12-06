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
        'heading' => 'Vérifier les lignes générées',
        'nothing_to_refine' => 'Commentez des lignes, ou sélectionnez des lignes et commentez-les, avant d\'envoyer la revue.',
        'not_staged' => 'Cette exécution n\'attend pas de revue (statut : :status).',
        'not_owner' => 'Cette revue appartient à un autre utilisateur.',
        'not_reviewable' => 'Cette exécution n\'a pas de propriétaire et ne peut donc pas être revue ici.',
        'closed' => 'Cette revue est clôturée (statut : :status).',
        'run_status' => [
            'pending' => 'en attente',
            'processing' => 'en cours',
            'completed' => 'terminée',
            'failed' => 'en échec',
            'staged' => 'en attente de revue',
            'discarded' => 'abandonnée',
        ],
        'empty' => 'Aucune ligne à afficher.',
        'search_placeholder' => 'Rechercher dans les valeurs proposées',
        'changed_tooltip' => 'Modifiée au dernier tour',
        'drafts_pending' => '{0} Aucune ligne commentée à envoyer pour l\'instant.|{1} :count ligne commentée sera envoyée.|[2,*] :count lignes commentées seront envoyées.',
        'comment_field' => 'Commentaire',
        'comment_placeholder' => 'Que doit changer l\'IA dans cette ligne ?',
        'bulk_comment_help' => 'Ajouté sur une nouvelle ligne au brouillon de commentaire de chaque ligne sélectionnée.',
        'message_field' => 'Message à l\'IA',
        'message_placeholder' => 'Consigne générale pour ce tour (facultatif). Elle est envoyée avec les lignes commentées.',
        'counts' => [
            'ready' => 'Prêtes',
            'failed' => 'En échec',
            'excluded' => 'Exclues',
            'commented' => 'Commentées',
        ],
        'status' => [
            'ready' => 'Prête',
            'failed' => 'En échec',
            'excluded' => 'Exclue',
        ],
        'columns' => [
            'position' => '#',
            'status' => 'Statut',
            'draft' => 'Commentaire',
            'changed' => 'Modifiée',
        ],
        'filters' => [
            'state' => 'Afficher',
            'all' => 'Toutes les lignes',
            'ready' => 'Prêtes',
            'failed' => 'En échec',
            'commented' => 'Commentées',
            'excluded' => 'Exclues',
        ],
        'actions' => [
            'open' => 'Ouvrir',
            'comment' => 'Commenter',
            'add_comment' => 'Ajouter le commentaire',
            'exclude' => 'Exclure',
            'include' => 'Inclure',
            'clear_draft' => 'Effacer le brouillon de commentaire',
            'submit' => 'Envoyer la revue',
            'approve' => '{0,1} Approuver & écrire :count ligne|[2,*] Approuver & écrire :count lignes',
            'discard' => 'Abandonner',
        ],
        'confirm' => [
            'approve_heading' => 'Écrire les lignes revues ?',
            'approve_description' => '{0,1} :count ligne sera écrite. Les lignes en échec sont signalées comme échecs ; les lignes exclues sont ignorées.|[2,*] :count lignes seront écrites. Les lignes en échec sont signalées comme échecs ; les lignes exclues sont ignorées.',
            'discard_heading' => 'Abandonner cette revue ?',
            'discard_description' => 'Toutes les lignes générées sont supprimées et rien n\'est écrit.',
        ],
        'row' => [
            'heading' => 'Ligne :position',
            'source' => 'Source',
            'proposed' => 'Proposition',
            'reason' => 'Raison',
            'draft' => 'Brouillon de commentaire',
            'history' => 'Historique des commentaires',
            'no_source' => 'Généré de zéro : il n\'y a pas de ligne source.',
            'no_proposed' => 'Aucune valeur proposée.',
            'no_history' => 'Aucun commentaire envoyé pour l\'instant.',
            'turn' => 'Tour :turn',
            'changed_fields' => 'Modifié : :fields',
            'nothing_changed' => 'Rien de modifié',
        ],
        'outcome' => [
            'updated' => 'Mise à jour',
            'failed' => 'En échec',
            'no_response' => 'Pas de réponse',
        ],
        'notifications' => [
            'not_found' => 'Cette revue n\'existe plus.',
            'refined' => 'L\'IA a revu les lignes commentées.',
            'discarded' => 'Revue abandonnée. Rien n\'a été écrit.',
            'refine_failed' => 'L\'IA n\'a pas pu revoir les lignes.',
            'commit_failed' => 'L\'écriture des lignes a échoué.',
            'discard_failed' => 'L\'abandon de la revue a échoué.',
        ],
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
