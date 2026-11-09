<?php
/**
 * A Source created in the admin.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Custom;

use SortCapy\Admin\Menu;
use SortCapy\Db\ItemRepository;
use SortCapy\Db\Schema;
use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Applied;
use SortCapy\Sources\Category;
use SortCapy\Sources\Field;
use SortCapy\Sources\Flag;
use SortCapy\Sources\Forms\Webhook;
use SortCapy\Sources\Item;
use SortCapy\Sources\Preview;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettings;
use SortCapy\Sources\SourceSettingsStore;

/**
 * A custom Source (lot 18 bis): created in the admin, with no hook of its own.
 * Code, REST or the sortcapy/submit ability send it items (Submission), each
 * stored as a `sortcapy_item` with its meta mirror, so that every part of the
 * pipeline works as for any Source: thresholds and the WordPress AI
 * connector's cap, background attempts after an outage, the review queue,
 * statistics, calibration and the network screen.
 *
 * - **Actions.** A category's action is what the sender should do, returned
 *   in the answer: `accept`, `reject`, or `review` (Source::REVIEW: the item
 *   joins the review queue). SortCapy applies nothing on the site.
 * - **E-mails.** Each category may carry addresses (`notify_to`). They are
 *   written to once per item, on an automatic or suggested decision whose
 *   category does not reject, or when a reviewer chooses such a category.
 * - **Webhook.** One signed URL per Source, called on every decision
 *   (`sortcapy.item_classified`) and every review (`sortcapy.item_reviewed`),
 *   with the decision only, never the text.
 * - **Labels** (Source API 1.8): e-mail and webhook, once per label and item,
 *   never on a rejected item.
 */
final class CustomSource extends Source {

	public const ACCEPT = 'accept';
	public const REJECT = 'reject';

	/**
	 * Category field: addresses written to.
	 */
	public const NOTIFY_TO = 'notify_to';

	/**
	 * Source setting: the webhook URL.
	 */
	public const WEBHOOK = 'webhook';

	/**
	 * Source setting: most items accepted per hour.
	 */
	public const HOURLY_CAP = 'hourly_cap';

	public const DEFAULT_HOURLY_CAP = 500;

	public const MAX_HOURLY_CAP = 100000;

	/**
	 * Default "Maximum text length".
	 */
	public const TEXT_MAX = 4000;

	/**
	 * Label actions.
	 */
	public const FLAG_EMAIL   = 'email';
	public const FLAG_WEBHOOK = 'webhook';

	/**
	 * Item meta: what was done for the item (JSON: emails, webhook, review).
	 */
	public const DONE = '_sortcapy_done';

	/**
	 * Item meta: set once the category's addresses were written to.
	 */
	public const EMAILED = '_sortcapy_emailed';

	/**
	 * Item meta: labels set (JSON: id => probability).
	 */
	public const FLAGS = '_sortcapy_flags';

	/**
	 * Item meta: labels whose actions ran (JSON list).
	 */
	public const FLAGS_DONE = '_sortcapy_flags_done';

	/**
	 * Characters of the text in an e-mail.
	 */
	private const MAIL_EXCERPT = 1000;

	/**
	 * Builds the Source.
	 *
	 * @param Definition          $definition Definition.
	 * @param SourceSettingsStore $settings   Settings.
	 * @param ItemRepository      $items      Items.
	 * @param Webhook             $webhook    Signed webhooks.
	 */
	public function __construct(
		private Definition $definition,
		private SourceSettingsStore $settings,
		private ItemRepository $items,
		private Webhook $webhook,
	) {
	}

	/**
	 * Identifier.
	 */
	public function id(): string {
		return $this->definition->id;
	}

	/**
	 * Name, as the owner wrote it.
	 */
	public function label(): string {
		return $this->definition->name;
	}

	/**
	 * Description, as the owner wrote it.
	 */
	public function description(): string {
		return $this->definition->description;
	}

	/**
	 * The definition.
	 */
	public function definition(): Definition {
		return $this->definition;
	}

