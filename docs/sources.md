# Writing a Source

A **Source** plugs one kind of content into SortCapy's engine: comments, product reviews, form entries, registrations… It declares what to ask the decision model (Jev or Clef, whichever the site owner selected) and which WordPress hooks to listen to; the core does everything else (calling the model, thresholds, fallbacks, storage, retries, review). This page is the contract of Source API version **1.3** (`SORTCAPY_API_VERSION`).

| Version | Added |
| --- | --- |
| 1 | The contract below, without the review methods. |
| 1.1 | `apply_review()`, `can_review()` and `preview()`, each with a default: a Source written for version 1 keeps working (its objects can be confirmed and corrected, which records feedback, but nothing is applied to them). Return `'1.1'` from `min_core_version()` if your Source needs the new methods to behave correctly. |
| 1.2 | `settings_fields()`, `derived_categories()`, `after_store()` and `apply_category()`, each with a default. The Posts and Registrations Sources need them and return `'1.2'`. |
| 1.3 | `bulk_statuses()`, `bulk_ids()`, `bulk_count()` and `apply_bulk()`, each with a default: a Source without bulk statuses simply does not appear on SortCapy > Bulk. `Field::NUMBER` and `Field::text_length()`, read with `text_length()` (lot 8: capped at what the selected model reads). |

The built-in Sources are the reference implementations: `src/Sources/Comments/CommentsSource.php` and `ReviewsSource.php` (comments and product reviews), `src/Sources/Posts/PostsSource.php` (taxonomy terms, settings fields, derived categories) and `src/Sources/Registrations/RegistrationsSource.php` (users, post-stage actions).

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
| `object_type()` | `string` | Meta type of your objects: `comment`, `post` or `user` (default `comment`). |
| `requires()` | `list<Requirement>` | Classes, functions or constants that must exist, with the plugin's name. Missing ones grey the Source out. |
| `hooks()` | `list<Hook>` | `new Hook( $name, Hook::PRE \| Hook::POST, $priority, $accepted_args )`. The core calls `add_filter()` / `add_action()`. |
| `outcomes()` | `array<string, string>` | Actions a category can trigger, id => label (for comments: approve, hold, spam, trash). |
| `default_settings()` | `SourceSettings` | Disabled, thresholds (0.85 / 0.6) and default categories. The owner can edit them. |
| `instructions()` | `string` | The instruction of the Choice question, in English. |
| `questions( $settings )` | `QuestionSet` | Default: one Choice question, `category`, whose options are the categories. Override only if you need more. |
| `extract( $stage, $args )` | `?Item` | Builds the item from the hook arguments, or `null` when the call is not for you. |
| `load( $object_id )` | `?Item` | Rebuilds the item from a stored object, `null` if it no longer exists. |
| `apply( $decision, $item, $args )` | `Applied` | Pre stage: the filter's return value and the name of the action it stands for. |
| `apply_later( $decision, $item )` | `?string` | Asynchronous stage: acts on the stored object and returns the action applied, or `null` if nothing was done. |
| `apply_review( $action, $object_id )` | `?string` | **1.1.** A reviewer confirmed or corrected a decision: apply the chosen category's action (one of `outcomes()`) as is, and return it. Default: `null`, nothing applied. |
| `can_review( $object_id )` | `bool` | **1.1.** Whether the current user may see and review this object. The core already requires `review_sortcapy`; add the object's own capability. Default: `review_sortcapy` only. Comments add `edit_comment`. |
| `preview( $object_id )` | `?Preview` | **1.1.** What the Review page shows: `new Preview( $title, $excerpt, $author, $edit_url, $state )`, plain text, shown in wp-admin only (never sent to the model), and only to users for whom `can_review()` is true. Default: `null`, the page shows the object ID. |
| `settings_fields()` | `list<Field>` | **1.2.** Settings besides the thresholds and categories: `new Field( $id, Field::SELECT \| Field::MULTISELECT \| Field::TOGGLE \| Field::NUMBER, $label, $description, $default, $choices, $depends_on, $min, $max )`. A choice may list the `parents` (values of the `depends_on` field) it applies to; a number is a whole number between `$min` and `$max` (1.3). `Field::text_length( $default )` is the "Maximum text length" setting the built-in Sources use (200 to 58,000 characters); read it with `$settings->text_length( $default )`, which never returns more than the selected model reads (30,000 characters for Jev, 22,000 for Clef Flash, 58,000 for Clef and Clef Omni). The core validates and stores the values; read the others with `$settings->option_string()`, `option_list()`, `option_bool()` or `option_int( $id, $fallback )`. Default: none. |
| `derived_categories( $settings )` | `?list<Category>` | **1.2.** Categories computed from the settings (the Posts Source offers the terms of the chosen taxonomies). They replace the stored ones, are never saved and are shown read-only. Default: `null`, the owner edits the categories. |
| `after_store( $decision, $item, $action )` | `void` | **1.2.** Post stage, once the object exists and the decision is recorded: act on it when the pre stage could only return a value (add a term to a new post, hold a new account). `$action` is what `apply()` returned. `ReviewGuard` is raised meanwhile. Default: nothing. |
| `apply_category( $category, $object_id )` | `?string` | **1.2.** Review with the whole category, for Sources whose action depends on the category itself (the Posts Source adds the chosen term). Default: `apply_review( $category->action, $object_id )`. |
| `bulk_statuses()` | `array<string, string>` | **1.3.** What a bulk job can select, value => label, the default first (comments: waiting, approved, both; posts: published, every status but trash; registrations: all accounts). Default: none, no bulk. |
| `bulk_ids( $selection, $after_id, $limit )` | `list<int>` | **1.3.** Identifiers of the selected objects after `$after_id`, ascending (keyset pagination: objects added during a job never shift the cursor). `BulkSelection` holds the status, an optional period (`date_sql( $column )`) and whether to skip what this Source already classified (`unclassified_sql( $source_id, $object_type, $id_column )`). |
| `bulk_count( $selection )` | `int` | **1.3.** Number of selected objects, with the same conditions. |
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

