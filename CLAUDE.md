# CLAUDE.md — règles du projet SortCapy pour les agents IA

SortCapy est un plugin WordPress open source (GPL-2.0-or-later) de classification par IA : il interroge le modèle de décision **Jev** (TypeSafe AI, aussi via OpenRouter et Vercel AI Gateway, clé apportée par l'utilisateur) pour trier commentaires, formulaires, inscriptions et articles grâce à des « Sources » extensibles. C'est aussi un projet vitrine pour des recruteurs (postes React) : la qualité du dépôt compte autant que les fonctionnalités.

## Contexte (Notion)

Lis ces pages avant de commencer un lot :

- Hub du projet : https://app.notion.com/p/40762317257b813a88edd2a144a17068
- 02 — Architecture (choix retenus, fait foi) : https://app.notion.com/p/40762317257b81de8475e45e3ebe7a87
- 07 — Rapport technique complet : https://app.notion.com/p/40962317257b8170b140dfd6afdafb97
- Base « Lots de développement » : https://app.notion.com/p/0992467a8fd94a48b1ff2e5ccaad9aef

Si une consigne contredit « 02 — Architecture », signale-le au lieu de trancher seul. La version anglaise de l'architecture est dans `docs/architecture.md`.

## Façon de travailler

- **Un lot à la fois.** Ne code rien qui appartient à un lot suivant (pas de client Jev, de Source ou de table tant que leur lot n'a pas commencé). Pas de dossiers vides « pour plus tard ».
- **Plan d'abord.** Présente un plan court (arborescence, versions, scripts) et attends l'accord avant de coder.
- **Langues.** On parle au propriétaire en **français** (comptes rendus compris). Le code, les noms, les PHPDoc, le README, `docs/` et les chaînes de l'interface sont en **anglais**.
- **Dépendances.** N'ajoute aucune dépendance (npm ou Composer) sans accord explicite.
- **Commits.** Petits commits en Conventional Commits (`feat:`, `fix:`, `test:`, `docs:`, `chore:`, `build:`, `ci:`).
- **« Fini » veut dire vérifié.** Un lot n'est terminé que si `npm run check` passe entièrement et que chaque critère de fin a été vérifié par toi-même (commandes lancées, résultats lus). Ne jamais écrire « ça devrait marcher ».

## Commandes

```bash
npm install && composer install   # dépendances
npm run build                     # build de l'admin (npm run start pour le watch)
npm run env:start                 # WordPress dev :8888 (admin / password) et tests :8889
npm run env:seed                  # articles et commentaires de démo
npm run check                     # TOUTES les vérifications, à lancer avant de dire « fini »
```

Détail : `composer lint` (PHPCS), `composer analyse` (PHPStan niveau 8), `composer test:unit`, `npm run lint`, `npm run typecheck`, `npm run test:unit` (Vitest), `npm run test:integration` (PHPUnit sur :8889), `npm run test:e2e` (Playwright sur :8889), `npm run plugin-check` (sur le paquet distribuable), `npm run i18n:pot`, `npm run zip`, `npm run env:reset`, `npm run env:cli -- wp …`, `npm run screenshots` (captures des écrans), `npm run contrast` (WCAG des tokens), `npm run brand:export` (kit de marque et PNG, voir `docs/brand.md`).

## Conventions PHP

- PHP 8.1+, WordPress 6.9+, `declare(strict_types=1);` dans tous les fichiers (seule exception : les scripts lancés par `wp eval-file`, où `declare` est une erreur fatale ; c'est commenté dans le fichier).
- Namespace `SortCapy\`, PSR-4 sur `src/`. Le fichier principal reste mince ; tout passe par `Plugin` et le `Container`.
- WordPress Coding Standards 3 (tabulations, `array()`, snake_case), préfixe `sortcapy` / `SortCapy` pour tout ce qui est global.
- PHPStan niveau 8 sans baseline et sans `@phpstan-ignore` : on corrige la cause.
- Action Scheduler : chargé depuis `vendor/` avant `plugins_loaded`, **jamais préfixé ni copié**.
- Toute chaîne affichée est traduisible (`__()`, text domain `sortcapy`).

## Conventions de l'admin (React)

- React en TypeScript strict, **celui de WordPress** (externals de `@wordpress/scripts`) : WordPress 7.1 fournit **React 18**.
- `@wordpress/api-fetch` pour REST, `@wordpress/i18n` pour les chaînes, `lucide-react` pour les icônes.
- **shadcn/ui** : les composants sont copiés par le CLI dans `assets/src/components/ui/` (`npx shadcn@latest add <composant>`). Après chaque ajout : relire le diff (le CLI a déjà tenté d'installer un paquet `cn` parasite et d'écrire un mauvais import), lancer `npm run lint -- --fix` puis les tests.
- Les composants shadcn v4 visent React 19 : tout wrapper qui reçoit une `ref` (cible d'un `asChild`, enfant direct d'un portail Radix) doit être écrit avec `React.forwardRef`.
- **TanStack Table** pour tous les tableaux, via `DataTable`.

### Isolation Tailwind / wp-admin (règles strictes)

1. Pas de Preflight : `index.css` n'importe que `theme` et `utilities` de Tailwind.
2. Toutes les classes portent le préfixe `sc:` (aussi dans `components.json`).
3. `tools/postcss-scope.js` limite toutes les règles et variables à `#sortcapy-root` et retire les `@layer` (sinon le CSS de wp-admin, non « layeré », gagne toujours). Il a ses tests : ne pas le modifier sans les compléter.
4. Les variables du thème shadcn sont dans `assets/src/styles/tokens.css`, écrites sur `:root` (déplacé vers `#sortcapy-root` au build). La direction artistique ne change que ce fichier et les images.
5. **Portails** : tout composant affiché en portail (Dialog, Popover, DropdownMenu, Select, Tooltip, Sheet…) doit passer `container={usePortalContainer()}` à son `Portal` Radix et ne rien rendre tant que le conteneur vaut `null`. Les overlays utilisent un `z-index` ≥ 100000 (barre d'admin : 99999).
6. CSS et JS ne sont chargés que sur les pages SortCapy (`Admin\Assets`). Seule exception (lot 20.4) : le panneau de l'éditeur de blocs (`Admin\EditorAssets`), chargé uniquement dans l'éditeur du type de contenu de la Source Articles, avec la même isolation (`assets/src/editor/editor.css`).
7. Le test E2E `tests/e2e/admin-isolation.spec.ts` doit rester vert : il compare les styles calculés du menu, de la barre d'admin et des notices avec et sans le plugin.

## Arborescence

```text
sortcapy.php  uninstall.php  readme.txt
src/                 PHP (Plugin, Container, Capabilities, Rest/, Admin/)
assets/src/          app React (components/ui = shadcn, components/, screens/, hooks/, api/, lib/, styles/)
tests/Unit           PHPUnit + Brain Monkey (sans WordPress)
tests/Integration    PHPUnit sur le WordPress de tests (tables wptests_)
tests/e2e            Playwright (+ fixtures/ : mu-plugin de test)
tools/               scope PostCSS, dist/zip, check, seed, wp-env, cloud/
docs/                architecture.md, cloud-dev.md, screenshots/<lot>/
```

## Session cloud Claude Code

- `tools/cloud/setup.sh` adapte la session cloud (limite Docker Hub, certificat du proxy, root, API GitHub refusée) ; il ne s'exécute jamais en local ni en CI. `npm run env:start` le lance automatiquement s'il détecte le cloud. Détails : `docs/cloud-dev.md`.
- En cloud, exporter `COMPOSER_ALLOW_SUPERUSER=1` avant Composer.
- Si un téléchargement est bloqué par le réseau, s'arrêter et donner le domaine exact à autoriser au propriétaire, sans contourner.
- Travailler **directement sur `main`** : pas de branche de lot, pas de pull request. Pousser `main` seulement avec l'accord du propriétaire. Le compte rendu va dans Notion, les captures Playwright dans `docs/screenshots/<lot>/`. Avant de clore un lot, vérifier qu'aucun travail n'est resté sur une autre branche.

## Fin de lot

Compte rendu en français (fait, choix et raisons, points ouverts, vérifications manuelles avec URL exactes), statut du lot passé à « En test » dans la base Notion et compte rendu ajouté en bas de la page du lot.
