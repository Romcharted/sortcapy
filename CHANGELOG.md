# Changelog

All notable changes to this project are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added (lot 20.4)

- A SortCapy panel in the block editor (Post tab, next to Categories and Tags) for the posts Source's type: "Suggest terms" sends the draft on screen, saved or not, and lists up to five terms with their probability, the model's choice marked "Best match"; "Add" checks a term in the editor, nothing is saved until the author saves. `POST /sortcapy/v1/editor/suggest` (`edit_post` on the post, cookie nonce), only terms the person can assign in taxonomies shown in the block editor.
- Estimated cost before a click and real cost after; 10 requests per person every 10 minutes and 200 a day per site (`sortcapy_editor_suggest_limits`); the same content asked again within 10 minutes is answered without a request. No decision row, meta or shadow call: only the counter of the day, shown under the new "Suggest in the editor" setting of the posts Source (on by default).
- Without a key, in demo mode, or while the circuit breaker is open, the panel says why and sends nothing. The featured image chosen in the editor goes along under the rules of lot 20.3.
- The panel's styles follow the admin's isolation (scoped to `#sortcapy-root`); the theme shared with the admin app moved to `assets/src/styles/theme.css`. An E2E test compares the editor's computed styles with and without the panel.

### Added (lot 20.3)

- Images and attachments: a "Send images to the model" option per Source (off by default, 1 to 4 images per item, 512, 768 or 1,024 pixels), for the photos of WooCommerce reviews stored by Customer Reviews for WooCommerce, the featured image of posts and custom post types, and the image files sent with Contact Form 7 and Forminator. Other photo plugins add attachments with the `sortcapy_item_images` filter. Source API 1.10: `supports_images()`, `images()`, `images_in_realtime()`, `apply_images()`.
- Images go only to a model that reads them: Clef, Clef Flash and Clef Omni on Cloudflare (`images` array), Gemini Decision 1 on OpenRouter (`image_url` parts in the state) and on Google AI Studio (`image` blocks at `low` resolution). With another model the option is greyed with the reason, and the text goes alone. `GET /settings` and `wp sortcapy provider list` say, per model, whether SortCapy sends it images.
- Each image is read from a local file only (never a URL), checked before decoding (type from the bytes and the name, 10 MB, 40 megapixels), turned upright, resized and re-encoded without metadata, under the model's byte limit.
- The background images pass (`sortcapy_images`): real time stays text only (Contact Form 7 aside, whose uploads disappear after the mail); stored items are classified again with their images and a confident answer acts on them. Recheck and bulk jobs send the images at once.
- Schema 9: `images_sent` and `image_note` on decisions, `images_sent` on shadow answers. The review queue says how many images a decision read; the personal data export lists it; the suggested privacy text names the Sources that send images; the Quality comparison flags the items only one model read with images.

### Changed (lot 20.3)

- Model facts revised against the providers' documentation: Jev on Cloudflare declares images (a beta, not sent), Jev on Vercel AI Gateway no longer does (Vercel's Decision guide answers 400 to an image). Jev reads images only as a TypeSafe beta "not ready for production": SortCapy does not send them.
- A request refused because of its images (413, or 400/422 with images) is sent again with the text alone (`image_rejected`), without a retry or the circuit breaker.

### Added (lot 20.2)

- The shadow model: a second model classifies a sample of the real traffic again (real time, recheck and custom Sources; never bulk jobs nor forms that keep no entry), in the background through Action Scheduler, and decides nothing. Settings: provider and model with both prices side by side, share of the traffic (10 % by default), monthly cap ($1 by default), its own key for another provider, what it spent this month and a 30-day estimate. Off by default.
- SortCapy > Quality compares the active model and the shadow model on the same items: agreement and the most frequent disagreements, accuracy on checked items, calibration by confidence band, the share each would act on automatically, latency, cost per 1,000 items and what switching would cost; "Switch to this model" swaps them after a confirmation. `GET /sortcapy/v1/shadow-comparison`, `POST /sortcapy/v1/settings/switch-model`, `wp sortcapy shadow status|use|off`.
- Schema 8: `sortcapy_shadow`, purged with the retention and covered by the personal data export and eraser. The suggested privacy text names a shadow provider that is not the active one. The home screen's Cost tile adds what the shadow model spent this month, apart from the real cost.

