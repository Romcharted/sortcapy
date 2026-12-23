# <picture><source media="(prefers-color-scheme: dark)" srcset="assets/brand/export/readme-logo-dark.png"><img src="assets/brand/export/readme-logo-light.png" alt="SortCapy" width="384"></picture>

[![CI](https://github.com/Romcharted/sortcapy/actions/workflows/ci.yml/badge.svg)](https://github.com/Romcharted/sortcapy/actions/workflows/ci.yml)
![Status: early development](https://img.shields.io/badge/status-early%20development-orange)
![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)

English: [README.md](README.md)

**Un anti-spam intelligent pour vos formulaires de contact et vos commentaires, qui trie aussi chaque message et l'envoie à la bonne personne.**

Les filtres anti-spam répondent à une seule question : spam ou pas. SortCapy lit le message. Les demandes de devis partent au service commercial, les questions de support et les réclamations au support, les messages urgents sont signalés, et le spam n'arrive jamais dans votre boîte.

> Eux filtrent, SortCapy comprend. Il fonctionne à côté d'Akismet, de CleanTalk ou d'Antispam Bee : gardez-les si vous les aimez.

## Ce qu'il fait

### 1. Il bloque le spam des formulaires et des commentaires

- **Formulaires :** Contact Form 7, WPForms, Fluent Forms, Forminator, Ninja Forms et Formidable Forms.
- **Commentaires,** avis produits WooCommerce, forums et communautés (bbPress, BuddyPress).
- Le spam est mis à part dans le dossier « indésirables » de chaque extension, sans envoyer ses e-mails de notification. Rien n'est supprimé.
- Les faux comptes sont refusés à l'inscription (WordPress, WooCommerce, BuddyPress).

### 2. Il trie chaque message selon son intention

- Par défaut, les messages des formulaires sont rangés en demande de devis, support, réclamation, candidature, spam et autre. Renommez ces catégories, ou ajoutez les vôtres en une phrase chacune : partenariat, presse…
- En plus de sa catégorie, un message peut recevoir des étiquettes indépendantes, comme **Urgent** : une demande de devis peut aussi être urgente.
- Chaque décision a un score de confiance. Les décisions sûres sont appliquées ; les autres vous attendent dans **À vérifier**.
- **Pendant l'écriture :** un panneau SortCapy dans l'éditeur de blocs propose catégories et étiquettes pour votre brouillon, avec leur probabilité ; un clic ajoute un terme, rien ne se fait tout seul.
- Chaque correction est gardée et mesurée : vous savez à quel point vous pouvez faire confiance aux seuils.

### 3. Il aiguille

Pour chaque catégorie, vous choisissez ce qui se passe :

- **E-mail** à la bonne personne (commercial@, support@…).
- **Étiquette :** la catégorie apparaît dans le sujet de l'e-mail (`[Demande de devis]`), et les commentaires, articles, commandes et messages de forum ont une colonne et un filtre dans leurs écrans WordPress habituels.
- **Statut :** remettre ou garder comme spam pour un message de formulaire ; publier, retenir ou mettre en spam pour un commentaire.
- **Webhook** signé, pour votre CRM ou votre outil de support.

### 4. Il montre ce qui s'est passé, et ce que ça coûte

- Un tableau de bord : volume par catégorie, précision mesurée sur vos corrections, coût et rapidité.
- Avant de nettoyer vos anciens contenus en masse, SortCapy estime le coût sur un échantillon.
- **Comparez deux modèles sur votre vrai trafic** avant d'en changer : un modèle ombre reclasse un échantillon en arrière-plan, ne décide rien et reste sous un plafond mensuel ; SortCapy > Fiabilité montre côte à côte l'accord, la précision sur vos corrections, la calibration, la latence et le coût, puis « Passer à ce modèle ».

### 5. Il utilise le fournisseur que vous choisissez

- **Jev,** de TypeSafe AI, en direct ou via OpenRouter, Vercel AI Gateway ou Cloudflare. **Clef,** de Cloudflare. Ou **Gemini Decision,** de Google, via OpenRouter, Vercel AI Gateway ou Google AI Studio.
- **Choisir en connaissant le prix :** les Réglages comparent côte à côte les modèles de chaque fournisseur, avec le prix d'entrée et de sortie, le contexte et les entrées acceptées.
- **Les images, si vous le voulez :** activez l'envoi des images sur une intégration, et les photos des avis WooCommerce (Customer Reviews for WooCommerce), les images mises en avant et les images envoyées avec Contact Form 7 ou Forminator partent vers les modèles qui les lisent (Clef, Gemini Decision), réduites et sans métadonnées. Désactivé par défaut, grisé avec la raison pour les autres modèles ; le visiteur ne les attend jamais.
- Vous apportez votre propre clé d'API : rien n'est inclus, rien ne passe par nous. Si le fournisseur la refuse, SortCapy suspend ses appels cinq minutes et vous prévient, au lieu de faire attendre chaque visiteur derrière une requête refusée.
- Un **mode démo** montre tous les écrans avec des données d'exemple, avant même d'avoir une clé.

### 6. Il trie tout autre texte que vous lui envoyez

- Créez une **source personnalisée** dans SortCapy > Intégrations : un nom, ce qu'il faut décider, vos catégories et leurs actions, des e-mails, un webhook signé et des étiquettes.
- Envoyez-lui du texte depuis votre thème ou votre extension (`sortcapy_classify( 'custom_tickets', $text )`), par l'API REST, ou depuis Zapier, Make et n8n avec l'ability `sortcapy/submit` : tickets de support, messages de chat, avis d'un autre site.
- La réponse donne la catégorie, la confiance, l'action à mener (accepter, refuser ou demander à un humain) et ce que SortCapy a fait. Les adresses e-mail et numéros de téléphone sont masqués avant tout ; les cas douteux attendent dans **À vérifier**.

### 7. Il s'enrichit des Sources d'autres développeurs

- **Ajouter**, dans SortCapy > Intégrations, liste des extensions de Sources publiées sur WordPress.org et les installe par WordPress lui-même, en deux clics de votre part (installer, puis activer). La liste est livrée avec SortCapy : la page ne contacte rien d'elle-même.
- Il montre aussi les extensions de Sources déjà installées, leurs Sources et ce qui leur manque.
- Vous en écrivez une ? Partez de l'[extension exemple](examples/example-source-for-sortcapy) et du [guide des Sources](docs/sources.md) ; [docs/catalog.md](docs/catalog.md) explique comment la faire référencer.

<details>
<summary>Combien ça coûte ?</summary>

Presque rien. SortCapy utilise un modèle de décision, pas un chatbot : il répond à quelques questions typées et n'écrit jamais de texte. Une décision coûte quelques millièmes de centime : un dollar de crédit trie des dizaines de milliers de messages, et trier mille anciens articles coûte quelques centimes.

</details>

## Captures d'écran

Captures de l'interface en anglais (l'extension est aussi traduite en français).

| Vue d'ensemble | À vérifier |
| --- | --- |
| [![La vue d'ensemble en mode démo : éléments à vérifier, spam bloqué, fiabilité, coût et un graphique par jour](docs/screenshots/dashboard.png)](docs/screenshots/dashboard.png) | [![La page À vérifier en mode démo : quatre éléments, chacun avec un bouton pour accepter la proposition](docs/screenshots/review-queue.png)](docs/screenshots/review-queue.png) |
| **Intégrations** | **La page d'une intégration** |
| [![La page Intégrations : une grille de cartes avec un interrupteur, une recherche et des filtres](docs/screenshots/sources.png)](docs/screenshots/sources.png) | [![La page de Contact Form 7 : ses catégories, l'action de chacune et qui la reçoit](docs/screenshots/source-settings.png)](docs/screenshots/source-settings.png) |

Autres écrans dans [docs/screenshots](docs/screenshots).

## La promesse de Capy

- **Ni harcèlement, ni pub** dans votre admin. Pas de bannière pour la version payante, pas de fenêtre « notez-nous ».
- **Gratuit, généreusement.** L'extension est gratuite et open source (GPL). Vous ne payez que votre fournisseur d'IA, à son prix, avec votre propre clé.
- **Légère.** Son CSS et son JavaScript ne se chargent que sur les écrans de SortCapy ; vos visiteurs n'en reçoivent rien.
- **Vos données restent à vous.** Le contenu ne part que chez le fournisseur d'IA que vous avez choisi, et seulement pour les sources que vous activez. Noms, adresses e-mail, téléphones et adresses IP sont masqués avant l'envoi. SortCapy n'envoie rien à son auteur : aucun suivi, aucune statistique d'usage. Vos données ne vont nulle part ailleurs, sauf là où vous l'avez décidé (une adresse e-mail, un webhook).

## Agents IA (MCP)

SortCapy déclare cinq [abilities WordPress](docs/abilities.md) : `sortcapy/classify`, `sortcapy/stats`, `sortcapy/get-rules`, `sortcapy/update-rules` et `sortcapy/submit` (envoie un élément à une source personnalisée, pour Zapier, Make ou n8n). Avec l'extension [MCP Adapter](https://wordpress.org/plugins/mcp-adapter/) (non incluse), un agent comme Claude ou Cursor relié à votre site peut répondre à :

> Combien de spam mes formulaires de contact ont-ils bloqué cette semaine ?

Les abilities vérifient les droits de l'utilisateur WordPress. `classify` n'applique jamais rien, et `update-rules` ne peut ni activer ni désactiver une source. Installation pour Claude et Cursor, schémas et droits (en anglais) : [docs/abilities.md](docs/abilities.md).

## État du projet

**Développement en cours.** Déjà fait : anti-spam et tri des formulaires, commentaires et communautés cités plus haut, aiguillage, vérification des cas douteux, vue d'ensemble, traitement en masse, mode démo, outils de vie privée, traduction française, calibration et export des données annotées, abilities pour les agents IA, le connecteur IA de WordPress en solution de repli, le multisite, les sources personnalisées, le catalogue de Sources, Gemini Decision 1, le modèle ombre, les images, le panneau de l'éditeur de blocs, le résumé hebdomadaire par e-mail, ainsi que la clé réseau et le traitement en masse sur plusieurs sites. Restent : la stabilisation, puis la version 1.0.0.

Le reste de la documentation (installation, scripts, architecture) est en anglais : voir [README.md](README.md).