	/**
	 * Labels (1.8) and meta tables of other plugins (1.9).
	 */
	public function min_core_version(): string {
		return '1.9';
	}

	/**
	 * Items live in sortcapy_items, their meta in sortcapy_itemmeta.
	 */
	public function object_type(): string {
		return Schema::ITEM_TYPE;
	}

	/**
	 * No hook: items are sent (Submission).
	 *
	 * @return list<\SortCapy\Sources\Hook>
	 */
	public function hooks(): array {
		return array();
	}

	/**
	 * What the sender should do.
	 *
	 * @return array<string, string>
	 */
	public function outcomes(): array {
		return array(
			self::ACCEPT => __( 'Accept', 'sortcapy' ),
			self::REJECT => __( 'Reject', 'sortcapy' ),
			self::REVIEW => __( 'Ask a human', 'sortcapy' ),
		);
	}

	/**
	 * Disabled, with two categories to rename.
	 */
	public function default_settings(): SourceSettings {
		return new SourceSettings(
			false,
			SourceSettings::DEFAULT_AUTO_THRESHOLD,
			SourceSettings::DEFAULT_REVIEW_FLOOR,
			array(
				new Category( 'important', __( 'Important', 'sortcapy' ), 'The text needs the attention of the site owner.', self::ACCEPT ),
				new Category( 'other', __( 'Other', 'sortcapy' ), 'Any other text.', self::ACCEPT ),
			)
		);
	}

	/**
	 * The owner's instruction.
	 */
	public function instructions(): string {
		return $this->definition->instructions;
	}

	/**
	 * Webhook, text length and hourly cap.
	 *
	 * @return list<Field>
	 */
	public function settings_fields(): array {
		return array(
			new Field(
				self::WEBHOOK,
				Field::URL,
				__( 'Webhook', 'sortcapy' ),
				__( 'An https:// address called after every decision and every review, with the category, the confidence and the labels (never the text), signed with the site\'s webhook secret.', 'sortcapy' ),
				''
			),
			Field::text_length( self::TEXT_MAX ),
			new Field(
				self::HOURLY_CAP,
				Field::NUMBER,
				__( 'Items per hour', 'sortcapy' ),
				__( 'Most items this source accepts in one hour; the next ones are refused until the hour is over. Protects your AI credit if a password used to send items leaks.', 'sortcapy' ),
				self::DEFAULT_HOURLY_CAP,
				array(),
				null,
				1,
				self::MAX_HOURLY_CAP
			),
		);
	}

	/**
	 * Addresses of each category.
	 *
	 * @return list<Field>
	 */
	public function category_fields(): array {
		return array(
			new Field(
				self::NOTIFY_TO,
				Field::EMAIL,
				__( 'Send to', 'sortcapy' ),
				__( 'Addresses written to when an item gets this category, separated by commas. Never for a category whose action is Reject.', 'sortcapy' ),
				''
			),
		);
	}

	/**
	 * What a label can do.
	 *
	 * @return array<string, string>
	 */
	public function flag_actions(): array {
		return array(
			self::FLAG_EMAIL   => __( 'Send an e-mail to its addresses', 'sortcapy' ),
			self::FLAG_WEBHOOK => __( 'Call the webhook', 'sortcapy' ),
		);
	}

	/**
	 * The addresses and the webhook of each label.
	 *
	 * @return list<Field>
	 */
	public function flag_fields(): array {
		return array(
			new Field( self::NOTIFY_TO, Field::EMAIL, __( 'Send to', 'sortcapy' ), __( 'Addresses written to when an item gets this label, separated by commas.', 'sortcapy' ), '' ),
			new Field( self::WEBHOOK, Field::URL, __( 'Webhook', 'sortcapy' ), __( 'An https:// address called with the item number and the label (never the text), signed with the site\'s webhook secret.', 'sortcapy' ), '' ),
		);
	}

