<?php
/**
 * Compares decision models on the labelled sets of tools/eval (development
 * tool only, real requests: it spends credit).
 *
 * Usage, on the development site (the keys and account IDs come from the
 * plugin's settings, never from the command line):
 *
 *     npx wp-env run cli --env-cwd=wp-content/plugins/sortcapy wp eval-file tools/eval/compare.php \
 *         models=cloudflare:typesafe/jev-1.14.0,cloudflare:@cf/cloudflare/clef-flash per=1,5 sets=comments,posts out=tools/eval/results.json
 *
 * Positional arguments (`wp eval-file` refuses unknown --options):
 * - models: provider:model pairs, comma-separated (pinned identifiers, as `wp sortcapy provider list` shows them);
 * - per: objects per request, comma-separated (1 to 10, packed as bulk jobs do);
 * - sets: comments and/or posts;
 * - out: JSON file for the full results (optional).
 *
 * States and questions mirror the Comments and Posts Sources with their
 * default settings. For each model it reports accuracy, how many answers
 * reach the default thresholds (0.85 acts alone, under 0.60 waits for a
 * human), wrong answers at or above 0.85, tokens and cost per object, and the
 * latency per request.
 *
 * No strict_types declaration: `wp eval-file` runs this file through eval(),
 * where a declare() statement is a fatal error.
 *
 * @package SortCapy
 */

use SortCapy\Jev\ChoiceAnswer;
use SortCapy\Jev\ChoiceQuestion;
use SortCapy\Jev\Client;
use SortCapy\Jev\JevException;
use SortCapy\Jev\ProviderId;
use SortCapy\Jev\QuestionSet;
use SortCapy\Jev\RequestOptions;
use SortCapy\Jev\Result;
use SortCapy\Jobs\Estimator;
use SortCapy\Jobs\Pack;
use SortCapy\Plugin;
use SortCapy\Settings\Settings;
use SortCapy\Sources\Posts\PostsSource;
use SortCapy\Sources\Registry;
use SortCapy\Sources\Source;

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) ) {
	exit;
}

$sortcapy_eval_args = array(
	'models' => 'openrouter:typesafe/jev-1.14',
	'per'    => '1',
	'sets'   => 'comments,posts',
	'out'    => '',
);
foreach ( (array) ( $args ?? array() ) as $sortcapy_eval_arg ) {
	if ( is_string( $sortcapy_eval_arg ) && 1 === preg_match( '/^(models|per|sets|out)=(.*)$/', $sortcapy_eval_arg, $sortcapy_eval_match ) ) {
		$sortcapy_eval_args[ $sortcapy_eval_match[1] ] = $sortcapy_eval_match[2];
	}
}

$sortcapy_eval_container = Plugin::instance()->container();
$sortcapy_eval_settings  = $sortcapy_eval_container->get( Settings::class );
$sortcapy_eval_client    = $sortcapy_eval_container->get( Client::class );
$sortcapy_eval_comments  = $sortcapy_eval_container->get( Registry::class )->get( 'comments' );
if ( ! $sortcapy_eval_comments instanceof Source ) {
	WP_CLI::error( 'The Comments Source is not registered.' );
}
$sortcapy_eval_dir = __DIR__;
if ( ! is_file( $sortcapy_eval_dir . '/comments.json' ) ) {
	$sortcapy_eval_dir = getcwd() . '/tools/eval';
}

/**
 * Reads a JSON file of the set.
 *
 * @param string $path File.
 * @return array<mixed>
 */
$sortcapy_eval_read = static function ( string $path ): array {
	$data = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
	if ( ! is_array( $data ) ) {
		WP_CLI::error( 'Unreadable set: ' . $path );
	}
	return $data;
};

// The two sets: states, expected labels and questions, as the Sources build them.
$sortcapy_eval_sets = array();

$sortcapy_eval_states = array();
$sortcapy_eval_labels = array();
foreach ( $sortcapy_eval_read( $sortcapy_eval_dir . '/comments.json' ) as $sortcapy_eval_item ) {
	$sortcapy_eval_states[] = array(
		'type'          => 'comment',
		'is_reply'      => false,
		'site_language' => 'en-US',
		'post_type'     => 'post',
		'post_title'    => $sortcapy_eval_item['post'],
		'link_count'    => (int) preg_match_all( '#https?://|www\.#i', $sortcapy_eval_item['text'] ),
		'text'          => $sortcapy_eval_item['text'],
	);
	$sortcapy_eval_labels[] = $sortcapy_eval_item['label'];
}
$sortcapy_eval_sets['comments'] = array( $sortcapy_eval_states, $sortcapy_eval_labels, $sortcapy_eval_comments->questions( $sortcapy_eval_comments->default_settings() ) );

