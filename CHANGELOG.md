# Changelog

All notable changes to this project are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- Abilities API (lot 16, WordPress 6.9+): category `sortcapy` and four abilities, exposed to the REST API (`/wp-abilities/v1`) and to MCP (`meta.public`, `meta.show_in_rest`, `meta.mcp.public`). See `docs/abilities.md`.
  - `sortcapy/classify` classifies a text with a Source's questions or with 2 to 20 ad hoc categories and returns the category, confidence, probabilities and, with a Source, the status and action it would apply and its labels. It applies and stores nothing. It is not readonly, so it runs with `POST` and the text never travels in a URL. `manage_sortcapy`.
  - `sortcapy/stats` returns the volumes per Source and category over 1 to 365 days (`Review\Stats::volumes()`). Readonly (`GET`), `review_sortcapy` like the Dashboard.
  - `sortcapy/get-rules` returns the rules of the Sources (thresholds, categories and their actions, labels, settings, available actions). Readonly (`GET`), `manage_sortcapy`.
  - `sortcapy/update-rules` changes the rules of one Source, with the same schema and checks as `POST /sortcapy/v1/sources/{id}`. It refuses `enabled` (HTTP 400 `sortcapy_enabled_not_allowed`) and runs with `POST`: it is declared destructive and not idempotent, since destructive and idempotent abilities run with `DELETE`. `manage_sortcapy`.
- `Sources\SettingsSchema`, `Sources\SettingsUpdate` and `Sources\SettingsPresenter`: the update schema, the update rules (availability, `SourceSettings::from_array()`) and the settings shape now shared by `POST /sources/{id}` and the abilities. The REST responses do not change.
- Development and tests: MCP Adapter 0.7.1 is installed by wp-env on the dev and test sites (never bundled nor a Composer dependency); an E2E test runs the abilities over REST and over MCP.

- Daily statistics (lot 15): table `sortcapy_stats_daily` (schema 5), one row per local day (site time zone, daylight saving time included), Source, provider, model that answered, prompt version, category chosen, status and error code, filled in the background by `sortcapy_stats_rollup` (30 days per run, the last 7 recomputed while all their decisions exist). The Dashboard reads stored days from it and later days from the raw decisions, so it stays right while the history is filled; latency over stored days is read from a histogram and shown with "≈" and a tooltip. The purge stores a day before deleting its decisions. `Review\Stats::volumes()` reads the decisions per Source and category over a period outside REST. `wp sortcapy stats [--by=source|category|day|model]`, `wp sortcapy stats rebuild|status`, `wp sortcapy purge --dry-run`.
- Calibration (lot 15): SortCapy > Quality shows, per Source and per category, the accuracy of the checked answers per confidence band and suggests the lowest automatic threshold right at least 95 % of the time and the lowest review threshold right at least 80 % of the time in the cautious zone, each on at least 30 checked answers (on the 0.05 grid). "Apply the suggestion…" previews what the thresholds would have done over the period and warns when an automatic threshold drops by more than 0.10. `GET /sortcapy/v1/calibration`, `POST /sortcapy/v1/calibration/{source}/preview`.
- Automatic threshold per category (`category_thresholds` in the Source settings and `POST /sources/{id}`), editable in Configure; the review threshold stays per Source.
- Model versions (lot 15): history of the selected provider and model (`sortcapy_model_history`, the user never exposed), comparison of the versions that answered and of the 14 days before / after each change (`GET /sortcapy/v1/model-versions`), and a Site Health test when the provider changes the version behind the selected model.
- Labelled data export (lot 15): CSV or JSON, streamed, from SortCapy > Quality and `wp sortcapy export`; never the text, the object, the raw answers or the reviewer.

