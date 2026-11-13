# Writing a Source

A **Source** plugs one kind of content into SortCapy's engine: comments, product reviews, form entries, registrations… It declares what to ask the decision model (Jev, Clef or Gemini Decision, whichever the site owner selected) and which WordPress hooks to listen to; the core does everything else (calling the model, thresholds, fallbacks, storage, retries, review). This page is the contract of Source API version **1.10** (`SORTCAPY_API_VERSION`).

| Version | Added |
| --- | --- |
| 1 | The contract below, without the review methods. |
| 1.1 | `apply_review()`, `can_review()` and `preview()`, each with a default: a Source written for version 1 keeps working (its objects can be confirmed and corrected, which records feedback, but nothing is applied to them). Return `'1.1'` from `min_core_version()` if your Source needs the new methods to behave correctly. |
| 1.2 | `settings_fields()`, `derived_categories()`, `after_store()` and `apply_category()`, each with a default. The Posts and Registrations Sources need them and return `'1.2'`. |
| 1.3 | `bulk_statuses()`, `bulk_ids()`, `bulk_count()` and `apply_bulk()`, each with a default: a Source without bulk statuses simply does not appear on SortCapy > Bulk. `Field::NUMBER` and `Field::text_length()`, read with `text_length()` (lot 8: capped at what the selected model reads). |
| 1.4 | `category_fields()` (`Field::EMAIL`, `Field::URL`, values in `Category::$options`), `boot()`, `Applied::$is_final`, post-stage items about object 0 and object types without a WordPress meta table, each with a default or backward compatible. The form Sources need them and return `'1.4'`. |
| 1.5 | `personal_objects()` (WordPress personal data exporter and eraser) and `recent_count()` (monthly cost estimate of the setup assistant), each with a default: a Source without them simply has no personal data to export and is "not counted". |
| 1.6 | `choice()` (the answer the decision is made from, for a Source that asks several questions about one state) and `Field::MULTISELECT` with `min: 0` (may stay empty), both backward compatible: the default `choice()` reads the `category` answer as before, and a multiselect without `min` still needs one value. The Posts Source needs them and returns `'1.6'`. |
| 1.7 | `Source::REVIEW` (`'review'`): an action `apply_later()`, `apply_bulk()` or `apply()` returns to ask for a human. The decision joins the review queue whatever its confidence, and SortCapy > Review shows it as "Flagged for a check". Backward compatible: no built-in Source used that action before. The Orders Source needs it. |
| 1.8 | Labels the owner defines: `flag_actions()`, `flag_fields()`, `flag_examples()`, `flag_questions()` and `flags()`, with `SourceSettings::$flags` (at most 10). All have defaults: a Source whose `flag_actions()` is empty (every Source but Orders) has no labels and asks nothing more. The Orders Source needs them and returns `'1.8'`. |
| 1.9 | Object types with a meta table a plugin registers (`_get_meta_table()` finds it, as `activity` for BuddyPress, `$wpdb->activitymeta`) get the meta mirror and the automatic new attempts after an outage, like comments; `MetaMirror::pending_ids()` reads any such table, and tables whose key column is `id` instead of `meta_id` (BuddyPress') are supported. Nothing changes for other Sources. The Activity Source needs it and returns `'1.9'`. |

The built-in Sources are the reference implementations: `src/Sources/Comments/CommentsSource.php` and `ReviewsSource.php` (comments and product reviews), `src/Sources/Posts/TermsSource.php` with `PostsSource.php` and `src/Sources/WooCommerce/ProductsSource.php` (taxonomy terms, settings fields, derived categories), `src/Sources/WooCommerce/OrdersSource.php` (no real-time stage, objects stored in WooCommerce's order tables), `src/Sources/Registrations/RegistrationsSource.php` (users, post-stage actions), `src/Sources/Community/` (bbPress topics and replies, BuddyPress activities in their own meta table, BuddyPress sign-ups without one) and `src/Sources/Forms/` (Contact Form 7, WPForms, Fluent Forms: category fields, routing, entries stored elsewhere or not at all). Site owners who write no code create [custom sources](#custom-sources-lot-18-bis) in the admin instead. A complete plugin to copy is [the example](#example-the-guestbook-plugin), and [Publishing a Source](#publishing-a-source) explains how one joins SortCapy > Catalog.

## Lifecycle

```text
plugins_loaded (20)
  └─ Registry::add() for the built-in Sources
  └─ do_action( 'sortcapy/register_sources', $registry )   ← your plugin adds its Source here
  └─ for each Source whose requires() are met: the core adds the hooks() it declares

A visitor submits something (pre stage, a filter)
  └─ Source::extract( 'pre', $args )      → Item or null ("not for me")
  └─ Item::$trusted?                     → nothing is sent, the value is returned unchanged
  └─ RealtimeGate: one model call (2.5 s, 3 s budget), memoised for the request
  └─ DecisionPolicy: confidence → auto | suggested | pending_review (or error)
  └─ Source::apply( $decision, $item, $args ) → the filter's return value

The object is stored (post stage, an action)
  └─ Source::extract( 'post', $args )     → Item with object_id and the same correlation key
  └─ the core writes the decisions row and the meta mirror
  └─ Source::after_store( $decision, $item, $action )   (1.2: act on the new object)
  └─ decision is an error? → the object is marked pending and an Action Scheduler action is queued

Later (Action Scheduler, group "sortcapy", priority 5)
  └─ Source::load( $object_id )           → Item rebuilt from the stored object
  └─ model call (10 s, 30 s budget) → Source::apply_later( $decision, $item )
  └─ failure → retried after 1, 2, 4… minutes (at most 1 h, or when the circuit breaker closes)
  └─ a sweep every 15 minutes re-queues lost attempts; after 15 days the item stays on hold for a human
```

Nothing happens while a Source is disabled (the default) or while no API key is configured: WordPress keeps its own behaviour.

## The contract

`SortCapy\Sources\Source` is an abstract class, not an interface: later API versions can add methods with defaults without breaking existing Sources.

| Method | Returns | Purpose |
| --- | --- | --- |
| `id()` | `string` | 1 to 32 lowercase letters, digits or underscores. Stored in every decision row. |
| `label()`, `description()` | `string` | Shown on SortCapy > Sources (translatable). |
| `min_core_version()` | `string` | Lowest Source API version you need (default `'1'`). A newer value than the site's is refused with a message. |
| `object_type()` | `string` | Meta type of your objects: `comment`, `post` or `user` (default `comment`). **1.4:** another identifier (at most 20 characters, e.g. `fluentform`) for objects stored outside WordPress' tables: decisions are recorded without a meta mirror or automatic new attempt, and reviewed on SortCapy > Review (a reviewer's "Reclassify" makes one attempt). **1.7:** `shop_order` (WooCommerce orders) is mirrored in the order's own meta, in the HPOS tables or in post meta, with the same retries as comments and posts. **1.9:** a type whose meta table a plugin registered (`activity`) is mirrored there, with the same retries. |
| `requires()` | `list<Requirement>` | Classes, functions or constants that must exist, with the plugin's name. Missing ones grey the Source out. |
| `hooks()` | `list<Hook>` | `new Hook( $name, Hook::PRE \| Hook::POST, $priority, $accepted_args )`. The core calls `add_filter()` / `add_action()`. |
| `outcomes()` | `array<string, string>` | Actions a category can trigger, id => label (for comments: approve, hold, spam, trash). |
| `default_settings()` | `SourceSettings` | Disabled, thresholds (0.85 / 0.6) and default categories. The owner can edit them. |
| `instructions()` | `string` | The instruction of the Choice question, in English. |
| `questions( $settings )` | `QuestionSet` | Default: one Choice question, `category`, whose options are the categories. Override only if you need more (the Posts Source adds `subcategory` for "Parent, then child"): every question is about the same state and billed in the same request. |
| `flag_actions()` | `array<string, string>` | **1.8.** What a label can do, id => label. A Source that returns some accepts labels the owner defines (at most `SourceSettings::MAX_FLAGS`, 10): each one is a yes/no question asked about every item in the same request as the Source's own questions, and the core validates and stores them with the settings (`flags`, `GET/POST /sortcapy/v1/sources`). Default: none, no labels. |
| `flag_fields()` | `list<Field>` | **1.8.** Fields every label carries (`Field::EMAIL`, `Field::URL`), like `category_fields()`; read them with `$flag->option( $id )`. Default: none. |
| `flag_examples()` | `list<array{label, description}>` | **1.8.** Labels the Configure dialog offers to add in one click: a translated name and the English sentence the model reads. Default: none. |
| `flag_questions( $settings, $set )` | `QuestionSet` | **1.8.** Adds one `NoulQuestion` `flag_{id}` per label to a set. The default `questions()` calls it; **a Source that redefines `questions()` must call it too**, or its labels are never asked. |
| `flags( $result, $settings )` | `array<string, float>` | **1.8.** The labels the model set: label id => probability of yes, for those at or above their own threshold. A missing answer (an outage) sets nothing. The Source decides what to do with them, usually in `apply_later()` and `apply_bulk()`. |
| `choice( $result, $settings )` | `?ChoiceAnswer` | **1.6.** The answer the decision is made from: its choice must be a category, and the thresholds apply to its confidence. Default: the answer to `category`. Override it when `questions()` asks more than one question (the Posts Source combines the parent and the child term, see below). Bulk jobs call it on each object's share of a packed answer. |
| `extract( $stage, $args )` | `?Item` | Builds the item from the hook arguments, or `null` when the call is not for you. **1.4:** a post-stage item whose `object_id` is 0 means the object was not stored (CF7 without Flamingo, WPForms Lite): the decision is recorded as a log row, never waits for review and is never classified again. |
| `load( $object_id )` | `?Item` | Rebuilds the item from a stored object, `null` if it no longer exists. Build the same state as in the `pre` stage: the shadow model (lot 20.2) compares only items whose rebuilt state has the same fingerprint as the one the active model read. |
| `apply( $decision, $item, $args )` | `Applied` | Pre stage: the filter's return value and the name of the action it stands for. **1.4:** `new Applied( $value, $action, true )` (`is_final`) when no post stage will follow (WPForms stops a refused submission at once): the core records the decision immediately, about object 0. |
| `apply_later( $decision, $item )` | `?string` | Asynchronous stage: acts on the stored object and returns the action applied, or `null` if nothing was done. |
| `apply_review( $action, $object_id )` | `?string` | **1.1.** A reviewer confirmed or corrected a decision: apply the chosen category's action (one of `outcomes()`) as is, and return it. Default: `null`, nothing applied. |
| `can_review( $object_id )` | `bool` | **1.1.** Whether the current user may see and review this object. The core already requires `review_sortcapy`; add the object's own capability. Default: `review_sortcapy` only. Comments add `edit_comment`. |
| `preview( $object_id )` | `?Preview` | **1.1.** What the Review page shows: `new Preview( $title, $excerpt, $author, $edit_url, $state )`, plain text, shown in wp-admin only (never sent to the model), and only to users for whom `can_review()` is true. Default: `null`, the page shows the object ID. |
| `settings_fields()` | `list<Field>` | **1.2.** Settings besides the thresholds and categories: `new Field( $id, Field::SELECT \| Field::MULTISELECT \| Field::TOGGLE \| Field::NUMBER, $label, $description, $default, $choices, $depends_on, $min, $max )`. A choice may list the `parents` (values of the `depends_on` field) it applies to; a number is a whole number between `$min` and `$max` (1.3); a multiselect needs one value unless it is declared with `$min` 0 (1.6), and then defaults to none. `Field::text_length( $default )` is the "Maximum text length" setting the built-in Sources use (200 to 58,000 characters); read it with `$settings->text_length( $default )`, which never returns more than the selected model reads (30,000 characters for Jev, 22,000 for Clef Flash, 58,000 for Clef and Clef Omni). The core validates and stores the values; read the others with `$settings->option_string()`, `option_list()`, `option_bool()` or `option_int( $id, $fallback )`. Default: none. |
| `category_fields()` | `list<Field>` | **1.4.** Fields every category carries, `Field::EMAIL` (one or more addresses checked with `is_email()`, commas between them, no line break can get through) or `Field::URL` (https, or http on a `local` or `development` site), both optional. The core validates them with the categories and the Configure dialog shows them under each category; read them with `$category->option( $id )` (`''` when empty). Default: none. |
| `boot()` | `void` | **1.4.** Called once when the Source is available, after the core added its `hooks()`: add the hooks the pipeline does not run (the form Sources filter the notification e-mails sent after the decision). Check that the Source is enabled when they run. Default: nothing. |
| `derived_categories( $settings )` | `?list<Category>` | **1.2.** Categories computed from the settings (the Posts Source offers the terms of the chosen taxonomies). They replace the stored ones, are never saved and are shown read-only. Default: `null`, the owner edits the categories. |
| `after_store( $decision, $item, $action )` | `void` | **1.2.** Post stage, once the object exists and the decision is recorded: act on it when the pre stage could only return a value (add a term to a new post, hold a new account). `$action` is what `apply()` returned. `ReviewGuard` is raised meanwhile. Default: nothing. |
| `apply_category( $category, $object_id )` | `?string` | **1.2.** Review with the whole category, for Sources whose action depends on the category itself (the Posts Source adds the chosen term). Default: `apply_review( $category->action, $object_id )`. |
| `bulk_statuses()` | `array<string, string>` | **1.3.** What a bulk job can select, value => label, the default first (comments: waiting, approved, both; posts: published, every status but trash; registrations: all accounts). Default: none, no bulk. |
| `bulk_ids( $selection, $after_id, $limit )` | `list<int>` | **1.3.** Identifiers of the selected objects after `$after_id`, ascending (keyset pagination: objects added during a job never shift the cursor). `BulkSelection` holds the status, an optional period (`date_sql( $column )`) and whether to skip what this Source already classified (`unclassified_sql( $source_id, $object_type, $id_column )`). |
| `bulk_count( $selection )` | `int` | **1.3.** Number of selected objects, with the same conditions. |
| `personal_objects( $email, $page, $per_page )` | `list<int>` | **1.5.** Identifiers of your objects (of `object_type()`) that belong to the person with this e-mail address, page `$page` (from 1) of at most `$per_page`; a shorter page is the last. The privacy tools export, or delete, the decisions about them and their meta mirror; the objects themselves are left to their owner's eraser. Comments match `comment_author_email`, posts and accounts the user with that address, form entries a field equal to it. Default: none. |
| `recent_count( $days )` | `?int` | **1.5.** How many objects you would have classified over the last `$days` days, for the monthly estimate. Default: `bulk_count()` of the "all" status (or the first one) since then for a Source with bulk statuses, otherwise `null` ("not counted"). |
| `apply_bulk( $decision, $item )` | `?string` | **1.3.** A bulk job may ask about several objects in one request (`Jobs\Pack`); the Source sees one `Result` per object as usual, so nothing changes for it. Acts on an existing object after a bulk decision and returns the action applied. Default: `null`, the label is only recorded (shown in the list tables and the review queue). `ReviewGuard` is raised meanwhile. Comments act only on comments waiting for moderation; posts add the term in Add mode and never change a status; registrations keep the default. |

### Item

`new Item( $state, $correlation, $object_id = 0, $trusted = false, $context = [] )`

- `state`: exactly what is sent to the model. Send the text and its context, never personal data: no e-mail, IP address, user agent, author name or URL. The core stores only its SHA-256 (`object_hash`), never the text.
- `correlation`: a key you compute identically in the pre and post stages (for comments: post ID, parent ID and type), so the core can attach the decision to the object created afterwards.
- `trusted`: the author must never be blocked (for comments: moderators and the post's author). No call is made.
- `context`: private data for your own `apply()` (for comments: WordPress' own verdict).

### Decision

`status` is one of `auto`, `suggested`, `pending_review` or `error`; `label` is the category the model chose, `confidence` its confidence, `action` the category's action. Map them to your system's actions with these rules:

1. **Never be more permissive on `error` than without SortCapy.** An outage holds; it never approves.
2. **`suggested` is cautious.** Destructive actions (spam, trash, reject) become a hold.
3. **`pending_review` holds** for a human.
4. **Never override a human.** In `apply_later()`, act only if the object is still in the state your fallback left it in.
5. **A reviewer is a human.** `apply_review()` is the opposite case: a moderator chose the category, so apply its action without the cautious rules (a confirmed spam goes to spam, a corrected legitimate item is published).

### Review

Reviewers confirm or correct decisions from the Comments screen, SortCapy > Review or `POST /sortcapy/v1/review`. For each one the core checks `review_sortcapy`, the request nonce and `can_review()`, refuses a decision that is not the latest of its object, calls `apply_review()` with the chosen category's action, writes a `confirmed` or `corrected` feedback row and marks the decision reviewed. "Reclassify" queues a new attempt through the same path as an outage recheck (`load()`, then `apply_later()`).

While `apply_review()` / `apply_category()` and `after_store()` run, `SortCapy\Review\ReviewGuard::active()` is true: if your Source records implicit feedback from status changes (as `CommentFeedback`, `PostFeedback` and `UserFeedback` do), skip it then, or SortCapy's own change would be counted as a human's.

### Registering

```php
add_action(
	'sortcapy/register_sources',
	static function ( \SortCapy\Sources\Registry $registry ): void {
		$registry->add( new My_Plugin\Sortcapy_Source() );
	}
);
```

`Registry::add()` returns `false` and keeps the reason (shown on SortCapy > Sources) when the identifier is invalid or taken, or when `min_core_version()` is newer than the site's Source API.

SortCapy > Sources lists the Sources in four groups (lot 17, `group` in `GET /sortcapy/v1/sources`): contact forms, comments and reviews, registrations and communities, then "More sources". The core decides (`Sources\SourceGroup`): a Source that extends `FormSource` joins the contact forms, any other Source of another plugin goes to "More sources", after the core ones, in the order it was registered.

## Example: the guestbook plugin

[`examples/example-source-for-sortcapy`](../examples/example-source-for-sortcapy) is a complete Source plugin to copy, "Example Source for SortCapy". It is linted with its own PHPCS ruleset, analysed by PHPStan and tested against the real pipeline (`tests/Integration/ExampleSourceTest.php`). wp-env installs it, inactive, on the dev and test sites, and it is not part of SortCapy's zip.

| File | What it shows |
| --- | --- |
| `example-source-for-sortcapy.php` | The header with `Requires Plugins: sortcapy`, and the registration. |
| `includes/class-guestbook.php` | The content being sorted: a private post type, the `[example_guestbook]` shortcode, a filter before the entry is saved (`example_source_for_sortcapy_entry_status`, default `pending`) and an action once it is (`example_source_for_sortcapy_entry_saved`). The guestbook works without SortCapy. |
| `includes/class-guestbook-source.php` | `Guestbook_Source` (Source API 1.1): the state without the visitor's name, one correlation key for both stages, `apply()` that publishes only a sure "Friendly message", `apply_later()` that never overrides a moderator, and the review methods. |
| `uninstall.php`, `readme.txt`, `phpcs.xml.dist` | A Source plugin's own data, readme ("External services" points to SortCapy's) and coding standards. |

The registration loads the class that extends `Source` inside the callback: WordPress loads plugins in alphabetical order, so SortCapy's classes may not exist yet when the plugin's main file runs.

```php
add_action(
	'sortcapy/register_sources',
	static function ( \SortCapy\Sources\Registry $registry ): void {
		require_once __DIR__ . '/includes/class-guestbook-source.php';
		$registry->add( new Guestbook_Source() );
	}
);
```

The two stages, from `Guestbook_Source`:

```php
public function hooks(): array {
	return array(
		new Hook( Guestbook::STATUS_FILTER, Hook::PRE, 10, 2 ), // ( $status, $entry ) before the save.
		new Hook( Guestbook::SAVED_ACTION, Hook::POST, 10, 2 ), // ( $post_id, $entry ) after it.
	);
}

public function extract( string $stage, array $args ): ?Item {
	$entry   = $args[1] ?? null;
	$message = is_array( $entry ) && is_string( $entry['message'] ?? null ) ? $entry['message'] : '';
	if ( '' === $message ) {
		return null;
	}
	if ( Hook::POST === $stage ) {
		return new Item( array(), self::correlation( $message ), (int) $args[0] );
	}
	// Only the message is sent, never the name; a moderator is never held back.
	return new Item( self::state( $message ), self::correlation( $message ), 0, current_user_can( 'edit_others_posts' ) );
}

public function apply( Decision $decision, Item $item, array $args ): Applied {
	$publish = Decision::AUTO === $decision->status && 'publish' === $decision->action;
	return new Applied( $publish ? 'publish' : 'pending', $publish ? 'publish' : 'hold' );
}
```

## Publishing a Source

A Source is an ordinary WordPress plugin:

1. **Name it "X for SortCapy"** (slug `x-for-sortcapy`): wordpress.org refuses a slug that begins with another project's name (guideline 17).
2. **Declare the dependency** with `Requires Plugins: sortcapy` in the header (WordPress 6.5+): WordPress refuses to activate the plugin without SortCapy, and to deactivate SortCapy while it is active.
3. **Declare the Source API** it needs with `min_core_version()`: an older SortCapy refuses the Source with a message instead of failing.
4. **Publish it on wordpress.org**, then ask for it to be listed in SortCapy > Catalog: [docs/catalog.md](catalog.md) gives the conditions, the submission form and the review checklist.

Once installed, SortCapy > Catalog lists it under "Installed source plugins", listed or not, with its Sources, what they miss and any refusal.

## Images (Source API 1.10)

A Source whose items can carry images says so, and the core does the rest: the "Send images to the model" option (off by default, 1 to 4 images, 512 to 1,024 pixels), the choice of models that read images, the safe preparation, the cost shown next to the option, the background pass.

- `supports_images(): bool` (default `false`).
- `images( Item $item ): list<ImageRef>`: the item's images as local files. Build them with `ImageRef::from_attachment( $id )` for a Media Library image, or `ImageRef::from_file( $path, $folder )` for a file below a folder your plugin owns; never a URL, which SortCapy does not read. Called only while the option is on.
- `images_in_realtime(): bool` (default `false`): images are read in the background, after a first decision on the text, unless the files are gone once the request ends (Contact Form 7).
- `apply_images( Decision $decision, Item $item ): ?string`: what to do with the decision made with the images on an object that may already carry the text decision's action. Default: a confident decision applies its action through `apply_review()`.
- Images never change `Item::hash()` nor the questions: the prompt version stays the same with and without images.
- Without a Source of your own, the filter `sortcapy_item_images` adds attachment IDs to the items of a Source that supports images: `add_filter( 'sortcapy_item_images', fn ( $ids, $source, $object_id ) => … , 10, 3 );`.

## What the core stores

- `{prefix}sortcapy_decisions`: one row per attempt (`source`, `object_type`, `object_id`, `object_hash`, `context` realtime or recheck, `prompt_version`, raw `answers`, `label`, `confidence`, `provider`, `model` that answered, tokens, `cost_nanos`, `latency_ms`, `status`, `error_code`, `applied_action`, `created_at`).
  Since schema version 2, `reviewed_at` and `reviewed_by` record the reviewer.
- `{prefix}sortcapy_feedback`: one row per human signal (`decision_id`, `predicted`, `label`, `is_correct`, `feedback_type`, `user_id`), no text. `feedback_type` is `confirmed` or `corrected` for a review, `implicit_status_change` when a moderator approves or spams a classified comment in WordPress itself.
- Retention (lot 11, Settings > Data and privacy): raw `answers` are emptied after 15 days, decisions are deleted after 90 days unless they still wait for a review, feedback is kept without limit by default; a daily purge applies it.
- Object meta (a mirror of the latest row, so list tables can filter without a JOIN): `_sortcapy_label`, `_sortcapy_confidence`, `_sortcapy_status`, `_sortcapy_decision_id`, `_sortcapy_action`, and `_sortcapy_pending` / `_sortcapy_attempts` while an item waits for a decision.

## Hooks used by the Posts Source (checked in WordPress 7.1.4)

- `wp_insert_post_data` (filter, `wp_insert_post()`, `wp-includes/post.php` l. 4978), priority 20: the data is slashed. Only the first publication of the chosen post type is classified (the stored status is not already published, scheduled or private, and no decision exists). The block editor saves through the REST controller, which calls `wp_insert_post()` too.
- `wp_after_insert_post` (action, `wp_after_insert_post()`, post.php l. 6021): fires after the terms and meta are saved, including from the REST controller (`class-wp-rest-posts-controller.php` l. 874 and 1050). The correlation key is `post:{ID}` for an update and a hash of type, title and author for a post created directly as published.
- `set_object_terms` (action, `wp_set_object_terms()`, `taxonomy.php` l. 3007): with `$append`, core passes the appended terms and no old ones (l. 2866-2877).
- Custom fields (lot 12): `wp_insert_post_data` runs before any meta of a new post is saved. `wp_insert_post()` saves `meta_input` after the insert, the REST controller updates `meta` after `wp_insert_post()` returns and before `wp_after_insert_post` (`class-wp-rest-posts-controller.php` l. 874), the classic editor and ACF save on `save_post` (ACF: `acf/save_post`), and the block editor posts ACF's meta boxes in a second request (`post.php?meta-box-loader=1`) once the REST save has published the post. So with custom fields the Source adds `wp_insert_post_data` priority 21 and `wp_after_insert_post` priority 20 from `boot()` and classifies 30 seconds later, through the recheck queue.

## The Posts Source: custom fields and term choice (lot 12, checked in Advanced Custom Fields 6.8.11)

**Custom fields** (setting "Custom fields", `meta_fields`, empty by default). For each post type, the Configure dialog lists the fields that may be sent with the title and the text: ACF fields of the groups shown on that type (text, choices, numbers, dates, yes/no; for taxonomy, post object and relationship fields, the names of the terms or the titles of the published posts they point to, at most 10), meta registered with `register_post_meta()` with a scalar type, and the keys found on the 100 latest posts of that type (refreshed every 10 minutes); at most 30. Keys starting with `_` are left out except ACF fields, and so are the block editor's `footnotes` (already in the text), media, files, links, e-mail, URL, password, user and map fields. A key whose name or label looks personal is not offered (the form Sources' rules: `PersonalData::PATTERNS` and the filters `sortcapy/forms/personal_types`, `sortcapy/forms/personal_patterns` and `sortcapy/forms/is_personal`, called with the Source ID `posts`); each value is checked again when it is sent and becomes `[provided]` if it now looks personal, and an e-mail address inside a text is replaced too. `sortcapy/posts/meta_fields` filters the candidates of a post type.

The state gets `fields: { label: value }`. The fields and the text share "Maximum text length": each field gets at most an equal share, `limit / (fields + 1)`, and the text keeps the rest.

With at least one field checked, the first publication is classified about **30 seconds after** it is published, once every field is saved, through the same queue as an outage recheck (`load()`, then `apply_later()`; the decision's context is `recheck`):

- "Hold for review" still applies: content an author cannot publish without an editor is saved as Pending until the decision, and published automatically if SortCapy is sure.
- If the author added a term to the content in the meantime, it is kept and the decision is only a suggestion, even in Add mode.
- Content unpublished, trashed or deleted before its turn is given up.
- Nothing is deferred while no key is configured.

`wp sortcapy classify posts <id> --state` prints exactly what would be sent, without sending it.

**Term choice** (`term_choice`). "One list of terms" (`flat`, the default) is the behaviour of lot 6: one question, the 19 most used terms. "Parent term, then its child" (`hierarchical`) asks two questions about the same state, in one request: `category` (the 19 most used top-level terms, plus "None of these") and `subcategory` (the 19 most used terms below them, labelled "Parent › Child", plus "None of these"). `PostsSource::choice()` decides:

1. The child is kept when its top-level term is the parent the model chose and the lower of the two confidences stays in the parent's band (automatic, suggested or review). The decision is the child, with that lower confidence.
2. Otherwise the decision is the parent alone, with its own confidence: no child fits, the child belongs to another parent, or the child is less sure than the parent's band. A more precise term never lowers the decision's status.
3. In **Add** mode, only the decided term is added: the child, **not its parent** (add the parent yourself if your theme needs both). A reviewer's correction removes exactly the term SortCapy added, as in lot 6.

The review screens and list tables offer the child terms too ("Parent › Child"). The second question costs about 90 input tokens more per request.

## Hooks used by the Registrations Source (checked in WordPress 7.1.4 and WooCommerce 11.2.2)

- `registration_errors` (filter, `register_new_user()`, `wp-includes/user.php` l. 3624), priority 20: adding an error refuses the registration; an error already present means WordPress refuses it, so no call is made.
- `woocommerce_registration_errors` (filter, `wc_create_new_customer()`, `includes/wc-user-functions.php` l. 134). The same function creates accounts at checkout (`class-wc-checkout.php` l. 1256, the Store API checkout and the order confirmation block): only the "My account" form (`WC_Form_Handler::process_registration()` on `wp_loaded` priority 20, with `$_POST['register']`) is classified. With the default "generate username", the username is derived from the e-mail address and is not sent.
- `user_register` (action, `wp_insert_user()`, user.php l. 2711), for both forms; `set_role()` runs before it (l. 2660), so the creation itself is not implicit feedback.
- `wp_authenticate_user` (filter, user.php l. 203 and 285) and `woocommerce_registration_auth_new_customer` (`class-wc-form-handler.php` l. 1387) keep held accounts out.
- `set_user_role` (action, `WP_User::set_role()`, `class-wp-user.php` l. 666).

## Hooks used by the Comments Source (checked in WordPress 7.1.4 and WooCommerce 11.2.2)

- `pre_comment_approved` (filter, `wp_check_comment_data()`), priority 20. Core applies it **twice** for one comment posted from the site: from `wp_allow_comment()`, then again after `wp_filter_comment()` in `wp_new_comment()`. The gate memoises the decision, so one comment costs one call. The REST controller (`WP_REST_Comments_Controller::create_item()`) applies it once through `wp_allow_comment()`, with unslashed data (`wp_new_comment()` passes slashed data). Notes (`note`, block editor) skip it.
- `wp_insert_comment` (action), which fires on both paths; `comment_post` does not fire for REST comments.
- WooCommerce: `WC_Comments::update_comment_type()` on `preprocess_comment` priority 1 sets `comment_type` to `review` on products before the filter; the rating is stored on `comment_post` priority 1, after it, so the pre stage reads the submitted value. Its REST route for reviews also calls `wp_allow_comment()`.
- Action Scheduler 4.2 (every Source): `as_enqueue_async_action()` returns 0 until `ActionScheduler::is_initialized()`, set on `init` priority 1 just before `action_scheduler_init`. The queue therefore checks `did_action( 'action_scheduler_init' )` and falls back to WP-Cron.

## The form Sources (checked in Contact Form 7 6.2.4.1, Flamingo 2.6.4, WPForms Lite 2.0.4, Fluent Forms 6.2.17, Forminator 1.58.4, Ninja Forms 3.16.0 and Formidable Forms 7.0)

wp-env installs these versions (`.wp-env.json`, `.wp-env.test.json`) and the integration tests load them, so a new release of a form plugin is a change of those pins and a green test run.

What they share (`src/Sources/Forms/FormSource.php`):

| Decision | Spam category | Other category |
| --- | --- | --- |
| `auto` (≥ 0.85) | blocked, no notification | sent to the category's addresses, "[Category]" in the subject, webhook queued |
| `suggested` | delivered, "[Spam?]" | as `auto` |
| `pending_review` | delivered to the form's own address, "[To review]" | same |
| `error` (outage) | delivered unchanged, the error is logged | same |

- Only the notification meant for the site is rerouted, never the copy sent to the visitor (CF7 "Mail (2)", a WPForms, Fluent Forms, Forminator or Ninja Forms notification whose recipient is a field: `{field_id="2"}`, `sendTo.type` field, `{email-1}`, `{field:email}`; `{admin_email}` or `{wp:admin_email}` are the site).
- "When a message is spam" (Forminator and Ninja Forms, lot 10; Formidable Forms, lot 13): **Keep it, without notification** (default) or **Refuse it with a neutral message**. Kept spam stays where the plugin stores entries and is listed on SortCapy > Review under "Blocked as spam" (`GET /sortcapy/v1/review?status=blocked`, every Source: the latest unreviewed decision applied as spam at the automatic threshold, about a stored object); refused spam is stored nowhere and its decision is a log row.
- Subjects are kept on one line (`Routing::subject()`) and addresses are checked again with `is_email()` when the e-mail is built.
- State: `type`, `form` (title), `site_name`, `site_language` and `fields` (label or name => value). Personal fields become `[provided]`: types (`email`, `tel`, `name`, `address`, `file`…), then names and labels matching `PersonalData::PATTERNS` (English and French words), then the filters `sortcapy/forms/personal_types`, `sortcapy/forms/personal_patterns` and `sortcapy/forms/is_personal`. Hidden fields, names starting with `_`, captchas, consent boxes and layout elements are left out.
- Webhook (`Webhook`): queued with Action Scheduler (`sortcapy_form_webhook`) after delivery, with decisions only (Source, form, entry number, category, confidence, status, action), never a submitted value. Headers `X-SortCapy-Event`, `X-SortCapy-Timestamp` and `X-SortCapy-Signature: sha256=` + HMAC-SHA256 of `"{timestamp}.{body}"`; the receiver should refuse a timestamp older than a few minutes. `wp_safe_remote_post()` refuses private and loopback addresses (on a development site, `add_filter( 'http_request_host_is_external', '__return_true' )` allows a local receiver), redirects are not followed, 5 s timeout, at most 3 attempts (now, 1 min, 5 min) on transport errors, 408, 429 and 5xx, then `do_action( 'sortcapy/webhook_failed', $url, $payload, $error )`. The secret is generated on first use, encrypted like the API keys (option `sortcapy_webhook_secret`), never returned by REST: `wp sortcapy webhook secret [--rotate]`.
- Latency: like every Source, a watched submission waits for one model call (2.5 s timeout, 3 s in all) before the plugin carries on; an outage never makes it wait longer. Nothing else is added: the webhook runs in another request, and Fluent Forms' e-mails are routed wherever they are sent (see below), so SortCapy never makes them synchronous.
- Default categories (lot 17): quote request, support, complaint, job application, spam and other. The store reads the defaults from the code until a Source is saved: a Source never saved gets Complaint, a saved one keeps its categories until "Reset to defaults".

### Form labels (lot 17, Source API 1.8)

`FormSource` accepts labels like the orders Source: up to 10, none by default, "Urgent" in one click ("The sender says the matter is urgent or time-sensitive: a deadline, an outage, an emergency, or a reply needed today."). The contract does not change: `FormSource` only declares `flag_actions()`, `flag_fields()` and `flag_examples()`, and `Source::questions()` adds one `flag_{id}` yes/no question per label. A Source of another plugin that extends `FormSource` gets them too.

- **Actions.** `email`: the label's `notify_to` addresses are added to the recipients of the notification meant for the site (the category's addresses, or the form's own), each address once whatever its case; entries that are not addresses (`[_site_admin_email]`, `{wp:admin_email}`) are kept as they are. `webhook`: one signed call per label set, after delivery. A new label has no action: its name in the subject is often enough.
- **Subject.** With "Add the category to the e-mail subject", the labels come before the category: `[Urgent] [Quote request] …`, `[Urgent] [To review] …`.
- **When.** On a delivered message (`auto`, `suggested`, `pending_review`), never on a message of the spam category (blocked or "[Spam?]": "URGENT" is a classic of scams), never on an outage, never during a bulk job (no notification is sent then).
- **Stored.** Nothing of its own: a form plugin has no SortCapy column (and CF7 keeps nothing without Flamingo). `Routing` carries the labels for the request; Fluent Forms, which may send its e-mails later, reads them back from the decision row's `answers` (`FormSource::stored_flags()`, empty once the raw answers are purged after 15 days).

```json
{
  "event": "sortcapy.form_entry_labelled",
  "source": "cf7",
  "site": "https://example.com/",
  "form": { "id": "12", "title": "Contact" },
  "entry_id": 0,
  "label": { "id": "urgent", "label": "Urgent" },
  "probability": 0.93,
  "created_at": "2026-11-09T14:31:07+00:00"
}
```

### Contact Form 7

- `wpcf7_spam` (filter, `includes/submission.php` l. 666), priority 20: after validation and the acceptance check, before `wpcf7_before_send_mail` (l. 715) and any e-mail. A submission another check already flagged (`$spam` true: nonce, user agent, Akismet, reCAPTCHA, Turnstile, disallowed list) is not sent to the model. Blocking returns true and adds `add_spam_log( [ 'agent' => 'sortcapy', 'reason' => … ] )`: CF7 sets the status `spam`, shows its spam message and sends nothing.
- `wpcf7_mail_components` (filter, `includes/mail.php` l. 241), priority 20: `recipient` and `subject` of the template named `mail` only (`WPCF7_Mail::name()`), never `mail_2`.
- `wpcf7_after_flamingo` (action, `modules/flamingo.php` l. 183): Flamingo stores spam, sent and failed messages (`wpcf7_flamingo_submit_if`) on `wpcf7_submit` priority 10 and passes `flamingo_inbound_id`, the reviewed object (a `flamingo_inbound` post, spam folder = status `flamingo-spam`). Review uses `Flamingo_Inbound_Message::spam()` / `unspam()` and the capability `flamingo_edit_inbound_message` (mapped to `edit_users`).
- `wpcf7_submit` (action, `includes/contact-form.php` l. 1091), priority 20: without Flamingo, records the decision as a log row (object 0). `WPCF7_Submission` is a singleton per request; the correlation key is the form ID and `get_posted_data_hash()`.

### WPForms

- `wpforms_process` (action, `includes/class-process.php` l. 586), priority 20: after WPForms' own anti-spam and validation; a form that already has an error is left alone. Blocking sets `wpforms()->obj( 'process' )->errors[ $form_id ]['header']`: the check at l. ~611 returns before `entry_save()` and `entry_email()`. WPForms Lite does the same for its own spam (spam entries are stored only with `store_spam_entries`, a Pro feature, l. 278). The visitor reads `WpFormsSource::refusal()`, which names neither spam nor AI; the decision is recorded at once (`Applied::$is_final`).
- `wpforms_entry_email_atts` (filter, l. 2035): `address` (a list) and `subject`, for notifications whose "Send To" has no `{field_id`. WPForms Lite sends one notification per form.
- `wpforms_process_complete` (action, l. 1041), priority 20: after the e-mails; `$entry_id` is 0 in Lite, which keeps no entries, so the decision is a log row (object 0).
- Not used: `wpforms_process_honeypot` (`src/Forms/Honeypot.php` l. 82, WPForms' own honeypot verdict) and `wpforms_process_before_send_emails`, which 2.0.4 does not have.

### Fluent Forms

Only the `fluentform/…` hooks: the `fluentform_…` ones are deprecated (`apply_filters_deprecated` since `FLUENTFORM_FRAMEWORK_UPGRADE` 4.3.22).

- `fluentform/filter_insert_data` (filter, `app/Services/Form/SubmissionHandlerService.php` l. 235), priority 20: the row about to be inserted (`form_id`, `response` JSON, `status`). A row Akismet or CleanTalk already set to `spam` is left alone. Blocking sets `status` to `spam`: `isSpamAndSkipProcessing()` (l. 492) inserts it and, as no `spam_from` source asks to skip, Fluent Forms goes on; `fluentform/global_notification_active_types` (`app/Hooks/Handlers/GlobalNotificationHandler.php`, in `globalNotify()`) then returns no feed for it, so no e-mail and no integration runs. `fluentform/validation_errors` is not used: a refused message would be lost.
- `fluentform/submission_inserted` (action, l. 270), priority 5: the entry ID, before `GlobalNotificationHandler::globalNotify()` (priority 10, `app/Hooks/actions.php` l. 1007) sends or queues the notifications, so the decision row exists by then.
- E-mails: 6.2.17 sends them during the submission (`add_filter( 'fluentform/notifying_async_email_notifications', '__return_false', 9 )`, `EmailNotificationActions.php` l. 24); a site can queue them for a later request. `fluentform/email_to` (`EmailNotification.php` l. 185) and `fluentform/email_subject` (l. 97) receive no entry ID, so `fluentform/integration_notify_notifications` (priority 5, before `EmailNotificationActions::notify()` at 10, same arguments on both paths: `$feed, $formData, $entry, $form`) notes the entry and the decision is read back from the decisions table. Only notifications with `sendTo.type` `email` are rerouted, never `field` or `routing`.
- Entries live in `{prefix}fluentform_submissions` (statuses `unread`, `read`, `spam`, `trashed`), which has no WordPress meta table: object type `fluentform`, no meta mirror. Review sets the status (`spam`, or `unread` to restore) and requires `fluentform_entries_viewer` or `manage_options`.

### Forminator

Forminator **does** have a native spam status, contrary to what the plan assumed: `forminator_spam_protection` (filter, `library/abstracts/abstract-class-front-action.php` l. 1229) sets `is_spam` 1 and `status` `spam` on the entry and `send_email()` (`front-action.php` l. 2958) skips the e-mails. But with a form's default "spam behaviour" (`akismet-protection-behavior` empty or `fail`), Forminator refuses the submission with the form's own message instead, so SortCapy does not use that filter: the result would depend on a setting it does not own.

- `forminator_custom_form_submit_errors` (filter, `library/modules/custom-forms/front/front-action.php` l. 1373, `check_errors()`), priority 20: after field validation and the captcha, before the honeypot and `is_spam()`. A submission with errors is left alone.
- Keep: `forminator_form_get_admin_email_recipients` (filter, `library/abstracts/abstract-class-mail.php` l. 254, called for every notification, admin or visitor) returns no address, so no e-mail leaves; the post stage moves the entry to `is_spam` 1, `status` `spam` (`{prefix}frmt_form_entry`), where Forminator's entries screen and a reviewer find it.
- Refuse: an error is added (Forminator throws its own exception and saves nothing) and `forminator_custom_form_invalid_form_message` (l. 3747) returns the neutral message.
- Routing: the recipients filter above, then `forminator_custom_form_mail_admin_subject` (`front-mail.php` l. 368) in the same loop, which has no notification argument: the recipients filter notes whether the current notification is the site's.
- Post: `forminator_form_after_save_entry` (`abstract-class-front-action.php` l. 553, AJAX submissions, `save_entry()`) or `forminator_form_after_handle_submit` (l. 361, submissions without JavaScript, `handle_submit()`), after the entry and the e-mails; the entry ID is 0 when the form stores nothing.
- Form names come from the form settings (`forminator_form_meta['settings']['formName']`): the post title of a `forminator_forms` post is a slug.
- Entries have no WordPress meta table: object type `forminator`, reviewed on SortCapy > Review (`manage_forminator` or `manage_options`).

### Ninja Forms

Ninja Forms has no spam status at all.

- An action of type `sortcapy` (`NinjaFormsAction`, extends `NF_Abstracts_Action`, timing `normal`) is registered on `ninja_forms_register_actions` (`ninja-forms.php` l. 1035, applied on `plugins_loaded` priority 10, before the Sources exist, so `Plugin::boot()` adds it) and added first to the actions of the watched forms by `ninja_forms_submission_actions` (`includes/AJAX/Controllers/Submission.php` l. 540): nothing to set up in the form builder. It runs after the fields are processed and before Store Submission (`late`, priority −1) and Email (`late`), and fires `sortcapy/ninja_forms/classify`, the pre-stage hook of the Source. Its parent constructor loads translated settings, so it runs on `init`.
- Keep: the submission is stored (an `nf_sub` post), the Email actions are skipped (`ninja_forms_run_action_type_email`, l. 584) and the meta mirror labels it spam.
- Refuse: `$data['errors']['form']['sortcapy']` = the neutral message; `maybe_halt()` (l. 725) answers at once, nothing is stored or sent.
- Routing: `ninja_forms_run_action_settings` (l. 577), priority 5, before the merge tags (`includes/Abstracts/MergeTags.php` l. 80, priority 10), on Email actions whose raw `to` has no `{field:` merge tag.
- Post: `ninja_forms_after_submission` (l. 610) with `actions.save.sub_id` (`includes/Actions/Save.php` l. 291).
- **Limit:** a kept spam is not marked in Ninja Forms' own submissions screen. Since 3.x, `edit.php?post_type=nf_sub` redirects to a React page (`admin.php?page=nf-submissions`, `includes/Admin/Menus/Submissions.php` l. 96) that core list table hooks cannot reach, so SortCapy adds no column there. Kept spam is found on SortCapy > Review, "Blocked as spam"; Review records the reviewer's choice (Ninja Forms has nothing to move).

### Formidable Forms

The free version 7.0 has a real spam folder: an entry whose `is_draft` is 4 (`FrmSpamEntriesHelper`) is listed under its Spam tab, and Formidable runs none of its actions for it (`classes/controllers/FrmFormActionsController.php` l. 957), so no e-mail leaves.

- `frm_validate_entry` (filter, `classes/models/FrmEntryValidate.php` l. 78), priority 20: after the field validation and Formidable's own spam checks (denylist, WordPress disallowed words, StopForumSpam, its honeypot). A submission with errors, one Formidable already flagged as spam (`FrmSpamEntriesHelper::get_flagged_source()`), a draft or an edit is left alone.
- Keep: `FrmSpamEntriesHelper::maybe_flag_submission( $form_id, 'sortcapy', … )`, and `frm_save_spam_entry` returns true for the `sortcapy` source: the entry is created in the Spam tab. **Formidable's global "save or block" choices per spam source (Global Settings) are not used**, and SortCapy adds no line there: the Source's own "When a message is spam" setting decides, as for Forminator and Ninja Forms. If Formidable cannot store spam (an add-on too old for it), the message is delivered with "[Spam?]" rather than lost.
- Refuse: `$errors['form']` = the neutral message; nothing is stored or sent, and the decision is a log row.
- Routing: `frm_to_email` (`classes/models/FrmEmail.php` l. 175, with the action ID as `email_key`) and `frm_email_subject` (l. 377), for e-mail actions whose raw "To" holds no field shortcode (`[25]`, `[email]`); `[admin_email]` is the site.
- Post: `frm_after_create_entry` (`classes/models/FrmEntry.php` l. 1242), priority 5, before Formidable runs the form's actions at 20 (`classes/controllers/FrmHooksController.php` l. 74). Child entries (repeaters, embedded forms) are not classified on their own.
- Entries live in `{prefix}frm_items` and `{prefix}frm_item_metas`, without a WordPress meta table: object type `formidable`, reviewed on SortCapy > Review (`frm_view_entries` or `manage_options`). Review moves the entry to the spam status or restores it (`restore_from_spam()`); restoring does not run the form's actions again.

## The WooCommerce products Source (checked in WooCommerce 11.2.2)

`ProductsSource` and `PostsSource` share `TermsSource` (term choice, custom fields, deferred classification, Suggest or Add, review, bulk); the Posts Source is unchanged by the split, and no longer offers the `product` type while WooCommerce is active, so a product is never classified twice. What differs:

- The post type is `product`. The taxonomies offered are the product's own ones shown in wp-admin (`product_cat`, `product_tag`, `product_brand`, custom ones), never the attribute taxonomies (`pa_*`: adding such a term does not add the attribute to the product), the product type, visibility or shipping class. "Uncategorized" (`default_product_cat`) is never offered nor counted as a human's choice.
- The first publication is always classified 30 seconds later (`TermsSource::DEFER_DELAY`), through the recheck queue: WooCommerce saves the price, the attributes and the categories after `wp_insert_post_data` (in wp-admin on `save_post` through `woocommerce_process_product_meta`, in its REST API after the insert).
- The state adds `fields` "Product type", "Price" (with the currency) and the attributes (WooCommerce's label => values, at most 10), sharing "Maximum text length" with the description, before the custom fields the owner checked.
- No "Hold for review": the shop's staff publishes products.
- In Suggest mode, the products list shows the proposed term next to the current ones, which is how misfiled products are found after a bulk job.

## The WooCommerce orders Source (checked in WooCommerce 11.2.2, HPOS and posts)

**When.** `woocommerce_checkout_order_processed` (`includes/class-wc-checkout.php` l. 1450) and `woocommerce_store_api_checkout_order_processed` (`src/StoreApi/Routes/V1/Checkout.php` l. 708, `CheckoutOrder.php` l. 160), added by `boot()`, priority 20: the order is marked pending and queued at once (`Scheduler`, then `Reclassifier`, `load()` and `apply_later()`). `hooks()` is empty: the checkout never waits for the model and the payment never depends on it. Orders of the shop's staff (`manage_woocommerce`), and orders created in wp-admin or through the REST API, are not classified; an order already decided or waiting is not queued twice (paying an existing order goes through the checkout again).

**Categories and actions.** `normal` ("Looks normal", action `accept`: a note) and `suspicious` (action `review`). Settings "Put risky paid orders on hold" and "Add a note to every order", both on.

| Decision | `review` category | `accept` category |
| --- | --- | --- |
| `auto` | paid online and still Processing: On hold (previous status kept in `_sortcapy_held_from`) and a note. Unpaid (cash on delivery, bank transfer, cheque: `sortcapy/orders/offline_methods`), status changed by a person meanwhile (`_sortcapy_touched`, set by `woocommerce_order_status_changed` for a logged-in `edit_shop_orders` user) or hold off: a note only. Applied action `review`: listed on SortCapy > Review | a note (if "Add a note to every order") |
| `suggested` | a note "possibly risky", nothing else | a note |
| `pending_review` | a note, review queue | a note, review queue |
| `error` | the order waits and is retried 1, 2, 4… minutes later (order meta mirror); never held | same |

- Never a cancellation or a refund. Notes are private (`add_order_note( $note, 0 )`).
- Review: `accept` puts back the status SortCapy held the order from, if it is still On hold, with a note; `review` holds a paid order. Bulk (Processing, On hold, or Processing, On hold and Completed): a note, never a status change; risky orders join the review queue.
- Customer e-mails: WooCommerce sends "Processing order" for On hold → Processing, and may send its e-mails later from an Action Scheduler action (`DeferredEmailQueue`, WooCommerce 11). `woocommerce_email_enabled_customer_on_hold_order` and `woocommerce_email_enabled_customer_processing_order` return false for the order and status SortCapy just set, recognised by the order meta `_sortcapy_quiet` ("status:time", for an hour, while the order still has that status).
- **State** (`OrderSignals`), derived signals only: `email_domain` (`disposable`, `free webmail`, `other`; lists extended by `sortcapy/orders/disposable_domains` and `sortcapy/orders/webmail_domains`), `billing_country`, `shipping_country`, `ip_country` (stored at checkout from `WC_Geolocation::geolocate_ip( '', false, false )`: the CDN's headers or MaxMind's local database, never an outside service; left out otherwise), `countries_match`, `currency`, `total`, `total_vs_store_average` (paid orders of the last 90 days, cached 12 hours), `item_count`, `distinct_products`, `items` (product name, quantity, first category; at most 10), `customer` (`guest` or `registered`, `previous_paid_orders`, `account_age_days`), `shipping_same_as_billing`, `payment_method`, `shipping_method`, `coupon_used`, `discount_percent`, `orders_same_ip_24h`, `failed_orders_same_customer_24h`, `has_customer_note`, `local_hour`, `channel`. Names, addresses, e-mail address, phone, company, IP address and the note itself are read only to compute a signal; product and method names go through `PersonalData::scrub()` (e-mail addresses and runs of 8 digits or more become `[provided]`). `sortcapy/orders/state` adds signals.
- The risk score in the notes is the share of the model's probabilities on the `review` categories (`OrdersSource::risk()`).
- Queries that `wc_get_orders()` cannot do cheaply (keyset pagination, the average) have two forms in `OrderTables`, chosen with `OrderUtil::custom_orders_table_usage_is_enabled()`.
- A "SortCapy" column on the orders list (`woocommerce_shop_order_list_table_columns` and `_custom_column` for HPOS, `manage_edit-shop_order_columns` for posts).

### Order labels (Source API 1.8)

Besides the fraud risk, the owner can define up to 10 labels in the Configure dialog ("Labels", none by default; Gift, Urgent, Special instructions and Business customer can be added in one click). A label is independent of the fraud category and of the other labels: an order can be suspicious, a gift and urgent at once.

- **A label** is a name, the English sentence the model reads ("The customer says the order is a gift."), a threshold (50 % to 99 %, 85 % by default) and its actions: `note` (a private note), `email` (to the label's `notify_to` addresses, checked like the form Sources' ones), `webhook` (the label's `webhook` URL) and `hold`.
- **Questions.** Each label is a `NoulQuestion` `flag_{id}` in the same request as the fraud `category` question: one state, several questions (about 30 more input tokens per label; the estimates include them since they count `questions()`).
- **State.** With at least one label, the state gets `customer_note` (instead of `has_customer_note`): the customer's note, at most 500 characters, after `OrderSignals::masked_note()` replaced e-mail addresses, phone numbers and the order's own names, company and address found in it by `[provided]`. Without labels, the note is not sent.
- **Set.** A label is set when the probability of yes reaches its threshold; below, nothing happens and nothing joins the review queue. On an outage, no label is set.
- **Stored.** One `_sortcapy_flag` order meta per label set (non-unique, in the HPOS tables or post meta), their probabilities in `_sortcapy_flags` (JSON). A new classification of the order replaces both.
- **Once per label and per order.** `_sortcapy_flags_done` lists the labels whose actions already ran on the order: a "Reclassify" or a recheck never sends the same e-mail or webhook again, nor adds the same note, nor holds again.
- **Hold.** Same guards as the fraud hold: only an order paid online, still Processing, whose status nobody changed meanwhile, without e-mail to the customer, its previous status kept in `_sortcapy_held_from`. When the fraud risk and labels all ask for it, the order is held once, and the note says who asked: "Put on hold, as asked by the fraud risk, the label "Urgent"." A hold asked by labels only does not put the order in the review queue: the merchant releases it in WooCommerce.
- **Bulk.** A bulk job stores the labels and notes them, but never sends an e-mail or a webhook nor holds an order (the labels it sets count as done).
- **Orders list.** The labels appear as badges in the SortCapy column, and a "All order labels" filter lists the labels defined now (`sortcapy_flag`; HPOS: `woocommerce_order_list_table_restrict_manage_orders` and `woocommerce_order_list_table_prepare_items_query_args`, posts: `restrict_manage_posts` and `pre_get_posts`).
- **A label deleted from the settings** keeps its meta on the orders it was set on (the column shows its identifier), but it is no longer asked, no longer offered in the filter and its actions never run again.

**Webhook.** The same queue, signature and headers as the form webhooks (`X-SortCapy-Timestamp`, `X-SortCapy-Signature: sha256=` + HMAC-SHA256 of `"{timestamp}.{body}"` with the site's webhook secret), with `X-SortCapy-Event: sortcapy.order_labelled`. One call per label set, with decisions only, never the customer or the note:

```json
{
  "event": "sortcapy.order_labelled",
  "source": "orders",
  "site": "https://shop.example.com/",
  "order": { "id": 1824, "number": "1824" },
  "label": { "id": "urgent", "label": "Urgent" },
  "probability": 0.94,
  "labels": [ "gift", "urgent" ],
  "created_at": "2026-11-08T14:31:07+00:00"
}
```

**E-mail.** Subject "[Gift] Order #1824 on My shop"; body: the label and its probability, every label of the order, the masked note and the link to the order in wp-admin.

## The community Sources (lot 14, checked in bbPress 2.6.21 and BuddyPress 14.5.4)

wp-env installs these versions (`.wp-env.json`, `.wp-env.test.json`, with BuddyPress' Activity, Groups and Notifications components) and the integration tests load them.

### Forums (bbPress): `forums`, object type `post`

- **When.** `bbp_new_topic_pre_insert` (filter, `includes/topics/functions.php` l. 353) and `bbp_new_reply_pre_insert` (`includes/replies/functions.php` l. 411), priority 20: after bbPress' Akismet extension (priority 1) and bbPress' own moderation (`bbp_check_for_moderation()`, which sets `pending`), in `bbp_new_topic_handler()` and `bbp_new_reply_handler()`, the forms of the forums and of BuddyPress groups. A message already `spam` or `trash`, or with a status a moderator chose, is left alone; edits and messages created in wp-admin are not classified; keymasters and the forum's moderators (`keep_gate`, `moderate`) are trusted. The setting "What to classify" picks topics, replies or both.
- **Pre stage.** The Source sets `post_status` in the data about to be inserted, exactly as bbPress' Akismet extension does: `spam` (bbPress' handler then adds `_bbp_spam_meta_status`, its "official" spam, l. 399 and 476), `trash` or `pending`. The rules are the Comments Source's: spam and trash need the automatic threshold, a suggested one is held, a legitimate message keeps bbPress' verdict (published, or pending when its moderation keys or link limit asked for it: SortCapy never publishes what bbPress would hold), aggressive messages, doubts and outages are held as pending.
- **Post stage.** `bbp_new_topic` (l. 408) and `bbp_new_reply` (l. 503), priority 10, after bbPress' counters and before it notifies the subscribers (`bbp_notify_forum_subscribers`, `bbp_notify_topic_subscribers`, priority 11), which it does only for a public message (`bbp_is_topic_public()`, `bbp_is_reply_published()`): a message SortCapy holds or spams sends no e-mail.
- **Later, review and bulk.** `apply_later()` and `apply_bulk()` act only on a message still pending, with bbPress' functions: `bbp_approve_topic()`, `bbp_spam_topic()`, `wp_trash_post()` (and their `_reply` twins). A review applies the category's action with `bbp_unspam_*()`, `bbp_approve_*()`, `bbp_unapprove_*()` or `bbp_spam_*()`. bbPress 2.6.20 defers the subscribers' e-mail of a pending or spam message (`_bbp_subscription_notification_pending`, `bbp_get_deferred_subscription_statuses()`) and sends it when the message becomes public for the first time (`bbp_notify_*_on_*_publication`, on `bbp_transition_post_status`): a held message approved later is announced then, once, as bbPress does for its own moderation.
- **Feedback.** `bbp_approved_topic` / `_reply` and `bbp_spammed_topic` / `_reply` by a forum moderator are implicit feedback; `bbp_unspammed_*` and `bbp_trashed_*` only take the message out of the review queue.
- **State.** `type` (`forum topic`, `forum reply`), `site_language`, `forum` (title), `topic_title` (reply), `title` (topic), `tags` (at most 5), `link_count`, `text` (4,000 characters by default). Never the author, even for anonymous posting.
- **Screens.** A SortCapy column (before "Created"), the label and status filters and the bulk actions on `edit.php?post_type=topic` and `edit.php?post_type=reply` (`ForumsListTable`, core's posts list table hooks), with the Forums Source's categories only. The Posts Source no longer offers `forum`, `topic` and `reply` while bbPress is active.

### Activity (BuddyPress): `activity`, object type `activity` (Source API 1.9)

- **When.** `bp_activity_before_save` (action, `bp-activity/classes/class-bp-activity-activity.php` l. 265, the activity passed by reference), priority 5: after BuddyPress' moderation and disallowed keys (`bp_activity_check_moderation_keys`, `bp_activity_check_disallowed_keys`, priority 2, which refuse the activity) and Akismet (priority 4), before the @-mentions are turned into links and their e-mails queued (`bp_activity_at_name_filter_updates`, priority 10, skipped for an activity marked spam). New activities only (no `id`), of the types BuddyPress moderates: `activity_update` and `activity_comment` (setting "What to classify"). `bp_activity_is_spam_before_save` (l. 254) is not used: it runs before the moderation keys and Akismet, so a refused activity would cost a call. Users with `bp_moderate` are trusted.
- **Post stage.** `bp_activity_after_save` (l. 336), priority 5, with the new identifier.
- **No moderation queue.** A BuddyPress activity is public or spam (hidden from every stream, listed under Activity > Spam). Spam is marked with `bp_activity_mark_as_spam( $activity, 'sortcapy' )` (l. 3755): the source is not `by_a_person`, so BuddyPress reports nothing to Akismet. "Hide until reviewed" marks it spam too, adds the activity meta `_sortcapy_held` and records the applied action `review` (Source API 1.7): the activity is listed on SortCapy > Review, and the Activity screen's SortCapy column says "Held for review", not "Spam", so that an admin emptying the spam does not delete it by mistake. A reviewer's "Legitimate" publishes it again (`bp_activity_mark_as_ham()`), without its notifications, as BuddyPress' own "Not spam" does.
- **Rules.** Spam needs the automatic threshold (a suggested spam is hidden for review), aggressive activities and doubts are hidden for review, and **an outage publishes**, as without SortCapy: BuddyPress has no queue, and hiding every activity during an outage would silence the community. The activity is marked pending and classified again in the background (the activity meta table has the mirror, Source API 1.9); `apply_later()` hides it then if it should be, unless someone already marked it spam.
- **Notifications of a hidden activity.** Mentions need nothing (above). `bp_activity_comment_posted` (`bp-activity-functions.php` l. 2915) fires for every new reply, spam or not: for a reply SortCapy hid, `bp_activity_new_comment_notification_helper` (l. 4055, e-mail and notification to the authors above it) and `bp_blogs_sync_add_from_activity_comment` (`bp-blogs-activity.php` l. 857) are removed for that call only. `bp_activity_posted_update` (l. 2243) and `bp_groups_posted_update` (`bp-groups-activity.php` l. 636) come after BuddyPress stored the update as the member's "latest update": SortCapy removes it, as BuddyPress' Akismet integration does.
- **Saving an existing activity** (later decision, review) marks it and calls `save()` as BuddyPress' Activity screen does, without the moderation keys (which would refuse the save of an existing activity) and without Akismet's check.
- **Feedback.** `bp_activity_mark_as_spam` and `bp_activity_mark_as_ham` with the source `by_a_person` and a user with `bp_moderate` are implicit feedback, and end the "held" mark.
- **State.** `type` (`activity update`, `reply to an activity update`), `site_language`, `component`, `group` (only a public group's name; for a private or hidden group the text is sent, the group's name never), `is_reply`, `link_count`, `text` with every @-mention replaced by `@member`. Never the author.
- **Screen.** `admin.php?page=bp-activity` (`BP_Activity_List_Table`): the SortCapy column (`bp_activity_list_table_get_columns`, `bp_activity_admin_get_custom_column`); the screen has no hook next to its Filter button, so the labels, "Waiting for review" and "Held for review" are links in its views row (`bp_activity_list_table_get_views`), applied through `bp_activity_get_where_conditions` on the meta mirror. No SortCapy bulk actions: the screen only runs its own.
- **Bulk.** Published activities, label only: a job never hides anything.

### Registrations (BuddyPress): `bp_signups`, object type `bp_signup`

- **When.** `bp_core_validate_user_signup` (filter, `bp-members/bp-members-functions.php` l. 1775), priority 20, from the registration page (`screens/register.php` l. 80) and BuddyPress' REST route: an error already present means BuddyPress refuses the sign-up, so no call is made. Users who can `create_users` are trusted.
- **Refuse.** An error under `user_email`, which the registration page shows next to the e-mail field (`screens/register.php` l. 86), with the Registrations Source's neutral message.
- **Post stage.** `bp_core_signups_after_add` (`classes/class-bp-signup.php` l. 513), with the pending sign-up's identifier. Since BuddyPress 14 the WordPress account exists only once the sign-up is activated: the object is the row of `{prefix}signups`, which has no meta table (Source API 1.4: no meta mirror, no automatic new attempt, reviewed on SortCapy > Review). SortCapy keeps its state (`sortcapy_state`: flagged, awaiting_approval, blocked) in the sign-up's own `meta` column (`BP_Signup::update()`).
- **Hold.** No activation e-mail: `bp_core_signup_send_activation_key` (l. ~1922) runs after the post stage and returns false. The other ways to send it are closed while the sign-up is held: an activation e-mail (`core-user-registration`) addressed to it is refused through `bp_send_email` and `bp_email_validate` unless a user who manages users sends it (Users > Pending accounts, "Resend"); the login screen shows "Your registration is waiting for the approval of the site owner." instead of BuddyPress' "resend" link (`authenticate`, priority 31, after `bp_core_signup_disable_inactive`; `login_form_bp-resend-activation`). The admin activates the account on Users > Pending accounts. A reviewer's "Accept" sends the activation e-mail (`BP_Signup::resend()`); "Refuse" keeps the sign-up from receiving it, and never deletes it.
- **Rules.** The Registrations Source's: refused only at the automatic threshold (a suggested bot is held), doubts and **outages accept and mark** the sign-up (its activation e-mail is sent, as without SortCapy); "Reclassify" makes one attempt.
- **State.** The Registrations Source's fields: `form` `buddypress`, site name and language, the username typed and its traits, the domain of the e-mail address. Never the e-mail address, the password or the profile fields.
- **Screen.** A SortCapy column on `users.php?page=bp-signups` (`bp_members_signup_columns`, `bp_members_signup_custom_column`), read from the latest decision row, saying whether the activation e-mail was held. The screen has no filter or bulk hook.

## Multisite and the WordPress AI connector (lot 18, no new Source API version)

Nothing changes for a Source, but two things are worth knowing when you write one.

- **Multisite.** The Registry is built on each request for the site of that request. A Source registered by a plugin active on one site only exists there, and its settings, decisions and meta are that site's. Store anything of your own in that site's options (prefix it with your plugin's slug), never in network options, so that each site keeps its own.
- **WordPress AI connector.** When the owner uses the connector of WordPress 7 instead of a SortCapy key, your questions are asked to a general model as JSON (one object per question). Its answers come back as the same `ChoiceAnswer` and `NoulAnswer`, flagged `Result::$self_reported`.
  - The confidence of a category and the probability of a label stay 0.01 under their automatic threshold, unless the owner lets the connector act on its own. `DecisionPolicy::cap()` does it, called by `DecisionPolicy::decide()` and `Source::flags()`.
  - If your Source reads a confidence itself to take an action, pass it through `DecisionPolicy::cap( $result, $confidence, $threshold )` first.
  - Keep the instructions and category descriptions self-contained: a general model knows nothing of Jev's conventions.

## Custom sources (lot 18 bis, no new Source API version)

A custom source is a Source the site owner creates in SortCapy > Sources, without writing one: no hook watches a plugin, the site's own code, the REST API or an automation tool **sends** it items. Use it for text no built-in Source reaches (support tickets, chat messages, reviews imported from another site); write a PHP Source when a plugin's hooks should be watched automatically.

- **Definition.** A name, an identifier (`custom_` and 1 to 25 lowercase letters, digits or underscores, never changed once created: code and automations use it), a description and the instruction the model reads ("Sort this support ticket by topic."), kept in the site option `sortcapy_custom_sources` (20 sources at most). `Sources\Custom\CustomSource` is built from it on every request and registered after `sortcapy/register_sources`: a plugin's Source keeps an identifier, and SortCapy > Sources says why a custom one was refused.
- **Settings.** Everything else is an ordinary Source setting in `sortcapy_sources`, edited in the Configure dialog and by `POST /sortcapy/v1/sources/{id}` or `sortcapy/update-rules`:
  - on/off (off when created), the two thresholds and the automatic threshold per category (so the WordPress AI connector's cap applies);
  - 2 to 20 categories, each a one-sentence description, an action and `notify_to` addresses. The actions are what the **sender** should do, returned in the answer: `accept`, `reject`, or `review` (Source API 1.7: the item joins the review queue). SortCapy applies nothing on the site;
  - `webhook` (one signed URL for the source), "Maximum text length" (4,000 characters by default) and `hourly_cap` ("Items per hour", 500 by default);
  - up to 10 labels (Source API 1.8), with an e-mail (`notify_to`) and a webhook each; Urgent and Unhappy in one click.
- **Items.** Each item is a row of `{prefix}sortcapy_items` (object type `sortcapy_item`): the masked text, the masked context, the sender's reference and the user who sent it (`submitted_by`, schema 7; 0 from PHP without a signed-in user). Its meta table, `{prefix}sortcapy_itemmeta`, follows WordPress' naming (`$wpdb->sortcapy_itemmeta`, set again on `switch_blog`), so the meta mirror, the background attempts after an outage, the 15-day hold, "Reclassify" and the review queue work as for comments (Source API 1.9).

### Sending items

Three ways in, one service (`Sources\Custom\Submission`) and one answer.

```php
// In a theme or a plugin, on init or later.
$result = sortcapy_classify(
	'custom_support_tickets',
	$message,
	array( 'channel' => 'chat', 'plan' => 'Pro' ), // Context, optional.
	array( 'reference' => 'ticket-1234' )         // Options: reference, mode (sync or async).
);
if ( is_wp_error( $result ) ) {
	return; // Disabled source, no provider, demo mode, invalid input or hourly cap: deliver as usual.
}
if ( 'reject' === $result['action'] ) {
	// Drop the message.
}
```

```bash
# A user with classify_sortcapy and an application password.
curl -X POST 'https://example.com/wp-json/sortcapy/v1/sources/custom_support_tickets/items' \
  -u 'zapier-bot:xxxx xxxx xxxx xxxx xxxx xxxx' -H 'Content-Type: application/json' \
  -d '{"text": "I was charged twice.", "reference": "ticket-1234", "mode": "async"}'
# 202 {"item_id": 42, "status": "queued", …}; then GET …/items/42 for the result.
```

The ability `sortcapy/submit` takes the same input with `source` (see [abilities.md](abilities.md#sortcapysubmit)): Zapier, Make and n8n call `POST /wp-json/wp-abilities/v1/abilities/sortcapy/submit/run` with `{"input": {"source": "custom_support_tickets", "text": "…"}}`.

```json
{
  "item_id": 42,
  "reference": "ticket-1234",
  "source": "custom_support_tickets",
  "status": "auto",
  "queued": false,
  "category": { "id": "billing", "label": "Billing" },
  "confidence": 0.93,
  "action": "accept",
  "labels": [ { "id": "urgent", "label": "Urgent", "probability": 0.91 } ],
  "done": { "emails": 1, "webhook": true, "review": false },
  "decision_id": 1234,
  "model": "typesafe/jev-1.14-20261014",
  "latency_ms": 812,
  "created_at": "2026-11-09T14:31:07"
}
```

- **Checks**, before anything is sent: the source exists and is on, SortCapy is not in demo mode and a provider is connected (409 otherwise); the text is not empty nor longer than the selected model reads (400); at most 20 context values (text, number or yes/no) under keys of 60 characters, 1,000 characters each (400); a reference of 191 characters (400); a REST body of 256 KB (413); the hourly cap (429). REST and the ability need `classify_sortcapy` (administrators have it, and so does the **SortCapy integration** role, made for the user an automation tool signs in as: see below), creating, editing and deleting a source `manage_sortcapy`. Every route needs a signed-in user (the admin's cookie and REST nonce, or an application password).
- **Masking.** E-mail addresses and runs of 8 digits or more become `[provided]` in the text and in each context value (`PersonalData::scrub()`), and a context value whose key looks personal (`email`, `phone`, `name`…: the form Sources' rules and filters, called with the source's identifier) becomes `[provided]`. E-mail addresses become `[provided]` in the reference too (digits are kept: it is an order or ticket number). Only masked values are sent and stored. Names inside the text cannot be found: do not send what does not need sorting, or mask them with the filter below, which runs before the text is sent and stored:

```php
// $masked: e-mail addresses and phone numbers already masked; $text: as sent (never stored).
add_filter( 'sortcapy/custom/masked_text', function ( string $masked, string $text, string $source_id, array $context ): string {
	return 'custom_support_tickets' === $source_id ? my_plugin_mask_customer_names( $masked ) : $masked;
}, 10, 4 );
```

  A text the filter empties is refused (400 `sortcapy_empty_text`) before any call.
- **State.** `type` (`custom item`), `source` (its name), `site_language`, `fields` (the context) and `text`, sharing "Maximum text length" like the Posts Source's custom fields.
- **Modes.** `sync` (default) classifies at once: within the real-time budget in PHP (3 s, a visitor may be waiting), 10 s per attempt and 20 s in all through REST and the ability. `async` stores the item, queues it (`sortcapy_classify`, Action Scheduler) and answers `queued` (REST: 202); the result reaches the webhook and `GET …/items/{id}`. **An outage** in `sync` mode answers `status: error`, `queued: true`, `action: null`: the item is classified again in the background like a comment, never accepted without a decision.
- **Status and action.** `auto` returns the category's action; `suggested` returns it too, except `reject`, which becomes `review` (a cautious suggestion); `pending_review` and a category whose action is `review` return `review` and the item waits on SortCapy > Review, titled with its reference. After a review the status is `reviewed` and the action the chosen category's.

### Zapier, Make or n8n: a dedicated user

Do not give an automation tool an administrator's password. SortCapy creates a **SortCapy integration** role on every site (`sortcapy_integration`: `read` and `classify_sortcapy`, nothing else), removed when SortCapy is uninstalled:

1. Users > Add New: a user such as `zapier-bot`, role **SortCapy integration**.
2. Its profile > Application passwords: add one named after the tool, and copy it.
3. In the tool, call `POST https://example.com/wp-json/wp-abilities/v1/abilities/sortcapy/submit/run` (or the items route) with HTTP Basic authentication: the user name and that application password, the body `{"input": {"source": "custom_support_tickets", "text": "…"}}`.

The user can send items to the custom sources and read the results of the items **it** sent: `GET …/items/{id}` answers 404 for another user's item, as for a missing one, so two tools sharing a site never see each other's items (users with `review_sortcapy` or `manage_sortcapy` read every item). It cannot open SortCapy's screens, change settings, review, or edit content. Revoke the application password to cut the tool off.

### E-mails and webhooks

- A category's `notify_to` addresses get one e-mail per item ("[Billing] New item in Support tickets on My site"; "[Billing?]" for a suggestion), with the decision, the labels, the reference, the masked text (its first 300 characters) and the link to SortCapy > Review. Never for a category whose action is `reject`, never on an outage; a doubt (`pending_review`) is e-mailed once a reviewer chooses its category.
- A label's actions run once per label and item, never on a rejected item nor on an outage: its own e-mail ("[Urgent] New item in …") and its own webhook.
- The source's webhook is called after every decision and every review, with the same signature, queue and retries as the form webhooks (`X-SortCapy-Signature`, see above):

```json
{
  "event": "sortcapy.item_classified",
  "source": "custom_support_tickets",
  "site": "https://example.com/",
  "item": { "id": 42, "reference": "ticket-1234" },
  "category": { "id": "billing", "label": "Billing" },
  "confidence": 0.93,
  "status": "auto",
  "action": "accept",
  "labels": [ { "id": "urgent", "label": "Urgent", "probability": 0.91 } ],
  "created_at": "2026-11-09T14:31:08+00:00"
}
```

`sortcapy.item_reviewed` has the reviewer's category, `status: "reviewed"` and no confidence; `sortcapy.item_labelled` (a label's webhook) adds `label` and `probability`. Never the text nor the context.

### Retention, deletion, multisite

- The text and context of an item are emptied with the raw answers (15 days by default) and the item is deleted with the decisions (90 days by default), except while it waits for a decision or a review (`ItemRepository`, run by the daily purge). An item whose text is gone cannot be reclassified.
- Deleting a source deletes its definition, its settings and its items (and their meta); its decisions and feedback stay in the statistics until the retention period ends. Code or automations that still send it items get a 404.
- Definitions, settings, items and decisions belong to the site: on a network, each site has its own custom sources, and the network screen counts their decisions like any Source's. Uninstall removes the option (prefix `sortcapy_`) and drops both tables on every site.
