<?php
/**
 * Plugin Name: SortCapy mood switcher (development only)
 * Description: Lot 2 tool. Adds a "Mood" menu to the admin bar that swaps the SortCapy design tokens for one of assets/src/styles/moods/*.css, live and without a rebuild.
 *
 * Mapped as a must-use plugin into the development site only (.wp-env.json).
 * It lives in tools/, which is never shipped with the plugin. The choice is
 * stored per user; "Default" goes back to the built tokens.css.
 *
 * @package SortCapy
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SORTCAPY_DEV_MOOD_META = 'sortcapy_dev_mood';

/**
 * Lists the moods, quietest first.
 *
 * @return array<string, array{file: string, name: string, letter: string, intent: string, identity: string}> Moods keyed by slug.
 */
function sortcapy_dev_moods(): array {
	static $moods = null;
	if ( null !== $moods ) {
		return $moods;
	}
	$moods  = array();
	$labels = array(
		'name'     => 'Mood',
		'letter'   => 'Letter',
		'intent'   => 'Intent',
		'identity' => 'Identity',
	);
	$files  = glob( WP_PLUGIN_DIR . '/sortcapy/assets/src/styles/moods/*.css' );
	foreach ( false === $files ? array() : $files as $file ) {
		$css  = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file of the repository.
		$meta = array(
			'file'     => $file,
			'name'     => basename( $file, '.css' ),
			'letter'   => '',
			'intent'   => '',
			'identity' => '',
		);
		foreach ( $labels as $key => $label ) {
			if ( preg_match( '/^\s*\*\s*' . $label . ':\s*(.+)$/m', $css, $match ) ) {
				$meta[ $key ] = trim( $match[1] );
			}
		}
		$moods[ basename( $file, '.css' ) ] = $meta;
	}
	uasort(
		$moods,
		static fn ( array $a, array $b ): int => array( (int) $a['identity'], $a['name'] ) <=> array( (int) $b['identity'], $b['name'] )
	);
	return $moods;
}

/**
 * Mood chosen by the current user, or '' for the built tokens.
 *
 * @return string Mood slug.
 */
function sortcapy_dev_current_mood(): string {
	$mood = (string) get_user_meta( get_current_user_id(), SORTCAPY_DEV_MOOD_META, true );
	return isset( sortcapy_dev_moods()[ $mood ] ) ? $mood : '';
}

/**
 * Saves the mood picked in the admin bar, then reloads the page without the
 * query arguments.
 */
function sortcapy_dev_save_mood(): void {
	if ( ! isset( $_GET['sortcapy_mood'] ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	check_admin_referer( 'sortcapy_mood' );
	$mood = sanitize_key( wp_unslash( $_GET['sortcapy_mood'] ) );
	if ( isset( sortcapy_dev_moods()[ $mood ] ) ) {
		update_user_meta( get_current_user_id(), SORTCAPY_DEV_MOOD_META, $mood );
	} else {
		delete_user_meta( get_current_user_id(), SORTCAPY_DEV_MOOD_META );
	}
	wp_safe_redirect( remove_query_arg( array( 'sortcapy_mood', '_wpnonce' ) ) );
	exit;
}
add_action( 'admin_init', 'sortcapy_dev_save_mood' );

/**
 * Adds the "Mood" menu to the admin bar, in wp-admin.
 *
 * @param WP_Admin_Bar $bar Admin bar.
 */
function sortcapy_dev_mood_menu( WP_Admin_Bar $bar ): void {
	if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$current = sortcapy_dev_current_mood();
	$moods   = sortcapy_dev_moods();
	$bar->add_node(
		array(
			'id'    => 'sortcapy-mood',
			'title' => '🎨 Mood: ' . esc_html( '' === $current ? 'Default' : $moods[ $current ]['letter'] . ' ' . $moods[ $current ]['name'] ),
		)
	);
	$default = array(
		'name'     => 'Default (tokens.css)',
		'letter'   => '',
		'intent'   => 'The tokens that npm run build ships.',
		'identity' => '',
	);
	$items   = array( '' => $default ) + $moods;
	foreach ( $items as $slug => $mood ) {
		$score = '' === $mood['identity'] ? '' : ' · identity ' . strtok( $mood['identity'], ' ' );
		$bar->add_node(
			array(
				'parent' => 'sortcapy-mood',
				'id'     => 'sortcapy-mood-pick-' . ( '' === $slug ? 'default' : $slug ),
				'title'  => ( $slug === $current ? '✓ ' : '' ) . esc_html( trim( $mood['letter'] . ' ' . $mood['name'] ) . $score ),
				'href'   => wp_nonce_url( add_query_arg( 'sortcapy_mood', '' === $slug ? 'default' : $slug ), 'sortcapy_mood' ),
				'meta'   => array( 'title' => $mood['intent'] ),
			)
		);
	}
}
add_action( 'admin_bar_menu', 'sortcapy_dev_mood_menu', 100 );

/**
 * Overrides the tokens of the SortCapy stylesheet with the chosen mood. The
 * doubled id outranks the built `#sortcapy-root` rule.
 */
function sortcapy_dev_mood_styles(): void {
	$mood = sortcapy_dev_current_mood();
	if ( '' === $mood || ! wp_style_is( 'sortcapy-admin', 'enqueued' ) ) {
		return;
	}
	$css = (string) file_get_contents( sortcapy_dev_moods()[ $mood ]['file'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file of the repository.
	$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
	if ( ! preg_match( '/:root\s*\{([^}]*)\}/', $css, $match ) ) {
		return;
	}
	wp_add_inline_style( 'sortcapy-admin', '#sortcapy-root#sortcapy-root{' . str_replace( '<', '', $match[1] ) . '}' );
}
add_action( 'admin_enqueue_scripts', 'sortcapy_dev_mood_styles', 20 );