- Forums Source (lot 14, bbPress 2.6.21): new topics and replies posted with bbPress' forms (also in BuddyPress groups) are classified before they are saved (`bbp_new_topic_pre_insert`, `bbp_new_reply_pre_insert`, after Akismet and bbPress' moderation); spam goes to bbPress' spam folder, aggressive messages and outages wait as pending, a legitimate message keeps bbPress' own verdict. Later decisions, reviews and bulk jobs use bbPress' functions (`bbp_spam_topic()`, `bbp_approve_topic()`…); bbPress' moderation links are implicit feedback. A setting picks topics, replies or both. A SortCapy column, filters and bulk actions on the Topics and Replies screens. The Posts Source no longer offers bbPress' post types.
- Activity Source (lot 14, BuddyPress 14.5.4): new activity updates and replies are classified before they are saved (`bp_activity_before_save`, after BuddyPress' moderation keys and Akismet, before the @-mentions). BuddyPress has no moderation queue: spam is marked spam, an aggressive activity is marked spam too with a "Held for review" mark and listed on SortCapy > Review, and a reviewer's "Legitimate" publishes it again; neither sends mention or reply e-mails. During an outage the activity is published, as without SortCapy, and classified again in the background. The group name is sent for public groups only. A SortCapy column and filter links on the Activity screen.
- BuddyPress registrations Source (lot 14): sign-ups on BuddyPress' registration page (`bp_core_validate_user_signup`, `bp_core_signups_after_add`), with the Registrations Source's fields and rules. Bots are refused next to the e-mail field; a doubtful sign-up gets no activation e-mail (nor from the login screen's "resend" link) until an admin approves it on Users > Pending accounts, where a SortCapy column shows it. During an outage the sign-up goes on and is marked; it is not classified again automatically.
- Source API 1.9: objects of a meta table a plugin registers (BuddyPress' `activity`, `$wpdb->activitymeta`) get the meta mirror and the retries after an outage (`MetaMirror::pending_ids()`), including tables whose key column is `id` rather than `meta_id`.
- Development and tests: bbPress 2.6.21 and BuddyPress 14.5.4 are installed by wp-env (with BuddyPress' Activity, Groups and Notifications components) and loaded by the integration tests.

- WooCommerce orders Source (lot 13): each new order from the classic or block checkout (Store API) is scored for fraud risk in the background, right after it is created, so the customer never waits and the payment never depends on the model. Only derived signals are sent (type of e-mail domain, billing, shipping and IP countries, order value versus the store average, items, first order, recent orders from the same IP address or customer, payment and shipping method), never a name, an address, an e-mail address, a phone number, an IP address or the customer's note. A private note gives the category, the risk score and the main signals; a risky order paid online and still Processing is put On hold at the automatic threshold (setting "Put risky paid orders on hold"), unpaid orders only get the note, and both are listed on SortCapy > Review. A reviewer who confirms the order puts its previous status back. SortCapy never cancels or refunds; a status changed by hand meanwhile is left alone; the customer gets no e-mail for SortCapy's status changes, even when WooCommerce sends its e-mails later. HPOS and orders stored as posts, bulk (a note, never a status change), a column on the orders list.
- WooCommerce products Source (lot 13): new products are filed in product categories, tags or brands like posts (one list or "Parent, then child", Suggest or Add, custom fields), from their description, product type, price and attributes, about 30 seconds after they are published, once WooCommerce saved them. "Uncategorized" is never offered; the Posts Source no longer offers the `product` type while WooCommerce is active.
- Order labels (lot 13): up to 10 labels the merchant defines (Gift, Urgent, Special instructions and Business customer in one click), each a yes/no question asked in the same request as the fraud risk, from the customer's note (sent only when labels exist, without e-mail addresses, phone numbers or the order's own names and address). Above its own threshold, a label takes its actions once per order: a private note, an e-mail to its addresses, a signed webhook (`sortcapy.order_labelled`) or a hold (paid orders only, one hold with the fraud risk). Labels are stored on the order, shown in the orders list and filtered there; a bulk job only notes and stores them.
- Formidable Forms Source (lot 13, free version 7.0): the form Sources' routing, webhook, thresholds, personal fields and "When a message is spam" setting; kept spam goes to Formidable's own Spam tab, where no notification or action runs. Messages Formidable's own checks already flagged are left alone.
- Source API 1.8: labels the owner defines for a Source (`flag_actions()`, `flag_fields()`, `flag_examples()`, `flag_questions()`, `flags()`, `SourceSettings::$flags`), each one a yes/no question in the same request; the Configure dialog edits them.
- Source API 1.7: an applied action `review` (`Source::REVIEW`) puts a decision in the review queue whatever its confidence; the Review page shows it as "Flagged for a check". `MetaMirror` mirrors decisions in WooCommerce order meta, in either storage. The Posts Source's logic is shared with the products one in `Sources\Posts\TermsSource`, without any change for posts.
- Development and tests: WooCommerce is pinned to 11.2.2 and Formidable Forms 7.0 is installed by wp-env and loaded by the integration tests.

- Posts Source, custom fields (lot 12): a "Custom fields" setting per post type, empty by default, lists ACF fields (text, choices, numbers, dates, yes/no, names of related terms and posts), registered post meta and the keys of the latest posts (at most 30; `_` keys only for ACF; personal-looking keys not offered; filter `sortcapy/posts/meta_fields`). Values are sent as `fields`, sharing "Maximum text length" with the text, checked again for personal data when sent. With custom fields, the first publication is classified 30 seconds later through the recheck queue, once the fields are saved; a term the author added in the meantime turns the decision into a suggestion, and content unpublished or deleted before its turn is given up.
- Posts Source, "Term choice" (lot 12): "Parent term, then its child" asks two questions about the same state in one request (`category`, `subcategory`); the child is used when it belongs to the chosen parent and keeps the parent's confidence band, and Add mode adds only that term. "One list of terms" stays the default, unchanged.
- Source API 1.6: `Source::choice()` (the answer the decision is made from) and multiselect fields that may be empty (`min: 0`); `DecisionPolicy` reads the answer through the Source.
- WP-CLI: `wp sortcapy classify <source> <id>... --state` prints the state that would be sent, without a key or a request.
- Development and tests: Advanced Custom Fields 6.8.11 is installed by wp-env and loaded by the integration tests.

- First-run setup assistant (lot 11), in the home screen: what SortCapy does in two sentences, the provider, a step-by-step guide to get a key (official links only), a real key test before the key is saved, the monthly cost for this site from the last 30 days (`GET sortcapy/v1/onboarding/estimate`, no provider call, one item per request assumed), done. Keyboard-friendly (`Stepper`, focus on each step's heading). A dismissible notice on the Plugins screen and the Dashboard, for `manage_sortcapy`, until it is finished or skipped; "Run the setup assistant again" in Settings.
- Demo mode without a key: an `apiFetch` middleware answers the dashboard, review and bulk routes with pre-computed, translatable sample data, so those requests never leave the browser; a banner on every screen. The server refuses it while a key exists (constant or stored), saving a key turns it off, and review and job writes answer 409 while it is on (`Rest\DemoGuard`).
- Privacy: personal data exporter and eraser for an e-mail address (decisions about the person's comments, posts, account and form entries, the reviews and bulk jobs of an account), following the WordPress paging; suggested privacy policy text; Site Health tests (provider key, background queue, provider availability) and a SortCapy section in the Info tab.
- Retention: raw answers 15 days, decisions and finished jobs 90 days, feedback without limit by default, configurable in Settings > Data and privacy; a daily Action Scheduler purge in bounded batches (WP-Cron fallback) and `wp sortcapy purge`.
- Uninstall: "Delete all SortCapy data when the plugin is deleted" (on by default) removes every option, table, meta key and Action Scheduler row of the plugin; off, only scheduled work is removed.
- Source API 1.5: `personal_objects()` (privacy tools) and `recent_count()` (monthly estimate), implemented by every built-in Source.
- French translation (`languages/sortcapy-fr_FR.*`: .po, .mo, .l10n.php and the JSON of the admin app), loaded through the plugin's Domain Path; `npm run i18n:update`, `i18n:compile` and `i18n:check` (part of `npm run check`: every string translated, placeholders kept, compiled files in step).

### Fixed

- Accuracy and calibration (lot 15): feedback rows detached from an erased decision (`decision_id` 0) each count on their own instead of collapsing into one.
- `npm run i18n:pot` no longer scans `dist/`, the copy of the plugin built for Plugin Check.

- Forminator and Ninja Forms Sources (lot 10), checked against Forminator 1.58.4 and Ninja Forms 3.16.0 (pinned in wp-env), with the lot 9 routing, webhook and personal data rules. A "When a message is spam" setting: keep it without notification (default; Forminator's own spam status, a labelled Ninja Forms submission) or refuse it with the neutral message. Ninja Forms is classified by a SortCapy action in the "normal" timing, added to the watched forms without any builder setup.
- SortCapy > Review: a "Blocked as spam" reason (`status=blocked`) lists the spam blocked with confidence for every Source, reachable from an empty queue.
- Development: `tools/wp-env/sortcapy-dev-memory.php` raises PHP's memory limit on the wp-env sites, which WooCommerce and six form plugins exceed while loading.

- Form Sources (lot 9): Contact Form 7 (`wpcf7_spam`, with Flamingo for review), WPForms (`wpforms_process`) and Fluent Forms (`fluentform/filter_insert_data`), checked against CF7 6.2.4.1, Flamingo 2.6.4, WPForms Lite 2.0.4 and Fluent Forms 6.2.17, which wp-env installs at those versions. Five default categories (quote, support, job, spam, other); a spam is blocked only at or above the automatic threshold, an unsure message is delivered with "[Spam?]" or "[To review]", an outage delivers it unchanged and logs it. Each category can send the notification to its own addresses and call a webhook; the copy sent to the visitor is never rerouted. Personal fields (e-mail, phone, name, address…, filterable) are sent as "[provided]".
- Webhooks: sent by Action Scheduler outside the visitor's request with decisions only (never the message), signed with HMAC-SHA256 over a timestamp and the body (`X-SortCapy-Timestamp`, `X-SortCapy-Signature`), https only outside development sites, `wp_safe_remote_post()`, at most 3 attempts, then `sortcapy/webhook_failed`. The secret is encrypted like the API keys; `wp sortcapy webhook secret [--rotate]` shows it.
- Source API 1.4: `Field::EMAIL` and `Field::URL`, `category_fields()` stored in `Category::$options`, `boot()` for hooks outside the pipeline, `Applied::$is_final` when no post stage follows, post-stage items about object 0 (entries nothing stored, logged only), object types without a WordPress meta table (no mirror, reviewed on SortCapy > Review).
- Development: `tools/wp-env/sortcapy-dev-mailbox.php` keeps the e-mails of both wp-env sites under Tools > Mailbox (dev); `after-start.php` accepts `slug@version`.

- Bulk processing (lot 7): table `sortcapy_jobs` and `sortcapy_decisions.job_id` (schema version 3); one Action Scheduler action per batch, a lock shared with the browser tick, a cursor moved after every object, Retry-After waits with a halved batch, a clean stop on a refused key, five errors in a row stop the job, a watchdog for orphaned jobs. Cost estimate from the count and an evenly spread sample of 25 objects, ±25 % or wider; unit price setting.
- Source API 1.3: `bulk_statuses()`, `bulk_ids()`, `bulk_count()` and `apply_bulk()`, with defaults. Comments and reviews change only comments waiting for moderation, posts get their term in Add mode and never change status, registrations only record the label.
- SortCapy > Bulk (estimate, start, progress, pause, resume, cancel, stalled-queue warning, latest jobs), REST `sortcapy/v1/jobs` and WP-CLI `wp sortcapy bulk`. `npm run env:seed -- posts=1000` creates demo posts for it.
- Several objects per request in bulk jobs (`Jobs\Pack`, "Items per request" 1, 5 or 10, `--per-request`, `sortcapy_jobs.per_request` in schema version 4): 36 to 53 % fewer tokens in real tests, the same or better answers; a group refused for its content is sent again one object at a time. The estimate samples the same way.
- "Maximum text length" for the Comments, Reviews and Posts Sources (200 to 30,000 characters), with a new `Field::NUMBER` field type and `SourceSettings::option_int()`.

- Source API 1.2: `settings_fields()` (Source-specific settings stored with the thresholds and rendered by the Configure dialog), `derived_categories()` (categories computed from the settings, never stored), `after_store()` (act on the object once it exists) and `apply_category()` (a review applies the chosen category itself). All have defaults: Sources written for 1.1 keep working.
- Posts / custom post types / taxonomies Source (`wp_insert_post_data` + `wp_after_insert_post`): the terms of the chosen taxonomies (19 most used, plus "none") are the options of the question; suggest or add mode; optional "Hold for review" that saves an unsure post by an author or contributor as Pending until a reviewer picks its term; implicit feedback when an editor changes the terms (`set_object_terms`).
- Registrations Source (`registration_errors`, `woocommerce_registration_errors` for the "My account" form only, `user_register`): accept, mark, remove the role, hold for approval or refuse. Only the typed username and its traits, the e-mail domain and the website host are sent. Held and refused accounts cannot log in (`wp_authenticate_user`) and WooCommerce does not sign them in; an outage never refuses an account. Implicit feedback when an administrator changes the role (`set_user_role`).
- SortCapy column, filters and bulk actions on the list of the classified post type (`PostsListTable`) and on the Users screen (`UsersListTable`), with an "Approve" row action for accounts waiting for approval. `admin-isolation.spec.ts` covers both screens.

- Review on the Comments screen: a SortCapy column (label, confidence, status, Confirm, Correct), label and status filters on the meta mirror, and bulk actions (Confirm, Change label, Reclassify), protected by the list table nonce and `review_sortcapy`. Built on an abstract `Review\ListTable` that lot 6 extends for posts and users.
- Explicit feedback (`confirmed`, `corrected`): a correction applies the action of the new category; decisions record `reviewed_at` and `reviewed_by` (schema version 2).
- SortCapy > Review: the latest decision of every object waiting for a human (low confidence or no answer), every Source, server-side pagination and filters, bulk actions and a correction dialog.
- SortCapy > Dashboard replaces the lot 1 welcome screen: decisions per day and per status, accuracy per Source broken down by model and prompt version, calibration by confidence band, cost, latency p50 / p95, errors and the oldest item waiting for review.
- REST (`review_sortcapy`): `GET /sortcapy/v1/decisions`, `GET /sortcapy/v1/decisions/{id}`, `GET|POST /sortcapy/v1/review`, `GET /sortcapy/v1/stats`.
- WP-CLI: `wp sortcapy classify <source> [<id>...] [--pending]` and `wp sortcapy decisions list`.
- Source API 1.1: `apply_review()`, `can_review()` and `preview()`, with defaults.
- Moderation e-mails are held back while a comment waits for a recheck, then sent if it still needs moderation (as Akismet does).

- Brand (lot 2): Capy the capybara, the « Bain » logo symbol and the SortCapy wordmark (colour, dark and one-colour, horizontal and stacked), the Matcha admin theme in `tokens.css` (WCAG AA), a Capy menu icon, the logo in every screen title and seven state illustrations (Capy waves on the welcome card, Capy with an unplugged cable when there is no key or a request fails). wordpress.org icons and banners, GitHub social image, avatar and README logos are rendered from the SVGs by `npm run brand:export`. Style guide: `docs/brand.md`.
- Source contract (`SortCapy\Sources\Source`), registry (`sortcapy/register_sources`, requirement and Source API version checks) and per-Source settings (thresholds and categories), documented in `docs/sources.md`.
- Real-time pipeline: one Jev call per item (2.5 s), thresholds (`auto_threshold` 0.85, `review_floor` 0.6), conservative fallback (hold) on any failure, asynchronous reclassification through Action Scheduler with backoff, a recheck sweep and a WP-Cron fallback.
- Comments Source (`pre_comment_approved` + `wp_insert_comment`, site form and REST API) and WooCommerce product reviews Source; moderators and post authors are never classified.
- Tables `sortcapy_decisions` and `sortcapy_feedback` with versioned migrations, a meta mirror of the latest decision, and implicit feedback when a moderator approves or spams a classified comment.
- REST: `GET /sortcapy/v1/sources`, `POST /sortcapy/v1/sources/{id}`, `POST /sortcapy/v1/sources/{id}/reset`.
- Sources screen (SortCapy > Sources) and the shadcn Textarea.
- `Container::bind()` for instances the plugin fills itself.

- Jev client (`SortCapy\Jev`): one `POST /v1/systemone` for TypeSafe, OpenRouter and Vercel AI Gateway, typed Choice / Score / Noul questions and answers, several questions per request, pinned model versions.
- Typed errors, retries (2 at most on 408, 429, 5xx and connection errors, backoff 0.5 to 5 s with jitter, `Retry-After`) and a global circuit breaker (a 429 without `Retry-After` opens it).
- Default privacy options: OpenRouter zero data retention and `data_collection: deny`, Vercel `disallowPromptTraining`.
- API keys: `wp-config.php` constants first, otherwise libsodium encryption in a non-autoloaded option; only a fingerprint is ever shown.
- REST: `GET|POST /sortcapy/v1/settings`, `DELETE /sortcapy/v1/settings/key`, `POST /sortcapy/v1/settings/test-key`.
- WP-CLI: `wp sortcapy key test|set|delete`.
- Settings screen (SortCapy > Settings) with shadcn Label, Select, RadioGroup, Alert and Switch.

### Changed

- The Select list opens above Dialogs (z-index 100010).
- Uninstall also drops the plugin's tables and meta.

### Fixed

- The shadcn Alert used `var(--spacing)`, undefined with the `sc` prefix.

## [0.1.0] - 2026-10-30

### Added

- Plugin bootstrap with constants, Action Scheduler 4.2 (Composer, not prefixed) and a notice when `vendor/` is missing.
- Reflection-based autowiring container with `get()`, `has()` and `replace()`.
- `manage_sortcapy` and `review_sortcapy` capabilities, granted to administrators on activation and removed on uninstall.
- `GET /sortcapy/v1/health` REST endpoint with a JSON schema.
- SortCapy admin page: React and TypeScript app with shadcn/ui, Tailwind CSS v4 scoped to `#sortcapy-root` and a reusable TanStack `DataTable`.
- wp-env development (:8888) and test (:8889) sites, demo content script.
- PHPCS, PHPStan, PHPUnit (unit and integration), Vitest, Playwright, Plugin Check and GitHub Actions CI.