	/**
	 * Labels to add in one click.
	 *
	 * @return list<array{label: string, description: string}>
	 */
	public function flag_examples(): array {
		return array(
			array(
				'label'       => __( 'Urgent', 'sortcapy' ),
				'description' => 'The text says the matter is urgent or time-sensitive: a deadline, an outage, an emergency, or a reply needed today.',
			),
			array(
				'label'       => __( 'Unhappy', 'sortcapy' ),
				'description' => 'The author is unhappy, angry or disappointed.',
			),
		);
	}

	/**
	 * No hook calls this Source.
	 *
	 * @param string       $stage Stage.
	 * @param array<mixed> $args  Arguments.
	 */
	public function extract( string $stage, array $args ): ?Item { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- No hooks.
		return null;
	}

	/**
	 * Rebuilds an item. Null once its text was purged.
	 *
	 * @param int $object_id Item identifier.
	 */
	public function load( int $object_id ): ?Item {
		$row = $this->items->get( $object_id );
		if ( null === $row || $row['source'] !== $this->id() || null === $row['text'] ) {
			return null;
		}
		return new Item( $this->state( $row['text'], $row['context'] ), self::correlation( $object_id ), $object_id );
	}

	/**
	 * The state sent to the model: the masked text and context, cut to the
	 * "Maximum text length". Context values share it with the text, each
	 * one at most an equal share.
	 *
	 * @param string                $text    Masked text.
	 * @param array<string, string> $context Masked context.
	 * @return array<string, mixed>
	 */
	public function state( string $text, array $context ): array {
		$max   = $this->settings->get( $this )->text_length( self::TEXT_MAX );
		$state = array(
			'type'          => 'custom item',
			'source'        => $this->label(),
			'site_language' => (string) get_bloginfo( 'language' ),
		);
		if ( array() !== $context ) {
			$share  = max( 1, intdiv( $max, count( $context ) + 1 ) );
			$fields = array();
			foreach ( $context as $key => $value ) {
				$fields[ $key ] = mb_substr( $value, 0, $share );
				$max           -= mb_strlen( $fields[ $key ] );
			}
			$state['fields'] = $fields;
		}
		$state['text'] = mb_substr( $text, 0, max( 0, $max ) );
		return $state;
	}

	/**
	 * Correlation key of an item.
	 *
	 * @param int $object_id Item identifier.
	 */
	public static function correlation( int $object_id ): string {
		return 'item:' . $object_id;
	}

	/**
	 * Never called (no hook): the action the decision stands for.
	 *
	 * @param Decision     $decision Decision.
	 * @param Item         $item     Item.
	 * @param array<mixed> $args     Arguments.
	 */
	public function apply( Decision $decision, Item $item, array $args ): Applied { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Same contract as every Source.
		return new Applied( null, $this->applied_action( $decision ) );
	}

	/**
	 * A decision about a stored item: e-mails, webhook and labels, then the
	 * action the sender should take.
	 *
	 * @param Decision $decision Decision (never an error: the pipeline retries those).
	 * @param Item     $item     Item.
	 */
	public function apply_later( Decision $decision, Item $item ): ?string {
		$id       = $item->object_id;
		$row      = $this->items->get( $id );
		$settings = $this->settings->get( $this );
		$category = null === $decision->label ? null : $settings->category( $decision->label );
		$action   = $this->applied_action( $decision );
		$done     = array(
			'emails'  => 0,
			'webhook' => false,
			'review'  => self::REVIEW === $action,
		);

		// Labels first: the e-mail and the webhook name them.
		$found = $this->set_flags( $id, $row, $decision, $settings, $category );

		$notify = in_array( $decision->status, array( Decision::AUTO, Decision::SUGGESTED ), true ) && null !== $category && self::REJECT !== $category->action;
		if ( $notify ) {
			$done['emails'] = $this->notify( $id, $row, $category, $decision->confidence, Decision::SUGGESTED === $decision->status, false, $found, $settings );
		}

		$url = $settings->option_string( self::WEBHOOK );
		if ( '' !== $url ) {
			$this->webhook->queue( $url, $this->payload( Webhook::ITEM_EVENT, $id, $row, $category, $decision->confidence, $decision->status, $action, $found, $settings ) );
			$done['webhook'] = true;
		}

		update_metadata( Schema::ITEM_TYPE, $id, self::DONE, (string) wp_json_encode( $done ) );
		return $action;
	}