$sortcapy_eval_posts    = $sortcapy_eval_read( $sortcapy_eval_dir . '/posts.json' );
$sortcapy_eval_criteria = $sortcapy_eval_posts['categories'] + array( PostsSource::NONE => 'None of the other options fits this content.' );
$sortcapy_eval_states   = array();
$sortcapy_eval_labels   = array();
foreach ( $sortcapy_eval_posts['posts'] as $sortcapy_eval_item ) {
	$sortcapy_eval_states[] = array(
		'type'          => 'post',
		'post_type'     => 'post',
		'site_language' => 'en-US',
		'title'         => $sortcapy_eval_item['title'],
		'text'          => $sortcapy_eval_item['text'],
	);
	$sortcapy_eval_labels[] = $sortcapy_eval_item['label'];
}
$sortcapy_eval_sets['posts'] = array( $sortcapy_eval_states, $sortcapy_eval_labels, new QuestionSet( array( Source::QUESTION => new ChoiceQuestion( 'Choose the term that best describes this content published on a website.', $sortcapy_eval_criteria ) ) ) );

$sortcapy_eval_options = new RequestOptions( timeout: 30.0, budget: 90.0, max_retries: 2, respect_breaker: false );
$sortcapy_eval_report  = array();

foreach ( array_filter( explode( ',', $sortcapy_eval_args['models'] ) ) as $sortcapy_eval_pair ) {
	list( $sortcapy_eval_provider, $sortcapy_eval_model ) = array_pad( explode( ':', $sortcapy_eval_pair, 2 ), 2, '' );
	$sortcapy_eval_id                                     = ProviderId::tryFrom( $sortcapy_eval_provider );
	if ( null === $sortcapy_eval_id ) {
		WP_CLI::error( 'Unknown provider: ' . $sortcapy_eval_provider );
	}
	try {
		$sortcapy_eval_connection = $sortcapy_eval_settings->connection( $sortcapy_eval_id, $sortcapy_eval_model );
	} catch ( JevException $sortcapy_eval_error ) {
		WP_CLI::error( $sortcapy_eval_error->user_message() );
	} catch ( InvalidArgumentException $sortcapy_eval_error ) {
		WP_CLI::error( $sortcapy_eval_error->getMessage() );
	}
	$sortcapy_eval_price = $sortcapy_eval_settings->price( $sortcapy_eval_id, $sortcapy_eval_model );

	foreach ( array_filter( explode( ',', $sortcapy_eval_args['sets'] ) ) as $sortcapy_eval_set ) {
		if ( ! isset( $sortcapy_eval_sets[ $sortcapy_eval_set ] ) ) {
			WP_CLI::error( 'Unknown set: ' . $sortcapy_eval_set );
		}
		list( $sortcapy_eval_states, $sortcapy_eval_labels, $sortcapy_eval_questions ) = $sortcapy_eval_sets[ $sortcapy_eval_set ];

		foreach ( array_map( 'intval', explode( ',', $sortcapy_eval_args['per'] ) ) as $sortcapy_eval_per ) {
			$sortcapy_eval_per     = max( 1, min( Pack::MAX_ITEMS, $sortcapy_eval_per ) );
			$sortcapy_eval_items   = array();
			$sortcapy_eval_latency = array();
			$sortcapy_eval_served  = array();
			$sortcapy_eval_index   = 0;

			foreach ( Estimator::groups( $sortcapy_eval_states, $sortcapy_eval_per, Pack::max_bytes( $sortcapy_eval_connection->model_profile ) ) as $sortcapy_eval_group ) {
				$sortcapy_eval_size  = count( $sortcapy_eval_group );
				$sortcapy_eval_start = microtime( true );
				try {
					if ( 1 === $sortcapy_eval_size ) {
						$sortcapy_eval_results = array( $sortcapy_eval_client->system_one( $sortcapy_eval_connection, $sortcapy_eval_group[0], $sortcapy_eval_questions, $sortcapy_eval_options ) );
					} else {
						$sortcapy_eval_packed  = $sortcapy_eval_client->system_one( $sortcapy_eval_connection, Pack::state( $sortcapy_eval_group ), Pack::questions( $sortcapy_eval_questions, $sortcapy_eval_size ), $sortcapy_eval_options );
						$sortcapy_eval_results = Pack::split( $sortcapy_eval_packed, $sortcapy_eval_questions, $sortcapy_eval_size );
					}
					$sortcapy_eval_error = '';
				} catch ( JevException $sortcapy_eval_exception ) {
					$sortcapy_eval_results = array_fill( 0, $sortcapy_eval_size, null );
					$sortcapy_eval_error   = $sortcapy_eval_exception->getMessage();
				}
				$sortcapy_eval_latency[] = (int) round( ( microtime( true ) - $sortcapy_eval_start ) * 1000 );

				foreach ( $sortcapy_eval_results as $sortcapy_eval_result ) {
					$sortcapy_eval_answer = $sortcapy_eval_result instanceof Result ? $sortcapy_eval_result->answer( Source::QUESTION ) : null;
					if ( $sortcapy_eval_result instanceof Result ) {
						$sortcapy_eval_served[ $sortcapy_eval_result->model ] = true;
					}
					$sortcapy_eval_items[] = array(
						'index'      => $sortcapy_eval_index,
						'expected'   => $sortcapy_eval_labels[ $sortcapy_eval_index ],
						'choice'     => $sortcapy_eval_answer instanceof ChoiceAnswer ? $sortcapy_eval_answer->choice : null,
						'confidence' => $sortcapy_eval_answer instanceof ChoiceAnswer ? round( $sortcapy_eval_answer->confidence(), 4 ) : null,
						'tokens'     => $sortcapy_eval_result instanceof Result ? $sortcapy_eval_result->usage->input_tokens : 0,
						'error'      => $sortcapy_eval_answer instanceof ChoiceAnswer ? '' : ( '' === $sortcapy_eval_error ? 'missing answer' : $sortcapy_eval_error ),
					);
					++$sortcapy_eval_index;
				}
			}//end foreach

			$sortcapy_eval_ok       = array_filter( $sortcapy_eval_items, static fn ( array $item ): bool => null !== $item['choice'] );
			$sortcapy_eval_right    = array_filter( $sortcapy_eval_ok, static fn ( array $item ): bool => $item['choice'] === $item['expected'] );
			$sortcapy_eval_count    = max( 1, count( $sortcapy_eval_ok ) );
			$sortcapy_eval_tokens   = array_sum( array_column( $sortcapy_eval_items, 'tokens' ) ) / max( 1, count( $sortcapy_eval_items ) );
			$sortcapy_eval_summary  = array(
				'provider'          => $sortcapy_eval_provider,
				'model'             => $sortcapy_eval_model,
				'served'            => array_keys( $sortcapy_eval_served ),
				'set'               => $sortcapy_eval_set,
				'per_request'       => $sortcapy_eval_per,
				'items'             => count( $sortcapy_eval_items ),
				'errors'            => count( $sortcapy_eval_items ) - count( $sortcapy_eval_ok ),
				'correct'           => count( $sortcapy_eval_right ),
				'accuracy'          => round( count( $sortcapy_eval_right ) / $sortcapy_eval_count, 4 ),
				'mean_confidence'   => round( array_sum( array_column( $sortcapy_eval_ok, 'confidence' ) ) / $sortcapy_eval_count, 4 ),
				'auto'              => count( array_filter( $sortcapy_eval_ok, static fn ( array $item ): bool => $item['confidence'] >= 0.85 ) ),
				'auto_wrong'        => count( array_filter( $sortcapy_eval_ok, static fn ( array $item ): bool => $item['confidence'] >= 0.85 && $item['choice'] !== $item['expected'] ) ),
				'held'              => count( array_filter( $sortcapy_eval_ok, static fn ( array $item ): bool => $item['confidence'] < 0.6 ) ),
				'tokens_per_item'   => round( $sortcapy_eval_tokens, 1 ),
				'cost_per_1000_usd' => round( $sortcapy_eval_tokens * $sortcapy_eval_price / 1e6 * 1000, 6 ),
				'price'             => $sortcapy_eval_price,
				'requests'          => count( $sortcapy_eval_latency ),
				'latency_ms_median' => (int) ( count( $sortcapy_eval_latency ) > 0 ? ( static function ( array $values ): float {
					sort( $values );
					return (float) $values[ intdiv( count( $values ), 2 ) ];
				} )( $sortcapy_eval_latency ) : 0 ),
				'mistakes'          => array_values(
					array_map(
						static fn ( array $item ): array => array( $item['index'], $item['expected'], $item['choice'], $item['confidence'], $item['error'] ),
						array_filter( $sortcapy_eval_items, static fn ( array $item ): bool => $item['choice'] !== $item['expected'] )
					)
				),
				'answers'           => $sortcapy_eval_items,
			);
			$sortcapy_eval_report[] = $sortcapy_eval_summary;

			WP_CLI::log(
				sprintf(
					'| %s | %s | %d | %d/%d | %.3f | %d (%d wrong) | %d | %.0f | $%.4f | %d ms |',
					$sortcapy_eval_model,
					$sortcapy_eval_set,
					$sortcapy_eval_per,
					$sortcapy_eval_summary['correct'],
					$sortcapy_eval_summary['items'],
					$sortcapy_eval_summary['mean_confidence'],
					$sortcapy_eval_summary['auto'],
					$sortcapy_eval_summary['auto_wrong'],
					$sortcapy_eval_summary['held'],
					$sortcapy_eval_summary['tokens_per_item'],
					$sortcapy_eval_summary['cost_per_1000_usd'],
					$sortcapy_eval_summary['latency_ms_median']
				)
			);
		}//end foreach
	}//end foreach
}//end foreach

if ( '' !== $sortcapy_eval_args['out'] ) {
	file_put_contents( $sortcapy_eval_args['out'], (string) wp_json_encode( $sortcapy_eval_report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local report.
	WP_CLI::log( 'Full results: ' . $sortcapy_eval_args['out'] );
}
WP_CLI::success( 'Columns: model | set | per request | correct | mean confidence | at or above 0.85 (wrong) | under 0.60 | input tokens per object | cost per 1,000 objects | median latency per request.' );