### Changed (lot 20.2)

- A request may carry its own circuit breaker: the shadow model's never pauses nor resumes the active model's calls.
- The zero data retention rule of lot 20.1 applies to the shadow model, without ever turning the option off: it would also apply to the active model's calls.

### Fixed (lot 20.2)

- SortCapy > Quality: two changes of model in the same second no longer share a React key in the model versions card.

### Added (lot 20.1)

- Gemini Decision 1, by Google, a third model family next to Jev and Clef: `google/gemini-decision-1` on OpenRouter and Vercel AI Gateway (their TypeSafe-compatible endpoint), and `gemini-decision-1` on a new direct provider, Google AI Studio (`v1beta/decisions`, key in `x-goog-api-key`, constant `SORTCAPY_GOOGLE_API_KEY`). $0.10 per million input tokens, output free, 262,144 tokens of context; SortCapy sends at most 200,000 characters.
- Every model describes its output price, the inputs its provider documents (text, image, audio, video, PDF) and whether it is served under the gateway's zero data retention routing: in `GET /settings` (`output_price`, `inputs`, `zero_data_retention`) and in `wp sortcapy provider list`.
- The model choice in Settings and in the setup assistant is a table: input and output price per million tokens, context, accepted inputs, recommended model and a note per family.
- Content the provider declines to judge (Google's safety filters, OpenRouter's moderation, a `refusal` answer) is recorded as `pending_review` with the `blocked` code: it waits for a person and is not sent again.
- Google AI Studio's free-tier warning (content used to improve Google's products, not allowed for sites used in the EEA, Switzerland or the UK) in Settings, the setup guide and `readme.txt`.

### Changed (lot 20.1)

- A refused key or account (401, 402, 403) pauses the calls for five minutes instead of failing for every visitor. The pause is shown in Site Health (critical), an admin notice, the settings screen and the home status table (`breaker` in `GET /health` and `GET /settings`); saving the settings or a key, resuming a bulk job or any successful call ends it. The breaker option keeps its reason and provider (the former timestamp is still read).
- A gateway's zero data retention option cannot be saved with a model it serves outside that routing (Gemini Decision 1 on OpenRouter and Vercel): Settings turn it off with an explanation, and a key test of such a model is sent as it would be saved.

### Security

- Custom sources (lot 20): a user who may only send items (`classify_sortcapy`, the SortCapy integration role) reads the results of the items it sent, and gets a 404 for the others, as for a missing item; reviewers and managers read every item. Schema 7 adds `sortcapy_items.submitted_by` (0 for the items sent before, which only reviewers and managers read).
- Custom sources: e-mail addresses are masked in the sender's reference too, and the filter `sortcapy/custom/masked_text` masks what SortCapy cannot find in the text (names) before it is sent and stored.
- SortCapy > Review only links to http and https preview URLs (`Preview::to_array()`), whatever a Source of another plugin returns.

### Fixed (lot 20)

- A site without Contact Form 7 got a fatal error on SortCapy > Sources, the Dashboard and the Review screen: describing the Source listed its forms through `WPCF7_ContactForm`. A form Source now lists no forms while its plugin is missing (Fluent Forms and Ninja Forms no longer query absent tables either).
- Real time: a retry never outlives the request budget. A provider slower than the timeout held a comment 5.4 s for a 3 s budget; a retry now gets what is left of the budget as its timeout, and is skipped below 0.5 s.
- `src/functions.php` stops when loaded outside WordPress (Plugin Check); `sortcapy.php` loads it instead of Composer's `files`.
- `npm run i18n:pot` runs WP-CLI with 1 GB of memory: parsing the minified `build/index.js` exhausted the default 128 MB.
- French: the plugin state badges of SortCapy > Catalog and the network screen read « Active » / « Inactive » (`_x()`, context `plugin state`).
- The E2E test of product reviews checks each review is stored; README.md explains the WSL `/etc/hosts` setting behind its timeouts.

### Changed (lot 20)

