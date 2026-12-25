<?php

/*
 * Contenu du guide d'utilisation (page « Guide d'utilisation »).
 *
 * Les étapes et leurs images sont dans steps.json, sous la même clé que le tutoriel.
 *
 * Tutoriel :
 *  - page : page ou ressource Filament ouverte par « Le faire maintenant » ; le
 *    tutoriel est masqué si la personne n'y a pas accès (liste = la première accessible) ;
 *  - need : droit exigé en plus (create, admin, collect, savings, adjust) ;
 *  - words : autres mots avec lesquels on peut le chercher.
 */

use App\Filament\Pages;
use App\Filament\Resources;

return [
    'sections' => [
        'demarrer' => [
            'title' => 'Bien démarrer', 'subtitle' => 'Se connecter, préparer l’entreprise et l’équipe',
            'icon' => 'heroicon-o-rocket-launch', 'color' => '#4f46e5', 'videos' => ['overview', 'admin'],
            'topics' => [
                'connexion' => ['title' => 'Se connecter', 'intro' => 'À faire chaque jour avant de commencer à travailler.', 'tip' => 'Mot de passe oublié ? L’administrateur peut en définir un nouveau dans « Utilisateurs & Rôles ».', 'words' => 'login mot de passe identifiant compte'],
                'entreprise' => ['title' => 'Renseigner son entreprise', 'intro' => 'Ces informations s’impriment sur les factures, les devis et les reçus. À faire une seule fois.', 'page' => 'profile', 'need' => 'admin', 'words' => 'logo adresse ifu pied de page paramètres profil'],
                'utilisateur' => ['title' => 'Ajouter un utilisateur', 'intro' => 'Chaque personne doit avoir son propre compte : c’est ce qui permet de savoir qui a fait quoi.', 'tip' => 'Ne partagez jamais un même compte entre deux personnes.', 'page' => Resources\UserResource::class, 'need' => 'create', 'words' => 'employé caissier vendeur compte personnel boutique'],
                'invitation' => ['title' => 'Inviter un collaborateur par lien', 'intro' => 'Une autre façon d’ajouter quelqu’un : il crée lui-même son mot de passe.', 'page' => Resources\InvitationResource::class, 'need' => 'create', 'words' => 'whatsapp email équipe'],
                'roles' => ['title' => 'Régler les droits de chacun', 'intro' => 'Un rôle regroupe ce qu’une personne peut voir et faire.', 'page' => Resources\RoleResource::class, 'need' => 'admin', 'words' => 'permission autorisation accès menu interdire'],
            ],
        ],
        'caisse' => [
            'title' => 'Vendre à la caisse', 'subtitle' => 'De l’ouverture à la fermeture de la journée',
            'icon' => 'heroicon-o-computer-desktop', 'color' => '#059669', 'videos' => ['pos'],
            'topics' => [
                'caisse_ouvrir' => ['title' => 'Ouvrir la caisse', 'intro' => 'La première action de la journée. Sans caisse ouverte, aucune vente n’est possible.', 'page' => Pages\Cashier\CashRegisterPage::class, 'words' => 'session fond de caisse matin commencer'],
                'caisse_vente' => ['title' => 'Faire une vente et imprimer le ticket', 'intro' => 'Le parcours complet, du choix du produit au ticket remis au client.', 'page' => Pages\Cashier\CashRegisterPage::class, 'words' => 'encaisser vendre client espèces mobile money carte monnaie reçu scanner'],
                'caisse_credit' => ['title' => 'Vendre à crédit ou avec un acompte', 'intro' => 'Le client emporte la marchandise et paiera le reste plus tard.', 'tip' => 'Choisissez toujours le client : c’est à son nom que le reste à payer sera inscrit.', 'page' => Pages\Cashier\CashRegisterPage::class, 'words' => 'vente dette avance partiel payer plus tard reste'],
                'payer_epargne' => ['title' => 'Payer avec l’épargne du client', 'intro' => 'Un client qui a un solde de tontine peut l’utiliser pour régler ses achats.', 'page' => Pages\Cashier\CashRegisterPage::class, 'words' => 'tontine solde'],
                'caisse_encaisser' => ['title' => 'Encaisser une facture impayée', 'intro' => 'Quand un client revient régler ce qu’il doit.', 'page' => Pages\Cashier\CashRegisterPage::class, 'words' => 'dette solder règlement reste'],
                'retrait_marchandise' => ['title' => 'Vendre maintenant, retirer plus tard', 'intro' => 'Le client paie aujourd’hui, mais laisse ses articles au magasin.', 'page' => Resources\SaleResource::class, 'words' => 'à retirer marchandise garder réserver laisser magasin'],
                'caisse_fermer' => ['title' => 'Fermer la caisse', 'intro' => 'La dernière action de la journée : compter le tiroir et vérifier l’écart.', 'tip' => 'L’argent de la tontine n’entre pas dans ce comptage : rangez-le à part.', 'page' => Pages\Cashier\CashRegisterPage::class, 'words' => 'clôture écart compter soir manque'],
                'sessions' => ['title' => 'Retrouver une journée de caisse', 'intro' => 'Pour contrôler une journée passée ou retélécharger son rapport.', 'page' => Pages\Cashier\CashSessionsHistory::class, 'words' => 'historique rapport ancien'],
            ],
        ],
        'factures' => [
            'title' => 'Factures et clients', 'subtitle' => 'Factures, devis, livraisons et argent à recevoir',
            'icon' => 'heroicon-o-document-text', 'color' => '#0284c7', 'videos' => ['sales'],
            'topics' => [
                'client' => ['title' => 'Enregistrer un client', 'intro' => 'Indispensable pour les ventes à crédit, les factures à son nom et la tontine.', 'page' => Resources\CustomerResource::class, 'need' => 'create', 'words' => 'acheteur téléphone ifu ajouter'],
                'vente' => ['title' => 'Créer une facture de vente', 'intro' => 'À utiliser quand le client demande une facture détaillée à son nom.', 'page' => Resources\SaleResource::class, 'need' => 'create', 'words' => 'facturer nouvelle vente'],
                'vente_paiement' => ['title' => 'Enregistrer le paiement d’une facture', 'intro' => 'La facture reste « Non payé » tant que cette étape n’est pas faite.', 'page' => Resources\SaleResource::class, 'words' => 'régler acompte payé'],
                'vente_facture' => ['title' => 'Télécharger, imprimer ou envoyer une facture', 'intro' => 'La dernière étape : remettre la facture au client.', 'page' => Resources\SaleResource::class, 'words' => 'pdf email imprimante partager'],
                'vente_avoir' => ['title' => 'Annuler une vente avec un avoir', 'intro' => 'Pour un retour de marchandise ou une erreur sur une vente terminée.', 'tip' => 'L’avoir est déduit le jour où vous le faites : les chiffres des mois passés ne changent pas.', 'page' => Resources\SaleResource::class, 'words' => 'rembourser retour erreur supprimer annulation'],
                'creances' => ['title' => 'Suivre et encaisser les dettes', 'intro' => 'La liste de tout l’argent qui reste à recevoir.', 'page' => Pages\CreancesClients::class, 'words' => 'créances qui me doit impayé relance'],
                'devis' => ['title' => 'Créer un devis', 'intro' => 'Une proposition de prix, sans effet sur le stock ni sur les ventes.', 'page' => Resources\QuoteResource::class, 'need' => 'create', 'words' => 'pro forma proforma proposition prix'],
                'devis_vente' => ['title' => 'Transformer un devis en vente', 'intro' => 'Quand le client accepte la proposition.', 'page' => Resources\QuoteResource::class, 'words' => 'accepter convertir'],
                'livraison' => ['title' => 'Faire un bon de livraison', 'intro' => 'Le document qui accompagne la marchandise et que le client signe.', 'page' => Resources\DeliveryNoteResource::class, 'need' => 'create', 'words' => 'livrer transporteur colis'],
                'commande' => ['title' => 'Programmer une commande régulière', 'intro' => 'Pour un client qui achète la même chose chaque semaine ou chaque mois.', 'tip' => 'La vente n’est pas créée toute seule à la date prévue : lancez-la avec « Exécuter maintenant ».', 'page' => Resources\RecurringOrderResource::class, 'need' => 'create', 'words' => 'abonnement récurrente automatique'],
                'classements' => ['title' => 'Voir les meilleurs vendeurs et clients', 'intro' => 'Pour récompenser les bons vendeurs et choyer les bons clients.', 'page' => Pages\CustomersRanking::class, 'words' => 'classement top performance fidèle'],
            ],
        ],
        'produits' => [
            'title' => 'Produits', 'subtitle' => 'Enregistrer ce que vous vendez, avec le bon prix',
            'icon' => 'heroicon-o-tag', 'color' => '#d97706', 'videos' => [],
            'topics' => [
                'produit' => ['title' => 'Enregistrer un produit', 'intro' => 'Le produit doit exister avant de pouvoir être vendu.', 'tip' => 'Beaucoup de produits à saisir ? Importez-les en une fois depuis Excel.', 'page' => Resources\ProductResource::class, 'need' => 'create', 'words' => 'article ajouter prix tva code-barres'],
                'produit_modif' => ['title' => 'Changer un prix ou une fiche', 'intro' => 'Pour changer un prix, corriger un nom ou un seuil d’alerte.', 'page' => Resources\ProductResource::class, 'need' => 'edit', 'words' => 'modifier tarif augmenter'],
                'import_produits' => ['title' => 'Importer ses produits depuis Excel', 'intro' => 'La méthode la plus rapide pour démarrer avec un grand catalogue.', 'tip' => 'Faites d’abord un essai avec deux ou trois lignes. Pour changer seulement des prix, les colonnes « nom » et « prix_vente » suffisent : le reste de la fiche ne bouge pas.', 'page' => Pages\ImportProducts::class, 'words' => 'fichier liste masse csv'],
                'etiquettes' => ['title' => 'Imprimer des étiquettes code-barres', 'intro' => 'Utile pour les articles qui n’ont pas de code-barres d’origine.', 'tip' => 'Si l’emballage a déjà un code-barres, enregistrez-le sur la fiche du produit : la caisse le lit directement.', 'page' => Resources\ProductResource::class, 'words' => 'scanner coller imprimer'],
                'stock_ajuster' => ['title' => 'Corriger la quantité d’un produit', 'intro' => 'Pour une casse, une perte ou une erreur sur un seul produit. Pour tout recompter, faites un inventaire.', 'page' => Resources\ProductResource::class, 'need' => 'edit', 'words' => 'stock ajuster casse perte vol'],
            ],
        ],
        'stock' => [
            'title' => 'Stock et achats', 'subtitle' => 'Approvisionner, déplacer et recompter',
            'icon' => 'heroicon-o-cube', 'color' => '#ea580c', 'videos' => ['stock'],
            'topics' => [
                'fournisseur' => ['title' => 'Enregistrer un fournisseur', 'intro' => 'À faire avant le premier achat chez lui.', 'page' => Resources\SupplierResource::class, 'need' => 'create', 'words' => 'grossiste'],
                'achat' => ['title' => 'Enregistrer un achat', 'intro' => 'Pour faire entrer dans le stock la marchandise livrée.', 'page' => Resources\PurchaseResource::class, 'need' => 'create', 'words' => 'approvisionnement réception entrer stock commander'],
                'achat_paiement' => ['title' => 'Payer un fournisseur', 'intro' => 'Un achat reste « Impayé » tant que son paiement n’est pas enregistré.', 'page' => Resources\PurchaseResource::class, 'need' => 'edit', 'words' => 'dette régler'],
                'transfert' => ['title' => 'Envoyer du stock vers une autre boutique', 'intro' => 'Un transfert suit trois étapes : approuver, expédier, réceptionner.', 'page' => Resources\StockTransferResource::class, 'need' => 'create', 'words' => 'transférer déplacer dépôt entrepôt'],
                'inventaire' => ['title' => 'Faire un inventaire', 'intro' => 'Pour remettre le stock de l’application en accord avec la réalité.', 'tip' => 'Évitez de vendre dans la boutique pendant le comptage.', 'page' => Resources\InventoryResource::class, 'need' => 'create', 'words' => 'compter recompter écart'],
                'stock_consolide' => ['title' => 'Voir le stock de toutes les boutiques', 'intro' => 'Une seule page pour comparer les quantités de chaque lieu.', 'page' => Pages\Warehouse\ConsolidatedStock::class, 'words' => 'quantité combien reste consolidé'],
                'entrepot' => ['title' => 'Créer une boutique ou un dépôt', 'intro' => 'Pour suivre le stock de plusieurs lieux séparément.', 'page' => Resources\WarehouseResource::class, 'need' => 'create', 'words' => 'entrepôt magasin lieu point de vente'],
            ],
        ],
        'tontine' => [
            'title' => 'Tontine', 'subtitle' => 'Collecter et suivre l’épargne des clients',
            'icon' => 'heroicon-o-wallet', 'color' => '#db2777', 'videos' => ['tontine'],
            'topics' => [
                'depot' => ['title' => 'Enregistrer un dépôt', 'intro' => 'À faire devant le client, au moment où il remet l’argent.', 'page' => [Pages\TontineOverview::class, Resources\SaverResource::class], 'need' => 'collect', 'words' => 'collecte cotisation épargne verser'],
                'retrait' => ['title' => 'Enregistrer un retrait', 'intro' => 'Quand un client récupère tout ou partie de son épargne.', 'page' => Pages\TontineOverview::class, 'need' => 'savings', 'words' => 'retirer rendre argent'],
                'epargnants' => ['title' => 'Consulter l’épargne d’un client', 'intro' => 'Pour répondre à la question « combien ai-je sur mon compte ? ».', 'page' => Resources\SaverResource::class, 'words' => 'solde mouvements compte'],
                'releve' => ['title' => 'Télécharger le relevé d’un client', 'intro' => 'Un document PDF avec tous les mouvements d’une période.', 'page' => Resources\SaverResource::class, 'need' => 'collect', 'words' => 'pdf historique'],
                'correction' => ['title' => 'Corriger une erreur de saisie', 'intro' => 'Un mouvement ne s’efface jamais : il est corrigé, et la trace reste visible.', 'tip' => 'Message « Solde d’épargne insuffisant » ? Le client a déjà utilisé une partie de ce dépôt : la correction le ferait passer sous zéro. Rien n’est modifié. Vérifiez d’abord ses retraits et ses achats.', 'page' => Resources\CustomerResource::class, 'need' => 'adjust', 'words' => 'annuler montant faux'],
                'zone' => ['title' => 'Créer une zone et désigner un tontinier', 'intro' => 'Une zone correspond à un quartier ou à une tournée de collecte.', 'page' => Resources\ZoneResource::class, 'words' => 'quartier agent tournée'],
                'zone_clients' => ['title' => 'Rattacher des clients à une zone', 'intro' => 'Pour que le tontinier voie les bons clients.', 'page' => Resources\CustomerResource::class, 'need' => 'admin', 'words' => 'affecter'],
                'rapports_tontine' => ['title' => 'Sortir les rapports de collecte', 'intro' => 'Pour faire le point sur une période, par zone et par tontinier.', 'page' => Pages\TontineReports::class, 'words' => 'bilan synthèse pdf'],
                'tontinier' => ['title' => 'Ce que voit un tontinier', 'intro' => 'Le tontinier utilise la même adresse, avec son propre compte.', 'page' => Resources\SaverResource::class, 'need' => 'collect', 'words' => 'agent menu'],
            ],
        ],
        'argent' => [
            'title' => 'Dépenses et rapports', 'subtitle' => 'Savoir où va l’argent et ce que vous gagnez',
            'icon' => 'heroicon-o-chart-bar', 'color' => '#7c3aed', 'videos' => ['expenses', 'accounting', 'invoicing'],
            'topics' => [
                'depense' => ['title' => 'Enregistrer une dépense', 'intro' => 'Chaque sortie d’argent de l’entreprise : transport, loyer, salaire…', 'tip' => 'Une dépense payée avec l’argent du tiroir n’est pas déduite du montant attendu à la fermeture de la caisse.', 'page' => Resources\ExpenseResource::class, 'need' => 'create', 'words' => 'sortie argent loyer transport salaire'],
                'depense_cat' => ['title' => 'Créer une catégorie de dépense', 'intro' => 'Les catégories servent à savoir où part l’argent.', 'page' => Resources\ExpenseCategoryResource::class, 'need' => 'create', 'words' => 'type classer'],
                'depense_export' => ['title' => 'Filtrer et exporter les dépenses', 'intro' => 'Pour préparer un point mensuel.', 'page' => Resources\ExpenseResource::class, 'words' => 'pdf mois période'],
                'rapports' => ['title' => 'Télécharger les rapports', 'intro' => 'Stock, ventes, bénéfice, achats et TVA au même endroit.', 'page' => Pages\ReportsCenter::class, 'words' => 'bénéfice marge bilan journal pdf excel rentabilité'],
                'tva' => ['title' => 'Suivre les recettes et la TVA', 'intro' => 'Une synthèse à consulter avant chaque déclaration.', 'page' => Pages\AccountingReports::class, 'words' => 'impôt déclaration taxe'],
                'comparatif' => ['title' => 'Comparer ses boutiques', 'intro' => 'Utile dès que vous avez plusieurs points de vente.', 'page' => Pages\WarehouseComparison::class, 'words' => 'performance magasin'],
                'historique' => ['title' => 'Voir qui a modifié quoi', 'intro' => 'En cas de doute sur une vente, un prix ou une suppression.', 'page' => Resources\ActivityLogResource::class, 'words' => 'journal traçabilité contrôle fraude'],
                'emcef' => ['title' => 'Configurer les factures certifiées e-MCeF', 'intro' => 'À faire une seule fois, avec les accès fournis par la DGI.', 'tip' => 'Hors mode test, chaque facture est transmise à la DGI. Pour en annuler une, faites un avoir.', 'page' => Pages\PpfSettings::class, 'need' => 'admin', 'words' => 'dgi normalisée mecef nim token'],
            ],
        ],
    ],

    // Parcours conseillés, un par métier
    'paths' => [
        'gerant' => ['label' => 'Gérant', 'topics' => ['entreprise', 'produit', 'utilisateur', 'caisse_ouvrir', 'caisse_vente', 'achat', 'depense', 'creances', 'rapports']],
        'caissier' => ['label' => 'Caissier', 'topics' => ['connexion', 'caisse_ouvrir', 'caisse_vente', 'caisse_credit', 'caisse_encaisser', 'caisse_fermer']],
        'vendeur' => ['label' => 'Vendeur', 'topics' => ['client', 'vente', 'vente_paiement', 'vente_facture', 'devis', 'devis_vente']],
        'magasinier' => ['label' => 'Magasinier', 'topics' => ['produit', 'fournisseur', 'achat', 'transfert', 'inventaire', 'stock_consolide']],
        'tontinier' => ['label' => 'Tontinier', 'topics' => ['tontinier', 'depot', 'epargnants', 'releve']],
    ],

    'popular' => ['caisse_vente', 'caisse_credit', 'vente_avoir', 'caisse_fermer', 'achat', 'depot', 'produit'],

    // « topics » : tutoriels qui aident ; la question est masquée si aucun n'est accessible (liste vide = toujours visible).
    'problems' => [
        ['q' => 'Un menu ou un bouton n’apparaît pas chez moi', 'a' => 'Votre rôle n’y donne sans doute pas accès. Demandez à l’administrateur : lui seul peut changer vos droits.', 'topics' => []],
        ['q' => 'Je ne trouve pas un produit à la caisse', 'a' => 'La caisse ne montre que les produits en stock dans sa boutique. S’il n’y en a plus, enregistrez la livraison reçue, transférez-en depuis une autre boutique ou corrigez la quantité.', 'topics' => ['achat', 'transfert', 'stock_ajuster', 'caisse_vente']],
        ['q' => 'Je me suis trompé sur une vente déjà validée', 'a' => 'Une vente terminée ne se modifie pas et ne se supprime pas. Faites un avoir : les articles reviennent en stock et le montant est déduit. Refaites ensuite la bonne vente.', 'topics' => ['vente_avoir']],
        ['q' => 'Il y a un écart à la fermeture de ma caisse', 'a' => 'Recomptez d’abord le tiroir, fond de caisse compris. Cherchez ensuite une dépense payée avec cet argent ou de l’argent de tontine mélangé : ni l’un ni l’autre n’entre dans le montant attendu.', 'topics' => ['caisse_fermer']],
        ['q' => 'La connexion a coupé pendant une vente', 'a' => 'Ne refaites pas la vente. Quand Internet revient, cliquez sur « Réessayer » dans la fenêtre « Connexion perdue » : la vente ne sera jamais comptée deux fois.', 'topics' => ['caisse_vente']],
        ['q' => 'La caisse ajoute de la TVA alors que je n’en facture pas', 'a' => 'La caisse applique le taux « TVA Vente » inscrit sur la fiche du produit. Ouvrez la fiche et mettez-le à 0 %.', 'topics' => ['produit_modif']],
        ['q' => 'J’ai enregistré un achat, mais le stock n’a pas bougé', 'a' => 'Vérifiez son statut : seul un achat « Terminé » fait entrer la marchandise en stock.', 'topics' => ['achat']],
        ['q' => 'La marchandise transférée n’est pas arrivée dans l’autre boutique', 'a' => 'Elle a quitté la première boutique à l’expédition. Elle entre dans la seconde quand quelqu’un clique sur « Réceptionner ».', 'topics' => ['transfert']],
        ['q' => 'J’ai fait un avoir, mais le total de ma caisse n’a pas baissé', 'a' => 'Le total baisse dans la caisse ouverte que vous avez choisie pour rendre l’argent. Avec « Aucune caisse », rien n’est déduit. Une caisse déjà fermée ne change jamais.', 'topics' => ['vente_avoir']],
        ['q' => 'Un écran paraît cassé ou ancien après une mise à jour', 'a' => 'Rechargez la page avec Ctrl + F5 pour que le navigateur prenne la nouvelle version.', 'topics' => []],
    ],

    'words' => [
        'Acompte' => 'Partie du prix payée tout de suite ; le reste est dû plus tard.',
        'AIB' => 'Acompte d’impôt ajouté aux factures des clients professionnels : 1 % s’ils ont un IFU, 5 % sinon. Il se règle dans le profil de l’entreprise.',
        'Avoir' => 'Document qui annule une facture et remet les articles en stock.',
        'Créance' => 'Argent qu’un client vous doit encore.',
        'e-MCeF' => 'Service de la DGI qui certifie les factures au Bénin.',
        'Écart de caisse' => 'Différence entre l’argent attendu et l’argent compté dans le tiroir.',
        'Fond de caisse' => 'Argent déjà dans le tiroir à l’ouverture, pour rendre la monnaie.',
        'HT et TTC' => 'HT : prix sans la TVA. TTC : prix payé par le client, TVA comprise.',
        'IFU' => 'Identifiant Fiscal Unique : le numéro à 13 chiffres d’une entreprise ou d’un contribuable.',
        'Session de caisse' => 'Période entre l’ouverture et la fermeture d’une caisse.',
        'Seuil d’alerte' => 'Quantité à partir de laquelle l’application signale qu’il faut racheter.',
        'Tontinier' => 'Personne qui collecte l’épargne des clients de ses zones.',
    ],
];
