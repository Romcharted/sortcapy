# Architecture

This page records the architecture of SortCapy and the decisions behind it, feature by feature, in the order they were built. It keeps what a contributor needs in the repository.

## Principles

- **Thin core, everything in `src/`** (namespace `SortCapy\`, PSR-4), as in WooCommerce and the 10up scaffold. The main file only declares the header and constants, loads Action Scheduler and the Composer autoloader, registers activation hooks and calls `Plugin::instance()->boot()`.
- **Copy what has proven itself:** Akismet for real-time checks, WooCommerce's `BatchProcessingController` for bulk work, Gravity Forms / Uncanny Automator add-on frameworks for Sources, Site Kit for the API key, core list tables for review.
- **Where the value is:** a multi-question Jev client (one request answers several questions, about 12× cheaper), a `feedback` table that turns every human correction into calibration data, and a `Source` contract small enough to be written in one file.

## Stack

- WordPress 6.9+ (required by Action Scheduler 4.x), PHP 8.1+.
- Admin in React + TypeScript built with `@wordpress/scripts`, **shadcn/ui + Tailwind CSS v4, isolated** from wp-admin, **TanStack Table** for every table, `apiFetch` and `@wordpress/i18n`. React is the copy shipped by WordPress. (This replaces `@wordpress/components` / DataViews from the research report: decision of 30 October 2026.)
- REST API `sortcapy/v1`, `wp sortcapy …` commands, WordPress 6.9+ abilities (in V1: the roadmap moved them from V2), reachable by AI agents through the MCP Adapter plugin.
- Local WordPress: Docker via `@wordpress/env` (dev :8888, tests :8889).
- Quality: WPCS 3 + PHPCompatibilityWP, PHPStan + WordPress extension, PHPUnit (unit with Brain Monkey, integration on WordPress), Playwright, Plugin Check, GitHub Actions.

## Directory layout (target)

```text
sortcapy/
├── sortcapy.php        # header, constants, Action Scheduler, autoload, boot
├── uninstall.php
├── src/
│   ├── Plugin.php  Container.php
│   ├── Rest/  Admin/
│   ├── Jev/          # client, providers, questions, answers, errors, CircuitBreaker
│   ├── Settings/     # settings option, encrypted API keys
│   ├── Sources/      # abstract Source, Registry, Item, settings, one folder per Source
│   ├── Pipeline/     # RealtimeGate, Decision, thresholds, queue, reclassification
│   ├── Jobs/         # bulk processing, cost estimate
│   ├── Db/           # schema, migrations, repositories, meta mirror
│   ├── Review/       # list table columns, filters, bulk actions
│   ├── Cli/  Privacy/  Abilities/  Stats/  Export/
│   ├── Catalog/      # curated Source plugins, install state
│   ├── functions.php # sortcapy_classify(), loaded by sortcapy.php
├── catalog/          # sources.json, the curated list shipped with the plugin
├── examples/         # the example Source plugin, not in the zip
├── assets/src/       # React (TypeScript)
├── build/            # generated
├── languages/
├── tests/{Unit,Integration,e2e}
├── docs/
├── .wordpress-org/   # icons, banners, screenshots
└── .github/workflows/
```

Folders are created by the feature that needs them. The foundations added `Plugin`, `Container`, `Capabilities`, `Rest/` and `Admin/`; the Jev client added `Jev/`, `Settings/` and `Cli/`; the engine added `Sources/`, `Pipeline/` and `Db/`; the review queue added `Review/`; onboarding and privacy added `Privacy/`; calibration added `Stats/` and `Export/`; the abilities added `Abilities/`; custom sources added `Sources/Custom/` and `src/functions.php`; the Source catalog added `Catalog/`, `catalog/` and `examples/`. Two deviations from the research report: the circuit breaker lives in `Jev/` (the client uses it, and came before the pipeline), and the key and settings code has its own `Settings/` folder.

## Foundations

### Bootstrap

`sortcapy.php` defines `SORTCAPY_VERSION`, `SORTCAPY_API_VERSION` (the Source contract version third-party Sources compare against), `SORTCAPY_FILE`, `SORTCAPY_PATH` and `SORTCAPY_URL`. If `vendor/autoload.php` is missing (a git checkout without `composer install`), it shows an admin notice and stops: no fatal error.

### Action Scheduler

Installed with Composer (`woocommerce/action-scheduler` ^4.2) and loaded with a `require_once` of `vendor/woocommerce/action-scheduler/action-scheduler.php` at the top level of the main file, before `plugins_loaded`. It is **never prefixed or copied**: every plugin that bundles it registers its version on `plugins_loaded` (priority 0) and only the newest copy is initialised (priority 1). This works through shared global class names. With WooCommerce active, both copies register and the newest wins; `GET /sortcapy/v1/health` reports the active version, the plugin that provided it and the number of registered copies.

### No Strauss

The research report planned Strauss to prefix runtime Composer dependencies. SortCapy has none to prefix (Action Scheduler must stay unprefixed), so the standard Composer autoloader is enough. Strauss will be added with the first real runtime dependency.

### Container

`SortCapy\Container` is a small reflection-based autowiring container, modelled on WooCommerce's `RuntimeContainer` (WooCommerce dropped League Container for it in 9.5). It resolves any concrete class of the `SortCapy\` namespace, builds constructor dependencies recursively, uses default values for scalar parameters, detects circular dependencies and shares one instance per class. Tests swap services with `replace()`.

### Capabilities

`manage_sortcapy` (settings, API key, provider) and `review_sortcapy` (review queue, corrections, bulk actions) are granted to administrators on activation and removed from every role on uninstall. Deactivation keeps them and only unschedules the plugin's Action Scheduler group.

### REST

`GET /sortcapy/v1/health` (`manage_sortcapy`) returns the plugin, Source API, WordPress and PHP versions, the minimum requirements and the Action Scheduler state, with a JSON schema (`OPTIONS` on the route).

## Jev client, providers and settings

### One request shape, three providers

Every provider accepts TypeSafe's native body on `POST <base URL>/v1/systemone` with `Authorization: Bearer <key>`, so a provider is only a base URL, pinned model identifiers, the wp-config.php constant of its key and its privacy fields (`Jev\ProviderProfiles`). Cloudflare came later, with a second body shape and a description of each model: see "Providers and models". Values checked in each provider's documentation on 2026-11-04, and again on 2026-12-22 for Jev 1.16:

| Provider | Base URL | Pinned models (recommended first) | Privacy fields sent by default | Key constant |
| --- | --- | --- | --- | --- |
| OpenRouter (default) | `https://openrouter.ai/api` | `typesafe/jev-1.16`, `typesafe/jev-1.14`, `typesafe/jev-1.13` | `provider: { zdr: true, data_collection: "deny" }` | `SORTCAPY_OPENROUTER_API_KEY` |
| TypeSafe | `https://api.typesafe.ai` | `jev-1.16.0`, `jev-1.14.0`, `jev-1.13.0` | none exist per request (the DPA applies) | `SORTCAPY_TYPESAFE_API_KEY` |
| Vercel AI Gateway | `https://ai-gateway.vercel.sh/typesafe` | `typesafe-ai/jev-1.16.0`, `typesafe-ai/jev-1.14.0` | `providerOptions: { gateway: { disallowPromptTraining: true } }` | `SORTCAPY_VERCEL_API_KEY` |

- Aliases (`jev-latest`, `~typesafe/jev-latest`, `typesafe-ai/jev`) are never offered: they move with each release and would silently change calibrated answers. The response's `model` (for example `typesafe/jev-1.14-20261014`) is the version that actually answered.
- Jev 1.16, 1.14 and 1.13 are on OpenRouter's zero data retention list (`/api/v1/endpoints/zdr`), so `zdr: true` does not block requests. Vercel's `zeroDataRetention` needs a paid Vercel plan or purchased credit: it is offered but off by default, because turning it on would make every request fail on free accounts.
- The profiles are not filterable: a filter would let any code send the key to another host.
- Vercel's `/v1/evaluate` path renames `noul` to `boolean`; the TypeSafe-compatible `/typesafe` base keeps one serializer for all three.

Sources: [TypeSafe OpenAPI](https://api.typesafe.ai/openapi.json), [Models](https://docs.typesafe.ai/models.md), [Errors](https://docs.typesafe.ai/api/errors.md), [SDK retries](https://docs.typesafe.ai/sdk/python/api/retries.md), [OpenRouter Jev](https://openrouter.ai/docs/guides/community/jev.md), [OpenRouter TypeSafe SDK](https://openrouter.ai/docs/guides/community/typesafe-sdk.md), [OpenRouter ZDR](https://openrouter.ai/docs/guides/features/zdr.md), [Vercel TypeSafe API](https://vercel.com/docs/ai-gateway/sdks-and-apis/typesafe), [Vercel ZDR](https://vercel.com/docs/ai-gateway/security-and-compliance/zdr), [Vercel prompt training](https://vercel.com/docs/ai-gateway/security-and-compliance/disallow-prompt-training).

### Questions and answers

`ChoiceQuestion` (1 to 255 options), `ScoreQuestion` (1 to 10 levels, lowest first) and `NoulQuestion` (optional yes/no criteria) are grouped in a `QuestionSet`, sent in one request: the state is billed once, whatever the number of questions. `questions` and Choice criteria are always encoded as JSON objects, even with numeric keys, and Score levels as a list. `ResponseParser` checks each answer against its question, recasts Score probability keys (`"0"`, `"1"`…) to integers, reads the cost when the provider returns it (OpenRouter `usage.cost`, Vercel `provider_metadata.gateway.cost`) and rejects anything malformed with an `invalid_response` error. `NoulAnswer::confidence()` is `|2p − 1|`, as TypeSafe's Confidence page suggests (the API returns none for Noul).

### Errors, retries and circuit breaker

- `JevException` carries an `ErrorKind` (`authentication`, `payment_required`, `rate_limited`, `overloaded`, `timeout`…), the HTTP status, a redacted provider detail and `Retry-After`. `getMessage()` is for logs, `user_message()` is the translated sentence shown in wp-admin.
- `RetryPolicy` follows the official SDK: at most 2 retries on 408, 429, 5xx (529 included) and connection errors, 0.5 s doubled up to 5 s with ±25 % jitter, `Retry-After` and `retry-after-ms` honoured, all within a time budget per call (`RequestOptions`).
- A 429 **without** `Retry-After` is load shedding (the September 2026 Vercel incident): it is not retried and opens the global `CircuitBreaker` (option `sortcapy_api_down_until`) for 60 s. Exhausted retries on transient errors open it too, for `Retry-After` or 60 s, capped at 10 minutes. While it is open, calls fail at once with `circuit_open`; a success closes it. The connection test ignores it. A refused key (401, 402, 403) opens it for 5 minutes too: see "Gemini Decision 1, model choice, refused keys".
- Transport: `wp_safe_remote_post()`, TLS verified, redirects disabled (a redirect would carry the `Authorization` header elsewhere), response size capped, and a `SortCapy/<version>` user agent instead of WordPress' default, which contains the site URL.

### API key storage

1. **wp-config.php constant first** (recommended): `SORTCAPY_OPENROUTER_API_KEY`, `SORTCAPY_TYPESAFE_API_KEY`, `SORTCAPY_VERCEL_API_KEY`, `SORTCAPY_CLOUDFLARE_API_TOKEN`, `SORTCAPY_GOOGLE_API_KEY`. The key never touches the database and the settings field is read-only.
2. **Otherwise, encrypted in the database**: libsodium `crypto_secretbox` (XSalsa20-Poly1305, authenticated, so any alteration is detected), a fresh random nonce per value, stored as `sc1:` + base64(nonce ‖ ciphertext) in the non-autoloaded option `sortcapy_api_keys`, which no REST route exposes.
3. **Key derivation**: secret = `SORTCAPY_ENCRYPTION_KEY` if defined, else `wp_salt( 'logged_in' )`; master = BLAKE2b-256(secret); key = `crypto_kdf_derive_from_key( 32, 1, 'sortcapy', master )`. Nothing is stored.
4. **Fingerprint**: the first 8 hex digits of the key's SHA-256, stored next to the ciphertext. It identifies a key without revealing any of its characters.
5. **Rotated salts**: the key becomes unreadable; the settings screen and an admin notice (for `manage_sortcapy` users) ask for it again, instead of failing silently.

The plaintext only leaves `ApiKeyStore` for `Jev\Connection`, which hides it from `var_dump()`, refuses serialisation and redacts it from any text that comes back from the network. As Trac #64789 notes, a malicious plugin with site access defeats any encryption: the constant remains the safer option.

### REST and WP-CLI

All routes require `manage_sortcapy`; none returns a key or a ciphertext.

| Route | Body | Response |
| --- | --- | --- |
| `GET /sortcapy/v1/settings` | | `provider`, `model`, `privacy`, `key` (`has_key`, `source`, `constant_name`, `constant_defined`, `fingerprint`, `status`, `updated_at`), `providers[]` |
| `POST /sortcapy/v1/settings` | `provider?`, `model?`, `privacy?`, `api_key?` (write-only) | same as GET; `409` if a constant defines the key, `400` for a malformed key or an unknown model |
| `DELETE /sortcapy/v1/settings/key` | `provider` | same as GET |
| `POST /sortcapy/v1/settings/test-key` | `provider?`, `model?`, `api_key?` (tested, not saved) | `ok`, `model_served`, `latency_ms`, `usage`, `error` (`code`, `message`, `upstream_status`) |

A provider failure during the test is returned as `ok: false` with HTTP 200: a 401 from OpenRouter must not look like a WordPress authentication failure.

`wp sortcapy key test [--provider=<id>]` sends the same minimal request (one Noul question about a fixed sentence: no site content) and exits non-zero on failure. `wp sortcapy key set <provider>` reads the key from standard input only, never from an argument (shell history, process list). `wp sortcapy key delete <provider>` removes a stored key.

### Settings screen

`admin.php?page=sortcapy-settings` (sub-page of the SortCapy menu): provider cards (RadioGroup), password field with the fingerprint of the saved key and a confirmation Dialog to remove it, a read-only field when a constant defines the key, the pinned model (Select, rendered in the portal container), the provider's privacy switches, Save and Test connection. A typed key is sent once, then cleared from the form; it is never displayed again.

## Engine and Comments Source

The Source contract, its lifecycle and a complete example are in [sources.md](sources.md). This section explains the engine around it.

### Real time, after Akismet

- **Pre stage** (a filter, `pre_comment_approved` for comments): `RealtimeGate` makes one Jev call with a 2.5 s timeout and a 3 s budget (at most one quick retry). The decision is memoised for the request: core applies `pre_comment_approved` twice for one comment posted from the site.
- **Thresholds** (`DecisionPolicy`, per Source, editable): at or above `auto_threshold` (0.85) the category's action is applied; from `review_floor` (0.6) a cautious version (spam and trash become "hold", a legitimate comment keeps WordPress' verdict); below, the item is held for a human.
- **Fallback**: any failure (timeout, network, 4xx/5xx, unreadable key, open circuit breaker) gives a `Decision::deferred()`: the comment is held (`0`), never approved, never rejected.
- **Post stage** (an action, `wp_insert_comment`): the decision is written; a deferred one marks the comment pending (`_sortcapy_pending`) and queues `sortcapy_classify` in Action Scheduler (group `sortcapy`, priority 5, unique), delayed until the circuit breaker closes.
- **Reclassification** (`Reclassifier`): 10 s timeout, 30 s budget; applied only if the comment is still waiting for moderation; failures retried after 1, 2, 4… minutes up to 1 h; a sweep (`sortcapy_recheck_pending`, every 15 minutes) re-queues attempts that were lost; after 15 days the comment stays on hold and is no longer retried.
- **Never blocked**: moderators and the post's author (the same rule as core) are never classified; with the Source disabled or without an API key, nothing is sent and WordPress decides alone.
- **Approving first-time commenters**: with WordPress' defaults ("the comment author must have a previously approved comment"), every new commenter is held. A legitimate comment at or above `auto_threshold` is approved if WordPress' other checks pass: `check_comment()` is run again without the history rule, so "Comment must be manually approved", moderation keywords and the link limit still hold it.

### What is sent for a comment

One request, one Choice question (`category`) whose options are the Source's categories (`ham`, `spam`, `toxic` by default, the labels of the demo content). The state is:

```json
{ "type": "comment", "is_reply": false, "site_language": "fr-FR", "post_type": "post",
  "post_title": "La vraie recette de la tarte Tatin", "categories": ["Recettes"],
  "link_count": 1, "text": "GAGNEZ 5000€ PAR SEMAINE…" }
```

The text is stripped of markup and cut at 4,000 characters by default ("Maximum text length" in the Configure dialog, 200 to 30,000); `link_count` is computed on the site. No author name, e-mail, URL, IP address or user agent is sent (an integration test checks the request body). Product reviews add the star `rating` and use the product categories.

### Tables and meta

- `sortcapy_decisions` (one row per attempt) and `sortcapy_feedback` (one row per human signal, no text), from the research report's schema with three changes: `cost_nanos` instead of `cost_micros` (a call costs about 12 micro-dollars), a `context` column (`realtime` or `recheck`), and no `job_id` yet (bulk processing added it). Migration 2 added `reviewed_at` and `reviewed_by`.
- `Migrator`: schema version in `sortcapy_db_version`, numbered steps run in order by `dbDelta()` on activation and on `plugins_loaded` (the activation hook does not run on updates), the version moves only after a step succeeds, and a lock option prevents concurrent runs.
- Meta mirror on the object (`_sortcapy_label`, `_sortcapy_confidence`, `_sortcapy_status`, `_sortcapy_decision_id`, `_sortcapy_action`, `_sortcapy_pending`, `_sortcapy_attempts`): the table stays the source of truth.
- **Implicit feedback**: when a moderator approves or spams a comment SortCapy classified, a `feedback` row records the prediction and the human's label (approve stands for the category whose action is approve, spam for the spam one). Changes made by SortCapy itself are ignored.
- Uninstall drops both tables, the meta and the options.

### REST and admin

All routes require `manage_sortcapy`.

| Route | Body | Response |
| --- | --- | --- |
| `GET /sortcapy/v1/sources` | | `has_key`, `sources[]` (`id`, `label`, `description`, `available`, `missing[]`, `enabled`, `settings`, `defaults`, `outcomes[]`), `rejected[]` |
| `POST /sortcapy/v1/sources/{id}` | `enabled?`, `auto_threshold?`, `review_floor?`, `categories?` | the Source; `400` invalid, `404` unknown, `409` enabling a Source whose plugin is missing |
| `POST /sortcapy/v1/sources/{id}/reset` | | the Source with its default thresholds and categories |

The Integrations screen (`admin.php?page=sortcapy-sources`) lists every Source as a card with a switch; a Source whose plugin is missing is greyed out with the reason. "Configure" opens a Dialog with the two thresholds and the categories (name, action, description sent to Jev). The Select now sits above Dialogs (z-index 100010).

### Container binding

The Source registry is filled once, on `plugins_loaded`. `Container::bind()` keeps that instance across `reset_all_resolved()` and `reset_replacements()` (used by tests), and the hooks of every Source resolve the `Pipeline` when they run, like every other service.

## Review, feedback and statistics

### One reviewer, every screen

`Review\Reviewer` is the only place where a human acts on a decision; the Comments screen, SortCapy > To review, REST and WP-CLI all go through it.

| Action | What happens |
| --- | --- |
| `confirm` | The label is right: `Source::apply_review()` applies the category's action (a held spam goes to spam), a `confirmed` feedback row is written, the decision gets `reviewed_at` / `reviewed_by`, the mirror says `confirmed`, and pending rechecks stop. |
| `correct` | Another category is right: same, with the new category's action and a `corrected` row (`confirmed` if it is the same label). |
| `reclassify` | The object is marked pending and queued (`sortcapy_classify`, the outage recheck path): `apply_later()` acts only if the object still waits for moderation. Only the selected objects; bulk processing is SortCapy > Existing content. |

- Only the **latest** decision of an object can be confirmed or corrected (`409` otherwise): an older one would apply an outdated label. Since a failed recheck now updates the mirror too, the mirror always points to the latest row.
- Checks: `review_sortcapy`, the request nonce (REST nonce, the list table's `bulk-comments`, or one nonce per decision for the row links), then `Source::can_review()` per object (comments: `edit_comment`). A reviewer who cannot edit an item sees no text and cannot act on it.
- `Review\ReviewGuard` is raised while the reviewer's choice is applied, so `CommentFeedback` does not record the same status change as implicit feedback.
- Implicit feedback (`implicit_status_change`) still comes from moderation in WordPress; approving, spamming or trashing a classified comment also marks its decision reviewed, which takes it out of the queue.

### The review queue

`DecisionRepository::search()` runs one fixed, fully prepared query (every filter is a placeholder that an empty value turns off). The queue is the latest decision of each object (an anti-join on the `object` index) whose status is `pending_review` or `error` and which nobody reviewed, oldest first. Migration 2 adds `reviewed_at`, `reviewed_by` and an index on `(status, reviewed_at)`.

### Comments screen

`Review\ListTable` holds what every core list table shares; `Review\CommentsListTable` adds the Comments hooks; the posts and users list tables are added the same way. Hooks checked in WordPress 7.1.4:

| Hook | Where (7.1.4) | Use |
| --- | --- | --- |
| `manage_edit-comments_columns` | `get_column_headers()`, `wp-admin/includes/screen.php` | the SortCapy column, before "In response to" |
| `manage_comments_custom_column` | `WP_Comments_List_Table::column_default()` | label, confidence pill, status, Confirm, Correct (a `<details>` list of links, no JavaScript) |
| `restrict_manage_comments` | `WP_Comments_List_Table::extra_tablenav()`, top only | label and status filters |
| `comments_list_table_query_args` | `WP_Comments_List_Table::prepare_items()` (since 5.1) | `meta_query` on `_sortcapy_label` / `_sortcapy_status` |
| `bulk_actions-edit-comments` | `WP_List_Table::bulk_actions()`; an array value is an optgroup (since 5.6) | Confirm, Reclassify, "Change SortCapy label to" |
| `handle_bulk_actions-edit-comments` | `wp-admin/edit-comments.php`, after `check_admin_referer( 'bulk-comments' )`, for actions core does not know | runs the reviewer, redirects with the result |
| `admin_post_sortcapy_review` | `wp-admin/admin-post.php` | the Confirm / Correct links of each row |

The column's few styles are inline and only on that screen (`.sortcapy-*` classes, wp-admin colours): the React app and Tailwind never load there.

### Statistics

`Db\StatsRepository` aggregates the two tables, `Review\Stats` assembles the report; nothing is counted elsewhere. Over the chosen period (7, 30 or 90 days, in the site's time zone):

- volume per Source and per day (empty days included), and per status;
- accuracy = `SUM(is_correct) / COUNT(*)` over the **latest feedback row of each decision** (a reviewer who changes their mind counts once), per Source and broken down by model and `prompt_version`; feedback about failed attempts has no prediction and is left out. The version the Source sends today is flagged, because editing a category description changes the questions;
- calibration: the same rows grouped by confidence band of 0.1 (1.0 falls in the 0.9 band), with the mean confidence, to compare with the accuracy;
- cost (`cost_nanos`), latency p50 / p95 by nearest rank over answered calls, errors per code, and the size and oldest item of the queue.

### Moderation e-mails during an outage

Settled, as Akismet does (`akismet_delay_moderation_email`): while a comment is marked pending because Jev could not be reached, the `notify_moderator` filter holds the e-mail back and records it (`_sortcapy_notify_held`). When the recheck classifies the comment, or gives up after 15 days, `sortcapy/pending_resolved` fires and the e-mail is sent if the comment still waits for moderation: a spam caught by the recheck sends nothing, and a manual reclassification never e-mails twice.

### REST and WP-CLI

All routes require `review_sortcapy`; none returns the raw answers or the object hash.

| Route | Body / query | Response |
| --- | --- | --- |
| `GET /sortcapy/v1/decisions` | `source`, `status`, `label`, `object_type`, `object_id`, `latest`, `after`, `before`, `page`, `per_page` | decisions, newest first; `X-WP-Total`, `X-WP-TotalPages` |
| `GET /sortcapy/v1/decisions/{id}` | | the decision and its `feedback[]` |
| `GET /sortcapy/v1/review` | `view` (`queue` or `history`), `source`, `status` (queue: `pending_review`, `error`, `blocked`; history: `automatic`, `reviewed`, `queue`), `label`, `order` (queue: `asc`, `desc`, `least_sure`), `after`, `before` (days in the site's time zone), `page`, `per_page` | `items[]` (with `object` preview, `can_review`, `action_label`, `reviewer`, `answer`), `total`, `total_pages`, `waiting` (the whole queue, whatever the filters), `sources[]` with their categories and thresholds |
| `POST /sortcapy/v1/review` | `action` (`confirm`, `correct`, `reclassify`), `ids` (1 to 100), `label?` | `done`, `failed`, `results[]` (each item succeeds or fails on its own) |
| `GET /sortcapy/v1/stats` | `days` (1 to 365) | `has_key`, `period`, `totals`, `by_status`, `by_day`, `sources[]` with `versions[]`, `calibration[]`, `latency`, `errors`, `queue` |

- `wp sortcapy classify <source> [<id>...] [--pending] [--limit=<n>]` classifies now, through the recheck path (a human's choice is never overridden; a failure is retried in the background).
- `wp sortcapy decisions list [--source] [--status] [--label] [--object-id] [--queue] [--per-page] [--page] [--fields] [--format]`.

`GET /stats` also returns `previous` (decisions, errors, spam stopped, cost, feedback and accuracy of the period just before, as long; null when there is no data from its first day) and, per day, `failed` (decisions that got no answer, per Source).

### Admin screens and capabilities

| Menu | Slug | Capability |
| --- | --- | --- |
| Overview | `sortcapy` | `review_sortcapy` |
| To review, with the number of items waiting | `sortcapy-review` | `review_sortcapy` |
| Integrations | `sortcapy-sources` | `manage_sortcapy` |
| Integrations, panel "Add an extension" (former Catalog address, redirected) | `sortcapy-sources&add=plugin` | `manage_sortcapy` |
| Existing content | `sortcapy-bulk` | `manage_sortcapy` |
| Accuracy | `sortcapy-quality` | `review_sortcapy` |
| Settings | `sortcapy-settings` | `manage_sortcapy` |

The names say what the page is for; the slugs, the REST routes and the code keep the first names (Sources, bulk, quality), so links and integrations do not break. The number next to "To review" comes from `DecisionRepository::queue_size()`, cached for five minutes and cleared by every new or reviewed decision; `lib/menuBadge.ts` keeps it in step without a reload. The page shell passes `data-can-manage`, so the dashboard only asks for the system status (`manage_sortcapy`) when the user may see it. The To review page has three tabs, kept in the address with their filters (`tab`, `source`, `label`, `result`, `after`, `before`): **To review** and **Blocked spam** are lists, not tables, because each item asks for one decision; **History** is a `DataTable` in server mode with the latest decision about every item. An item offers the suggested category as its main button, the others in a menu (each with the action it triggers), and the rest under "…". "Why?" opens a side panel (`WhyPanel.tsx`): the text, the confidence on a scale with the Source's thresholds, who checked it, the model and its cost. The thresholds are today's, so the panel leaves their sentence out when they no longer explain the decision. J and K move between items and Enter accepts (`useListKeys.ts`), never while a field, a menu or a dialog has the focus. Charts are plain CSS bars in the theme's colours (no chart library), each with a hover tooltip and the same figures in a table for screen readers.

**Overview.** It starts with the items to review, then the figures of the period against the one before. It counts as sorted only the items that got an answer. The system status shows only when a check fails; the full table is in Settings > System. Without an API key, the page only leads to the setup assistant.

**Integrations.** The page (`sortcapy-sources`) holds the list and, with `&source=<id>&tab=<categories|sensitivity|labels|advanced>`, the page of one integration. The four tabs share one draft, saved in one request. `&add=plugin|custom` opens the Add panels; the former `sortcapy-catalog` address redirects to `&add=plugin`. The interface says "integration"; code, REST routes and hooks keep `Source`.

**Settings.** Four sections, one shown at a time and named in the address (`&section=connection|email|data|system`). Each group of settings registers with `useSavePart()`; one save bar saves them in order, each through its own REST route, and reports partial failures. Actions with an effect of their own (test or remove a key, test e-mail, demo mode, consent to share statistics) stay outside the bar.

Integrations and Settings share the same bar (`components/SaveBar.tsx`).

## Posts, taxonomies and registrations

Two Sources that are not comments, to prove the contract: one for content (`post`), one for people (`user`). The hooks and their lines are listed in [sources.md](sources.md).

### Source API 1.2

The posts and registrations Sources needed four things the contract did not have; each is a method with a default, so Sources written for 1.1 keep working (`SORTCAPY_API_VERSION` was `1.2`; bulk processing added the methods of 1.3).

| Method | Why |
| --- | --- |
| `settings_fields()` | The planned `settings_fields`, deferred until the posts Source: a post type, taxonomies, a mode, a toggle. `Sources\Field` (select, multiselect, toggle, choices that depend on another field) is validated by `SourceSettings::from_array()` and stored in `SourceSettings::$options`. A stored value that no longer applies (an unregistered taxonomy) falls back to its default alone; a value sent over REST must be valid (`400` otherwise). The Configure dialog renders the fields (`SourceFields.tsx`). |
| `derived_categories()` | The categories of the posts Source are the terms of the chosen taxonomies: computed on every read, never stored, shown read-only. |
| `after_store()` | A pre-stage filter can only return a value (the post data, the registration errors). Adding a term to the new post or holding the new account happens once the object exists, right after the core writes the decision. |
| `apply_category()` | `apply_review( $action, $id )` cannot say which term a reviewer chose: the posts Source needs the whole category. The default calls `apply_review()`. |

`ReviewGuard` is raised during `after_store()` as during a review, and bound in the container next to the registry, so the Sources, the pipeline and the reviewer share it.

### Terms as options, and prompt_version

Each term of the chosen taxonomies becomes a category `t{term_id}` (term ids are unique across taxonomies since WordPress 4.2), labelled with its name (and its taxonomy when several are chosen), described by "name: description" (or "name: content about name."), plus `none` ("None of these"). The 19 most used terms are offered (20 options, the `SourceSettings` limit); "Uncategorized" is not. Adding, renaming or describing a term changes the questions, hence `prompt_version`: this is wanted, because feedback stays grouped by the version of the questions it was given for, and the dashboard already flags the current version. One term per content: Jev answers one Choice question; several terms per content would need one question per taxonomy and per-question feedback (open point).

### Posts and custom post types

- **When**: the first time content of the chosen type is published or scheduled, from the editor, REST or `wp_insert_post()`. Updates are never classified again. A future post published by WP-Cron (`wp_publish_post()`) does not go through `wp_insert_post_data`: it was classified when it was scheduled.
- **Modes**: "Suggest" records the term (shown in the list of posts, confirmed by an editor); "Add" adds it at or above the automatic threshold. Terms are only ever added; a correction removes only the term SortCapy itself added.
- **Hold for review**: when SortCapy is not at the automatic threshold (or could not answer), content published by someone who cannot `edit_others_posts` is saved as Pending (`_sortcapy_held`). A review, or a recheck that reaches the automatic threshold, publishes it (a future date schedules it, as core does). Editors and administrators are never held.
- **Sent**: content type, post type, site language, title, the excerpt then the content (2,000 characters by default, "Maximum text length"), current term names, and the custom fields the owner checked (see below). Never the author.

### Custom fields and parent then child terms

Source API **1.6** (`SORTCAPY_API_VERSION`), backward compatible: `Source::choice( $result, $settings )` returns the answer the decision is made from (default: the `category` answer, so every other Source is unchanged), and a `Field::MULTISELECT` declared with `min: 0` may stay empty. `DecisionPolicy::decide()` receives the Source from `RealtimeGate` and `BulkRunner` and reads the answer through it.

**Custom fields** (`Sources\Posts\MetaFields`, setting `meta_fields`, empty by default: nothing is sent unless the owner checks it).

- Candidates per post type, at most 30: ACF fields of the groups shown on that type when ACF is active (text, choices, numbers, dates, yes/no, and the names of the terms or the titles of the published posts a relation field points to; media, files, links, e-mail, URL, password, user and map fields are never offered; an ACF field name may start with `_`), meta registered with `register_post_meta()` with a scalar type, and the keys found on the 100 latest posts of the type (a transient kept 10 minutes). Other keys starting with `_` (internal data), SortCapy's own and core's `footnotes` (already in the text) are left out. Filter `sortcapy/posts/meta_fields`.
- Personal data: a key whose name or label matches the form Sources' `PersonalData` rules (e-mail, phone, name, address, website, birth date, identifiers, and their filters with the Source ID `posts`) is not offered. Defence in depth: every value is checked again when it is sent (a key chosen before a rule changed is sent as `[provided]`), and an e-mail address inside a free text becomes `[provided]`.
- State: `fields: { label: value }`, plain text (markup removed, lists joined with ", ", ACF choices as their labels, yes/no). The fields and the text share "Maximum text length" (already capped by the selected model): each field gets at most `limit / (fields + 1)` characters, the text the rest, so a state is never longer than without fields. `Jobs\Pack` keeps `fields` per item (not a scalar); a bigger state simply fits fewer items in a group.
- **When**: at `wp_insert_post_data` the fields of new content are not saved yet: the REST controller writes meta after inserting the post, the classic editor and ACF on `save_post`, and the block editor sends ACF's meta boxes in a second request after publishing. With at least one field checked, the first publication is therefore classified `PostsSource::DEFER_DELAY` (30) seconds later through the recheck path: `defer_pre()` (`wp_insert_post_data`, priority 21) notes it and, with "Hold for review", saves an author's content as Pending; `defer_post()` (`wp_after_insert_post`, priority 20) stores the term IDs it has (`_sortcapy_deferred`), marks it pending and queues `sortcapy_classify`. The `Reclassifier` then calls `load()`, which reads the saved fields, and `apply_later()`. Guards: a term the author added in the meantime is kept and the decision becomes a suggestion; content unpublished, trashed or deleted before its turn is given up (`load()` returns null, the mark is removed). Nothing is deferred while no key is configured. The decision row has the `recheck` context.

**Parent, then child** (setting `term_choice`: `flat`, the default and the original behaviour, byte for byte, or `hierarchical`).

- Two questions about the same state, in one request: `category` offers the top-level terms of the chosen taxonomies (the 19 most used, plus `none`), `subcategory` the terms below them whose top-level term is offered (the 19 most used, labelled with their path "Parent › Child", plus `none`). `derived_categories()` returns both lists, so review, list tables and implicit feedback know the child terms. About 90 more input tokens per request; the estimate follows, as it asks `questions()`.
- `PostsSource::refine()`: the child wins when its top-level term is the chosen parent and the lower of the two confidences stays in the parent's band (automatic, suggested or review); the decision is then the child with that confidence. Otherwise (no child fits, a child of another parent, a child less sure than the band) the parent alone, with its own confidence. A more precise term never lowers the status.
- "Add" adds only the decided term (the child, not its parent), so a correction can still remove exactly what SortCapy added.

### Registrations

- **Forms**: `wp-login.php?action=register` and the WooCommerce "My account" form. Accounts WooCommerce creates at checkout go through the same function and are left alone: a false positive must never cost an order.
- **Actions**: accept, mark for review (`_sortcapy_account = flagged`), accept without a role (the roles are kept in `_sortcapy_roles_before` and given back on approval), hold for manual approval (`awaiting_approval`) and refuse. Refusing is only possible at the pre stage and at or above the automatic threshold; in the suggested band it becomes a hold; below the review threshold or during an outage the account is created and marked, as WordPress would have accepted it, and classified again in the background. An existing account is never deleted ("refuse" on review or recheck disables its login). Users who can `create_users` are never held, blocked or left without a role.
- **Login**: `AccountGate` refuses held and blocked accounts on `wp_authenticate_user`, ends their sessions, and stops WooCommerce from signing a held customer in. An administrator approves from the Users screen ("Approve", the same signed link as correcting to the category whose action is `allow`).
- **Sent** (rapport 07 § 8): the form, the site name and language, the username the visitor typed (not the one WooCommerce derives from the e-mail address), its length and numbers of digits, symbols and consecutive consonants, the e-mail **domain**, the website host. Never the address, the IP or the user agent. The correlation key (SHA-256 of the lowercase e-mail) stays in memory.

### List tables and implicit feedback

`PostsListTable` (screen `edit-{post_type}`, the type the Source classifies, nonce `bulk-posts`, filters through `pre_get_posts` on the list's main query) and `UsersListTable` (screen `users`, `manage_users_custom_column` is a filter, filters printed at the top only with their own button, nonce `bulk-users`) extend `Review\ListTable` without changing it, except a hook for an extra line in the cell (the account state) and the name of a term no longer offered.

| Signal | Feedback |
| --- | --- |
| An editor adds an offered term (`set_object_terms`) | that term |
| An editor removes the term SortCapy chose, without adding another offered one | `none` |
| An administrator gives a role to a classified account (`set_user_role`) | the category whose action is `allow` |
| An administrator removes every role | the category whose action is `no_role`, if any |

Each signal also marks the decision reviewed and stops background attempts. Changes made by SortCapy (guard, `sortcapy_classify`), saves that change nothing, and users without `edit_post` / `promote_user` are ignored; the same appended term twice counts once. `can_review()` is `edit_post` for content, `edit_user` and `promote_user` for accounts; previews show the e-mail domain, never the address.

## Bulk processing and cost estimate

### One action per batch

The WooCommerce `BatchProcessingController` pattern, with the state in a table rather than options because the owner starts any number of jobs: `sortcapy_jobs` (schema version 3, `per_request` added in version 4) keeps the selection, the counters, the cursor `last_id` (`CURSOR` is reserved in MySQL), `batch_size`, `next_allowed_at`, `consecutive_failures`, the estimate and the cost spent, and a lock (`lock_token`, `locked_until`). `sortcapy_decisions.job_id` links a decision to its job (index `job_object`).

`Jobs\BulkScheduler` schedules one Action Scheduler action `sortcapy_bulk_batch` (group `sortcapy-bulk`, priority 20, the job id as only argument) per batch. `Jobs\BulkRunner::run()` takes the lock (an `UPDATE … WHERE locked_until < now`), reads at most `batch_size` identifiers after the cursor (`Source::bulk_ids()`), and for each object: skips it if this job already stored a decision for it, otherwise `load()`, one request (10 s, no retry inside the request), `DecisionPolicy`, `apply_bulk()` under `ReviewGuard`, the decision row and the meta mirror, then moves the cursor and the counters with `UPDATE … SET n = n + 1`. It stops starting new objects after 15 s (the runner allows 30 s) or 5 s for a tick, and reads the status between two objects, so pause and cancel take effect at once. The scheduler then queues the next batch while the job runs (unique actions are not used: Action Scheduler 4.2 refuses a unique action while the same one is running, which is exactly when the next batch is queued).

| Event | Effect |
| --- | --- |
| 429, 529, or the circuit breaker open | `next_allowed_at` from Retry-After (60 s by default), batch halved (at least 5), the next action scheduled at that time; a batch without error doubles it again up to 50 |
| 401, 402, 403, 404, no key or an unreadable key | the job stops (`failed`) with the error; Resume restarts it where it stopped |
| 5xx, timeout, network | wait 60 s; the object is tried again, nothing is lost |
| 400, 422, unreadable answer, empty state | the object counts as failed and the job moves on |
| five errors in a row | the job stops |

A recurring watchdog (`sortcapy_bulk_watchdog`, every 10 minutes) re-queues a running job without a pending or running batch (a batch killed by a fatal error, or the plugin reactivated: deactivation removes the `sortcapy-bulk` actions and keeps the jobs). One job at a time per Source.

### Several objects per request

Jev bills a fixed part on every request and each question, while the state is read once per request (real measures, 2026-11-07: about 270 tokens per request, 94 per choice question of four options, the state once whatever the number of questions). `Jobs\Pack` therefore sends up to 10 consecutive objects in one request (`per_request`, 5 by default on the Existing content screen and in WP-CLI, 1 when the REST call omits it, realtime always 1):

- the state is `{ …fields shared by every object, items: [ { id: "i1", … }, … ] }`, identical scalar fields (type, site language…) sent once;
- each question of the Source is asked once per object, as `i{n}_{k}`, its instructions starting with "Answer only about the item whose id is "i{n}" and ignore the others";
- the answers are split back into one `Result` per object, with an equal share of the tokens and the cost (the first object takes the remainder), so `DecisionPolicy`, `apply_bulk()` and the decision rows are unchanged;
- a group stays under 30,000 bytes of JSON states (Jev reads 32k tokens per question, the whole state plus that question); a larger object goes alone;
- a group refused for its content (400, 422, an answer missing or unreadable) is sent again one object at a time; a rate limit, a refused key or a provider error is handled as for one object, the cursor still before the group.

The estimate sends its sample the same way (`Estimator::groups()`). Real tests on the dev site with OpenRouter:

| Set | Alone | 5 per request | 10 per request |
| --- | --- | --- | --- |
| 40 seeded posts, 4 categories | 543 tokens each, 40/40 | 345 (−36 %), 40/40 | 317 (−42 %), 40/40 |
| 30 varied comments (ham, spam, aggressive, edge cases) | 474 tokens each, 29/30 | 256 (−46 %), 30/30 | 224 (−53 %), 30/30 |

The one difference: a veiled threat ("If I ever see you at the market…") was legitimate at 0.55 alone, aggressive at 0.80 and 0.99 in a group. Confidence is slightly higher in groups (0.980 alone, 0.992 and 0.998), so a set where neighbours bias each other remains possible; 1 per request keeps the realtime behaviour.

### Text length

`Field::text_length()` (a `Field::NUMBER`, Source API 1.3) is the "Maximum text length" setting of the Comments, Reviews and Posts Sources: 4,000 characters for comments and reviews, 2,000 for posts by default, between 200 and 30,000. Fewer characters cost less (English is about 0.22 token per character, French 0.23); 30,000 is the most that stays under Jev's 32k tokens per question in every language, Chinese and Japanese using about one token per character. It applies to real time, rechecks and bulk jobs.

### The browser speeds it up

Action Scheduler's async runner only starts on admin requests, so the Existing content screen calls `POST /sortcapy/v1/jobs/{id}/tick` every 2 s while it is open (the Yoast indexing pattern): a short batch under the same lock, then the next action is made sure. Closing the tab leaves the job to Action Scheduler. A running job without progress for two minutes, outside a rate-limit wait, is shown as stalled, with `wp action-scheduler run --group=sortcapy-bulk`. SortCapy never changes Action Scheduler's global filters (time limit, retention), which WooCommerce shares.

### Estimate

No provider publishes a tokenizer for Jev. `Jobs\Estimator` counts the selection (`bulk_count()`), sends a sample of at most 25 objects spread evenly over it (every k-th identifier, deterministic so an estimate can be checked; nothing is stored), and multiplies the mean input tokens by the count and the unit price (setting `price`, 0.042 USD per million input tokens by default, editable in Settings and used for the cost of any request whose answer carries no cost). The range is ±25 %, wider when the sample varies (two standard errors of the mean, at most ±100 %). On the test site, 1 000 seeded posts of very different lengths were estimated at $0.0087 to $0.0144 and cost $0.0130 with the mock, billed by length.

### What changes on the site

| Source | `apply_bulk()` |
| --- | --- |
| Comments, product reviews | the asynchronous treatment, only for comments still waiting for moderation; approved ones keep their status |
| Posts | the term in Add mode at or above the automatic threshold; a status never changes (nothing held, nothing published) |
| Registrations | nothing: the label only; an existing account is never locked out by a job |

### REST, WP-CLI and screen

`GET /sortcapy/v1/jobs` (latest jobs, Sources with their bulk statuses, unit price), `POST /jobs/estimate`, `POST /jobs`, `GET /jobs/{id}`, `POST /jobs/{id}/tick|pause|resume|cancel`, all with `manage_sortcapy` (a job spends the site's credit). `wp sortcapy bulk start <source> [--status] [--after] [--before] [--include-classified] [--per-request] [--estimate-only] [--yes]`, `status`, `pause`, `resume`, `cancel` and `run` (processes a job in the terminal). SortCapy > Existing content: selection, estimate, start, then a panel per job (progress, time left, cost against the estimate, waits, errors, pause, resume, cancel) and the latest jobs in a `DataTable`.

## Providers and models

The owner chose to move away from "Jev only" (02 — Architecture, decision of 2026-11-07): SortCapy now talks to decision models, Jev by TypeSafe and Clef by Cloudflare, which take the same request (a state and typed `noul`, `choice` and `score` questions, 1 to 64 per request) and return the same answers. Jev on OpenRouter stays the default.

### A catalogue of models

`Jev\ProviderProfile` lists `Jev\Model` entries instead of bare identifiers. A model carries what used to be global:

| Field | Use |
| --- | --- |
| `id` | Pinned identifier stored in the settings and shown in the model list |
| `wire()`, `path` | The body's `model` value and the URL path, when they differ from the identifier and the provider's path |
| `shape` | `RequestShape::Native` (`{model, state, questions}`) or `Wrapped` (`{model, input: {state, questions}}`) |
| `family` | `ModelFamily::Jev` or `Clef` (labels, the Clef warning on the Settings screen) |
| `context_tokens` | Context window documented by the provider |
| `price` | List price, USD per million input tokens (output is free everywhere) |
| `text_limit` | Most characters of text sent per object, and most bytes of JSON states packed in one request |

`Client` asks the profile for the body (`payload()`), the URL (`Connection::endpoint()`) and the headers (`Connection::headers()`, with `privacy_headers()`); the retries, the breaker, the parser and the errors are shared. Adding a provider or a model is one entry in `ProviderProfiles`, plus its privacy options when it has some. The catalogue is still not filterable.

### Cloudflare

| Model | Identifier | Request | Context | Text limit | List price |
| --- | --- | --- | --- | --- | --- |
| Jev 1.14 (recommended) | `typesafe/jev-1.14.0` | `POST …/ai/run`, wrapped in `input` | 32,000 | 30,000 | $0.042 / M |
| Clef Flash (9B) | `@cf/cloudflare/clef-flash` | `POST …/ai/run/@cf/cloudflare/clef-flash`, native, `model: "clef-flash"` | 24,576 | 22,000 | $0.038 / M |
| Clef (27B) | `@cf/cloudflare/clef` | `POST …/ai/run/@cf/cloudflare/clef`, native, `model: "clef"` | 65,536 | 58,000 | $0.24 / M |
| Clef Omni (30B MoE) | `@cf/cloudflare/clef-omni` | `POST …/ai/run/@cf/cloudflare/clef-omni`, native, `model: "clef-omni"` | 64,000 | 58,000 | $0.15 / M |

- Base URL `https://api.cloudflare.com/client/v4/accounts/{account_id}`, `Authorization: Bearer <API token>` (permission Account › Workers AI › Read). Jev through Cloudflare needs no TypeSafe key: it is billed to the Cloudflare credit (Unified Billing, 5 % fee on credit purchases).
- **Account ID**: a setting (it is not a secret), or the `SORTCAPY_CLOUDFLARE_ACCOUNT_ID` constant. Only 32 lowercase hexadecimal characters reach the URL (`ProviderProfile::ACCOUNT_PATTERN`, checked again by `Connection`), so no value can point the token at another host or path. Without it, the provider is "not configured" like a provider without key (Sources stay inert).
- **Token**: the encrypted key store, or `SORTCAPY_CLOUDFLARE_API_TOKEN`. `wp sortcapy key set cloudflare` reads it from standard input.
- **Answers**: the parser accepts both the bare answer and Cloudflare's REST envelope `{result, success, errors}`; errors are read from `errors[].message`. Cloudflare returns no cost, so the model's price is used.
- **Privacy**: `cf-aig-collect-log-payload: false` by default, so AI Gateway logs only the metadata of each request (model, tokens, status, duration), not the state or the answers. `cf-aig-collect-log` is not used: it inverts the gateway's default instead of setting it. Clef is listed with zero data retention.
- **No version for Clef**: Cloudflare publishes `@cf/cloudflare/clef` without a version number. It is offered anyway, as the only identifier that exists; the model that answered is stored with every decision and the Settings screen says so. `typesafe/jev` (a moving alias) is never offered.
- **Silent truncation**: Clef cuts a state that is longer than its context. SortCapy never relies on it: Sources cut texts at the model's `text_limit` first.

Sources: [Clef](https://developers.cloudflare.com/workers-ai/models/clef/), [Clef Flash](https://developers.cloudflare.com/workers-ai/models/clef-flash/), [Clef Omni](https://developers.cloudflare.com/workers-ai/models/clef-omni/), [Clef output schema](https://developers.cloudflare.com/workers-ai/models/clef/schema-output.json), [Jev 1.14 on Cloudflare](https://developers.cloudflare.com/ai/models/typesafe/jev-1.14.0/), [AI REST API](https://developers.cloudflare.com/changelog/post/2026-05-21-rest-api/), [Unified Billing](https://developers.cloudflare.com/ai-gateway/features/unified-billing/), [Logging](https://developers.cloudflare.com/ai-gateway/observability/logging/) (checked on 2026-11-07).

### Price and limits per model

- **Price**: stored per provider and model (`prices` in `sortcapy_settings`), the list price by default. The former single `price` still applies to Jev models that have no price of their own, so a site that changed it keeps its estimates. `Settings::price()` (estimates, bulk spend) and `Settings::nanos_per_token()` (decision `cost_nanos` when the answer carries no cost) use the selected model.
- **Text**: `Field::TEXT_LENGTH_MAX` is 58,000 (the most any offered model reads); `SourceSettings::text_length()` returns the Source's setting capped at `Settings::text_limit()`, the selected model's limit. The field's help text gives that limit.
- **Packing**: `Pack::max_bytes( $model )` replaces the single 30,000-byte limit (it is the model's `text_limit`); `BulkRunner` and `Estimator::groups()` use the connection's model.

### REST, WP-CLI and screen

- `GET /sortcapy/v1/settings` adds `text_limit` (selected model) and, per provider, `models[]` (`id`, `label`, `family`, `context_tokens`, `list_price`, `price`, `text_limit`) and `account` (`required`, `account_id`, `source`, `constant_name`, `constant_defined`). `POST /settings` takes `account_id` (`''` removes it) and a `price` for the provider's model; `POST /settings/test-key` takes an `account_id` to test before saving.
- `wp sortcapy provider list [--format]` lists every model with its context, text limit, price and key; `wp sortcapy provider use <provider> [--model] [--account-id]` selects one.
- Settings screen: a Cloudflare card, an Account ID field (read-only when the constant defines it), the token permission to create, each model with its context, text limit and list price, the Clef warning, and the price of the selected model.
- Texts that named Jev as the one deciding ("Jev chose", "Connected to Jev"…) now say "the model".

### Comparison on the same sets

`tools/eval/` holds two labelled sets, versioned so that any model can be measured again: 30 comments (14 legitimate, including harsh criticism and links, 8 spam, 8 aggressive including a veiled threat and a sexist remark; English, French, Spanish and German) and 40 posts (9 per category among recipes, travel, gardening and technology, mostly without the category in the title, plus 4 that fit none; four languages). `tools/eval/compare.php` builds the states and questions as the Comments and Posts Sources do with their default settings, sends them alone or packed, and reports accuracy, answers at or above the 0.85 threshold (and how many of them are wrong), answers under 0.60, input tokens and cost per object, and latency.

Real run on 2026-11-07, through Cloudflare (thresholds of the Sources' defaults; "≥ 0.85" acts alone, "< 0.60" waits for a human; cost at list price):

| Model | Set | Per request | Correct | Mean confidence | ≥ 0.85 (wrong) | < 0.60 | Input tokens per object | Cost per 1,000 objects | Median latency per request |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Clef Flash | comments | 1 | 29/30 | 0.733 | 11 (0) | 6 | 269 | $0.0102 | 208 ms |
| Clef Flash | comments | 5 | 29/30 | 0.726 | 13 (0) | 8 | 236 | $0.0090 | 201 ms |
| Clef | comments | 1 | 30/30 | 0.842 | 19 (0) | 1 | 269 | $0.0645 | 378 ms |
| Clef | comments | 5 | 30/30 | 0.851 | 21 (0) | 2 | 236 | $0.0566 | 273 ms |
| Clef Omni | comments | 1 | 30/30 | 0.727 | 3 (0) | 4 | 268 | $0.0401 | 181 ms |
| Clef Omni | comments | 5 | 30/30 | 0.807 | 15 (0) | 4 | 236 | $0.0354 | 190 ms |
| Clef Flash | posts | 1 | 40/40 | 0.879 | 34 (0) | 1 | 280 | $0.0107 | 201 ms |
| Clef Flash | posts | 5 | 40/40 | 0.751 | 14 (0) | 8 | 254 | $0.0096 | 462 ms |
| Clef | posts | 1 | 40/40 | 0.921 | 38 (0) | 2 | 280 | $0.0673 | 331 ms |
| Clef | posts | 5 | 40/40 | 0.878 | 28 (0) | 1 | 254 | $0.0608 | 408 ms |
| Clef Omni | posts | 1 | 40/40 | 0.852 | 29 (0) | 0 | 279 | $0.0419 | 177 ms |
| Clef Omni | posts | 5 | 40/40 | 0.812 | 21 (0) | 1 | 254 | $0.0380 | 193 ms |

- **Jev through Cloudflare** was refused: `402`, Cloudflare error `2021` "Insufficient balance; add money to your gateway or use BYOK" (the test account had no Unified Billing credit). SortCapy reports it as `payment_required` ("Cloudflare says the account has no credit left"), and bulk jobs stop on it. Jev was not measured on these two sets, neither through Cloudflare nor through OpenRouter: the bulk processing figures (Jev 1.14 on OpenRouter, 29/30 and 40/40 alone, 474 and 543 tokens per object) come from other sets.
- **No confident mistake**: no Clef answer at or above 0.85 was wrong. Clef Flash's only mistake is the veiled threat ("If I ever see you at the market…"), read as spam alone and as legitimate in a group, both times at a confidence near 0.1, so it would wait in the review queue; Clef read it as aggressive (0.80 alone, 0.90 in a group), Clef Omni too but with a low confidence (0.17 and 0.51).
- **Clef's confidence is stricter than Jev's**: on the real answers it equals the squared gap between the two most probable options (ham 0.66 / spam 0.34 → 0.107; 0.77 / 0.23 → 0.297), which Cloudflare only describes as "derived from the probabilities". For the same probabilities Clef reports a lower confidence, so more items wait for a human (Clef Flash: 6 to 8 comments out of 30 under 0.60) while precision stays high. The 0.85 / 0.60 thresholds are kept: lowering them for Clef should follow the Overview's calibration on real traffic, per Source.
- **Packing helps Clef less**: 5 per request saves 9 to 12 % of input tokens (Jev: 36 to 46 %), and Clef Flash's confidence on posts drops (0.88 → 0.75); accuracy is unchanged.
- **Real responses**: Cloudflare answers in its REST envelope `{result: {model, answers, usage}, success, errors, messages}`; `usage` has `input_tokens` and `output_tokens` (0 for Clef); there is no cost, but a `cf-ai-neurons` header (Workers AI billing unit). The served `model` is `clef`, `clef-flash` or `clef-omni`.
- **Recommendation**: Jev on OpenRouter stays the default: it needs one key and no credit purchase. On Cloudflare, Clef is the most accurate and the most confident but costs about six times Jev's price per token ($0.06 per 1,000 comments); Clef Flash has a price per token close to Jev's and billed fewer tokens per comment here (269, against 474 for Jev on the bulk processing set: not the same texts), about $0.01 per 1,000 comments, but sends more items to the review queue; Clef Omni sits in between. The recommended model of the Cloudflare profile stays Jev 1.14 (the version the thresholds were calibrated with), which needs Unified Billing credit or BYOK. The default version is now Jev 1.16 elsewhere: see "Jev 1.16 and Gemini Decision 2".

## Form messages

Three Sources (`src/Sources/Forms/`), one per form plugin, on a shared `FormSource`. The rule set by the project: losing a genuine message costs more than letting a spam through, so the fallback is "deliver and log", the opposite of comments (hold).

### Decide, then route

The pre stage classifies the submission before the plugin stores or sends anything (`wpcf7_spam`, `wpforms_process`, `fluentform/filter_insert_data`). A spam is blocked only at or above the automatic threshold; everything else is delivered, and the decision becomes a `Routing`: the category's addresses, a subject prefix ("[Quote request]", "[Spam?]", "[To review]") and its webhook. The plugin's own notification filters then apply it, on the notification meant for the site only. CF7 and WPForms send their e-mails in the same request, so the routing of the request is kept in memory; Fluent Forms may send them in a later request and its e-mail filters get no entry ID, so it reads the decision back by entry, noted by `fluentform/integration_notify_notifications`.

### Where the entry lives

| Plugin | Object | Review | Recheck after an outage |
| --- | --- | --- | --- |
| Contact Form 7 + Flamingo | `flamingo_inbound` post (meta mirror) | spam folder in or out | yes: a confident spam moves to Flamingo's spam folder |
| Contact Form 7 alone, WPForms Lite | none: a log row about object 0 | not in the queue | no: the e-mail is gone |
| Fluent Forms | `fluentform_submissions` row, no meta table | Spam tab in or out | on a reviewer's "Reclassify" |

This needed Source API 1.4, every change backward compatible: post-stage items about object 0, `Applied::$is_final` for WPForms (which stops a refused submission before any post-stage hook), object types without a WordPress meta table (`MetaMirror::supports()`), `category_fields()` with `Field::EMAIL` / `Field::URL` and `Source::boot()`.

### Personal data

The state holds the form title, the site name and language and the fields; personal values become `[provided]` (`PersonalData`, by type, then by name or label, then three filters), hidden fields and tokens are left out. The webhook carries decisions only and waits in Action Scheduler, so no submitted value is stored by SortCapy.

### Webhooks

Signed (HMAC-SHA256 over the timestamp and the body, a secret encrypted at rest and shown by WP-CLI only), `wp_safe_remote_post()` (no private or loopback address, no redirect), https outside development sites, 3 attempts, then `sortcapy/webhook_failed`.

### Development

`.wp-env.json` and `.wp-env.test.json` pin the third-party plugins (`after-start.php slug@version`), and the integration bootstrap loads them. The versions named in this file and in [sources.md](sources.md) are those whose code was read; the pinned ones, which may be newer, are those the tests run against. `tools/wp-env/sortcapy-dev-mailbox.php` keeps every e-mail of both sites under Tools > Mailbox (dev); PHPUnit keeps its own MockPHPMailer.

## Forminator and Ninja Forms

Two more Sources on `FormSource`, with the form message rules unchanged. What differs is where a confident spam can go:

| Plugin | Spam storage | "Keep it" (default) | "Refuse it" |
| --- | --- | --- | --- |
| Forminator 1.58.4 | native (`is_spam`, `status` spam), but its own filter refuses by default | no notification, entry moved to spam after saving | neutral message (`forminator_custom_form_invalid_form_message`), nothing saved |
| Ninja Forms 3.16.0 | none | stored as an `nf_sub` post, Email actions skipped, labelled spam in SortCapy's meta | form error, `maybe_halt()`, nothing saved |

- **Choice exposed** as the "When a message is spam" setting of both Sources. Keeping is the default: nothing is lost, and a reviewer restores a genuine message.
- **Blocked spam on SortCapy > To review.** The "Blocked spam" tab (`status=blocked` on `GET /sortcapy/v1/review`) lists the latest unreviewed decisions applied as spam at the automatic threshold, for every Source, about stored objects. It is the only place where Ninja Forms' kept spam shows, since its React submissions screen offers no list table hooks; an empty queue links to it.
- **Ninja Forms needs its own action.** Its pre-stage hook is an action of the plugin itself (`NinjaFormsAction`, timing `normal`), injected into the watched forms: classification sees the processed fields and runs before Store Submission and Email. The action type is registered before the Sources (Ninja Forms builds them on `plugins_loaded` priority 10).
- **Two Forminator paths.** AJAX submissions end with `forminator_form_after_save_entry`, the others with `forminator_form_after_handle_submit`: the post stage listens to both.
- **Development**: with WooCommerce and six form plugins, PHP's 128 MB limit is reached while WordPress loads, including in the WP-CLI commands wp-env runs: `tools/wp-env/sortcapy-dev-memory.php` raises it before the plugins load (WP_MEMORY_LIMIT in wp-config.php comes too late there).

## Onboarding, demo mode, privacy, French

### Setup assistant

`screens/onboarding/SetupAssistant.tsx` replaces the home screen while `Admin\Onboarding::needed()` (status `pending` in `sortcapy_onboarding` and no key, stored or constant) for a `manage_sortcapy` user, or with `?setup=1`. Four steps in the page, not in a dialog: the reading order is the keyboard order, and each step moves the focus to its heading (`Stepper` marks the current one with `aria-current="step"`).

1. **Welcome**: set it up, see the demo (no key needed) or later; the consent to usage statistics below, unticked, never blocks.
2. **Connect**: provider, key guide and key on one screen. One button tests the typed key for real, saves provider, key, account ID and model together only if the provider accepted them, and goes on. The recommended model is already chosen; the table of models opens on demand.
3. **Protect**: one switch per available Source, forms and comments first and on by default when nothing is on yet. `GET sortcapy/v1/onboarding/estimate` gives what each received over 30 days (`Source::recent_count()`, API 1.5), what already waits there, and the most one item should cost: mean input tokens of the stored decisions (350 until there are some) × unit price, plus 50 %. No provider is called for it. `POST sortcapy/v1/onboarding` with `sources` turns the chosen ones on, and the others off, in one request.
4. **All set**: what is on, and one click to sort the comments that were already waiting (a normal bulk job).

No redirect on activation (discouraged on wordpress.org): `Admin\Notices::setup()` shows a notice on the Plugins screen and the Overview instead, dismissed per user (user meta, nonce); setting the assistant back to `pending` shows it again.

### Anonymous usage statistics (opt-in)

Off until someone with `manage_sortcapy` ticks the box; one choice per site (`sortcapy_usage`: `enabled`, `heard`), so each site of a network decides for itself.

- **Content** (`Usage\UsageReport`): SortCapy, WordPress and PHP versions (major.minor for the last two), language, assistant status, whether a key exists, the answer to "How did you hear about SortCapy?", provider and model, the core Sources that are on, how many custom or third-party ones without their name, bulk jobs, shadow model and weekly e-mail in use, and decisions and corrections of the last 7 days as ranges (`1-100`, `101-1000`…). No text, name, address, URL, key nor identifier: two summaries of one site cannot be linked.
- **Send** (`Usage\UsageSender`): one single Action Scheduler action (`sortcapy_usage_send`, WP-Cron without it), the first one day after the consent, then weekly. The consent is checked when planning and again when sending; refusing cancels the action at once. A failed send is dropped. The user agent is `SortCapy`: WordPress' own contains the site's address. Sites whose environment type is `local` or `development` send nothing, and neither does a build whose `UsageSender::COLLECTION` is empty.
- **Where**: `https://sortcapy.romain-sonnet.fr/plugin/usage`, SortCapy's website, which neither records nor passes on the sender's address.
- **REST**: `GET|POST /sortcapy/v1/usage` returns the choice and `preview`, the exact body a send would have now ("See what is sent"). `UsageTest` checks that no request leaves without consent and that the body names nothing of the site.

### Demo mode

`settings.demo` is honoured only while `ApiKeyStore::any()` is false, `POST /settings` refuses it with a key (409) and saving a key turns it off. `#sortcapy-root` carries `data-demo`; `index.tsx` then installs `api/demo/middleware.ts` before the first render. It answers `GET stats`, `GET|POST review`, `GET jobs` and `POST jobs…` from `api/demo/fixtures.ts` (translatable, obviously fictional, a store per page load, JSON copies), so those requests never reach the server; settings, sources, health and onboarding stay real (configuration only). Server-side safety net: `Rest\DemoGuard` makes review and job writes answer 409 in demo mode. `DemoBanner` labels every screen; leaving the demo reloads the page.

### Privacy

| Piece | Where | What |
| --- | --- | --- |
| Exporter / eraser | `Privacy\Exporter`, `Privacy\Eraser`, `Privacy\PersonalObjects` | For an e-mail address, every Source (available, or with decisions left) lists its objects (`personal_objects()`, page N of 50); their decisions are exported, or deleted with their meta mirror. Feedback rows of an erased decision are kept but detached (`decision_id = 0`); an account is removed from feedback, `reviewed_by` and jobs. Paging is WordPress' (`page`, `done`). The eraser runs before every other one (added last to the filter, at the head of the list): the core comment eraser and those of the form and shop plugins remove the address SortCapy looks for. Form entries: Flamingo `_from_email`, Fluent Forms response (quoted value), Forminator and Ninja Forms field values. |
| Policy text | `Privacy\PolicyText` | `wp_add_privacy_policy_content()`: what is sent, to the selected provider (its privacy page), and the retention periods. |
| Site Health | `Admin\SiteHealth` | Direct tests `sortcapy_key`, `sortcapy_queue` (pending SortCapy actions late by more than an hour), `sortcapy_provider` (circuit breaker); a `debug_information` section without the key. |
| Retention | `Privacy\Retention`, `Privacy\Purge`, `Db\PrivacyRepository` | Raw answers 15 days (`answers` set to NULL), decisions 90 days except those still waiting for a review, finished jobs 90 days, feedback without limit (0) or N days. A recurring Action Scheduler action (`sortcapy_purge`, daily, WP-Cron without Action Scheduler) works in batches of 1,000 per table and queues `sortcapy_purge_continue` when a batch was full; `wp sortcapy purge`. |
| Uninstall | `uninstall.php` | Always removes the scheduled work. With `erase_on_uninstall` (default): capabilities, every `sortcapy_` option and transient, the six tables (the daily statistics add `sortcapy_stats_daily`, custom sources `sortcapy_items` and `sortcapy_itemmeta`), every `_sortcapy_`/`sortcapy_` meta key, and the Action Scheduler rows of the `sortcapy` group. |

### French

`languages/sortcapy-fr_FR.po` with its `.mo`, `.l10n.php` (WordPress 6.5+) and `sortcapy-fr_FR-<md5("build/index.js")>.json`, the name `load_script_textdomain()` looks for. No `load_plugin_textdomain()`: since WordPress 6.7, `wp-settings.php` registers the `Domain Path` of every active plugin (`WP_Textdomain_Registry::set_custom_path()`) and just-in-time loading uses it (checked in WordPress 7.1.4), so Plugin Check has nothing to warn about. A pack from translate.wordpress.org in `wp-content/languages/plugins` still wins. Workflow and glossary: `docs/translation.md`.

## WooCommerce orders and products, Formidable Forms

The details of each Source (hooks with their line numbers, states, settings) are in [sources.md](sources.md); this section records the design choices.

### Orders: after the checkout, never in it

The orders Source has no real-time stage (`hooks()` is empty). The checkout hooks only mark the order as waiting and queue it, and the existing recheck path (`Reclassifier`, `load()`, `apply_later()`) classifies it a moment later. Three reasons:

- the customer never waits for the model, even when the provider is slow or down;
- the payment never depends on SortCapy: gateways run as usual, and an outage only delays a note;
- nothing would be gained by deciding before the payment, since SortCapy never refuses an order.

The only status SortCapy changes is Processing → On hold, for an order paid online, at the automatic threshold, that nobody touched since the checkout. That transition sends no e-mail to the customer in WooCommerce. A reviewer who confirms the order puts the previous status back; the customer e-mails of both changes are switched off for that order and status (`_sortcapy_quiet`), including when WooCommerce 11 sends them later from Action Scheduler. Unpaid orders (cash on delivery, transfer, cheque) are never held: their status already waits for a person.

### A queue reason for "ask a human" (Source API 1.7)

A risky order decided at the automatic threshold is not "low confidence", yet a person must look at it. `Source::REVIEW` (`'review'`) is an applied action that puts the decision in the review queue whatever its status (`DecisionRepository`: `status IN (pending_review, error) OR applied_action = 'review'`); the To review page shows it as "Flagged for a check". No built-in Source used that action before, so nothing else changes.

### Order meta in either storage

Orders live in WooCommerce's own tables (HPOS, the default since 8.2) or as `shop_order` posts. `MetaMirror` treats the object type `shop_order` like a meta type: it reads and writes through the order (`get_meta()`, `update_meta_data()` then `save_meta_data()`, so that no order hook runs because of SortCapy), and `pending_ids()` uses `wc_get_orders()` with a `meta_query` for HPOS and `get_posts()` otherwise. Orders therefore get what comments and posts have: the column, the retries after an outage and the 15-minute sweep. The few aggregate queries (keyset pagination for bulk jobs, the store's average order) are written twice in `OrderTables`. The integration tests run the order scenarios in both storages.

### Signals, not personal data

The order state is built by `OrderSignals` from the order, but holds none of its personal data: the e-mail address becomes a type of domain, the addresses become country codes and "same address or not", the IP address becomes a count of orders and, when WooCommerce can geolocate it locally at checkout, a country code. The texts that remain (product, payment and shipping method names) go through `PersonalData::scrub()`. A test builds an order full of personal data and checks that none of it is in the request.

### Order labels: independent yes/no questions (Source API 1.8)

The merchant defines up to 10 labels (Gift, Urgent, Business customer…), each a sentence the model reads, a threshold and actions (note, e-mail, signed webhook, hold). They are a generic concept of the Source contract, not an orders feature: `SourceSettings::$flags` stores them with the categories, `Source::flag_actions()` says whether a Source takes any, and the default `questions()` adds one `NoulQuestion` per label to the Source's own questions. Everything that reads `questions()` follows without a change: the request (one state, several questions), `prompt_version`, the cost estimates and the bulk packing (`Jobs\Pack` already splits any question type per object). `Source::flags()` returns the labels at or above their threshold; the Source acts on them.

The orders Source sends the customer's note only when at least one label exists (it is what gives labels their value, and the fraud score does not need it), masked first: e-mail addresses and phone numbers, and the order's own names, company and address found as they are in the text. It stores the labels set in order meta (one row each, for the list filter) and remembers which labels already acted on an order, so that a new classification replaces the labels without sending the same e-mail or webhook twice. A hold asked by the fraud risk and by labels is one hold, with one saved status and a note that names who asked.

### Products share the posts' code

The posts logic moved to `Sources\Posts\TermsSource`, without any behavioural change (the custom fields tests pass unmodified). `PostsSource` keeps its settings and the choice of post type; `ProductsSource` fixes the type to `product`, offers the product taxonomies (not the attribute ones), skips "Uncategorized", always defers the first classification by 30 seconds (WooCommerce saves the product data after the post) and adds the product type, price and attributes to `fields`. Both use the same list table class, now able to handle any post type a terms Source classifies.

### Formidable Forms

Formidable 7.0 has a spam folder with sources (captcha, denylist…), each saved or blocked according to Formidable's global settings. SortCapy flags its spam with its own source name and lets it be saved through `frm_save_spam_entry`, following the Source's "When a message is spam" setting: the form Sources keep one setting each, in SortCapy, and Formidable's global screen is left unchanged.

### Communities: bbPress and BuddyPress (Source API 1.9)

Three Sources in `Sources\Community`, each following the moderation model of the plugin it serves (hooks checked in bbPress 2.6.21 and BuddyPress 14.5.4, detailed in [sources.md](sources.md)):

- **Forums** (`ForumsSource`, topics and replies are posts): bbPress has a real moderation queue, so the Comments Source's rules apply as they are. The pre stage sets the status in the data bbPress is about to insert, as bbPress' own Akismet extension does, so that bbPress' handler spams or trashes the message itself and sends no subscriber e-mail; later decisions, reviews and bulk jobs go through bbPress' functions (`bbp_spam_topic()`, `bbp_approve_topic()`…), which keep its counters, favourites and subscriptions right.
- **Activity** (`ActivitySource`, object type `activity`): BuddyPress has no queue, only "public" and "spam". Holding an activity therefore marks it spam with a SortCapy mark and the applied action `review` (Source API 1.7), so that it is listed on SortCapy > To review and shown as "Held for review" on BuddyPress' Activity screen. During an outage an activity is published, as without SortCapy (hiding every activity would silence the community), then classified again in the background.
- **BuddyPress registrations** (`SignupsSource`, object type `bp_signup`): the Registrations Source's fields and rules, on the pending sign-ups BuddyPress 14 keeps in its own table. Holding a sign-up withholds its activation e-mail, so that it waits for an admin on Users > Pending accounts; the table has no meta table, so these decisions follow the Source API 1.4 rules (no mirror, no automatic new attempt).

**Source API 1.9.** The activities need the meta mirror (list filters, review state) and the retries after an outage, which `MetaMirror` gave only to comments, posts, users and orders. It now reads and writes any meta table WordPress' metadata API knows (`_get_meta_table()`), and finds the objects waiting for a decision with one generic query on it. BuddyPress' meta tables name their key column `id`, not `meta_id`: the metadata calls on such a table rename the column in their queries, outside quoted values, as BuddyPress itself does (`bp_filter_metaid_column_name()`). The change is backward compatible: no method was added, and the existing types keep their own code paths.

## Calibration, daily statistics, export, model versions

### Daily statistics (`sortcapy_stats_daily`, schema 5)

Decisions are purged after 90 days, while the Overview offers up to 365 days, and a busy site would make it read hundreds of thousands of rows. The daily table keeps one row per **local day** × Source × provider × model that answered × prompt version × category chosen × status × error code, with the decisions, the cost, the sum and count of confidences and a latency histogram. It holds no object, text or person.

- **Local days, daylight saving time included.** `Stats\DayBounds` computes each day's UTC bounds from the site's time zone (`wp_timezone()`): in Paris, 25 October 2026 lasts 25 hours, 29 March 23. Raw decisions are grouped with a `CASE WHEN created_at < <end of day>` over those bounds, never with a fixed offset.
- **Filled in the background.** `Stats\DailyRollup` (recurring `sortcapy_stats_rollup`, daily, WP-Cron fallback) stores the finished days after `sortcapy_stats_rolled_until`, oldest first, at most 30 per run, jumping over days without decisions, and queues `sortcapy_stats_rollup_continue` while days are missing: the migration only creates the table, the history is filled later without holding a request. Each run also recomputes the last 7 stored days (a review changes a status), but only days whose decisions are all still there: a day the purge has started on is never recomputed, or its figures would shrink.
- **Always right meanwhile.** `Stats\PeriodGroups` reads stored days from the table and every later day (today, and any day not stored yet) from the raw decisions, in the same shape. `GET /stats` keeps its format.
- **The purge stores before it deletes.** `Privacy\Purge::decisions_cutoff()` never deletes a decision of a day that is not stored, and lets the rollup catch up first (12 rounds at most per run), so a late background run never holds the retention back.
- **Latency.** Percentiles cannot be added up, bucket counts can: 12 buckets (100 ms to 10 s and above), p50 / p95 interpolated inside the bucket (`Stats\LatencyHistogram`). When stored days are involved the Overview says "≈", with a tooltip; a period read only from raw decisions keeps the exact nearest-rank values.
- **No explicit transaction.** Replacing a day is a `DELETE` then multi-row `INSERT`s: `START TRANSACTION … COMMIT` would commit a transaction the caller opened (the WordPress test suite runs each test in one).
- **Reuse.** `Review\Stats::volumes( $days, $now, $source )` returns the decisions per Source and per category (with how many were acted on automatically, cautiously or held) over a period, without capability check, text or object: `wp sortcapy stats --by=category` and the `sortcapy/stats` ability use it.
- WP-CLI: `wp sortcapy stats [--days] [--by=source|category|day|model] [--format]`, `wp sortcapy stats rebuild [--from] [--to]`, `wp sortcapy stats status`; `wp sortcapy purge --dry-run` counts what a purge would remove.

### Calibration and suggested thresholds

- **Per category.** `SourceSettings::$category_thresholds` gives some categories an automatic threshold of their own; `DecisionPolicy::status()` uses the chosen category's. The review threshold stays per Source and may not exceed a category's own threshold. The Source contract does not change (it is a setting of the owner), and it works for derived categories (taxonomy terms), since the map is keyed by category identifier.
- **Data.** `Db\CalibrationRepository` counts, per predicted category and confidence bin of 0.01, the latest feedback row of each decision (what humans checked, with how many were right) and the answered decisions (what the thresholds act on). Feedback rows detached from an erased decision (`decision_id` 0) now each count on their own in every accuracy query: they used to collapse into one.
- **Rule** (`Stats\ThresholdAdvisor`): the automatic threshold is the lowest one, from 0.50 to 0.95 by 0.05, at or above which at least 95 % of the checked answers were right, on at least 30 of them; the review threshold is the lowest one from 0.30 such that at least 80 % of the checked answers between it and the automatic threshold were right, on at least 30. Without enough feedback there is no suggestion and the screen says how many checked answers are missing. Suggestions are on the 0.05 grid, so always within the setting's bounds.
- **Proposal** (`Stats\Calibration::proposed()`): the complete, valid set of thresholds to apply (a category whose suggestion equals the Source's gets no threshold of its own; nothing goes below the review threshold).
- **Preview** (`POST /sortcapy/v1/calibration/{source}/preview`): what any set of thresholds would have done over the period (decisions acted on automatically, cautiously or held; checked automatic and cautious actions that were wrong), and each change, flagged `big_drop` when an automatic threshold goes down by more than 0.10. Applying goes through `POST /sources/{id}` (`manage_sortcapy`), which takes `category_thresholds` (null gives a category back the Source's threshold).
- **Limit.** Only checked answers count, and automatic actions are rarely checked unless someone undoes them: the high bands tend to look worse than they are, so the suggestions err on the safe side. Labels (Source API 1.8) keep their own thresholds and are not calibrated.

### Model versions

- `Stats\ModelHistory` notes every change of the selected provider or model (option `sortcapy_model_history`, 50 entries, autoload off) by watching the settings option, whatever made it (Settings screen, assistant, `wp sortcapy provider use`). The user ID is kept for the site's records but never returned by the REST API nor exported, and the eraser removes it.
- `Stats\ModelComparison` compares, from the daily groups and the feedback, every version that answered (decisions, error rate, accuracy, mean confidence, share acted on automatically, cost per 1,000 decisions, latency) and the 14 days before and after each change (the day of the change mixes both and is left out). `GET /sortcapy/v1/model-versions`, `wp sortcapy stats --by=model`.
- **Pinning.** The catalogue only offers pinned identifiers; a provider may still change the version behind one (an OpenRouter snapshot `typesafe/jev-1.14-2026…`). When more than one served version appears since the last change of selection, the Accuracy screen and a Site Health test (`sortcapy_model_version`) say so: SortCapy can detect it, not prevent it.

### Labelled data export

`Export\LabelledExport` writes one row per decision a human checked (their latest word; `--all-feedback` for every row) from the feedback table, joined to the decision while it still exists, in CSV or JSON, 1,000 rows per query, straight to the output: memory stays flat whatever the size. Columns: `decision_id`, `decided_at`, `feedback_at`, `source`, `object_type`, `context`, `provider`, `model`, `prompt_version`, `predicted`, `confidence`, `status`, `applied_action`, `human_label`, `is_correct`, `feedback_type`, `cost_nanos`, `latency_ms`. Never the text, the object identifier or hash, the raw answers, the reviewer (`LabelledExport::FORBIDDEN`, checked by tests in both formats). CSV cells that a spreadsheet would read as a formula are prefixed with a quote. From SortCapy > Accuracy (`admin-post.php?action=sortcapy_export`, nonce, `manage_sortcapy`) and `wp sortcapy export`.

### Accuracy screen

SortCapy > Accuracy (`review_sortcapy`; applying and exporting need `manage_sortcapy`): the calibration of one Source (bands, thresholds table with "Now", "Suggested" and why, "Apply the suggestion…" with the preview dialog), the model versions, and the export. In demo mode the screen reads sample data in the browser and nothing can be applied or exported. The shadcn `tooltip` component was added for the "≈" explanations; the CLI's parasite `cn` package and import were reverted, and its portal targets `#sortcapy-root`.

## Abilities and MCP

Details, schemas and client setup: [abilities.md](abilities.md).

- **Abilities API (core since 6.9).** `Abilities\Registrar` registers the `sortcapy` category (`wp_abilities_api_categories_init`) and four abilities (`wp_abilities_api_init`), five since `sortcapy/submit`. Each one is a class implementing `Abilities\Ability` (`name()`, `args()`), built by the container:
  - `Classify` (`sortcapy/classify`);
  - `Stats` (`sortcapy/stats`);
  - `GetRules` (`sortcapy/get-rules`);
  - `UpdateRules` (`sortcapy/update-rules`).

  `Registrar::meta()` sets the annotations and exposes each ability: `public` (read by 7.1), `show_in_rest` and `mcp.public` (needed on 6.9 and 7.0).
- **Annotations decide the HTTP verb.** WordPress' `/run` controller requires:
  - `GET` for readonly abilities;
  - `DELETE` for destructive *and* idempotent ones;
  - `POST` for the others.

  GET and DELETE carry the input in the query string. Hence:
  - `classify` is not readonly: a text in a URL ends up in logs;
  - `update-rules` is destructive but declared not idempotent, so that it takes `POST`.
- **Permissions follow the REST API.** `stats` needs `review_sortcapy`, like `GET /stats`; `classify`, `get-rules` and `update-rules` need `manage_sortcapy`, like `/sources` and `/settings`.
- **One validation for REST and abilities.** `Sources\SettingsSchema` holds the update properties and their bounds:
  - `rules()` for the ability;
  - `update()`, which adds `enabled`, for `POST /sources/{id}`.

  `Sources\SettingsUpdate::apply()` holds the shared rules: an unavailable Source cannot be turned on, then `SourceSettingsStore::update()` → `SourceSettings::from_array()`. `Sources\SettingsPresenter::values()` shapes the settings for both. `update-rules` refuses `enabled`: turning a Source on starts costs and automatic actions, so it stays a human choice in the admin. On WordPress 7.1+ the `wp_ability_validate_input` filter gives a clear `sortcapy_enabled_not_allowed` error; on earlier versions, `additionalProperties: false` refuses it with WordPress' message.
- **`classify` stores nothing.**
  - It sends `{type, text, site_language}` (or `{text, site_language}` with ad hoc categories) and returns what the Source would do: status and action, never applied.
  - There is no decision row, meta or log. It reuses `DecisionPolicy::status()`, `Source::choice()` and `Source::flags()`.
  - In demo mode, or without a key, it answers an error, never a simulated result.
  - It is the code first written as `sortcapy/classify-text` alongside calibration (reverted when the scope changed), renamed.
- **MCP Adapter is never shipped.** The wp-env sites install `mcp-adapter@0.7.4` from wordpress.org (`tools/wp-env/after-start.php`), like the other test plugins. The plugin and its Composer and npm manifests do not reference it.
  - Its default server (`/wp-json/mcp/mcp-adapter-default-server`, or `wp mcp-adapter serve` over STDIO) reaches public abilities through three tools: discover, get info and execute.
  - The ability's own permission is checked on each call.

## Anti-spam positioning

SortCapy is presented as smart anti-spam for contact forms and comments that also sorts each message by intent and routes it ("They filter, SortCapy understands"); AI comes second. The core does not change; this work moves the order of things and adds two form features.

- **Texts.** README.md (and a French README.fr.md), readme.txt (title "SortCapy – Smart Anti-Spam & Form Sorting", which is also the `Plugin Name`, five tags), the plugin description and the admin speak of spam checks, sorting and routing. Everyday words say "check" or "sort" (Clean up existing content, Check again, Not checked yet); posts and products keep "classify", and so do the REST descriptions and the abilities, which are developer and agent interfaces. requestUtils finds a plugin by its name in kebab case, and the REST API escapes the "&" of that name: the E2E tests turn SortCapy on and off by its file (`PUT /wp/v2/plugins/sortcapy/sortcapy`).
- **Order.** `Plugin::register_sources()` registers the forms first, then comments and reviews, registrations and communities, then posts, products and orders: every list of Sources follows (Sources, Bulk, the review filters, the assistant's estimate). `Sources\SourceGroup` gives each Source its group, exposed as `group` by `GET /sources`; SortCapy > Integrations shows one titled section per group, and `#forms`, `#comments`… scroll to it once the Sources are loaded. The setup assistant shows forms and comments first, by the same groups.
- **Dashboard.** `Review\Stats::report()` adds `spam` (`stopped`: decisions of a `spam` or `bot` category applied automatically; `held`: the same categories suggested or waiting for review) and `by_category` (per Source and category, in registration order), both read from the daily groups already loaded. The Dashboard starts with a "Spam stopped" card and a "Messages by category" table, before the decisions, accuracy, cost and latency tiles. The demo mode builds figures that add up.
- **Complaint.** A sixth default category of the form Sources. No migration: a Source never saved takes the defaults from the code, a saved Source keeps its categories. Its questions, and so its `prompt_version`, change for the Sources that take it, whose calibration then starts from a new version.
- **Form labels (Source API 1.8, no new version).** `FormSource` accepts labels (Urgent in one click): the name before the category in the notification subject, the addresses added to its recipients once each, a signed `sortcapy.form_entry_labelled` webhook; never on spam, outages or bulk jobs. See [sources.md](sources.md#form-labels-source-api-18).

## WordPress AI connector and multisite

The owner moved the WordPress AI Client fallback, multisite and the custom Source from V3 to before the 1.0 release. Declarative JSON Sources were dropped: the custom Source replaces them.

### WordPress AI connector (`ProviderId::WpAiClient`)

WordPress 7.0 ships an AI Client (`wp_ai_client_prompt()`, `wp-includes/php-ai-client`) and a Settings > Connectors screen where the owner stores the key of a provider plugin (OpenAI, Anthropic, Google…). Core ships no provider of its own.

- **Opt-in by a click only.** SortCapy > Settings offers the connector when WordPress has the AI Client (`WpAiClientProvider::exists()`) and no SortCapy key exists. It is used once the owner clicks "Use the WordPress AI connector" (`provider: wp_ai_client`). A connector set up for another plugin is not a choice for SortCapy.
  - A SortCapy key always wins: `Settings::provider()` returns the provider of a key added later (wp-config.php constant, WP-CLI), and saving a key selects its provider.
- **Same pipeline.** `Settings::connection()` returns a `Connection` without endpoint or key, and `Jev\Client::system_one()` hands it to `Providers\WpAiClientProvider`.
  - Real time, recheck, bulk, estimate, the `classify` ability and the connection test do not change.
  - Without a usable connector, `connection()` throws `NotConfigured` and the Sources stay inert, as without a key.
  - Whether a connector can generate text (`is_supported_for_text_generation()`) is cached in the transient `sortcapy_connector_available`: AI Provider for OpenAI answers with `GET /v1/models` on every call, which nothing else caches (measured on 2026-11-10). "Yes" is kept 10 minutes, "no" 1 minute; adding, changing or deleting a `connectors_…` option, or activating or deactivating a plugin, empties it, and the Settings screen checks afresh. `wp_supports_ai()` is read every time.
- **Request.** One request per item:
  - the Source's questions become a system instruction (the item is data, never instructions) and a JSON schema, one closed object per question (`{choice, confidence}`, `{yes_probability}` or `{level, confidence}`);
  - temperature 0, and 200 output tokens plus 60 per question;
  - the context's timeout.

  Bulk jobs send one item per request (`Pack` is Jev's format). Texts are cut at 8,000 characters.
- **Answer.** The JSON becomes `ChoiceAnswer`, `NoulAnswer` or `ScoreAnswer`; the rest of a choice's probability is spread over the other options.
  - A text that is not that JSON, or an option that does not exist, is `invalid_response`: the outage path, never more permissive.
  - The AI Client's `WP_Error` codes map to `ErrorKind`: 429 rate limited, 5xx server, timeout, `prompt_prevented` forbidden, "no models found" not configured.
- **What SortCapy knows.** The model that answered (`provider/model`, from the result's metadata) and the tokens are stored with each decision.
  - The AI Client returns no price and no probabilities.
  - The cost is therefore 0, and the admin says "Billed by OpenAI" (`data-billed-by`, `lib/billing.ts`). Bulk estimates give tokens only.
- **Confidence cap.** A generative model only declares how sure it is (`Result::$self_reported`).
  - `DecisionPolicy::cap()` keeps that confidence just under the automatic threshold of the category (0.01 below). The connector therefore suggests, and never spams, trashes, blocks or sets a label alone.
  - `Source::flags()` and the `classify` ability apply the same cap.
  - "Let the connector act on its own" (`connector_acts_alone`) lifts it.
- **Not a key provider.** `GET /settings` leaves it out of `providers` and describes it in `connector` (`supported`, `available`, `in_use`, `providers`, `acts_alone`, `settings_url`). `ApiKeyStore` refuses to store a key for it.
- **Tests.**
  - A provider of the AI Client written for the tests (`tests/Integration/Support/FakeAiProvider.php`) answers the integration tests.
  - The E2E site installs the real "AI Provider for OpenAI" 1.2.0, in wp-env only, never bundled nor a dependency. `tests/e2e/fixtures/sortcapy-e2e-openai-mock.php` answers its requests.

### Multisite

Everything SortCapy stores already lives in each site's tables (`$wpdb->prefix`) and options. A network only needs each site installed, and its tables dropped with it.

- **Installer.** `Installer::install()` grants the capabilities, runs the migrations and records the version.
  - `maybe_install()` (on `plugins_loaded`, priority 5) also installs a site that has no table yet.
  - A fresh site gets the current tables in one pass (`Schema::current()`), and `MigrationsTest` checks them against the step-by-step migrations.
- **Network.** `Multisite\Network` handles the network:
  - network activation installs the first 100 sites (`get_sites()`, `switch_to_blog()`), and the others install themselves on their first request;
  - `wp_initialize_site` installs a site created while SortCapy is network-active;
  - `wpmu_drop_tables` drops a deleted site's tables (`Schema::TABLES`, six since custom sources);
  - network deactivation cancels the background work of the first 100 sites.
- **Per site.**
  - Keys and settings. A `SORTCAPY_*_API_KEY` constant in wp-config.php serves the whole network, and so does the network key (below) for a site without a key of its own.
  - Action Scheduler queues. Its tables carry the site's prefix, and each site's queue runs on that site's requests, or with `wp action-scheduler run --url=…`.
  - Privacy requests. WordPress handles them per site, and so do SortCapy's exporter and eraser.
  - The WordPress AI connector. Its key is a site option.
- **Uninstall.** `uninstall.php` runs on every site by pages of 100, each with its own "keep the data" choice. User meta and the network options (`sortcapy_network_api_keys`, `sortcapy_network_settings`, `sortcapy_network_bulk_runs`), shared by the network, go only when no site keeps its data.
- **Network Admin > SortCapy.** A React screen for super admins (`manage_network_options`) with three tabs (`&tab=sites|key|bulk`).
- **Sites tab.** Read-only, one row per site built from that site's options and tables only, never from the Source registry, which describes the site of the request. Each row shows:
  - whether SortCapy is active;
  - the provider and where its key comes from (`key_source`: the site's own, the network key, wp-config.php, the WordPress AI connector, none);
  - the Sources with a decision over 30 days;
  - the decisions, the items to review and the cost over 30 days (`cost_nanos`);
  - a link to the site's SortCapy.

  The route is `GET /sortcapy/v1/network/sites` (`page`, `per_page` up to 100, `search`).
- **Tests.**
  - `phpunit-integration-multisite.xml.dist` runs `tests/Integration/Multisite` on a network (`WP_MULTISITE=1`, tables `wpmstests_`), in the same container and within `npm run test:integration`.
  - `npm run env:multisite:start` builds an optional three-site network on :8891, outside `npm run check`. `tests/e2e/network-bulk.spec.ts` runs against it (`SORTCAPY_E2E_MULTISITE=1`) and is skipped otherwise.

### The network key

A super admin enters one key for the whole network; each site can replace it with its own (owner decision of 2026-11-16).

- **Resolution, per provider** (`ApiKeyStore::source()`): the wp-config.php constant, then the key the site stored, then the network key (`KeySource::Network`). A site's own key always wins; removing it brings the network key back. A site never removes the network key.
- **Storage** (`Settings\NetworkKeyStore`): the network option `sortcapy_network_api_keys`, in the same format as a site's keys, encrypted by `Encryptor` with the **network subkey** (`crypto_kdf_derive_from_key` subkey 2, sites use 1): a value copied into a site's option cannot be opened there. The secret is the same (`SORTCAPY_ENCRYPTION_KEY` or `wp_salt( 'logged_in' )`, shared by the network). No REST route returns it; only its fingerprint.
- **Provider and model** (`Settings\NetworkSettings`, network option `sortcapy_network_settings`): the provider, its model and the Cloudflare account ID chosen by the super admin. A site that stores no key of its own follows them (`Settings::follows_network()`), unless a constant defines the key of the provider it selected; saving a key of its own puts its own choices back. The site's privacy options still apply, except that a network model served outside a gateway's zero data retention routing is sent without it (the network screen says so): the site cannot choose another model while it follows the network.
- **The WordPress AI connector** chosen by a site stays: the network key does not replace it (a site's own key still does).
- **Effects.** A network key ends the demo mode and the setup assistant's key step, like any key; Site Health and the site's Settings say "network key"; an undecryptable network key asks the network administrator, not the site, to enter it again.
- **REST** (`Rest\NetworkSettingsController`, multisite only, `manage_network_options`): `GET|POST /sortcapy/v1/network/settings` (`provider`, `model`, `account_id`, `api_key` write-only; the stored key reads as `database` on that screen), `DELETE /network/settings/key`, `POST /network/settings/test-key` (the same minimal request as a site's test, no content of any site). `GET /sortcapy/v1/settings` of a site gives `key.source: "network"` and `follows_network`.
- **WP-CLI.** `wp sortcapy key set <provider> --network` (standard input only; it also selects the provider for the network), `wp sortcapy key delete <provider> --network`, `wp sortcapy key test --network`. `--network` is refused outside a network.
- **Not coordinated.** Each site keeps its own circuit breaker: a rate limit of the shared key is met site by site.

### Bulk processing on several sites

Network Admin > SortCapy > Existing content estimates, starts, follows and stops the same bulk job on up to 100 sites, with the total cost before it starts.

- **In each site's own request.** A Source only exists in a request of its site: its plugins, post types and taxonomies are not loaded anywhere else, and `switch_to_blog()` changes the tables, not the code. The network screen therefore never counts, estimates nor classifies:
  - `Multisite\NetworkBulk` queues `sortcapy_network_bulk_estimate`, then `sortcapy_network_bulk_start`, in each site's own Action Scheduler queue (group `sortcapy-bulk`, argument: the run ID);
  - `Multisite\SiteRun` runs them in the site: the real `Estimator` (the usual sample of 25), then `BulkJobs::start()` with that estimate and the super admin as the job's user. The job is an **ordinary job of the site**: its table, decisions, cursor, watchdog and Existing content screen, where a badge says "Started from the network" (`from_network`, read from the site's option: no migration);
  - each site writes its part in its own option `sortcapy_network_run` (state, count, estimate, job ID, error), so sites never write the same row.
- **Waking the queues.** A site's queue runs on that site's requests. While the network screen is open it calls `POST …/tick` every 5 s, which sends at most once a minute per site (network transient `sortcapy_network_kicks`) a non-blocking request without cookie nor token to that site's `wp-cron.php` (`get_site_url()`), as `spawn_cron()` does; WP-Cron runs the site's queue. Page closed, each site's WP-Cron and the watchdog carry on. Hosts that block loopback requests show the sites as stalled, with `wp site list --field=url | xargs -I % wp --url=% action-scheduler run --group=sortcapy-bulk`.
- **Pause, resume, stop** act at once under `switch_to_blog()`: they only change the status of each site's job in its table (the runner reads it between two objects) and its Action Scheduler actions, with no Source involved. The run also remembers the pause (`paused`), so a site still starting its job when the run is paused starts it paused, and a run whose sites are all still starting reads as paused. Stop cancels every job and every pending estimate or start; decisions already taken stay.
- **The run** (`Multisite\NetworkRuns`, network option `sortcapy_network_bulk_runs`, the 20 latest): Source ID, selection, items per request, site IDs, super admin, state (`estimating`, `started`, `cancelled`), whether it is paused and dates. No content, no object ID. Its displayed state (`estimating`, `ready`, `running`, `paused`, `done`, `cancelled`) and totals are read from the sites.
- **One run at a time.** A new run replaces one only estimated, and waits (409) while a started one has an active job. On each site, one job per Source still holds ("busy").
- **Which sites.** The screen picks the sites on the network key or wp-config.php; a site with its own key can be added, with a warning that its owner pays; sites without SortCapy, in demo mode, on the connector or without a key cannot. The server refuses sites of another network, archived, deleted or spam, and more than 100.
- **REST** (`Rest\NetworkBulkController`, multisite only, `manage_network_options`): `GET /sortcapy/v1/network/bulk` (Sources, latest run, history), `POST /network/bulk/runs` (`source`, `sites[]`, `status`, `after`, `before`, `unclassified`, `per_request`), `GET /network/bulk/runs/{id}`, `POST /network/bulk/runs/{id}/start|tick|pause|resume|cancel`. No WP-CLI command: `wp site list --field=url | xargs -I % wp --url=% sortcapy bulk start <source> --yes` already runs in each site's context.
- **Tests.** `tests/Integration/Multisite/NetworkKeyTest.php`, `NetworkBulkTest.php` (each site's queue, data per site, pause (also before the sites start), resume, stop, busy and missing sites, the wake-up interval, permissions), `tests/Integration/NetworkFeaturesOnASingleSiteTest.php`, `assets/src/screens/network/NetworkTabs.test.tsx`.

### Constraints for the custom Source

The custom Source is a Source created in the admin and fed by a PHP function, REST or an ability. It needs no new extension point, provided that:

1. it stores its definitions in an option of the site, prefixed `sortcapy_`, so that uninstall removes it on every site with nothing to add;
2. its decisions go through the usual pipeline into `sortcapy_decisions`, so that the network screen counts it like any Source, whatever declares it;
3. its categories carry the usual automatic threshold, so that the WordPress AI connector's cap applies to it too.

## Custom sources

A custom Source is created in the admin and fed by a PHP function, REST or an ability. It meets the three constraints set above and adds no Source API version.

1. **Definitions** (id `custom_…`, name, description, instructions) are the site option `sortcapy_custom_sources` (`Sources\Custom\DefinitionStore`, 20 at most), removed by uninstall with every `sortcapy_` option.
2. **Decisions** go through the usual pipeline into `sortcapy_decisions`: `RealtimeGate`, `DecisionPolicy`, `DecisionRepository`, `MetaMirror`, `Scheduler` and `Reclassifier`. The network screen counts them like any Source's.
3. **State and thresholds** are the usual Source settings in `sortcapy_sources`: enabled, thresholds per Source and per category (so `DecisionPolicy::cap()` applies to the WordPress AI connector), categories, `notify_to`, webhook, labels.

- **Items.** Schema 6 adds `sortcapy_items` and `sortcapy_itemmeta`. The meta table follows WordPress' naming (`$wpdb->sortcapy_itemmeta`, set on load and on `switch_blog`), so the meta mirror, the retries after an outage, the 15-day hold and the review queue of Source API 1.9 work for items unchanged. Only masked text is stored (`PersonalData::scrub()` and the personal key rules); the purge empties it with the raw answers and deletes the item with the decisions. Schema 7 adds `submitted_by`: a user with `classify_sortcapy` only reads the items it sent (`Submission::can_read()`, 404 otherwise); reviewers and managers read every item.
- **One service.** `Sources\Custom\Submission` checks, masks, stores, classifies and answers for `sortcapy_classify()` (`src/functions.php`, loaded by `sortcapy.php`), `CustomSourcesController` (`POST|GET /sortcapy/v1/sources/{id}/items`, `POST|DELETE /sortcapy/v1/custom-sources[/{id}]`) and the `sortcapy/submit` ability. `sync` uses the real-time budget from PHP and 10 s / 20 s from REST (`RealtimeGate::decide()` takes optional `RequestOptions`); `async` and outages queue the item.
- **Actions** are returned to the sender (`accept`, `reject`, `review`); `CustomSource::apply_later()` only writes e-mails, queues the signed webhook (`sortcapy.item_classified`, `sortcapy.item_reviewed`, `sortcapy.item_labelled`) and records what it did in the item's meta (`_sortcapy_done`), once per item for e-mails and once per label.
- **Security.** `classify_sortcapy`, a new capability administrators get on install and on the schema update, lets an automation user send items without managing SortCapy. The **SortCapy integration** role (`sortcapy_integration`: `read`, `classify_sortcapy`) is created by `Installer` on every site (network activation, new sites, updates) and removed by uninstall; creating, editing and deleting need `manage_sortcapy`. Every route needs a signed-in user. Limits: the model's text limit, 20 context values, a 256 KB body and a per-Source cap of items per hour (`hourly_cap`, counted in the items table).
- **Registry.** Custom Sources are added after `sortcapy/register_sources`; `CustomSources` keeps the Registry of the request in step when a source is created, renamed (`Registry::remove()` then `add()`) or deleted (`SourceSettingsStore::forget()`, items deleted by batches).
- **Admin.** SortCapy > Integrations has a "Custom sources" group: a creation dialog (name, identifier made from it, description, instructions) that opens the Configure dialog; Edit, Delete (with a confirmation) and "How to send items" (PHP, REST and ability snippets) on each card. Source-level URL and e-mail fields render as inputs.
- **Later.** Export and import of a custom source as JSON (owner's decision, 9/11/2026).

## The Source catalog

The Add button of SortCapy > Integrations lists Source plugins by other developers and installs them through WordPress itself. It adds no Source API version. Details, rules and the submission process: [docs/catalog.md](catalog.md).

- **The list ships with the plugin.** `catalog/sources.json` (empty at launch) is read by `Catalog\Catalog` and checked entry by entry by `Catalog\Entry` (a wordpress.org slug, plain texts with a maximum length, Source ids, `min_api`); an invalid entry is left out whole. The `sortcapy/catalog/entries` filter adds entries with the same checks. No download: a remote list would be an external service and fall under guideline 8 ("regularly updated lists of data").
- **WordPress installs.** The screen calls core's `POST /wp/v2/plugins { slug, status: "inactive" }`, then, on a second click, `POST /wp/v2/plugins/{plugin} { status: "active" }`. SortCapy has no upgrader code. Core checks `install_plugins`, which `map_meta_cap()` refuses with `DISALLOW_FILE_MODS` and, on a network, to anyone but a super admin (WordPress 7.1, `capabilities.php`), and `activate_plugins`. Activation on a network is per site; network activation stays in Network Admin > Plugins.
- **Read-only route.** `GET /sortcapy/v1/catalog` (`manage_sortcapy`, `Rest\CatalogController`) returns the entries with their state (`not_installed`, `inactive`, `active` from `get_plugins()`), the installed Source plugins, the number of built-in Sources, the Source API version and the user's permissions (`can_install`, `can_activate`, `file_mods_allowed` read with core's own `capability_update_core` context, `multisite`). Nothing is fetched from wordpress.org.
- **Installed Source plugins.** `Catalog\SourcePlugins` lists the plugins that declare `Requires Plugins: sortcapy` or registered a Source. A Source is tied to its plugin by the file of its class (`ReflectionClass::getFileName()`, then its folder under `WP_PLUGIN_DIR`). `Registry::rejected_class()` keeps the class of a refused Source, so a refusal is shown under its plugin too.
- **The example.** `examples/example-source-for-sortcapy` (a guestbook, Source API 1.1) has its own PHPCS ruleset (`composer lint` runs both), is analysed by PHPStan, tested against the real pipeline (`tests/Integration/ExampleSourceTest.php`), mounted inactive in wp-env and left out of the zip (`.distignore`).
- **Tests.** Unit (`tests/Unit/Catalog`), integration (`CatalogRouteTest`, `Multisite/CatalogTest`: a site administrator gets `can_install: false` and a 403 from core), Vitest (`CatalogScreen.test.tsx`) and E2E (`catalog.spec.ts`, with the `sortcapy_e2e_catalog` cookie of `tests/e2e/fixtures/sortcapy-e2e-catalog.php`; the install request is intercepted, so no test downloads anything).

## Gemini Decision 1, model choice, refused keys

SortCapy becomes multi-model: Jev, Clef and Gemini Decision 1 (Google, released 2026-11-11). The owner chooses, with each price in view (owner decision of 2026-11-12).

### Gemini Decision 1 on three providers

`ModelFamily::GeminiDecision`. Values checked in the official documentation on 2026-11-12:

| Provider | Endpoint | Model id | Body | Key header | Inputs (documented for that endpoint) |
| --- | --- | --- | --- | --- | --- |
| OpenRouter | `https://openrouter.ai/api/v1/systemone` | `google/gemini-decision-1` | System One (`state`) | `Authorization: Bearer` | text, image, audio, video, PDF |
| Vercel AI Gateway | `https://ai-gateway.vercel.sh/typesafe/v1/systemone` | `google/gemini-decision-1` | System One (`state`) | `Authorization: Bearer` | text, image (audio, video and PDF need AI SDK 7) |
| Google AI Studio (`ProviderId::Google`) | `https://generativelanguage.googleapis.com/v1beta/decisions` | `gemini-decision-1` | `RequestShape::GoogleDecisions` | `x-goog-api-key` | text, image, audio, video, PDF |

- **Price and limits.** $0.10 per million input tokens everywhere (Google's paid tier), output free (zero output tokens), 262,144 tokens of context for the input and every question together, 1 to 1,000 questions per request. SortCapy sends at most 200,000 characters (`GEMINI_DECISION_TEXT_LIMIT`), which leaves room for the questions even at one token per character.
- **Google's body.** `{model, input, questions}`: `input` is text, so a JSON state (a packed bulk request) is serialised, as Google's guide asks; a yes/no question's criteria are `true_description` and `false_description`; question keys must match `[A-Za-z0-9_-]{1,64}` (an `InvalidArgumentException` before any request otherwise). Google's response has no `model` and no cost: the requested id is recorded and the tokens (`usage.total_input_tokens`) are priced at the model's price.
- **Answers.** Same three types. Yes/no probabilities stay between 0.01 and 0.99, so a threshold above 0.99 never matches; choice options are sorted alphabetically by Google before evaluation. SortCapy keeps its own yes/no confidence (`|2p − 1|`), so the thresholds mean the same for every family.
- **No dated version.** Google publishes `gemini-decision-1` only (OpenRouter serves the snapshot `gemini-decision-1-20261111`). Accepted as for Clef: the model that answered is recorded with every decision, and the Accuracy screen compares it like any other.
- **Zero data retention.** OpenRouter's only endpoint for the model is Google AI Studio, absent from its ZDR list (`/api/v1/endpoints/zdr`), and its "Google" ZDR group removes AI Studio endpoints; Vercel lists it with `zdr: none`. With `zdr: true` (OpenRouter's default in SortCapy) every request would fail, so `Settings::update()` refuses a gateway ZDR option together with a model outside it (`Model::$zero_data_retention`), and the settings screen turns the option off with an explanation when the owner picks such a model. A key test of a model not saved yet is sent as it would be saved (`Settings::connection()`). Data collection stays denied.
- **Google's free tier.** Free of charge, but Google uses the content to improve its products and people may read it; the Gemini API terms allow only paid services for API clients made available to users in the EEA, Switzerland or the UK. SortCapy cannot tell a free key from a paid one: the warning is in Settings (Privacy card), in the setup guide and in `readme.txt` (External services).

Sources: [Google Decisions API](https://aistudio.google.com/docs/decisions-api.md), [model page](https://aistudio.google.com/docs/models/gemini-decision-1.md), [pricing](https://aistudio.google.com/docs/pricing.md), [rate limits](https://aistudio.google.com/docs/rate-limits.md), [terms](https://aistudio.google.com/docs/terms.md), [API errors](https://aistudio.google.com/docs/api-errors.md), [OpenRouter model](https://openrouter.ai/google/gemini-decision-1), [OpenRouter endpoints](https://openrouter.ai/api/v1/models/google/gemini-decision-1/endpoints), [Multimodal Decisions](https://openrouter.ai/docs/guides/community/multimodal-decisions.md), [OpenRouter ZDR](https://openrouter.ai/docs/guides/features/zdr.md), [OpenRouter errors](https://openrouter.ai/docs/api/reference/errors-and-debugging.md), [Vercel changelog](https://vercel.com/changelog/gemini-decision-1-now-available-on-ai-gateway), [Vercel models](https://ai-gateway.vercel.sh/v1/models).

### Model facts and the model choice

Each `Model` now carries its output price, the inputs the provider documents for it (`InputType`: text, image, audio, video, pdf; SortCapy sends images where `Model::$images` says so) and `zero_data_retention`. `GET /sortcapy/v1/settings` returns them per model (`output_price`, `inputs`, `zero_data_retention`), and `wp sortcapy provider list` shows them. In Settings, and on demand in the setup assistant, the model choice is a table (`DataTable` with a radio per row): model and recommended badge, input and output price per million tokens, context, accepted inputs, and a note per family. Prices were already per model (`Settings::price()`, `nanos_per_token()`): estimates, bulk costs and the cost of a request without a provider cost all use the selected model's price, and the Cost tile adds up the cost stored with each decision.

### Refused keys pause the calls

- A final 401, 402 or 403 now opens the `CircuitBreaker` for `KEY_REFUSED_COOL_DOWN` (5 minutes; a 402 with `Retry-After`, OpenRouter's in-flight budget, waits that long). Before, every visitor paid a refused round trip. The option `sortcapy_api_down_until` now stores `{until, reason, provider}` (a bare timestamp is still read).
- It closes at once when the settings or a key are saved (`add/update/delete_option` hooks on `sortcapy_settings` and `sortcapy_api_keys` call `reset_key_refusal()`), when a bulk job is resumed, and on any successful call; a breaker opened by an overloaded provider is left alone. The connection test still ignores it.
- It is reported by Site Health (`sortcapy_provider`, critical, with a link to the settings), an admin notice on every screen but the settings one, an alert on the settings screen, the "Provider calls" row of the home status table, and `GET /health` and `GET /settings` (`breaker`). A bulk job stopped by it ends with the key error instead of waiting.

### Content the provider declines

`ErrorKind::Blocked` covers Google's safety filters (400 with `error.code` `safety`, `prohibited_content`, `blocklist`, `image_safety` or `content_blocked`), OpenRouter's moderation (403 with `error.metadata.reasons` or `flagged_input`) and a `refusal` answer from OpenRouter's Decisions API. It concerns one item: no retry, no breaker, and `Decision::blocked()` records a `pending_review` decision with the `blocked` code, so the item waits for a person instead of being sent again in the background. In a bulk job the item is recorded the same way and the job moves on.

## Jev 1.16 and Gemini Decision 2

Two models added on 2026-12-22, and Jev 1.16 made the default (owner decision of 2026-12-22). Values checked that day on the providers' own pages and public catalogues, without a real call:

| Model | OpenRouter | TypeSafe | Vercel AI Gateway | Cloudflare | Google AI Studio |
| --- | --- | --- | --- | --- | --- |
| Jev 1.16 (released 2026-12-16) | `typesafe/jev-1.16`, ZDR | `jev-1.16.0` | `typesafe-ai/jev-1.16.0`, ZDR | not served | — |
| Gemini Decision 2 (released 2026-12-15) | `google/gemini-decision-2`, ZDR | — | `google/gemini-decision-2`, ZDR | served, not offered | `gemini-decision-2` |

- **Price of Jev 1.16.** The catalogue keeps the standard price, $0.042 per million input tokens. TypeSafe charges half until 2026-12-31 (UTC): with $0.021 in the code, estimates and the shadow model's cap would be wrong by half from the next day. An owner can type the offer's price in Settings; OpenRouter returns the real cost of each request anyway.
- **Context of Jev.** Unchanged for every version: 32k tokens per question, 64k per request. The 262,144 tokens of OpenRouter's catalogue are TypeSafe's long-context mode, opt-in through a header, slower and less accurate by TypeSafe's own account: not used, so `JEV_TEXT_LIMIT` stays.
- **Gemini Decision 2.** Same price, context, body and inputs as Gemini Decision 1, images included. Yes/no probabilities cover 0 to 1 (0.01 to 0.99 for Gemini Decision 1). OpenRouter and Vercel serve it from Vertex AI too, with zero data retention, so the ZDR options stay on. Google asks for thresholds to be tuned again. Google AI Studio keeps Gemini Decision 1 as its default.
- **Cloudflare.** Jev 1.14 stays its default. It serves Gemini Decision 2 (and 1) as `{model, input: {input, questions}}`, a body SortCapy does not build, and says nothing about data retention: not offered.
- **Thresholds.** Unchanged, and calibrated on Jev 1.14: there is no measurement on Jev 1.16 yet, and TypeSafe asks for thresholds to be evaluated again. The model picker says so. `tools/eval/compare.php` compares both versions on the labelled sets, and the shadow model on a site's own traffic.
- **Sites already in use keep their model.** `Settings::update()` stores a model for every provider, so a site that ever saved its settings is not concerned. A site with a key and no stored model (a constant, `wp sortcapy key set`) followed the default: step 10 of the `Migrator` (`Settings\ModelPin`) stores Jev 1.14 for it, and for a network key saved without a model, without an entry in the model history (nothing changed). A fresh site never runs the steps, and a site without any key takes the new default. `NetworkSettings::update()` now always stores the model with the provider.

Sources: [TypeSafe models](https://docs.typesafe.ai/models), [TypeSafe changelog](https://docs.typesafe.ai/changelog), [OpenRouter endpoints](https://openrouter.ai/api/v1/models/typesafe/jev-1.16/endpoints), [OpenRouter ZDR list](https://openrouter.ai/api/v1/endpoints/zdr), [Jev 1.16 on Vercel](https://vercel.com/ai-gateway/models/typesafe-ai/jev-1.16.0), [Gemini Decision 2 on Vercel](https://vercel.com/ai-gateway/models/gemini-decision-2), [Gemini Decision 2](https://aistudio.google.com/docs/models/gemini-decision-2), [migration from Gemini Decision 1](https://aistudio.google.com/docs/decisions-api), [Gemini Decision 2 on Cloudflare](https://developers.cloudflare.com/ai/models/google/gemini-decision-2/).

## The shadow model

Compare two models on the site's real traffic before switching (decisions of 2026-11-12). A second model, the shadow model, classifies a sample of the items again, in the background, and decides nothing; SortCapy > Accuracy compares both on the same items.

### Setting

- `Settings\ShadowSettings` in `sortcapy_settings['shadow']`: `{enabled, provider, model, sample_rate, monthly_cap}`. Off by default, 10 % of the traffic, $1 a month (from $0.01 to $100). `Settings::update_shadow()` refuses the active model itself, the WordPress AI connector (no price, a capped confidence), a model the provider does not serve, and the zero data retention rule: a model outside a gateway's ZDR routing (Gemini Decision 1 on OpenRouter or Vercel) is refused while the option is on, and **the option is never turned off for the owner**, since it also applies to the active model's calls. `Settings::update()` checks the saved shadow model the same way, so turning the option back on is refused too.
- The shadow model uses its provider's key (`ApiKeyStore`, one per provider); `POST /settings` takes `key_provider` to save a key for another provider without selecting it. `Settings::shadow_connection()` uses the privacy options as saved (never relaxed like a key test).
- `GET /settings` returns `shadow` with its prices, its `state` (`off`, `active`, `same_model`, `no_key`, `cap_reached`, `paused`), what it spent this month, the cap and a 30-day estimate (the last 30 days' traffic × share × mean input tokens × price). `POST /settings/switch-model` ("Switch to this model") makes the shadow model active and the active one the shadow model, with the same share and cap; `ModelHistory` records it like any change. `wp sortcapy shadow status|use|off`.

### The calls

- **Which items.** Right after an answered decision about a stored object is written: real time (`Pipeline::post()`), recheck (`Reclassifier`) and custom Sources (`Custom\Submission`). Never errors, declined content (`blocked`), rows about object 0 (a form that keeps no entry: there is nothing to read back without keeping the text) nor bulk jobs (they would empty the cap in one job). `Shadow::offer()` draws `wp_rand( 1, 100 ) <= sample_rate` and queues `sortcapy_shadow` with the decision ID only: no text ever waits in Action Scheduler's tables, which the retention and the privacy tools do not cover.
- **In the background** (`Shadow::run()`, priority 10, below the recheck): the item is read again with `Source::load()` and asked the same `QuestionSet` (10 s timeout, 30 s budget, 2 retries, no later retry). Skipped, with a row that says why: `same_model`, `cap_reached`, `paused`, `no_key`, `gone` (item or Source gone), `changed` (`Item::hash()` differs from the decision's `object_hash`: both models must read the same thing; core's filters on a stored comment do not change it, `CommentsSource::normalize()` removes the markup), `prompt_changed` (the questions changed since), `too_long` (the text is beyond the shadow model's limit, e.g. 30,000 characters read by Jev, 22,000 by Clef Flash). The category, confidence and the status the shadow model **would** have had with today's thresholds come from `Source::choice()` and `DecisionPolicy` (pure functions); nothing is applied: no status, no meta mirror, no review, no e-mail, no webhook, no daily statistics.
- **Its own circuit breaker.** `RequestOptions` may carry a `CircuitBreaker`; the client reads, trips and closes that one instead of its own. The shadow model's lives in `sortcapy_shadow_down_until`: a refused shadow key never pauses the active model (nor shows in Site Health, the admin notice or the home status), and a successful shadow call never closes the active model's breaker. A `blocked` answer is only recorded.
- **Cost.** The provider's figure when it gives one, otherwise the tokens at the shadow model's input and output prices (`Shadow::cost()`). `Pipeline\ShadowBudget` keeps one counter per calendar month in the site's time zone (`sortcapy_shadow_spend_YYYYMM`, autoload off), increased with a single `UPDATE … SET option_value = option_value + n`, so concurrent workers lose nothing; a counter, not a sum over the table, since the retention may keep a single day. The check before each call lets at most one call per concurrent worker go past the cap (a fraction of a cent). Counters older than 13 months are deleted by the purge.

### Storage and privacy

- `sortcapy_shadow` (schema 8): one row per shadow call or skip, tied to `decision_id`, with `source`, `object_type`, `object_id`, `provider`, `requested_model` (the setting) and `model` (the version that answered), `prompt_version`, `label`, `confidence`, `would_status`, `answers`, tokens, `cost_nanos`, `latency_ms`, `error_code`. No text and no person. Apart from the decisions table on purpose: the review queue, the meta mirror, the daily statistics, the labelled export and the version drift never read it.
- The purge empties `answers` after the raw answers' period and deletes the rows after the decisions' period; the exporter adds each shadow answer of the person's decisions (group `sortcapy-shadow`); the eraser deletes them with the decisions and objects. The suggested privacy text names a shadow provider that is not the active one. Uninstall drops the table and the counters.

### Comparison

`Stats\ShadowComparison` (`GET /sortcapy/v1/shadow-comparison?source&days`, `review_sortcapy`) reads the shadow rows joined to their decision and the latest human word on it (as the calibration), 2,000 rows per query, folded as they come, grouped by shadow provider and requested model: agreement and the five most frequent disagreements, accuracy on checked items (a hint below 30), calibration in five confidence bands, the share each model would act on automatically with today's thresholds, latency p50/p95 from the histogram buckets (the shadow model answers in the background with a longer timeout), cost per 1,000 items and what switching would cost in 30 days, skips by reason. SortCapy > Accuracy shows it between the calibration and the model versions, with "Switch to this model" behind a confirmation (both prices, the 30-day cost, the thresholds tuned on the current model). The home screen's Cost tile keeps the decisions' cost and adds a line with what the shadow model spent this month (`shadow` in `GET /stats`).

## Images and attachments

**Text by default; images only when the site owner turns them on for a Source, resized and without metadata** (owner decision of 2026-11-13, replacing "text only" in "02 — Architecture"). An image never reaches a model that does not read it.

### What each model reads, and what SortCapy sends

Checked in each provider's documentation on 2026-11-13. `Model::$inputs` is what the provider documents; `Model::$images` (`Jev\ImageSupport`) is what SortCapy sends, in which shape, within which limits, or why not.

| Model | Provider (endpoint) | Documented | Sent | Shape (`ImageEncoding`) | Limits kept |
| --- | --- | --- | --- | --- | --- |
| Jev 1.16, 1.14, 1.13 | TypeSafe `/v1/systemone` | text, PNG/JPEG images, "Dreamer-ready" | no: `beta` | `assets` map + references in `state`, header `TypeSafe-Danger-Zone-Images: true` (`TypeSafeAssets`) | 280–1,568 px a side, 16 MiB a file, 32 MiB a request; image tokens not published |
| Jev 1.16, 1.14, 1.13 | OpenRouter `/api/v1/systemone` | text, image (served by TypeSafe) | no: `beta` | same `assets` (the `DecisionsRequest` of `/v1/systemone` has it); every Jev request with an image runs in TypeSafe's slower, less accurate long-context mode | as TypeSafe (OpenRouter says 256 px: 280 kept) |
| Jev 1.14 | Cloudflare `/ai/run` | text; images "beta and dreamer-ready, not recommended for production" | no: `beta` | `input.assets` (`TypeSafeAssets`, wrapped) | as TypeSafe |
| Jev 1.16, 1.14 | Vercel `/typesafe/v1/systemone` | catalogue: image; Decision guide: `typesafe-ai/jev` answers 400 to an image | no: `undocumented` | none documented | — |
| Gemini Decision 2, 1 | Vercel `/typesafe/v1/systemone` | changelog: text and image on the TypeSafe-compatible API | no: `undocumented` | none documented | — |
| Gemini Decision 2, 1 | OpenRouter `/api/v1/systemone` | text, image, audio, video, file | yes | `state` becomes `["<state as JSON text>", {type: image_url, image_url: {url: data:…, detail: low}}]`, top level only (`StateParts`) | JPEG, PNG, WebP; Google's own limits |
| Gemini Decision 2, 1 | Google AI Studio `/v1beta/decisions` | text, image, audio, video, PDF | yes | `input: [{type: text}, {type: image, data, mime_type, resolution: low}]` (`GoogleBlocks`) | 100 MB inline per request; about 280 tokens an image at `low` |
| Clef Flash, Clef, Clef Omni | Cloudflare `/ai/run/@cf/cloudflare/<model>` | text, images (Omni: audio, video) | yes | top-level `images: [data URL]` (`CloudflareImages`) | 4 images, 4 MiB each, 8 MiB together; 64 to 1,024 (+3) tokens each; kept under about 300 KB (Clef, Omni) and 70 KB (Flash: Workers AI counts about 4 base64 characters a token before reading) |

Sources: [OpenRouter Multimodal Decisions](https://openrouter.ai/docs/guides/community/multimodal-decisions.md), [OpenRouter Jev](https://openrouter.ai/docs/guides/community/jev.md), [OpenRouter DecisionsRequest](https://openrouter.ai/docs/client-sdks/typescript/models/decisionsrequest.md), [TypeSafe images](https://docs.typesafe.ai/images.md), [TypeSafe models](https://docs.typesafe.ai/models.md), [Vercel TypeSafe API](https://vercel.com/docs/ai-gateway/sdks-and-apis/typesafe.md), [Vercel Decision](https://vercel.com/docs/ai-gateway/modalities/decision.md), [Vercel OpenAI-compatible Decisions](https://vercel.com/docs/ai-gateway/sdks-and-apis/openai-decisions.md), [Vercel catalogue](https://ai-gateway.vercel.sh/v1/models), [Cloudflare Clef](https://developers.cloudflare.com/workers-ai/models/clef/) and its [input schema](https://developers.cloudflare.com/workers-ai/models/clef/schema-input.json), [Cloudflare Jev](https://developers.cloudflare.com/ai/models/typesafe/jev-1.14.0/), [Google Decisions API](https://aistudio.google.com/docs/decisions-api.md), [Google media resolution](https://aistudio.google.com/docs/media-resolution.md).

`ProviderProfile::payload()` refuses images for a model that gets none, or more than it takes (the last guard). `Client::system_one_with_images()` sends them and, when the provider refuses them (`ErrorKind::ImageRejected`: a 413, or a 400/422 on a request that carried images), sends the text alone once: the decision records `image_rejected`. Never a URL: always base64 bytes, even where Google would fetch a public link.

### Preparing an image (`Sources\Images\ImagePreparer`)

- **Only local files** (`ImageRef`): a Media Library image attachment, or a file below a form plugin's folder; the real path must stay below the uploads folder (or Contact Form 7's temporary folder), so a symbolic link out of it, a URL or a path with a NUL byte is refused. No HTTP request reads an image: no SSRF.
- **Before decoding:** at most 10 MB and 40 megapixels (a PNG header that claims 100 megapixels is refused unread); the type is read from the bytes (`wp_get_image_mime()`), must be JPEG, PNG, WebP or GIF, and must agree with the file name (`wp_check_filetype_and_ext()`): a `.php` file with a GIF header is refused, an SVG too.
- **Re-encoded** with WordPress' image editor, GD first (it writes no metadata; Imagick only when GD cannot read the type): turned upright from the EXIF orientation, scaled down to the Source's longest side and the model's, JPEG (PNG only for transparency the model reads), quality lowered from 82 to 46, then the size reduced by a quarter up to four times, until the model's byte limit fits. A site filter that turns uploads into WebP or AVIF is suspended meanwhile. The output is checked again: EXIF/XMP (APP1), IPTC (APP13) or PNG text chunks found → not sent (`metadata`).
- Nothing is written but a temporary file, deleted at once; `Jev\PreparedImage` keeps the bytes in memory and out of `var_dump()`.

### Sources and the option (Source API 1.10)

- `Source::supports_images()`, `images( Item )` (a list of `ImageRef`), `images_in_realtime()` and `apply_images()` (defaults: none, none, false, a confident decision applies its action through `apply_review()`). `Item::$images` holds the references; `Item::hash()` stays the text's.
- `Source::all_settings_fields()` adds three fields to a Source that has images: `images` (switch, off), `images_max` (1 to 4, default 1) and `images_side` (512, 768 or 1,024 px, default 768). `GET /sources` fills their `disabled_reason` when the active model gets no image (the switch is greyed with that sentence) and appends what an image costs to the switch's help: the mean measured on the Source's last 30 days (`DecisionRepository::image_tokens()`, from 5 decisions with images) or the provider's figure at the chosen size; "unknown until the first items" when the provider publishes none.
- `SourceImages::attach()` adds the Source's images, then the image attachments of the `sortcapy_item_images` filter (`list<int>`, for photo plugins SortCapy does not read itself), at most 10 before preparation.
- **WooCommerce reviews:** the photos Customer Reviews for WooCommerce 5.128.0 stores in the Media Library (`ivole_review_image2`, one comment meta row per attachment, added on `wp_insert_comment` after its own upload step). Its photos hosted elsewhere (`ivole_review_image`, URLs) are never read. Chosen over Photo Reviews for WooCommerce (Revopic): 80,000 active installs against 10,000, local attachments in both. WooCommerce has no review photos itself.
- **Posts and custom post types:** the featured image only (`get_post_thumbnail_id()`); after the images pass a term is added as after any background decision (`apply_later()`).
- **Contact Form 7:** the image files of `[file]` fields, from `wpcf7_upload_tmp_dir()` (CF7 deletes them after the mail): `images_in_realtime()`, so they go with the real-time call.
- **Forminator:** the image files of `upload-*` fields, by the `file.file_path` stored with the entry (a list for multiple uploads), below the uploads folder; never the URL, so a folder Forminator protects stays private.
- Fluent Forms, WPForms, Formidable and Ninja Forms offer file fields only in their paid versions: not read (the filter covers them).

### When images are sent

- **Real time stays text only** (except Contact Form 7): the visitor's 3-second budget is unchanged, and a review's photos only exist once the comment does. After a decision on a stored object, when its Source sends images and the active model reads them, `Pipeline\ImagePass::offer()` queues `sortcapy_images` (Action Scheduler, priority 6, the decision ID only). `ImagePass::run()` does nothing if a person reviewed the decision or a later decision replaced it, or if the item has no image after all; otherwise it reads the item again with its images (`RealtimeGate`, `CONTEXT_IMAGES`, 15 s per attempt) and stores the new decision, which `Source::apply_images()` applies: a review approved on its text whose photo is spam goes to spam. A failed call, or no image the model could take, leaves the text decision.
- The recheck after an outage ("Reclassify" included) and bulk jobs send the images at once; a bulk job with images sends one object per request.
- **Shadow model:** the same rule with its own model (images only if it reads them); with an images pass to come, the shadow model is offered the decision made with the images. `sortcapy_shadow.images_sent` records what it read; the comparison counts the pairs where only one model read the images (`mixed_inputs`) and gives the agreement on the pairs that read alike (`agreement_same`).

### Storage and privacy

- Schema 9: `sortcapy_decisions.images_sent` and `image_note` (why an image was not sent: `model_text_only`, `type`, `too_large`, `too_small`, `unreadable`, `metadata`, `limit`, `image_rejected`), `sortcapy_shadow.images_sent`. No image, thumbnail, URL or file name is stored.
- The personal data export lists "Images sent" for each decision and shadow answer. The eraser is unchanged: the files belong to WordPress or to the form plugin, SortCapy deletes none. The suggested privacy text adds a paragraph naming the Sources that send images, only when one does. `readme.txt` (External services) says which images, to which models, how they are prepared, and that no new endpoint serves a file: the review queue shows how many images a decision read, never the images.
- `wp sortcapy provider list` has an `images` column (`yes`, or the reason).

## The block editor panel

A panel in the block editor helps the author while they write, before the first publication classifies the post.

- **Where.** `PluginDocumentSettingPanel` of `@wordpress/editor` (the `@wordpress/edit-post` slots are deprecated since 6.6), registered with `@wordpress/plugins`: the "SortCapy suggestions" panel of the Post tab, next to Categories and Tags. `@wordpress/plugins`, `@wordpress/editor` and `@wordpress/data` are WordPress' own scripts (webpack externals, listed in `build/editor.asset.php`), not npm dependencies: `assets/src/editor/wp-editor.d.ts` declares the few functions used, and the E2E test checks them against the real editor.
- **What.** "Suggest terms" sends what the editor shows (title, excerpt, content, checked terms, featured image), saved or not, to `POST /sortcapy/v1/editor/suggest` (`Rest\EditorController`). `Editor\Suggester` builds the state of the first publication with `TermsSource::editor_state()` (the terms checked on screen replace the saved ones; custom fields are read as saved), asks the posts Source's own questions (one list, or parent then child), and returns up to 5 terms of 5 % or more, most probable first, with `best` on the model's choice and `none` when it chose "None of these". Only terms of taxonomies shown in the block editor (`show_in_rest`) that the person can assign (`assign_terms`). "Add" checks the term in the editor (`editPost`, undoable); nothing is saved until the author saves.
- **Nothing automatic, nothing stored.** No decision row, no meta, no shadow call, no daily statistics: a draft is not a decision, and it must not enter the review queue, the calibration or the feedback. The first publication is classified as before, a second request (open point: reuse the editor's answer when the content did not change).
- **Who.** The route is POST (no text in a URL) behind the REST API's cookie nonce (`X-WP-Nonce`, set by `apiFetch`); `edit_post` on the post, of the type the posts Source files. Authors and contributors may ask for their own drafts.
- **Setting.** `editor` on the posts Source ("Suggest in the editor", on by default: turning the Source on already agrees to send that content). The panel and the route answer only while the Source and the setting are on.
- **Cost and limits** (`Editor\SuggestLimits`). The panel shows an estimate before a click (`Suggester::estimate()`: tokens of the questions and of the state's keys, plus the text on screen at about 4 characters per token, cut to the Source's text length, plus the featured image's tokens when it goes) and the real cost after. 10 requests per person every 10 minutes and 200 a day per site (`sortcapy_editor_suggest_limits`), 429 with `Retry-After` beyond. The same request by the same person within 10 minutes is answered from a transient (`cached`, no cost); its key is a hash and it holds no text. The counter of the day (requests, cost) is the only thing stored, shown under the setting.
- **When it cannot.** No key, demo mode, the Source or the setting off: 409 and no request. The circuit breaker open or a refused key: 503 with `until`; the panel greys its button with the reason (and a link to the settings for `manage_sortcapy`). A provider error is a 502 with the usual message and counts nothing.
- **Images**. The featured image chosen on screen, saved or not, goes with the request only when the Source sends images and the active model reads them, if it is an image of the Media Library the person can read; prepared by `SourceImages` and `ImagePreparer` (local, resized, no metadata). 15 s timeout with an image, 10 s without; a refused image falls back to the text.
- **Assets** (`Admin\EditorAssets`, `enqueue_block_editor_assets`). `build/editor.js` and `build/editor.css` load only in the block editor of the Source's post type, Source and setting on, for a person who can edit the post and assign one of its taxonomies; `window.sortcapyEditor` carries the status, the estimate inputs and the taxonomies. The panel renders `<div id="sortcapy-root">` and `editor.css` follows the admin's isolation rules (no Preflight, `sc:` classes, scoped by `tools/postcss-scope.js`), generating only the utilities of the panel and of the three components it uses (18 KB). The theme shared with the admin app moved to `assets/src/styles/theme.css`. No portal in the panel.
- **Accessibility.** The button reports `aria-busy`; a `role="status"` line announces how many terms came back; errors are alerts; probabilities are text (the bar is `aria-hidden`); each button is named "Add “Term” (Category)" or "Remove…" and keeps the focus when it flips.
- **Tests.** `tests/Unit/Editor`, `tests/Integration/EditorSuggestTest.php` (permissions, state, nothing stored, limits, breaker, images, assets), `assets/src/editor/SuggestPanel.test.tsx`, `tests/e2e/editor-panel.spec.ts` (with the editor's computed styles compared with and without the panel, and no SortCapy style in the canvas iframe).

## The weekly summary e-mail

Keep the owner informed without opening the admin (owner decisions of 2026-11-14). Everything lives in `src/Digest/`.

- **Setting** (`DigestSettings`, option `sortcapy_digest`): on or off (**off by default**), the day (Monday by default) and up to 10 recipients, stored as user IDs. A recipient is an account of the site with `review_sortcapy` (`DigestStore::can_receive()`, also a member of the blog on a network), checked when the setting is saved and again at every send: someone who lost access gets nothing and leaves the list; the last one to leave turns the summary off. No free address, no address stored.
- **When** (`Schedule`, `DigestScheduler`). One Action Scheduler single action, `sortcapy_digest_send`, at the next local "day, 8:00" in the site's time zone (`wp_timezone()`), computed on wall-clock time so the hour holds across daylight saving time changes; each run plans the next one, and changing the day, turning it on or off or changing the time zone plans again (`update_option_sortcapy_digest`, `update_option_timezone_string`, `update_option_gmt_offset`). WP-Cron without Action Scheduler; deactivation unschedules it.
- **Which week.** A send on local day D covers D−7 to D−1, compared with the week before. `WeeklySummary::run()` takes the week of the latest planned send, claims it in `sortcapy_digest_last` before sending (a retried action or a second worker sends nothing), skips a week found more than 3 days late (`late`) and anything in demo mode (`demo`), and records how many e-mails `wp_mail()` accepted or refused.
- **Figures** (`WeeklyFigures`), read like the Overview: the daily groups (`PeriodGroups`: the daily table, then the raw decisions) for the decisions, spam stopped and held (`Review\Stats::spam()`), errors, cost of the week, of the week before and of the calendar month so far, and decisions per Source (6 at most, then "and N more"); the latest human word on each decision for the accuracy, shown from 10 checked items; the review queue as it is at send time; the shadow model's spending this month when it is on. **Counters only**: no text, title, name, address, IP or object ID ever reaches the e-mail (checked by `DigestTest::test_no_personal_data_in_the_email`).
- **Problems** (`Problems`): the SortCapy Site Health tests that are not good (key, provider and refused key, late background actions), an error rate of 5 % or more over 20 decisions or more, and a shadow model at its cap, in Site Health's words.
- **The e-mail** (`DigestRenderer`, `Palette`). HTML written for mail clients: layout tables with `role="presentation"`, styles inline on every element, a 600 px column (an Outlook conditional table) whose figures stack under 520 px, a coloured cell around the button link, the system font stack, `lang` and `dir` of the recipient's locale, a hidden preheader, light colour scheme declared. One image: the colour lockup (`images/email-logo.png`, 308 × 64 for a 32 px height, exported by `npm run brand:export`, shipped with the plugin) embedded in the message with `wp_mail()`'s `$embeds` (WordPress 6.9+) and referenced as `cid:sortcapy-logo`, with `alt="SortCapy"`. No script, no remote resource, no tracking. Colours are the Matcha tokens copied as values, since mail clients do not read CSS variables; `tests/Unit/Digest/PaletteTest.php` fails when `tokens.css` changes and the copy does not. Every value is escaped where it is written. The plain-text part is built from the same figures and strings, so both say the same.
- **Sending** (`WeeklySummary::send_to()`). One `wp_mail()` per recipient, within `switch_to_user_locale()` (figures read again in that language for the Source names). `wp_mail()` has no parameter for the plain-text part: a `phpmailer_init` callback, added just before the call and removed after, sets `AltBody`, which makes the message `multipart/alternative`. The same callback adds `List-Unsubscribe` and `List-Unsubscribe-Post: List-Unsubscribe=One-Click` (RFC 8058), but only when PHPMailer would send the header as it is: through PHP's `mail()` it encodes a header longer than a line (RFC 2047), which mail clients do not read in that header. `Auto-Submitted: auto-generated`. The From address and name stay the site's or its SMTP plugin's.
- **Unsubscribe** (`Unsubscribe`, `admin-post.php?action=sortcapy_digest_unsubscribe&user=…&token=…`, logged in or not). The token is an HMAC of the blog ID and the user ID with a secret of the site (`sortcapy_digest_secret`); it works for that account on that site only. A GET only shows a confirmation page with a button (mail scanners follow links); a POST, from that button or from the mail client's one-click unsubscribe, takes the person off the list.
- **REST** (`Rest\DigestController`, `manage_sortcapy`): `GET`/`POST /sortcapy/v1/digest` (setting, the accounts that may receive it by display name only, next and last send in UTC and as labels in the site's time zone), `GET /digest/preview` (the current user's e-mail of last week, HTML with the logo inline as a data URI, and text), `POST /digest/test` (to the current user only, `[Test]` in the subject, no unsubscribe header, 5 an hour then 429, 409 in demo mode, 502 when `wp_mail()` fails). WP-CLI: `wp sortcapy digest status|preview [--recipient=<id>] [--format=text|html]|send [--test --recipient=<id>]` (`--user` is a WP-CLI global parameter).
- **Admin.** The "Weekly summary" card of SortCapy > Settings (`WeeklySummaryCard.tsx`): switch (turning it on with nobody listed starts with yourself), day, recipients, next and last send in site time, Preview (a Dialog with the e-mail in an `iframe` with `sandbox=""` and `srcdoc`, or its plain text) and "Send me a test". In demo mode the preview shows sample figures marked as such and no e-mail is sent.
- **Multisite.** Everything is per site: setting, recipients (members of that site), Action Scheduler queue, figures, unsubscribe secret. Nothing is sent from a site whose administrators did not turn it on, network activation included. There is no network-wide summary for super admins yet.
- **Development.** The dev mailbox mu-plugin (Tools > Mailbox (dev)) shows an HTML e-mail in a sandboxed frame with its embedded images, its plain-text part (read by running `phpmailer_init` on a throwaway mailer, since a short-circuited `wp_mail()` never fires it) and its headers.
- **Tests.** `tests/Unit/Digest` (dates across daylight saving time, setting, palette against `tokens.css`, HTML and text), `tests/Integration/DigestTest.php` (a known week in Paris from raw decisions and from the daily table, planning, one e-mail per recipient in their language with both parts and the embedded logo, never twice, no personal data, lost access, late week, demo mode, the encoded header through `mail()`, REST permissions and limits, unsubscribe, deactivation), `tests/Integration/Multisite/DigestTest.php`, `WeeklySummaryCard.test.tsx`, `tests/e2e/digest.spec.ts` (screenshot in `docs/screenshots/weekly-summary-email.png`).

## Admin UI

The admin is a React app mounted in `<div id="sortcapy-root">` on the SortCapy page. It uses shadcn/ui components (Radix primitives copied into `assets/src/components/ui/` by the shadcn CLI) and Tailwind CSS v4. Both are designed for a page they own; wp-admin is not such a page, so the stylesheet is isolated in both directions.

### Our styles must not leak into wp-admin

1. **No Preflight.** `assets/src/styles/index.css` imports only Tailwind's `theme` and `utilities` layers, never the base reset that would restyle every element of the page.
2. **Prefixed classes.** Every utility is written `sc:flex`, `sc:bg-primary`… The prefix is set in the CSS import (`prefix(sc)`) and in `components.json`, so the shadcn CLI writes prefixed classes too. Tailwind's own CSS variables are prefixed as well (`--sc-color-…`).
3. **Everything is scoped to `#sortcapy-root`.** `tools/postcss-scope.js` runs after Tailwind and prefixes every top-level selector with `#sortcapy-root`. It turns `:root`, `:host`, `html` and `body` into `#sortcapy-root`, so the shadcn theme variables and Tailwind's theme live on the root element only. It leaves `@keyframes`, `@property`, nested rules and rules already scoped to the root untouched. It has its own unit tests.
4. **Assets load on SortCapy pages only.** `Admin\Assets` enqueues the script and stylesheet only for the `toplevel_page_sortcapy` screen. One exception: `Admin\EditorAssets` loads the editor panel in the block editor of the posts Source's type, under the same isolation.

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

The shadcn theme variables (colours, radius, fonts) live in `assets/src/styles/tokens.css`: the Matcha palette (see `docs/brand.md`), checked against WCAG AA by `npm run contrast`. Besides the shadcn variables it defines `--density` (the spacing unit: Tailwind's `--spacing` points to it), `--elevation-xs` to `--elevation-lg` (the `shadow-*` utilities) and `--canvas` / `--canvas-padding` (the backdrop of the screens, transparent so wp-admin's grey page shows). `index.css` maps the tokens to Tailwind theme values.

### Brand components

`ScreenTitle` (`assets/src/components/brand/`) leads every screen title with the logo symbol. `Illustration` and `WithIllustration` show Capy's state illustrations (`welcome`, `api-error`, `review-empty`, `success`, `bulk`, `demo`, `stats`). The SVGs live in `assets/brand/` and are bundled as data URIs (`@svgr/webpack` + `url-loader` in `@wordpress/scripts`), so they cost no request and the images are decorative (`alt=""`). The admin menu icon is a base64 SVG data URI in `AdminMenu::ICON`, painted by WordPress like a dashicon.

### Tables

Every table uses `DataTable` (`assets/src/components/DataTable.tsx`), built on TanStack Table following shadcn's "data table" pattern: sorting, pagination, global filter and row selection. Sorting and pagination work uncontrolled by default and can be controlled (`manualSorting`, `manualPagination`, `rowCount`) for server-side data. The table sits on an opaque card; a text header sorts when its column has a value; numbers go to the right (`meta.align`); the pager appears from two pages on and the count of selected rows once a row is selected. Below 640 px each row becomes a card, with the name of the column before each value (`meta.label`).

### Dates

Every period is chosen in `components/PeriodField.tsx`: a button that opens four shortcuts and shadcn's Calendar (`react-day-picker`) in range mode. It gives and takes days (`YYYY-MM-DD`, `lib/dates.ts`), never instants: the server reads them in the site's time zone. The week starts on the day set in WordPress (`data-week-start` on the root), and `Intl` names the months in the language of the page, so no date locale is bundled.

### Pages, loading and errors

`components/Page.tsx` gives every page the same width (1152 px), title, sentence and actions; the header stays while the content loads (`Loading`, grey shapes) or fails (`LoadError`, always with "Try again"). An action that worked says so in a toast (`components/Toaster.tsx`, Radix Toast inside the root), which moves nothing; an error that needs reading stays in the page as an Alert. A dialog or a form with unsaved changes asks before it lets them go (`useDiscardGuard`, `useLeaveWarning`). After a review, the keyboard focus moves to the item that took the place of the last one.

### Non-regression

`tests/e2e/admin-isolation.spec.ts` compares the computed styles of the admin menu, admin bar, a standard notice and the footer on the SortCapy page with and without the SortCapy stylesheet, and on the dashboard with the plugin active and inactive. It fails if the isolation breaks (checked by disabling the scope plugin and re-enabling Preflight).

## Internationalisation

Text domain `sortcapy`. PHP strings use `__()` and friends; JS strings use `@wordpress/i18n`, and the script is registered with `wp_set_script_translations()`. `npm run i18n:pot` builds the app then runs `wp i18n make-pot` in wp-env: WP-CLI cannot parse TypeScript, so JS strings are extracted from `build/index.js` and `build/editor.js`, which are also the files whose paths WordPress uses to find the JS translations. The French translation ships in `languages/` (see `docs/translation.md`).

## Packaging

`tools/dist.php` copies the repository minus `.distignore` into `dist/sortcapy/` and installs production Composer dependencies there; `npm run zip` turns it into `sortcapy.zip`. Plugin Check (`npm run plugin-check`, and `wordpress/plugin-check-action` in CI) runs on that folder, which is what wordpress.org receives. The deploy workflow (disabled for now) pushes the same folder with `10up/action-wordpress-plugin-deploy`.

## Points to check during development

- Direct sign-ups at TypeSafe were paused at the end of September 2026: OpenRouter and Vercel are first-class paths (OpenRouter is the default).
- Vercel's `providerOptions.gateway` privacy fields on the `/typesafe/v1/systemone` path are documented by Vercel for its gateway in general and shown on that path for decision fallbacks; they still have to be confirmed with a real Vercel key.
- Form plugin hooks were checked against the installed versions when the form Sources were added (docs/sources.md); a new release is checked by changing its pin in the wp-env files and running the tests.
- The GDPR exporter and eraser follow the keys of WordPress 7.1.4 (`data`/`done`; `items_removed`, `items_retained`, `messages`, `done`), checked when the privacy tools were added. (The list table hooks of comments, posts and users were checked in WordPress 7.1.4.)
- WooCommerce shows product reviews on its own screen (Products > Reviews), whose list table hooks differ: reviews are reviewed on SortCapy > To review for now.