- The WordPress AI connector's availability is cached for 10 minutes (1 minute when unavailable) in the transient `sortcapy_connector_available`, emptied when an option of Settings > Connectors or a plugin changes: AI Provider for OpenAI listed its models over HTTP on every request that classified.
- Queries name tables and columns with `%i` and pass lists of IDs as placeholders; the default term and the order being classified are left out in PHP rather than with `NOT IN`. The remaining Plugin Check warnings are explained in place (`phpcs:ignore` with the reason).
- The package leaves out `README.fr.md`.
- `tools/perf.php` and `docs/performance.md`: how real-time and bulk classification were measured, and the results.

### Added

- Source catalog (lot 19): SortCapy > Catalog, right after Sources, lists the Source plugins of `catalog/sources.json` (shipped with the plugin, empty for now, never downloaded) with a search, and installs one through core's `POST /wp/v2/plugins` on a click, then activates it on a second click. WordPress checks `install_plugins` (refused with `DISALLOW_FILE_MODS`, and to anyone but a super admin on a network) and `activate_plugins`; the screen says why a button is missing. "View on WordPress.org" is a plain link: the page contacts nothing by itself. An empty catalog says so and points to the built-in Sources, custom Sources, the Source guide and the submission form. `GET /sortcapy/v1/catalog`, filter `sortcapy/catalog/entries` (same checks: wordpress.org slugs only). See `docs/catalog.md`.
- "Installed source plugins" on SortCapy > Catalog: every plugin that declares `Requires Plugins: sortcapy` or registered a Source, with its Sources, the requirements they miss, the Sources SortCapy refused and the required plugins that are missing. `Registry::rejected_class()`.
- Example Source for SortCapy (`examples/example-source-for-sortcapy`): a guestbook and its Source (API 1.1) to copy, with its own PHPCS ruleset, tested against the real pipeline, installed inactive by wp-env and left out of the zip. `docs/sources.md` uses it as its example and explains how to publish a Source.
- Source submission process: the GitHub issue form `source-submission.yml`, and in `docs/catalog.md` the conditions (wordpress.org, GPL, free and complete, `Requires Plugins: sortcapy`, "X for SortCapy"), the review checklist and the removal rules.

- Custom sources (lot 18 bis): a Source created in SortCapy > Sources (name, identifier `custom_…`, description, what to decide), stored in the site option `sortcapy_custom_sources` and registered after the other plugins' Sources. Its enabled state, thresholds, categories (actions `accept`, `reject`, `review`, with `notify_to` addresses), webhook, text length, items per hour and labels (e-mail, webhook) are ordinary Source settings. Edit, delete (its settings and items; decisions stay until the retention period ends) and "How to send items" on its card. See `docs/sources.md`.
- Three ways to feed a custom source, one service (`Sources\Custom\Submission`) and one answer (`item_id`, `reference`, `status`, `queued`, `category`, `confidence`, `action`, `labels`, `done`, `decision_id`, `model`, `latency_ms`): `sortcapy_classify( $source_id, $text, $context, $options )` in PHP; `POST /sortcapy/v1/sources/{id}/items` (200, or 202 in `async` mode) and `GET /sortcapy/v1/sources/{id}/items/{item}`; the `sortcapy/submit` ability. `sync` classifies at once (3 s in PHP, 20 s through REST and the ability), `async` queues the item; an outage queues it too, never accepting it without a decision.
- Masking before anything is sent or stored: e-mail addresses and phone numbers in the text and the context values (`PersonalData::scrub()`), and context values whose key looks personal (`[provided]`). Text up to the selected model's limit (400 beyond), at most 20 context values of 1,000 characters, a reference of 191 characters, a 256 KB body, and a per-Source cap of items per hour (500 by default, 429 beyond).
- Signed webhook events `sortcapy.item_classified`, `sortcapy.item_reviewed` and `sortcapy.item_labelled`, with the decision only, never the text. A category's addresses are written to once per item, never for a category whose action is `reject`; a doubt is e-mailed once a reviewer decides. The e-mail carries the first 300 characters of the masked text.
- Capability `classify_sortcapy` (administrators; given on the schema update too) and the role **SortCapy integration** (`sortcapy_integration`: `read` and `classify_sortcapy`), created on every site and removed on uninstall, for the user an automation tool signs in as with an application password.
- Schema 6: tables `sortcapy_items` (masked text, context, reference) and `sortcapy_itemmeta` (the decision mirror, through `$wpdb->sortcapy_itemmeta`, kept in step with `switch_blog`). The retention purge empties item texts with the raw answers and deletes items with the decisions, except those a human still waits on; uninstall and `wpmu_drop_tables` drop both tables. `GET /sortcapy/v1/sources` gives the group `custom` and a `custom` part (instructions, items route, ability). `RealtimeGate::decide()` takes optional timeouts.