## Example: a minimal Source

```php
final class Guestbook_Source extends \SortCapy\Sources\Source {

	public function id(): string { return 'guestbook'; }
	public function label(): string { return __( 'Guestbook', 'my-guestbook' ); }
	public function description(): string { return __( 'Sorts guestbook entries.', 'my-guestbook' ); }
	public function object_type(): string { return 'post'; }

	public function requires(): array {
		return array( new \SortCapy\Sources\Requirement( 'class', 'My_Guestbook', 'My Guestbook' ) );
	}

	public function hooks(): array {
		return array(
			new \SortCapy\Sources\Hook( 'my_guestbook_entry_status', \SortCapy\Sources\Hook::PRE, 10, 2 ),
			new \SortCapy\Sources\Hook( 'my_guestbook_entry_saved', \SortCapy\Sources\Hook::POST, 10, 1 ),
		);
	}

	public function outcomes(): array {
		return array( 'publish' => __( 'Publish', 'my-guestbook' ), 'hold' => __( 'Hold', 'my-guestbook' ) );
	}

	public function default_settings(): \SortCapy\Sources\SourceSettings {
		return new \SortCapy\Sources\SourceSettings( false, 0.85, 0.6, array(
			new \SortCapy\Sources\Category( 'ok', __( 'Fine', 'my-guestbook' ), 'A friendly message for the site owner.', 'publish' ),
			new \SortCapy\Sources\Category( 'spam', __( 'Spam', 'my-guestbook' ), 'Advertising, links or scams.', 'hold' ),
		) );
	}

	public function instructions(): string { return 'Classify this guestbook entry.'; }

	public function extract( string $stage, array $args ): ?\SortCapy\Sources\Item {
		if ( \SortCapy\Sources\Hook::POST === $stage ) {
			return new \SortCapy\Sources\Item( array(), 'entry', (int) $args[0] );
		}
		return new \SortCapy\Sources\Item( array( 'text' => wp_strip_all_tags( (string) $args[1]['message'] ) ), 'entry' );
	}

	public function load( int $object_id ): ?\SortCapy\Sources\Item {
		$post = get_post( $object_id );
		return $post ? new \SortCapy\Sources\Item( array( 'text' => wp_strip_all_tags( $post->post_content ) ), 'entry', $object_id ) : null;
	}

	public function apply( \SortCapy\Pipeline\Decision $decision, \SortCapy\Sources\Item $item, array $args ): \SortCapy\Sources\Applied {
		$publish = \SortCapy\Pipeline\Decision::AUTO === $decision->status && 'publish' === $decision->action;
		return new \SortCapy\Sources\Applied( $publish ? 'publish' : 'pending', $publish ? 'publish' : 'hold' );
	}

	public function apply_later( \SortCapy\Pipeline\Decision $decision, \SortCapy\Sources\Item $item ): ?string {
		if ( 'pending' !== get_post_status( $item->object_id ) ) {
			return null; // A human already decided.
		}
		$applied = $this->apply( $decision, $item, array() );
		wp_update_post( array( 'ID' => $item->object_id, 'post_status' => $applied->value ) );
		return $applied->action;
	}

	// Source API 1.1: optional, for the review tools.
	public function apply_review( string $action, int $object_id ): ?string {
		wp_update_post( array( 'ID' => $object_id, 'post_status' => 'publish' === $action ? 'publish' : 'pending' ) );
		return $action;
	}

	public function can_review( int $object_id ): bool {
		return parent::can_review( $object_id ) && current_user_can( 'edit_post', $object_id );
	}

	public function preview( int $object_id ): ?\SortCapy\Sources\Preview {
		$post = get_post( $object_id );
		return $post ? new \SortCapy\Sources\Preview( 'Guestbook', \SortCapy\Sources\Preview::excerpt( wp_strip_all_tags( $post->post_content ) ), get_the_author_meta( 'display_name', (int) $post->post_author ), (string) get_edit_post_link( $post, 'raw' ), $post->post_status ) : null;
	}
}
```