	/**
	 * A reviewer chose a category: its addresses are written to if no
	 * e-mail went yet, and the webhook hears of it.
	 *
	 * @param Category $category  Chosen category.
	 * @param int      $object_id Item identifier.
	 */
	public function apply_category( Category $category, int $object_id ): string {
		$row      = $this->items->get( $object_id );
		$settings = $this->settings->get( $this );
		$found    = self::stored_flags( $object_id );
		$done     = self::done( $object_id );

		$done['review'] = false;
		if ( self::REJECT !== $category->action ) {
			$done['emails'] += $this->notify( $object_id, $row, $category, null, false, true, $found, $settings );
		}
		$url = $settings->option_string( self::WEBHOOK );
		if ( '' !== $url ) {
			$this->webhook->queue( $url, $this->payload( Webhook::ITEM_REVIEWED_EVENT, $object_id, $row, $category, null, 'reviewed', $category->action, $found, $settings ) );
			$done['webhook'] = true;
		}
		update_metadata( Schema::ITEM_TYPE, $object_id, self::DONE, (string) wp_json_encode( $done ) );
		return $category->action;
	}

	/**
	 * Same as apply_category() for a bare action (not used by the core,
	 * which reviews with the whole category).
	 *
	 * @param string $action    Action.
	 * @param int    $object_id Item identifier.
	 */
	public function apply_review( string $action, int $object_id ): ?string {
		$category = $this->settings->get( $this )->category_for_action( $action );
		return null === $category ? null : $this->apply_category( $category, $object_id );
	}

	/**
	 * The Review page: the reference (or the item number) and the masked text.
	 *
	 * @param int $object_id Item identifier.
	 */
	public function preview( int $object_id ): ?Preview {
		$row = $this->items->get( $object_id );
		if ( null === $row || $row['source'] !== $this->id() ) {
			return null;
		}
		/* translators: %d: item number. */
		$title = '' !== $row['reference'] ? $row['reference'] : sprintf( __( 'Item #%d', 'sortcapy' ), $object_id );
		$text  = $row['text'] ?? __( 'The text was deleted at the end of the retention period.', 'sortcapy' );
		return new Preview( $title, Preview::excerpt( $text ), '', '', $this->label() );
	}

