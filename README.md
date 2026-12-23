# <picture><source media="(prefers-color-scheme: dark)" srcset="assets/brand/export/readme-logo-dark.png"><img src="assets/brand/export/readme-logo-light.png" alt="SortCapy" width="384"></picture>

[![CI](https://github.com/Romcharted/sortcapy/actions/workflows/ci.yml/badge.svg)](https://github.com/Romcharted/sortcapy/actions/workflows/ci.yml)
![Status: early development](https://img.shields.io/badge/status-early%20development-orange)
![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)

Français : [README.fr.md](README.fr.md)

**Smart anti-spam for your contact forms and comments, that also sorts every message and sends it to the right person.**

Spam filters answer one question: spam or not. SortCapy reads the message. Quote requests go to sales, support questions and complaints to support, urgent messages are flagged, and spam never reaches your inbox.

> They filter, SortCapy understands. It works next to Akismet, CleanTalk or Antispam Bee: keep them if you like them.

## What it does

### 1. Stops spam in your forms and comments

- **Forms:** Contact Form 7, WPForms, Fluent Forms, Forminator, Ninja Forms and Formidable Forms.
- **Comments,** WooCommerce product reviews, and forum and community posts (bbPress, BuddyPress).
- Spam is kept apart in each plugin's own spam folder, without sending its notification e-mails. Nothing is deleted.
- Fake accounts are refused at registration (WordPress, WooCommerce, BuddyPress).

### 2. Sorts each message by intent

- Out of the box, form messages are sorted into quote request, support, complaint, job application, spam and other. Rename them, or add your own in one sentence each: partnership, press…
- On top of its category, a message can get independent labels, such as **Urgent**: a quote request can be urgent too.
- Each decision comes with a confidence score. Confident decisions are applied; the others wait for you in **To review**.
- **While you write:** a SortCapy panel in the block editor suggests categories and tags for your draft, with their probability; one click adds a term, nothing happens on its own.
- Every correction you make is kept and measured, so you can trust the thresholds.

### 3. Routes it

For each category, choose what happens:

- **E-mail** the right person (sales@, support@…).
- **Label** it: the category goes in the e-mail subject (`[Quote request]`), and comments, posts, orders and forum posts get a column and a filter on their usual WordPress screens.
- **Change its status:** deliver or keep as spam for a form message; publish, hold or spam for a comment.
- **Call a webhook,** signed, for your CRM or helpdesk.

### 4. Shows you what happened, and what it costs

- A dashboard: volume per category, accuracy measured on your corrections, cost and speed.
- Before you clean up your existing content in bulk, SortCapy estimates the cost on a sample.
- **Compare two models on your real traffic** before switching: a shadow model classifies a sample again in the background, decides nothing and stays within a monthly cap; SortCapy > Accuracy shows agreement, accuracy on your corrections, calibration, latency and cost side by side, then "Switch to this model".

### 5. Uses the provider you choose

- **Jev,** by TypeSafe AI, directly or through OpenRouter, Vercel AI Gateway or Cloudflare. **Clef,** by Cloudflare. Or **Gemini Decision,** by Google, through OpenRouter, Vercel AI Gateway or Google AI Studio.
- **Choose knowing the price:** Settings compare each provider's models side by side, with input and output price, context and the inputs each accepts.
- **Images, when you want them:** turn on "Send images" for an integration and the photos of WooCommerce reviews (Customer Reviews for WooCommerce), featured images and images sent with Contact Form 7 or Forminator go to the models that read them (Clef, Gemini Decision), resized and without metadata. Off by default, greyed with the reason for the other models; the visitor never waits for them.
- Bring your own API key: nothing is bundled, nothing goes through us. If the provider refuses it, SortCapy pauses its calls for five minutes and tells you, instead of making every visitor wait for a refused request.
- A **demo mode** shows every screen with sample data before you have a key.

### 6. Sorts any other text you send it

- Create a **custom source** in SortCapy > Integrations: a name, what to decide, your categories with their actions, e-mails, a signed webhook and labels.
- Send it text from your theme or plugin (`sortcapy_classify( 'custom_tickets', $text )`), from the REST API, or from Zapier, Make and n8n through the `sortcapy/submit` ability: support tickets, chat messages, reviews from another site.
- The answer gives the category, the confidence, the action to take (accept, reject or ask a human) and what SortCapy did. E-mail addresses and phone numbers are masked first; doubts wait in **To review**.

### 7. Grows with other developers' Sources

- **Add** in SortCapy > Integrations lists Source plugins published on WordPress.org and installs them through WordPress itself, in two clicks you make (install, then activate). The list ships with SortCapy: the page contacts nothing by itself.
- It also shows the Source plugins already installed, their Sources and what they miss.
- Writing one? Start from the [example plugin](examples/example-source-for-sortcapy) and the [Source guide](docs/sources.md); [docs/catalog.md](docs/catalog.md) explains how to get it listed.

<details>
<summary>How much does it cost?</summary>

Almost nothing. SortCapy uses a decision model, not a chatbot: it answers a few typed questions and never writes text. A decision costs a few thousandths of a cent, so one dollar of credit sorts tens of thousands of messages, and sorting a thousand old posts costs a few cents.

</details>

## Screenshots

| Overview | To review |
| --- | --- |
| [![The overview in demo mode: items to review, spam stopped, accuracy, cost and a chart per day](docs/screenshots/dashboard.png)](docs/screenshots/dashboard.png) | [![The To review page in demo mode: four items, each with a button to accept the suggestion](docs/screenshots/review-queue.png)](docs/screenshots/review-queue.png) |
| **Integrations** | **The page of an integration** |
| [![The Integrations page: a grid of cards with a switch, a search and filters](docs/screenshots/sources.png)](docs/screenshots/sources.png) | [![The page of Contact Form 7: its categories, what to do with each and who receives it](docs/screenshots/source-settings.png)](docs/screenshots/source-settings.png) |

More screens in [docs/screenshots](docs/screenshots).

## The Capy promise

- **No nags, no ads** in your admin. No upsell banners, no "rate us" pop-ups.
- **Generously free.** The plugin is free and open source (GPL). You only pay your AI provider, at its price, with your own key.
- **Light.** Its CSS and JavaScript load only on SortCapy's own screens; your visitors get none of it.
- **Your data stays yours.** Content is sent only to the AI provider you chose, and only for the sources you turn on. Names, e-mail addresses, phone numbers and IP addresses are masked before sending. SortCapy sends nothing to its author unless you agree to share anonymous usage statistics (off by default). The only other places your data can go are the ones you set yourself (an e-mail address, a webhook).

## AI agents (MCP)

SortCapy registers five [WordPress abilities](docs/abilities.md): `sortcapy/classify`, `sortcapy/stats`, `sortcapy/get-rules`, `sortcapy/update-rules` and `sortcapy/submit` (sends an item to a custom source, for Zapier, Make or n8n). With the [MCP Adapter](https://wordpress.org/plugins/mcp-adapter/) plugin (not bundled), an agent such as Claude or Cursor connected to your site can answer:

> How much spam did my contact forms stop this week?

The agent lists the form Sources with `sortcapy/get-rules`, reads `sortcapy/stats` over 7 days and adds up their `spam` category: how many messages were stopped automatically and how many wait for a human. Abilities check the WordPress user's capabilities (`review_sortcapy` for the statistics, `classify_sortcapy` to send items, `manage_sortcapy` for the rest). `classify` never applies anything, and `update-rules` cannot turn a Source on or off. Setup for Claude and Cursor, schemas and permissions: [docs/abilities.md](docs/abilities.md).

## Status

**Early development.** Done: spam protection and sorting for the forms, comments and communities listed above, routing, review of the doubts, dashboard, bulk processing, demo mode, privacy tools, French translation, calibration and export of the labelled data, abilities for AI agents, the WordPress AI connector as a fallback, multisite, custom sources, the catalogue of Sources, Gemini Decision 1, the shadow model, images, the block editor panel, the weekly summary e-mail, and the network key and bulk processing on several sites. Still to come: stabilisation, then the 1.0.0 release. See the [roadmap](#roadmap).

## Stack

| Area | Tools |
| --- | --- |
| Plugin | PHP 8.1+, WordPress 6.9+, PSR-4 (`SortCapy\` → `src/`), small reflection-based DI container, [Action Scheduler](https://actionscheduler.org) 4.2 via Composer |
| Admin UI | **React 18** (the copy shipped with WordPress) in **TypeScript**, **shadcn/ui** (Radix), **Tailwind CSS v4** isolated from wp-admin, **TanStack Table**, lucide-react, `@wordpress/api-fetch` and `@wordpress/i18n` |
| Build | `@wordpress/scripts` (webpack + PostCSS), a custom PostCSS plugin that scopes the CSS to `#sortcapy-root` |
| Local WordPress | `@wordpress/env` (Docker): dev site on :8888, test site on :8889, with WooCommerce, the form plugins (Contact Form 7, WPForms, Fluent Forms, Forminator, Ninja Forms, Formidable Forms), Query Monitor and Plugin Check |
| Quality | PHPCS (WordPress Coding Standards 3 + PHPCompatibilityWP), PHPStan level 8 + WordPress extension, ESLint, Stylelint, `tsc --strict` |
| Tests | PHPUnit (unit with Brain Monkey, integration on WordPress), Vitest + Testing Library, Playwright E2E with `@wordpress/e2e-test-utils-playwright`, Plugin Check |
| CI | GitHub Actions: lint, static analysis, unit tests on PHP 8.1 and 8.3, integration, E2E, build, Plugin Check |

## Requirements

- Docker (Docker Desktop on macOS and Windows)
- Node.js 22.22.2 or later (see `.nvmrc`) and npm 10
- PHP 8.1 or later with the `zip` extension, and Composer 2

## Quick start

```bash
git clone https://github.com/Romcharted/sortcapy.git && cd sortcapy
npm install
composer install
npm run build
npm run env:start
```

Then open <http://localhost:8888/wp-admin> (user `admin`, password `password`) and click **SortCapy** in the menu.
`npm run env:seed` adds demo posts and comments (French and English, including spam and aggressive ones).

## Scripts

| Command | What it does |
| --- | --- |
| `npm run env:start` / `env:stop` | Start / stop the dev (:8888) and test (:8889) WordPress sites |
| `npm run env:reset` | Destroy both sites and recreate them from scratch |
| `npm run env:logs` | Follow the dev site's container logs |
| `npm run env:cli -- <command>` | Run a command in the WP-CLI container, e.g. `npm run env:cli -- wp plugin list` |
| `npm run env:seed` | Create demo posts and comments (idempotent; `-- reset` to recreate them, `-- posts=1000` to add posts for bulk jobs) |
| `npm run build` / `start` | Build the admin app / rebuild on change |
| `npm run lint` | ESLint and Stylelint |
| `npm run typecheck` | TypeScript in strict mode |
| `npm run test:unit` | JS unit tests (Vitest) |
| `npm run test:integration` | PHP integration tests on the :8889 site, then on a network (multisite) in the same container |
| `npm run test:e2e` | Playwright end-to-end tests on the :8889 site |
| `npm run plugin-check` | Plugin Check on the distributable build |
| `npm run i18n:pot` | Regenerate `languages/sortcapy.pot` |
| `npm run i18n:update` / `i18n:compile` / `i18n:check` | Merge the POT into the `.po` files / build the `.mo`, `.l10n.php` and JSON files / check that every string is translated (see `docs/translation.md`) |
| `npm run zip` | Build `sortcapy.zip`, installable from Plugins > Add New |
| `npm run env:zip:start` / `env:zip:destroy` | Start / destroy a blank WordPress on :8890 to try `sortcapy.zip` (the dev site mounts the repository: uploading or deleting the plugin there would overwrite or delete your working copy) |
| `npm run env:multisite:start` / `env:multisite:destroy` | Start / destroy an optional three-site network on :8891 with SortCapy active network-wide (Network Admin > SortCapy), outside `npm run check` |
| `npm run check` | Everything above that checks quality, in sequence, with a summary |
| `composer lint` / `analyse` / `test:unit` | PHPCS / PHPStan / PHP unit tests |

`npm run check`, `test:integration`, `test:e2e` and `plugin-check` need the sites to be running (`npm run env:start`).

**WSL:** `/etc/hosts` must map `::1` to `localhost` too (`::1 localhost ip6-localhost ip6-loopback`, with `generateHosts = false` under `[network]` in `/etc/wsl.conf` so WSL keeps it). Otherwise Node waits about 10 seconds for each new connection to `localhost`, and the E2E tests that post as a visitor from Node (product reviews, guest checkout) time out.

## Repository layout

```text
sortcapy/
├── sortcapy.php            # Plugin header, constants, Action Scheduler, autoload, boot
├── uninstall.php           # Removes capabilities, options, tables and meta
├── src/                    # PHP (SortCapy\, PSR-4)
│   ├── Plugin.php  Container.php  Capabilities.php
│   ├── Jev/                # decision client: providers and models, questions, answers, retries, circuit breaker
│   ├── Settings/           # Settings option, encrypted API keys
│   ├── Sources/            # Source contract, Registry, settings; Comments/, Posts/, Registrations/
│   ├── Pipeline/           # Real-time gate, thresholds, background queue, reclassification
│   ├── Db/                 # Decisions, feedback, jobs and daily statistics tables, migrations, meta mirror, queries
│   ├── Stats/              # Daily statistics, calibration and suggested thresholds, model versions
│   ├── Export/             # Labelled data export (CSV, JSON)
│   ├── Review/             # Confirm / correct / reclassify, list table column and bulk actions, stats report
│   ├── Abilities/          # WordPress abilities: sortcapy/classify, stats, get-rules, update-rules
│   ├── Catalog/            # Curated Source plugins and their install state
│   ├── Rest/               # /sortcapy/v1/health, /settings, /sources, /decisions, /review, /stats, /calibration, /model-versions, /catalog
│   ├── Cli/                # wp sortcapy key, provider, classify, decisions, bulk, purge, stats, export
│   └── Admin/              # Menu, Assets, Notices
├── catalog/                # sources.json: the curated list of SortCapy > Integrations > Add
├── examples/               # Example Source for SortCapy (a guestbook), not in the zip
├── assets/src/             # Admin app (React + TypeScript)
│   ├── components/ui/      # shadcn/ui components (copied by the shadcn CLI)
│   ├── components/         # DataTable, PortalContainer
│   ├── screens/  hooks/  api/  lib/
│   └── styles/             # index.css (Tailwind, scoped) and tokens.css (design tokens)
├── build/                  # Compiled assets (generated)
├── languages/              # sortcapy.pot
├── tests/                  # Unit/ (PHP), Integration/ (PHP on WordPress), e2e/ (Playwright)
├── tools/                  # Dev tooling: PostCSS scope plugin, dist/zip, seed, cloud setup
├── docs/                   # Architecture, Source contract, catalog, abilities and MCP, cloud sessions, screenshots
└── .github/                # CI, (disabled) wordpress.org deploy, Source submission issue form
```

## Architecture in short

- **Thin main file, everything in `src/`.** `Plugin::instance()->boot()` registers hooks; services are built lazily by a small autowiring container (modelled on WooCommerce's `RuntimeContainer`).
- **Action Scheduler is required, never prefixed.** It is loaded from `vendor/` before `plugins_loaded`, so it negotiates versions with the copy bundled by WooCommerce (the newest one wins).
- **One request, five providers, three model families.** Jev (TypeSafe, OpenRouter, Vercel AI Gateway, Cloudflare), Clef (Cloudflare) and Gemini Decision (OpenRouter, Vercel AI Gateway, Google AI Studio) take the same `{state, questions}` and return the same answers; a provider profile only says where to send it, how to shape the body (wrapped for Cloudflare, Google's `input` for Google AI Studio), which header carries the key and which privacy fields or headers to add. Each model carries its context window, text limit, input and output prices, accepted inputs and zero data retention routing. Several questions share one billed state. Typed errors, SDK-style retries and a global circuit breaker, which a refused key opens for five minutes.
- **Sources declare, the core acts.** A Source (comments, product reviews, posts, WooCommerce products and orders, registrations, Contact Form 7, WPForms, Fluent Forms, Forminator, Ninja Forms and Formidable Forms messages…) declares its hooks, questions and categories; the core calls the model in real time (2.5 s), applies per-Source confidence thresholds, holds the item on any failure and classifies it again through Action Scheduler. The contract fits in one file: [docs/sources.md](docs/sources.md).
- **Every correction is a measurement.** Confirming or correcting a decision (Comments screen, To review page, REST) applies the category's action and writes a `feedback` row; moderating a classified comment does too. The dashboard computes accuracy per Source, model and prompt version from the tables themselves; SortCapy > Accuracy turns the feedback into suggested thresholds per Source and category (95 % precision on at least 30 checked answers), shows what they change before applying them, and exports the labelled data without any text.
- **The API key is never shown back.** A `wp-config.php` constant wins; otherwise the key is encrypted with libsodium before it is saved, and the UI and REST only ever show a fingerprint.
- **The admin UI is isolated from wp-admin.** No Tailwind Preflight, an `sc:` class prefix, every rule and CSS variable scoped to `#sortcapy-root`, and Radix portals rendered inside that root. An E2E test checks that the admin menu, admin bar and notices keep the same computed styles.

Details: [docs/architecture.md](docs/architecture.md). Measures of real-time and bulk classification: [docs/performance.md](docs/performance.md). Working in a Claude Code cloud session: [docs/cloud-dev.md](docs/cloud-dev.md).

## Roadmap

Everything below is planned for the 1.0.0 release.

Done:

- Foundations
- Art direction, logo and the Capy mascot
- Jev client, providers (TypeSafe, OpenRouter, Vercel) and settings
- Engine and comments Source (real time)
- Review queue, feedback and statistics
- Posts / custom post types / taxonomies and registrations Sources
- Bulk processing with cost estimate
- Providers: Cloudflare (Jev and Clef), price and limits per model
- Forms: Contact Form 7, WPForms, Fluent Forms, Forminator and Ninja Forms
- Onboarding, demo mode, privacy, French translation
- Posts and custom post types: custom fields and term choice
- WooCommerce orders and products, Formidable Forms
- Communities: bbPress and BuddyPress
- Calibration, daily statistics, labelled data export, model comparison
- Abilities API and MCP for AI agents (classify, stats, rules)
- Positioning: smart anti-spam and form sorting (readme, admin texts, screen order)
- WordPress AI connector as a fallback, WordPress Multisite
- Custom Source: created in the admin, fed by PHP, REST or an ability
- Catalogue of Sources in the admin (infrastructure)
- Gemini Decision 1, model choice with prices, pause on a refused key
- Shadow model: compare two models on the real traffic
- Images and attachments sent to the models that read them
- SortCapy panel in the block editor
- Weekly summary e-mail
- Multisite: a network key and bulk processing on several sites

Next:

- Stabilisation: manual tests, security review, version matrix, performance
- 1.0.0 release (GitHub and wordpress.org)

## License

[GPL-2.0-or-later](LICENSE).