## What the core stores

- `{prefix}sortcapy_decisions`: one row per attempt (`source`, `object_type`, `object_id`, `object_hash`, `context` realtime or recheck, `prompt_version`, raw `answers`, `label`, `confidence`, `provider`, `model` that answered, tokens, `cost_nanos`, `latency_ms`, `status`, `error_code`, `applied_action`, `created_at`).
  Since schema version 2, `reviewed_at` and `reviewed_by` record the reviewer.
- `{prefix}sortcapy_feedback`: one row per human signal (`decision_id`, `predicted`, `label`, `is_correct`, `feedback_type`, `user_id`), no text. `feedback_type` is `confirmed` or `corrected` for a review, `implicit_status_change` when a moderator approves or spams a classified comment in WordPress itself.
- Object meta (a mirror of the latest row, so list tables can filter without a JOIN): `_sortcapy_label`, `_sortcapy_confidence`, `_sortcapy_status`, `_sortcapy_decision_id`, `_sortcapy_action`, and `_sortcapy_pending` / `_sortcapy_attempts` while an item waits for a decision.

## Hooks used by the Posts Source (checked in WordPress 7.1.4)

- `wp_insert_post_data` (filter, `wp_insert_post()`, `wp-includes/post.php` l. 4978), priority 20: the data is slashed. Only the first publication of the chosen post type is classified (the stored status is not already published, scheduled or private, and no decision exists). The block editor saves through the REST controller, which calls `wp_insert_post()` too.
- `wp_after_insert_post` (action, `wp_after_insert_post()`, post.php l. 6021): fires after the terms and meta are saved, including from the REST controller (`class-wp-rest-posts-controller.php` l. 874 and 1050). The correlation key is `post:{ID}` for an update and a hash of type, title and author for a post created directly as published.
- `set_object_terms` (action, `wp_set_object_terms()`, `taxonomy.php` l. 3007): with `$append`, core passes the appended terms and no old ones (l. 2866-2877).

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
- Action Scheduler 4.2: `as_enqueue_async_action()` returns 0 until `ActionScheduler::is_initialized()`, set on `init` priority 1 just before `action_scheduler_init`. The queue therefore checks `did_action( 'action_scheduler_init' )` and falls back to WP-Cron.