- WordPress AI connector (lot 18, WordPress 7.0+): a site without a SortCapy key can use the AI provider set up in Settings > Connectors (OpenAI, Anthropic, Google… through their provider plugins), once the owner clicks "Use the WordPress AI connector" in SortCapy > Settings. Each item is one `wp_ai_client_prompt()` request asking for JSON that matches a schema built from the Source's questions (temperature 0); the model that answered and the tokens are stored with the decision, the cost is shown as "Billed by OpenAI" since the AI Client returns no price. A generative model only declares its confidence, so its decisions stay under each Source's automatic threshold (suggestions, labels not set) until the owner checks "Let the connector act on its own". A SortCapy key always wins; without a usable connector the Sources stay inert, as without a key. The real-time budget (3 s) and the outage path do not change. Provider `wp_ai_client` in `POST /sortcapy/v1/settings`, `connector` and `connector_acts_alone` in its response.
- WordPress Multisite (lot 18): network activation installs the first 100 sites and every other site on its first request; a site created while SortCapy is network-active is installed at once; a deleted site loses its SortCapy tables (`wpmu_drop_tables`); uninstalling removes SortCapy from every site, each with its own "keep the data" choice, and the shared user meta only when no site keeps its data. Tables, options, keys, Action Scheduler queues and privacy requests stay per site.
- Network Admin > SortCapy (multisite, super admins): one read-only row per site with whether SortCapy is active, the provider, the Sources in use and the decisions and items to review over 30 days, and a link to the site's SortCapy. `GET /sortcapy/v1/network/sites`.
- A fresh site gets the current tables in one pass (`Schema::current()`), instead of version 1 altered four times.
- Development and tests: the integration tests also run on a network (`phpunit-integration-multisite.xml.dist`, `WP_MULTISITE=1`) within `npm run test:integration`; `npm run env:multisite:start` builds an optional three-site network on :8891; the test site installs "AI Provider for OpenAI" 1.2.0, whose requests a mu-plugin answers (never bundled nor a dependency).

- Form labels (lot 17, Source API 1.8): the form Sources accept up to 10 labels, independent of the category, with "Urgent" as the one-click example. A label set on a delivered message (never on spam, an outage or a bulk job) goes before the category in the notification subject (`[Urgent] [Quote request]`), adds its addresses to the notification's recipients (each address once, case-insensitive) and can call its own signed webhook (`sortcapy.form_entry_labelled`, without the message). Fluent Forms reads the labels back from the decision's stored answers. See `docs/sources.md`.
- Complaint, a default category of the form Sources. Settings already saved keep their categories; Sources never saved, and "Reset to defaults", get it.
- `GET /sortcapy/v1/stats`: `spam` (spam and bot decisions applied automatically, and held for a human) and `by_category` (messages per Source and category). The Dashboard starts with a "Spam stopped" card and a "Messages by category" table, also in the demo mode.
- `GET /sortcapy/v1/sources`: `group` (`forms`, `comments`, `community`, `more`, from `SourcesSourceGroup`). SortCapy > Sources shows the Sources in titled groups, contact forms first and "More sources" last; `#forms` or `#comments` in the address goes to the group.
- README.fr.md, a French version of the product part of the README.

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

- Positioning (lot 17): SortCapy is presented as smart anti-spam for contact forms and comments that also sorts and routes each message. New README, readme.txt title ("SortCapy – Smart Anti-Spam & Form Sorting", also the plugin name), tags, description and plugin description; the admin speaks of spam checks and sorting ("Clean up existing content", "Check again", "Not checked yet", "What to check"…), while posts and products keep "classify".
- The Sources are registered forms first, then comments and reviews, registrations and communities, then posts, products and orders: every list of Sources follows that order.
- The setup assistant ends on two choices, Contact forms (with the form plugins found on the site) and Comments, which open SortCapy > Sources at their group; Other sources opens the whole page.
- A new label starts with a private note only on a Source that offers one (orders); elsewhere it starts without action.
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