	/**
	 * Items received over the last days, for the monthly estimate.
	 *
	 * @param int $days Days.
	 */
	public function recent_count( int $days ): int {
		return $this->items->count_since( $this->id(), gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) );
	}

	/**
	 * The action recorded and returned to the sender, never more permissive
	 * than the decision: a doubt or a suggestion to reject asks a human.
	 *
	 * @param Decision $decision Decision.
	 */
	public function applied_action( Decision $decision ): ?string {
		if ( $decision->is_deferred() ) {
			return null;
		}
		$category = null === $decision->label ? null : $this->settings->get( $this )->category( $decision->label );
		if ( null === $category || Decision::PENDING_REVIEW === $decision->status ) {
			return self::REVIEW;
		}
		if ( Decision::SUGGESTED === $decision->status && self::REJECT === $category->action ) {
			return self::REVIEW;
		}
		return $category->action;
	}

	/**
	 * What was done for an item (item meta).
	 *
	 * @param int $object_id Item identifier.
	 * @return array{emails: int, webhook: bool, review: bool}
	 */
	public static function done( int $object_id ): array {
		$done = json_decode( (string) get_metadata( Schema::ITEM_TYPE, $object_id, self::DONE, true ), true );
		$done = is_array( $done ) ? $done : array();
		return array(
			'emails'  => is_int( $done['emails'] ?? null ) ? $done['emails'] : 0,
			'webhook' => true === ( $done['webhook'] ?? null ),
			'review'  => true === ( $done['review'] ?? null ),
		);
	}

	/**
	 * Labels set on an item (item meta).
	 *
	 * @param int $object_id Item identifier.
	 * @return array<string, float>
	 */
	public static function stored_flags( int $object_id ): array {
		$stored = json_decode( (string) get_metadata( Schema::ITEM_TYPE, $object_id, self::FLAGS, true ), true );
		$flags  = array();
		foreach ( is_array( $stored ) ? $stored : array() as $id => $probability ) {
			if ( is_string( $id ) && is_numeric( $probability ) ) {
				$flags[ $id ] = (float) $probability;
			}
		}
		return $flags;
	}

	/**
	 * Stores the labels the model set and runs the actions of the new ones,
	 * once per label and item. A rejected item gets labels but no action.
	 *
	 * @param int                  $id       Item identifier.
	 * @param array<string, mixed> $row      Item row, or null.
	 * @param Decision             $decision Decision.
	 * @param SourceSettings       $settings Settings.
	 * @param Category|null        $category Chosen category.
	 * @return array<string, float> Labels set.
	 *
	 * @phpstan-param array{id: int, source: string, reference: string, text: string|null, context: array<string, string>, created_at: string}|null $row
	 */
	private function set_flags( int $id, ?array $row, Decision $decision, SourceSettings $settings, ?Category $category ): array {
		if ( array() === $settings->flags || null === $decision->result ) {
			return array();
		}
		$found = $this->flags( $decision->result, $settings );
		update_metadata( Schema::ITEM_TYPE, $id, self::FLAGS, (string) wp_json_encode( $found ) );
		if ( null === $category || self::REJECT === $category->action ) {
			return $found;
		}

		$done = json_decode( (string) get_metadata( Schema::ITEM_TYPE, $id, self::FLAGS_DONE, true ), true );
		$done = is_array( $done ) ? array_values( array_filter( $done, 'is_string' ) ) : array();
		foreach ( $found as $flag_id => $probability ) {
			$flag = $settings->flag( $flag_id );
			if ( null === $flag || in_array( $flag_id, $done, true ) ) {
				continue;
			}
			$done[] = $flag_id;
			if ( $flag->has_action( self::FLAG_EMAIL ) ) {
				$this->mail_flag( $id, $row, $flag, $probability, $found, $settings );
			}
			if ( $flag->has_action( self::FLAG_WEBHOOK ) && '' !== $flag->option( self::WEBHOOK ) ) {
				$payload                = $this->payload( Webhook::ITEM_FLAG_EVENT, $id, $row, $category, $decision->confidence, $decision->status, $this->applied_action( $decision ), $found, $settings );
				$payload['label']       = array(
					'id'    => $flag->id,
					'label' => $flag->label,
				);
				$payload['probability'] = $probability;
				$this->webhook->queue( $flag->option( self::WEBHOOK ), $payload );
			}
		}
		update_metadata( Schema::ITEM_TYPE, $id, self::FLAGS_DONE, (string) wp_json_encode( $done ) );
		return $found;
	}

	/**
	 * Writes to a category's addresses, once per item.
	 *
	 * @param int                  $id         Item identifier.
	 * @param array<string, mixed> $row        Item row, or null.
	 * @param Category             $category   Category.
	 * @param float|null           $confidence Confidence (null for a reviewer's choice).
	 * @param bool                 $suggested  Whether the decision is only suggested.
	 * @param bool                 $reviewed   Whether a reviewer chose the category.
	 * @param array<string, float> $found      Labels set.
	 * @param SourceSettings       $settings   Settings.
	 * @return int Addresses written to.
	 *
	 * @phpstan-param array{id: int, source: string, reference: string, text: string|null, context: array<string, string>, created_at: string}|null $row
	 */
	private function notify( int $id, ?array $row, Category $category, ?float $confidence, bool $suggested, bool $reviewed, array $found, SourceSettings $settings ): int {
		$to = self::addresses( $category->option( self::NOTIFY_TO ) );
		if ( array() === $to || '' !== (string) get_metadata( Schema::ITEM_TYPE, $id, self::EMAILED, true ) ) {
			return 0;
		}
		update_metadata( Schema::ITEM_TYPE, $id, self::EMAILED, '1' );

		$tag = $suggested ? $category->label . '?' : $category->label;
		/* translators: 1: category name, 2: source name, 3: site name. */
		$subject = sprintf( __( '[%1$s] New item in %2$s on %3$s', 'sortcapy' ), $tag, $this->label(), self::site_name() );
		if ( $reviewed ) {
			/* translators: 1: source name, 2: category name. */
			$intro = sprintf( __( 'A reviewer sorted an item of "%1$s" as "%2$s".', 'sortcapy' ), $this->label(), $category->label );
		} elseif ( $suggested ) {
			/* translators: 1: source name, 2: category name, 3: confidence in percent. */
			$intro = sprintf( __( 'SortCapy suggests "%2$s" for an item of "%1$s" (%3$d %%): check it.', 'sortcapy' ), $this->label(), $category->label, (int) round( 100 * (float) $confidence ) );
		} else {
			/* translators: 1: source name, 2: category name, 3: confidence in percent. */
			$intro = sprintf( __( 'SortCapy sorted an item of "%1$s" as "%2$s" (%3$d %%).', 'sortcapy' ), $this->label(), $category->label, (int) round( 100 * (float) $confidence ) );
		}
		wp_mail( $to, self::one_line( $subject ), implode( "\n\n", $this->mail_lines( $intro, $id, $row, $found, $settings ) ) );
		return count( $to );
	}

	/**
	 * The e-mail of a label.
	 *
	 * @param int                  $id          Item identifier.
	 * @param array<string, mixed> $row         Item row, or null.
	 * @param Flag                 $flag        Label.
	 * @param float                $probability Probability of "yes".
	 * @param array<string, float> $found       Labels set.
	 * @param SourceSettings       $settings    Settings.
	 *
	 * @phpstan-param array{id: int, source: string, reference: string, text: string|null, context: array<string, string>, created_at: string}|null $row
	 */
	private function mail_flag( int $id, ?array $row, Flag $flag, float $probability, array $found, SourceSettings $settings ): void {
		$to = self::addresses( $flag->option( self::NOTIFY_TO ) );
		if ( array() === $to ) {
			return;
		}
		/* translators: 1: label name, 2: source name, 3: site name. */
		$subject = sprintf( __( '[%1$s] New item in %2$s on %3$s', 'sortcapy' ), $flag->label, $this->label(), self::site_name() );
		/* translators: 1: label name, 2: probability in percent, 3: source name. */
		$intro = sprintf( __( 'SortCapy set the label "%1$s" (%2$d %%) on an item of "%3$s".', 'sortcapy' ), $flag->label, (int) round( 100 * $probability ), $this->label() );
		wp_mail( $to, self::one_line( $subject ), implode( "\n\n", $this->mail_lines( $intro, $id, $row, $found, $settings ) ) );
	}

	/**
	 * Body of an e-mail: what was decided, the labels, the reference, the
	 * masked text and the link to the review page.
	 *
	 * @param string               $intro    First line.
	 * @param int                  $id       Item identifier.
	 * @param array<string, mixed> $row      Item row, or null.
	 * @param array<string, float> $found    Labels set.
	 * @param SourceSettings       $settings Settings.
	 * @return list<string>
	 *
	 * @phpstan-param array{id: int, source: string, reference: string, text: string|null, context: array<string, string>, created_at: string}|null $row
	 */
	private function mail_lines( string $intro, int $id, ?array $row, array $found, SourceSettings $settings ): array {
		$lines = array( $intro );
		if ( array() !== $found ) {
			/* translators: %s: label names. */
			$lines[] = sprintf( __( 'Labels: %s.', 'sortcapy' ), implode( ', ', self::flag_names( $found, $settings ) ) );
		}
		/* translators: %d: item number. */
		$lines[] = sprintf( __( 'Item #%d', 'sortcapy' ), $id ) . ( null !== $row && '' !== $row['reference'] ? ' (' . $row['reference'] . ')' : '' );
		$text    = null === $row ? null : $row['text'];
		if ( null !== $text && '' !== $text ) {
			$excerpt = mb_strlen( $text ) > self::MAIL_EXCERPT ? mb_substr( $text, 0, self::MAIL_EXCERPT ) . '…' : $text;
			/* translators: %s: the text, personal data removed. */
			$lines[] = sprintf( __( 'Text (personal data removed): %s', 'sortcapy' ), $excerpt );
		}
		$lines[] = admin_url( 'admin.php?page=' . Menu::REVIEW_SLUG );
		return $lines;
	}

	/**
	 * Body of a webhook: the decision, never the text.
	 *
	 * @param string               $event      Event.
	 * @param int                  $id         Item identifier.
	 * @param array<string, mixed> $row        Item row, or null.
	 * @param Category|null        $category   Category.
	 * @param float|null           $confidence Confidence.
	 * @param string               $status     Decision status, or "reviewed".
	 * @param string|null          $action     Action for the sender.
	 * @param array<string, float> $found      Labels set.
	 * @param SourceSettings       $settings   Settings.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param array{id: int, source: string, reference: string, text: string|null, context: array<string, string>, created_at: string}|null $row
	 */
	private function payload( string $event, int $id, ?array $row, ?Category $category, ?float $confidence, string $status, ?string $action, array $found, SourceSettings $settings ): array {
		$labels = array();
		foreach ( $found as $flag_id => $probability ) {
			$flag     = $settings->flag( $flag_id );
			$labels[] = array(
				'id'          => $flag_id,
				'label'       => null === $flag ? $flag_id : $flag->label,
				'probability' => $probability,
			);
		}
		return array(
			'event'      => $event,
			'source'     => $this->id(),
			'site'       => home_url( '/' ),
			'item'       => array(
				'id'        => $id,
				'reference' => null === $row ? '' : $row['reference'],
			),
			'category'   => null === $category ? null : array(
				'id'    => $category->id,
				'label' => $category->label,
			),
			'confidence' => null === $confidence ? null : round( $confidence, 4 ),
			'status'     => $status,
			'action'     => $action,
			'labels'     => $labels,
			'created_at' => gmdate( 'c' ),
		);
	}

	/**
	 * Names of the labels set.
	 *
	 * @param array<string, float> $found    Labels set.
	 * @param SourceSettings       $settings Settings.
	 * @return list<string>
	 */
	private static function flag_names( array $found, SourceSettings $settings ): array {
		$names = array();
		foreach ( array_keys( $found ) as $flag_id ) {
			$flag    = $settings->flag( $flag_id );
			$names[] = null === $flag ? $flag_id : $flag->label;
		}
		return $names;
	}

	/**
	 * Valid addresses of a comma-separated list (checked again when sent).
	 *
	 * @param string $addresses Addresses.
	 * @return list<string>
	 */
	private static function addresses( string $addresses ): array {
		$list = array();
		foreach ( explode( ',', $addresses ) as $address ) {
			$address = sanitize_email( trim( $address ) );
			if ( '' !== $address && false !== is_email( $address ) && ! in_array( strtolower( $address ), array_map( 'strtolower', $list ), true ) ) {
				$list[] = $address;
			}
		}
		return $list;
	}

	/**
	 * The site name, without HTML entities.
	 */
	private static function site_name(): string {
		return wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * A subject on one line: a line break would let a header be injected.
	 *
	 * @param string $subject Subject.
	 */
	private static function one_line( string $subject ): string {
		return trim( (string) preg_replace( '/[\r\n\t]+/', ' ', $subject ) );
	}
}
