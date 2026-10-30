# Architecture

This page mirrors the "02 — Architecture" decisions of the project. The full research report (sources, code samples) lives in the project's Notion workspace; this file keeps what a contributor needs in the repository. Only what exists in lot 1 is described in detail; the rest is the agreed target.

## Principles

- **Thin core, everything in `src/`** (namespace `SortCapy\`, PSR-4), as in WooCommerce and the 10up scaffold. The main file only declares the header and constants, loads Action Scheduler and the Composer autoloader, registers activation hooks and calls `Plugin::instance()->boot()`.
- **Copy what has proven itself:** Akismet for real-time checks, WooCommerce's `BatchProcessingController` for bulk work, Gravity Forms / Uncanny Automator add-on frameworks for Sources, Site Kit for the API key, core list tables for review.
- **Where the value is:** a multi-question Jev client (one request answers several questions, about 12× cheaper), a `feedback` table that turns every human correction into calibration data, and a `Source` contract small enough to be written in one file.

## Stack

- WordPress 6.9+ (required by Action Scheduler 4.x), PHP 8.1+.
- Admin in React + TypeScript built with `@wordpress/scripts`, **shadcn/ui + Tailwind CSS v4, isolated** from wp-admin, **TanStack Table** for every table, `apiFetch` and `@wordpress/i18n`. React is the copy shipped by WordPress. (This replaces `@wordpress/components` / DataViews from the research report: decision of 30 October 2026.)
- REST API `sortcapy/v1`, `wp sortcapy …` commands, WordPress 6.9+ abilities in V2.
- Local WordPress: Docker via `@wordpress/env` (dev :8888, tests :8889).
- Quality: WPCS 3 + PHPCompatibilityWP, PHPStan + WordPress extension, PHPUnit (unit with Brain Monkey, integration on WordPress), Playwright, Plugin Check, GitHub Actions.

## Directory layout (target)

```text
sortcapy/
├── sortcapy.php        # header, constants, Action Scheduler, autoload, boot
├── uninstall.php
├── src/
│   ├── Plugin.php  Container.php            # lot 1
│   ├── Rest/  Admin/                        # lot 1
│   ├── Jev/          # client, providers, questions, answers, errors
│   ├── Sources/      # abstract Source, Registry, Item, Decision, one folder per Source
│   ├── Pipeline/     # RealtimeGate, CircuitBreaker
│   ├── Jobs/         # bulk processing, cost estimate
│   ├── Db/           # schema, migrations, repositories
│   ├── Review/       # list table columns, filters, bulk actions
│   ├── Cli/  Privacy/  Abilities/  Internal/
├── assets/src/       # React (TypeScript)
├── build/            # generated
├── languages/
├── tests/{Unit,Integration,e2e}
├── docs/
├── .wordpress-org/   # icons, banners, screenshots
└── .github/workflows/
```

Folders are created by the lot that needs them; lot 1 only has `Plugin`, `Container`, `Capabilities`, `Rest/` and `Admin/`.

## Lot 1 building blocks

### Bootstrap

`sortcapy.php` defines `SORTCAPY_VERSION`, `SORTCAPY_API_VERSION` (`'1'`, the Source contract version third-party Sources compare against), `SORTCAPY_FILE`, `SORTCAPY_PATH` and `SORTCAPY_URL`. If `vendor/autoload.php` is missing (a git checkout without `composer install`), it shows an admin notice and stops: no fatal error.

### Action Scheduler

Installed with Composer (`woocommerce/action-scheduler` ^4.2) and loaded with a `require_once` of `vendor/woocommerce/action-scheduler/action-scheduler.php` at the top level of the main file, before `plugins_loaded`. It is **never prefixed or copied**: every plugin that bundles it registers its version on `plugins_loaded` (priority 0) and only the newest copy is initialised (priority 1). This works through shared global class names. With WooCommerce active, both copies register and the newest wins; `GET /sortcapy/v1/health` reports the active version, the plugin that provided it and the number of registered copies.

### No Strauss in lot 1

The research report planned Strauss to prefix runtime Composer dependencies. Lot 1 has none to prefix (Action Scheduler must stay unprefixed), so the standard Composer autoloader is enough. Strauss will be added with the first real runtime dependency.

### Container

`SortCapy\Container` is a small reflection-based autowiring container, modelled on WooCommerce's `RuntimeContainer` (WooCommerce dropped League Container for it in 9.5). It resolves any concrete class of the `SortCapy\` namespace, builds constructor dependencies recursively, uses default values for scalar parameters, detects circular dependencies and shares one instance per class. Tests swap services with `replace()`.

### Capabilities

`manage_sortcapy` (settings, API key, provider) and `review_sortcapy` (review queue, corrections, bulk actions) are granted to administrators on activation and removed from every role on uninstall. Deactivation keeps them and only unschedules the plugin's Action Scheduler group.

### REST

`GET /sortcapy/v1/health` (`manage_sortcapy`) returns the plugin, Source API, WordPress and PHP versions, the minimum requirements and the Action Scheduler state, with a JSON schema (`OPTIONS` on the route).

## Admin UI

The admin is a React app mounted in `<div id="sortcapy-root">` on the SortCapy page. It uses shadcn/ui components (Radix primitives copied into `assets/src/components/ui/` by the shadcn CLI) and Tailwind CSS v4. Both are designed for a page they own; wp-admin is not such a page, so the stylesheet is isolated in both directions.

### Our styles must not leak into wp-admin

1. **No Preflight.** `assets/src/styles/index.css` imports only Tailwind's `theme` and `utilities` layers, never the base reset that would restyle every element of the page.
2. **Prefixed classes.** Every utility is written `sc:flex`, `sc:bg-primary`… The prefix is set in the CSS import (`prefix(sc)`) and in `components.json`, so the shadcn CLI writes prefixed classes too. Tailwind's own CSS variables are prefixed as well (`--sc-color-…`).
3. **Everything is scoped to `#sortcapy-root`.** `tools/postcss-scope.js` runs after Tailwind and prefixes every top-level selector with `#sortcapy-root`. It turns `:root`, `:host`, `html` and `body` into `#sortcapy-root`, so the shadcn theme variables and Tailwind's theme live on the root element only. It leaves `@keyframes`, `@property`, nested rules and rules already scoped to the root untouched. It has its own unit tests.
4. **Assets load on SortCapy pages only.** `Admin\Assets` enqueues the script and stylesheet only for the `toplevel_page_sortcapy` screen.

### wp-admin styles must not win over ours

- `tools/postcss-scope.js` also **unwraps the cascade layers** that Tailwind emits. Unlayered CSS always beats layered CSS, whatever the specificity, and all of wp-admin's CSS is unlayered: without this step, a rule like `input[type=text]` from wp-admin would override every utility. Tailwind emits its layers in cascade order (theme, base, components, utilities), so unwrapping keeps the intended order.
- The `#sortcapy-root` prefix gives every utility an id in its specificity, above wp-admin's class and element selectors.
- A minimal reset, scoped to the root, replaces what the components expect from Preflight (box sizing, border style) and neutralises wp-admin rules on bare elements (headings, paragraphs, `code`, inputs, tables).
- The `dark:` variant only applies under a `.dark` class, never from the operating system setting.

### Portals stay inside the root

Radix renders overlays (Dialog, Popover, DropdownMenu, Select, Tooltip, Sheet…) in a portal appended to `<body>` by default, outside `#sortcapy-root` and therefore unstyled. `PortalContainer` (in `assets/src/components/`) renders an element inside the root and provides it through a React context. Every shadcn wrapper that uses a portal reads it with `usePortalContainer()` and passes it as the Radix `container` prop; `usePortalContainer()` throws outside the provider, so a forgotten wrapper fails loudly in tests. Overlays use `z-index` 100000+ so they cover the admin bar (99999).

### React 18

shadcn/ui's current components target React 19, where `ref` is a regular prop. WordPress 7.1 ships React 18.3, where refs passed to function components are dropped (Radix needs them for focus management and portals). The wrappers that receive refs (`Button`, `Badge`, `Input`, `Checkbox`, `DialogOverlay`) are therefore written with `React.forwardRef`, with a comment. When WordPress moves to React 19 this can be reverted.

### Design tokens

The shadcn theme variables (colours, radius, fonts) live in `assets/src/styles/tokens.css` with neutral placeholder values. The art direction (lot 2) only changes that file and the images. `index.css` maps the tokens to Tailwind theme values.

### Tables

Every table uses `DataTable` (`assets/src/components/DataTable.tsx`), built on TanStack Table following shadcn's "data table" pattern: sorting, pagination, global filter and row selection. Sorting and pagination work uncontrolled by default and can be controlled (`manualSorting`, `manualPagination`, `rowCount`) for server-side data.

### Non-regression

`tests/e2e/admin-isolation.spec.ts` compares the computed styles of the admin menu, admin bar, a standard notice and the footer on the SortCapy page with and without the SortCapy stylesheet, and on the dashboard with the plugin active and inactive. It fails if the isolation breaks (checked by disabling the scope plugin and re-enabling Preflight).

## Internationalisation

Text domain `sortcapy`. PHP strings use `__()` and friends; JS strings use `@wordpress/i18n`, and the script is registered with `wp_set_script_translations()`. `npm run i18n:pot` builds the app then runs `wp i18n make-pot` in wp-env: WP-CLI cannot parse TypeScript, so JS strings are extracted from `build/index.js`, which is also the file whose path WordPress uses to find the JS translations.

## Packaging

`tools/dist.php` copies the repository minus `.distignore` into `dist/sortcapy/` and installs production Composer dependencies there; `npm run zip` turns it into `sortcapy.zip`. Plugin Check (`npm run plugin-check`, and `wordpress/plugin-check-action` in CI) runs on that folder, which is what wordpress.org receives. The deploy workflow (disabled for now) pushes the same folder with `10up/action-wordpress-plugin-deploy`.

## Points to check during development

- Direct sign-ups at TypeSafe were paused at the end of September 2026: OpenRouter and Vercel are first-class paths.
- Exact privacy parameters for OpenRouter (`provider.data_collection`, `zdr`) and Vercel (`disallowPromptTraining`) in a `/systemone` request.
- Forminator, Ninja Forms and WPForms hooks against the real plugin versions.
- Return keys of the GDPR eraser and list table column hook names, to re-read in the handbook when the code is written.
