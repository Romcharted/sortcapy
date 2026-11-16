# CLAUDE.md — contributor guide for SortCapy

This guide is for everyone who works on SortCapy, people and AI coding agents alike.

SortCapy is an open source WordPress plugin (GPL-2.0-or-later) that classifies content with AI: it asks the **Jev** decision model (TypeSafe AI, also through OpenRouter and Vercel AI Gateway, with the site owner's own key) to sort comments, form messages, registrations and posts through extensible "Sources".

## Working rules

- **`docs/architecture.md` is the reference** for the architecture. If a change contradicts it, say so instead of deciding alone, and update it with the change.
- **One change at a time.** Do not build what a later feature needs before that feature starts, and do not add empty folders "for later".
- **Dependencies.** Add no npm or Composer dependency without the maintainer's agreement.
- **Commits.** Small commits following Conventional Commits (`feat:`, `fix:`, `test:`, `docs:`, `chore:`, `build:`, `ci:`).
- **Languages.** Code, names, PHPDoc, the README, `docs/` and the UI strings are in **English**. The French translation lives in `languages/`.
- **Done means verified.** A change is done only when `npm run check` passes entirely and every expected result has been checked by running the commands and reading their output. Never write "it should work".

## Commands

```bash
npm install && composer install   # dependencies
npm run build                     # build the admin (npm run start to watch)
npm run env:start                 # WordPress dev :8888 (admin / password) and tests :8889
npm run env:seed                  # demo posts and comments
npm run check                     # EVERY check; run it before saying "done"
```

Details: `composer lint` (PHPCS), `composer analyse` (PHPStan level 8), `composer test:unit`, `npm run lint`, `npm run typecheck`, `npm run test:unit` (Vitest), `npm run test:integration` (PHPUnit on :8889), `npm run test:e2e` (Playwright on :8889), `npm run plugin-check` (on the distributable package), `npm run i18n:pot`, `npm run zip`, `npm run env:reset`, `npm run env:cli -- wp …`, `npm run screenshots` (screenshots of the main screens), `npm run contrast` (WCAG check of the tokens), `npm run brand:export` (brand kit and PNGs, see `docs/brand.md`).

## PHP conventions

- PHP 8.1+, WordPress 6.9+, `declare(strict_types=1);` in every file (only exception: scripts run by `wp eval-file`, where `declare` is a fatal error; the file says so in a comment).
- Namespace `SortCapy\`, PSR-4 on `src/`. The main file stays thin; everything goes through `Plugin` and the `Container`.
- WordPress Coding Standards 3 (tabs, `array()`, snake_case), prefix `sortcapy` / `SortCapy` for everything global.
- PHPStan level 8 with no baseline and no `@phpstan-ignore`: fix the cause.
- Action Scheduler: loaded from `vendor/` before `plugins_loaded`, **never prefixed or copied**.
- Every displayed string is translatable (`__()`, text domain `sortcapy`).

## Admin conventions (React)

- React in strict TypeScript, **the copy shipped by WordPress** (externals of `@wordpress/scripts`): WordPress 7.1 ships **React 18**.
- `@wordpress/api-fetch` for REST, `@wordpress/i18n` for strings, `lucide-react` for icons.
- **shadcn/ui**: the CLI copies components into `assets/src/components/ui/` (`npx shadcn@latest add <component>`). After each addition: review the diff (the CLI once tried to install a stray `cn` package and to write a wrong import), run `npm run lint -- --fix`, then the tests.
- shadcn v4 components target React 19: any wrapper that receives a `ref` (target of an `asChild`, direct child of a Radix portal) must be written with `React.forwardRef`.
- **TanStack Table** for every table, through `DataTable`.

### Tailwind / wp-admin isolation (strict rules)

1. No Preflight: `index.css` only imports Tailwind's `theme` and `utilities`.
2. Every class carries the `sc:` prefix (also in `components.json`).
3. `tools/postcss-scope.js` scopes every rule and variable to `#sortcapy-root` and removes the `@layer`s (otherwise wp-admin's CSS, which has no layers, always wins). It has its own tests: do not change it without extending them.
4. The shadcn theme variables live in `assets/src/styles/tokens.css`, written on `:root` (moved to `#sortcapy-root` at build time). The art direction only changes that file and the images.
5. **Portals**: every component shown in a portal (Dialog, Popover, DropdownMenu, Select, Tooltip, Sheet…) passes `container={usePortalContainer()}` to its Radix `Portal` and renders nothing while the container is `null`. Overlays use a `z-index` ≥ 100000 (admin bar: 99999).
6. CSS and JS load only on SortCapy pages (`Admin\Assets`). Only exception: the block editor panel (`Admin\EditorAssets`), loaded only in the editor of the post type the posts Source files, with the same isolation (`assets/src/editor/editor.css`).
7. The E2E test `tests/e2e/admin-isolation.spec.ts` must stay green: it compares the computed styles of the admin menu, the admin bar and the notices with and without the plugin.

## Tree

```text
sortcapy.php  uninstall.php  readme.txt
src/                 PHP (Plugin, Container, Capabilities, Rest/, Admin/)
assets/src/          React app (components/ui = shadcn, components/, screens/, hooks/, api/, lib/, styles/)
tests/Unit           PHPUnit + Brain Monkey (no WordPress)
tests/Integration    PHPUnit on the test WordPress (wptests_ tables)
tests/e2e            Playwright (+ fixtures/: test mu-plugins and scripts)
tools/               PostCSS scope, dist/zip, check, seed, wp-env, cloud/
docs/                architecture.md, cloud-dev.md, brand.md, brand/ (brand boards), screenshots/
```

## Screenshots

- `docs/screenshots/` holds **one current screenshot per screen**, named after the screen (`dashboard.png`, `sources.png`, `review-queue.png`…), in English. The README shows some of them.
- `npm run screenshots` retakes the main admin screens there. Other screens come from the E2E specs: set `SORTCAPY_SCREENSHOTS_DIR` to a scratch folder (for example `artifacts/screenshots`, ignored by Git) and copy the capture you need over the matching file.
- Brand boards (logo, moods, illustrations) live in `docs/brand/` and are written by the `npm run brand:*` scripts.
- Never add dated or numbered screenshot folders.

## Cloud sessions (Claude Code)

- `tools/cloud/setup.sh` adapts a cloud session (Docker Hub limit, proxy certificate, root user, GitHub API refused); it never runs locally or in CI. `npm run env:start` runs it automatically when it detects the cloud. Details: `docs/cloud-dev.md`.
- In the cloud, export `COMPOSER_ALLOW_SUPERUSER=1` before running Composer.
- If the network blocks a download, stop and report the exact domain to allow, without working around it.
