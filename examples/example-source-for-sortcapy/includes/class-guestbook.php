<?php
/**
 * A minimal guestbook: the content the example Source sorts.
 *
 * @package ExampleSourceForSortCapy
 */

declare(strict_types=1);

namespace ExampleSourceForSortCapy;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Entries are posts of a private post type, left by visitors with the
 * [example_guestbook] shortcode. Without SortCapy, every entry waits for a
 * moderator (status "pending"). The guestbook exposes two hooks, which is
 * all a Source needs:
 *
 * - the filter `example_source_for_sortcapy_entry_status`, applied before
 *   the entry is saved (SortCapy's "pre" stage: it may return "publish");
 * - the action `example_source_for_sortcapy_entry_saved`, fired once it is
 *   saved (the "post" stage: SortCapy records the decision about it).
 */
final class Guestbook {

	public const POST_TYPE = 'example_guestbook';

	public const SHORTCODE = 'example_guestbook';

	public const STATUS_FILTER = 'example_source_for_sortcapy_entry_status';

	public const SAVED_ACTION = 'example_source_for_sortcapy_entry_saved';

	public const FORM_ACTION = 'example_guestbook_submit';

	public const NAME_META = '_example_guestbook_name';

	public const MAX_NAME = 100;

	public const MAX_MESSAGE = 2000;

	/**
	 * Adds the hooks.
	 */
	public static function boot(): void {
		add_action( 'init', array( self::class, 'register' ) );
		add_action( 'admin_post_nopriv_' . self::FORM_ACTION, array( self::class, 'handle' ) );
		add_action( 'admin_post_' . self::FORM_ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * Registers the post type and the shortcode.
	 */
	public static function register(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'       => array(
					'name'          => __( 'Guestbook', 'example-source-for-sortcapy' ),
					'singular_name' => __( 'Guestbook entry', 'example-source-for-sortcapy' ),
				),
				'public'       => false,
				'show_ui'      => true,
				'show_in_rest' => false,
				'menu_icon'    => 'dashicons-book',
				'supports'     => array( 'title', 'editor' ),
			)
		);
		add_shortcode( self::SHORTCODE, array( self::class, 'render' ) );
	}

	/**
	 * Saves a visitor's entry (admin-post.php), then goes back to the page.
	 */
	public static function handle(): void {
		$nonce = isset( $_POST['_example_guestbook_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_example_guestbook_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::FORM_ACTION ) ) {
			wp_die( esc_html__( 'This form has expired. Go back and try again.', 'example-source-for-sortcapy' ), '', array( 'response' => 403 ) );
		}

		$back = wp_get_referer();
		$back = false === $back ? home_url( '/' ) : $back;

		// A field people never see: bots fill it in.
		if ( ! empty( $_POST['example_guestbook_website'] ) ) {
			self::redirect( $back, 'held' );
		}

		$name    = isset( $_POST['example_guestbook_name'] ) ? sanitize_text_field( wp_unslash( $_POST['example_guestbook_name'] ) ) : '';
		$message = isset( $_POST['example_guestbook_message'] ) ? trim( sanitize_textarea_field( wp_unslash( $_POST['example_guestbook_message'] ) ) ) : '';
		if ( '' === $message ) {
			self::redirect( $back, 'empty' );
		}

		$entry  = array(
			'name'    => mb_substr( $name, 0, self::MAX_NAME ),
			'message' => mb_substr( $message, 0, self::MAX_MESSAGE ),
		);
		$status = self::status( $entry );

		$post_id = wp_insert_post(
			array(
				'post_type'    => self::POST_TYPE,
				'post_status'  => $status,
				'post_title'   => wp_trim_words( $entry['message'], 8 ),
				'post_content' => $entry['message'],
				'meta_input'   => array( self::NAME_META => $entry['name'] ),
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			self::redirect( $back, 'error' );
		}

		/**
		 * Fires once a guestbook entry is saved.
		 *
		 * @param int                                   $post_id Entry.
		 * @param array{name: string, message: string} $entry   What the visitor sent.
		 */
		do_action( 'example_source_for_sortcapy_entry_saved', $post_id, $entry );

		$published = 'publish' === get_post_status( $post_id );
		self::redirect( $back, $published ? 'published' : 'held' );
	}

	/**
	 * The status of a new entry: "pending" unless a filter publishes it.
	 *
	 * @param array{name: string, message: string} $entry What the visitor sent.
	 */
	public static function status( array $entry ): string {
		/**
		 * Filters the status of a new guestbook entry: "pending" (the
		 * default) or "publish".
		 *
		 * @param string                                $status Status.
		 * @param array{name: string, message: string} $entry  What the visitor sent.
		 */
		$status = apply_filters( 'example_source_for_sortcapy_entry_status', 'pending', $entry );
		return 'publish' === $status ? 'publish' : 'pending';
	}

	/**
	 * The [example_guestbook] shortcode: the form, then the published entries.
	 */
	public static function render(): string {
		$notice = isset( $_GET['guestbook'] ) ? sanitize_key( wp_unslash( $_GET['guestbook'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$texts  = array(
			'published' => __( 'Thank you! Your message is published.', 'example-source-for-sortcapy' ),
			'held'      => __( 'Thank you! Your message will appear once a moderator has read it.', 'example-source-for-sortcapy' ),
			'empty'     => __( 'Please write a message.', 'example-source-for-sortcapy' ),
			'error'     => __( 'Your message could not be saved. Please try again.', 'example-source-for-sortcapy' ),
		);

		ob_start();
		if ( isset( $texts[ $notice ] ) ) {
			printf( '<p class="example-guestbook-notice" role="status">%s</p>', esc_html( $texts[ $notice ] ) );
		}
		?>
		<form class="example-guestbook-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<p>
				<label for="example-guestbook-name"><?php esc_html_e( 'Your name', 'example-source-for-sortcapy' ); ?></label>
				<input id="example-guestbook-name" name="example_guestbook_name" type="text" maxlength="<?php echo esc_attr( (string) self::MAX_NAME ); ?>" autocomplete="name" />
			</p>
			<p>
				<label for="example-guestbook-message"><?php esc_html_e( 'Message', 'example-source-for-sortcapy' ); ?></label>
				<textarea id="example-guestbook-message" name="example_guestbook_message" rows="4" maxlength="<?php echo esc_attr( (string) self::MAX_MESSAGE ); ?>" required></textarea>
			</p>
			<p hidden aria-hidden="true">
				<label for="example-guestbook-website"><?php esc_html_e( 'Website', 'example-source-for-sortcapy' ); ?></label>
				<input id="example-guestbook-website" name="example_guestbook_website" type="text" tabindex="-1" autocomplete="off" />
			</p>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::FORM_ACTION ); ?>" />
			<?php wp_nonce_field( self::FORM_ACTION, '_example_guestbook_nonce' ); ?>
			<p><button type="submit"><?php esc_html_e( 'Sign the guestbook', 'example-source-for-sortcapy' ); ?></button></p>
		</form>
		<?php
		$entries = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 20,
			)
		);
		if ( array() !== $entries ) {
			echo '<ul class="example-guestbook-entries">';
			foreach ( $entries as $post ) {
				if ( $post instanceof WP_Post ) {
					printf(
						'<li><strong>%1$s</strong> %2$s</li>',
						esc_html( self::author( $post ) ),
						wp_kses_post( wpautop( esc_html( $post->post_content ) ) )
					);
				}
			}
			echo '</ul>';
		}
		return (string) ob_get_clean();
	}

	/**
	 * The name the visitor gave, or "Anonymous".
	 *
	 * @param WP_Post $post Entry.
	 */
	public static function author( WP_Post $post ): string {
		$name = (string) get_post_meta( $post->ID, self::NAME_META, true );
		return '' !== $name ? $name : __( 'Anonymous', 'example-source-for-sortcapy' );
	}

	/**
	 * Goes back to the page with a notice, and stops.
	 *
	 * @param string $url    Page.
	 * @param string $notice Key of the notice.
	 */
	private static function redirect( string $url, string $notice ): never {
		wp_safe_redirect( add_query_arg( 'guestbook', $notice, $url ) );
		exit;
	}
}
