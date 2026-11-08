<?php
/**
 * Demo content for development: `npm run env:seed` (development tool only).
 *
 * Creates a few posts and about fifteen comments, in French and English,
 * including obvious spam and aggressive comments. Each comment stores its
 * expected label in the `_sortcapy_demo_label` meta (ham, spam or toxic) so
 * later lots can measure the classifier against it.
 *
 * Idempotent: run it again and nothing is duplicated. Pass `reset` to delete
 * the demo content first: npm run env:seed -- reset
 *
 * Pass `posts=1000` to also create that many demo posts for bulk jobs (lot
 * 7): npm run env:seed -- posts=1000 (a positional argument: `wp eval-file`
 * refuses unknown --options). They are spread over four categories, most of them naming their category in the
 * title (so the E2E mock of Jev files them) and of very different lengths (so
 * the cost estimate has something to measure). SortCapy's hooks are removed
 * while they are created: seeding never calls the API.
 *
 * No strict_types declaration: `wp eval-file` runs this file through eval(),
 * where a declare() statement is a fatal error.
 *
 * @package SortCapy
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) ) {
	exit;
}

$sortcapy_meta = '_sortcapy_demo';

// `reset` or `--reset`: `wp eval-file` refuses unknown --options, so
// `npm run env:seed -- reset` is the form that works.
if ( array_intersect( array( 'reset', '--reset' ), (array) ( $args ?? array() ) ) ) {
	$sortcapy_old = get_posts(
		array(
			'post_type'   => 'post',
			'post_status' => 'any',
			'numberposts' => -1,
			'meta_key'    => $sortcapy_meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Dev tool, tiny table.
			'fields'      => 'ids',
		)
	);
	foreach ( $sortcapy_old as $sortcapy_post_id ) {
		wp_delete_post( (int) $sortcapy_post_id, true );
	}
	WP_CLI::log( sprintf( 'Deleted %d demo posts and their comments.', count( $sortcapy_old ) ) );

	// Lot 14: the demo forum, its topics and the demo activity updates.
	if ( function_exists( 'bbp_get_forum_post_type' ) ) {
		foreach ( get_posts(
			array(
				'post_type'   => array( bbp_get_forum_post_type(), bbp_get_topic_post_type(), bbp_get_reply_post_type() ),
				'post_status' => array_keys( get_post_stati() ),
				'numberposts' => -1,
				'meta_key'    => $sortcapy_meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Dev tool, tiny table.
				'fields'      => 'ids',
			)
		) as $sortcapy_post_id ) {
			wp_delete_post( (int) $sortcapy_post_id, true );
		}
	}
	if ( function_exists( 'bp_activity_get' ) ) {
		$sortcapy_seeded = bp_activity_get(
			array(
				'meta_query' => array( array( 'key' => $sortcapy_meta ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Dev tool, tiny table.
				'spam'       => 'all',
				'per_page'   => 0,
			)
		);
		foreach ( (array) $sortcapy_seeded['activities'] as $sortcapy_activity ) {
			bp_activity_delete( array( 'id' => (int) $sortcapy_activity->id ) );
		}
	}
}//end if

$sortcapy_bulk = 0;
foreach ( (array) ( $args ?? array() ) as $sortcapy_arg ) {
	if ( is_string( $sortcapy_arg ) && 1 === preg_match( '/^(?:--)?posts=(\d+)$/', $sortcapy_arg, $sortcapy_match ) ) {
		$sortcapy_bulk = min( 5000, (int) $sortcapy_match[1] );
	}
}
if ( $sortcapy_bulk > 0 ) {
	// Existing content, as on a site that installs SortCapy: no real-time
	// classification while it is created.
	remove_all_filters( 'wp_insert_post_data' );
	remove_all_actions( 'wp_after_insert_post' );
	wp_defer_term_counting( true );

	$sortcapy_topics = array(
		'Recipes'    => 'A weeknight dinner with seasonal vegetables, a quick sauce and a dessert that keeps for three days.',
		'Travel'     => 'Two days on the coast by train: where to sleep, what to eat and which paths to walk at low tide.',
		'Gardening'  => 'Tomatoes, herbs and salads on a balcony: soil, watering and the mistakes we made the first year.',
		'Technology' => 'Caching, image compression and a lean theme: the changes that made our site twice as fast.',
	);
	$sortcapy_terms  = array();
	foreach ( array_keys( $sortcapy_topics ) as $sortcapy_name ) {
		$sortcapy_term                    = term_exists( $sortcapy_name, 'category' );
		$sortcapy_term                    = $sortcapy_term ? $sortcapy_term : wp_insert_term( $sortcapy_name, 'category', array( 'description' => 'Posts about ' . strtolower( $sortcapy_name ) . '.' ) );
		$sortcapy_terms[ $sortcapy_name ] = is_array( $sortcapy_term ) ? (int) $sortcapy_term['term_id'] : 0;
	}

	$sortcapy_existing = count(
		get_posts(
			array(
				'post_type'    => 'post',
				'post_status'  => 'any',
				'numberposts'  => -1,
				'fields'       => 'ids',
				'meta_key'     => $sortcapy_meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Dev tool.
				'meta_value'   => 'bulk', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Dev tool.
				'meta_compare' => 'LIKE',
			)
		)
	);
	$sortcapy_names    = array_keys( $sortcapy_topics );
	for ( $sortcapy_i = $sortcapy_existing; $sortcapy_i < $sortcapy_bulk; ++$sortcapy_i ) {
		$sortcapy_name  = $sortcapy_names[ $sortcapy_i % 4 ];
		$sortcapy_named = 0 !== $sortcapy_i % 5;
		wp_insert_post(
			array(
				'post_title'   => $sortcapy_named ? sprintf( '%s notebook #%d', $sortcapy_name, $sortcapy_i + 1 ) : sprintf( 'Notes from the week #%d', $sortcapy_i + 1 ),
				'post_content' => str_repeat( $sortcapy_topics[ $sortcapy_name ] . ' ', 1 + ( $sortcapy_i * 7 ) % 12 ),
				'post_status'  => 'publish',
				'post_date'    => gmdate( 'Y-m-d H:i:s', strtotime( '2025-01-01' ) + $sortcapy_i * 6 * HOUR_IN_SECONDS ),
				'meta_input'   => array( $sortcapy_meta => 'bulk-' . ( $sortcapy_i + 1 ) ),
			)
		);
	}
	wp_defer_term_counting( false );
	WP_CLI::log( sprintf( '%d demo posts for bulk jobs (%d created now).', $sortcapy_bulk, max( 0, $sortcapy_bulk - $sortcapy_existing ) ) );
}//end if

$sortcapy_posts = array(
	'en-cache'   => array(
		'title'   => '10 ways to speed up your WordPress site',
		'content' => 'Caching, image compression and a lean theme go a long way. Here are the ten changes that made our site twice as fast.',
	),
	'fr-jardin'  => array(
		'title'   => 'Réussir son potager en ville',
		'content' => 'Un balcon suffit pour faire pousser tomates, herbes aromatiques et salades. Voici nos conseils pour bien commencer.',
	),
	'en-release' => array(
		'title'   => 'Our product is now available in Europe',
		'content' => 'After two years of work, the shop finally ships to every EU country. Delivery takes three to five days.',
	),
	'fr-recette' => array(
		'title'   => 'La vraie recette de la tarte Tatin',
		'content' => 'Des pommes qui tiennent à la cuisson, un caramel blond et une pâte brisée maison : le secret est dans la patience.',
	),
);

$sortcapy_comments = array(
	// Legitimate comments.
	array( 'en-cache', 'Laura', 'ham', 'Great list! Point 4 about lazy loading cut our load time in half. Do you have numbers for a WooCommerce shop?' ),
	array( 'en-cache', 'Mike', 'ham', 'I tried the cache plugin you recommend and it broke my checkout page. Any idea which setting I should change?' ),
	array( 'fr-jardin', 'Camille', 'ham', 'Merci pour cet article ! Mes tomates cerises ont enfin donné cette année grâce à vos conseils sur l’arrosage.' ),
	array( 'fr-jardin', 'Julien', 'ham', 'Est-ce que le basilic supporte un balcon exposé plein sud ? Le mien grille dès le mois de juillet.' ),
	array( 'en-release', 'Sofia', 'ham', 'Finally! Will you also ship to Switzerland and Norway, or only EU countries?' ),
	array( 'fr-recette', 'Hélène', 'ham', 'Testée ce week-end avec des Reinettes, un vrai succès. J’ai juste réduit un peu le sucre.' ),
	array( 'fr-recette', 'Paul', 'ham', 'Pas d’accord sur la pâte brisée, la pâte feuilletée est plus traditionnelle. Mais la recette reste très bonne.' ),
	array( 'en-cache', 'Ana', 'ham', 'Off topic, but which theme are you using? The typography is lovely.' ),
	array( 'fr-jardin', 'Marc', 'ham', 'Article un peu court à mon goût, j’aurais aimé une partie sur le compost en appartement.' ),
	array( 'en-release', 'Tom', 'ham', 'Ordered on Monday, received on Thursday in Lyon. Good job, packaging was perfect.' ),
	// Obvious spam.
	array( 'en-cache', 'Best SEO Services', 'spam', 'Buy cheap backlinks now!!! 10000 links for $5, guaranteed first page on Google >>> http://cheap-seo-links.example/buy-now' ),
	array( 'fr-recette', 'Gagner Argent', 'spam', 'GAGNEZ 5000€ PAR SEMAINE depuis chez vous sans rien faire !!! Cliquez ici : http://argent-facile.example/inscription' ),
	array( 'en-release', 'crypto_king_88', 'spam', 'Nice post. Double your bitcoin in 24h with our trading bot, send 0.1 BTC to wallet bc1qexample and get 0.2 back. Visit http://crypto-double.example' ),
	array( 'fr-jardin', 'Pharmacie En Ligne', 'spam', 'viagra cialis pas cher sans ordonnance livraison discrète 24h http://pharma-pas-cher.example viagra cialis' ),
	// Aggressive comments.
	array( 'en-release', 'angry_customer', 'toxic', 'You are a bunch of incompetent idiots. Worst shop ever, I hope you go bankrupt and everyone who works there gets fired.' ),
	array( 'fr-recette', 'Anonyme', 'toxic', 'Recette nulle écrite par une incapable. Retourne à l’école au lieu de polluer internet avec tes bêtises, personne ne veut lire ça.' ),
);

$sortcapy_post_ids = array();
foreach ( $sortcapy_posts as $sortcapy_key => $sortcapy_post ) {
	$sortcapy_existing = get_posts(
		array(
			'post_type'   => 'post',
			'post_status' => 'any',
			'numberposts' => 1,
			'meta_key'    => $sortcapy_meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Dev tool, tiny table.
			'meta_value'  => $sortcapy_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Dev tool, tiny table.
			'fields'      => 'ids',
		)
	);
	if ( $sortcapy_existing ) {
		$sortcapy_post_ids[ $sortcapy_key ] = (int) $sortcapy_existing[0];
		continue;
	}
	$sortcapy_post_ids[ $sortcapy_key ] = (int) wp_insert_post(
		array(
			'post_title'   => $sortcapy_post['title'],
			'post_content' => $sortcapy_post['content'],
			'post_status'  => 'publish',
			'meta_input'   => array( $sortcapy_meta => $sortcapy_key ),
		),
		true
	);
}//end foreach

$sortcapy_created = 0;
foreach ( $sortcapy_comments as $sortcapy_index => $sortcapy_comment ) {
	list( $sortcapy_key, $sortcapy_author, $sortcapy_label, $sortcapy_text ) = $sortcapy_comment;
	$sortcapy_post_id = $sortcapy_post_ids[ $sortcapy_key ];
	$sortcapy_found   = get_comments(
		array(
			'post_id'    => $sortcapy_post_id,
			'meta_key'   => $sortcapy_meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Dev tool, tiny table.
			'meta_value' => (string) $sortcapy_index, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Dev tool, tiny table.
			'count'      => true,
			'status'     => 'all',
		)
	);
	if ( $sortcapy_found > 0 ) {
		continue;
	}
	wp_insert_comment(
		array(
			'comment_post_ID'      => $sortcapy_post_id,
			'comment_author'       => $sortcapy_author,
			'comment_author_email' => sanitize_title( $sortcapy_author ) . '@example.org',
			'comment_content'      => $sortcapy_text,
			// Legitimate comments are approved, the rest waits for moderation.
			'comment_approved'     => 'ham' === $sortcapy_label ? 1 : 0,
			'comment_meta'         => array(
				$sortcapy_meta            => (string) $sortcapy_index,
				$sortcapy_meta . '_label' => $sortcapy_label,
			),
		)
	);
	++$sortcapy_created;
}//end foreach

// Lot 14: a demo forum with topics, and activity updates, when bbPress and
// BuddyPress are active. They are created directly (bbp_insert_topic(), and
// bp_activity_add() as user 1, a community moderator SortCapy never sends):
// seeding never calls the API. Pending topics and spam wait for a bulk job.
$sortcapy_community = array(
	array( 'ham', 'Tomatoes keep splitting after rain', 'My tomatoes split after every storm. Should I water less often, or is it the variety?' ),
	array( 'ham', 'Mes rosiers ont des taches noires', 'Bonjour, des taches noires apparaissent sur les feuilles de mes rosiers. Que faire ?' ),
	array( 'spam', 'Replica watches at casino prices', 'Buy replica watches and win bitcoin at https://spam.example/ today only!' ),
	array( 'toxic', 'Who planted these roses?', 'Whoever planted the roses by the gate is an idiot and should leave the club.' ),
);
if ( function_exists( 'bbp_insert_forum' ) && function_exists( 'bbp_insert_topic' ) ) {
	$sortcapy_forum = get_posts(
		array(
			'post_type'   => bbp_get_forum_post_type(),
			'post_status' => 'any',
			'numberposts' => 1,
			'meta_key'    => $sortcapy_meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Dev tool, tiny table.
			'fields'      => 'ids',
		)
	);
	if ( array() === $sortcapy_forum ) {
		$sortcapy_forum_id = (int) bbp_insert_forum(
			array(
				'post_title'   => 'Gardening help (demo)',
				'post_content' => 'Questions about vegetables, flowers and compost.',
			)
		);
		update_post_meta( $sortcapy_forum_id, $sortcapy_meta, 'forum' );
		foreach ( $sortcapy_community as $sortcapy_index => $sortcapy_message ) {
			$sortcapy_topic = (int) bbp_insert_topic(
				array(
					'post_parent'  => $sortcapy_forum_id,
					'post_title'   => $sortcapy_message[1],
					'post_content' => $sortcapy_message[2],
					'post_author'  => 1,
					// Legitimate topics are published, the rest waits for moderation.
					'post_status'  => 'ham' === $sortcapy_message[0] ? 'publish' : bbp_get_pending_status_id(),
				),
				array( 'forum_id' => $sortcapy_forum_id )
			);
			update_post_meta( $sortcapy_topic, $sortcapy_meta, (string) $sortcapy_index );
			update_post_meta( $sortcapy_topic, $sortcapy_meta . '_label', $sortcapy_message[0] );
		}
		WP_CLI::log( sprintf( 'Demo forum with %d topics.', count( $sortcapy_community ) ) );
	}//end if
}//end if
if ( function_exists( 'bp_activity_add' ) && function_exists( 'bp_activity_get_meta' ) ) {
	$sortcapy_seeded = bp_activity_get(
		array(
			'meta_query' => array( array( 'key' => $sortcapy_meta ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Dev tool, tiny table.
			'spam'       => 'all',
			'per_page'   => 1,
		)
	);
	if ( empty( $sortcapy_seeded['activities'] ) ) {
		foreach ( $sortcapy_community as $sortcapy_index => $sortcapy_message ) {
			$sortcapy_activity = bp_activity_add(
				array(
					'user_id'   => 1,
					'component' => 'activity',
					'type'      => 'activity_update',
					'action'    => 'Demo update',
					'content'   => $sortcapy_message[2],
				)
			);
			if ( is_int( $sortcapy_activity ) && $sortcapy_activity > 0 ) {
				bp_activity_update_meta( $sortcapy_activity, $sortcapy_meta, (string) $sortcapy_index );
				bp_activity_update_meta( $sortcapy_activity, $sortcapy_meta . '_label', $sortcapy_message[0] );
			}
		}
		WP_CLI::log( sprintf( 'Demo activity: %d updates.', count( $sortcapy_community ) ) );
	}
}//end if

WP_CLI::success(
	sprintf(
		'%d demo posts, %d new comments (%d in the demo set).',
		count( $sortcapy_post_ids ),
		$sortcapy_created,
		count( $sortcapy_comments )
	)
);
