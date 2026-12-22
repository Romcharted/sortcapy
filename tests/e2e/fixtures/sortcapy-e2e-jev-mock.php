<?php
/**
 * Plugin Name: SortCapy E2E Jev mock
 * Description: Test environment only (mapped by .wp-env.test.json). Answers every Jev request with a scripted response, so that no E2E test ever reaches a real provider or needs a real key. Keys starting with "sk-e2e-valid", "vck-e2e-valid" or "cf-e2e-valid" succeed, "sk-e2e-ratelimit" gets a 429, "sk-e2e-down" gets a 503 (provider outage), "sk-e2e-nocredit" gets a 402 (no credit left), anything else gets a 401; Google AI Studio takes keys starting with "AIza-e2e-valid" in x-goog-api-key and answers in its own shape; Gemini Decision answers "ham" at 0.8 to a text holding "sortcapy-e2e-shadow-differs"; images are read in each provider's shape, a URL instead of base64 data gets a 400, and a request with an image whose text holds "sortcapy-e2e-photo" is "spam". Choice questions are answered from keywords of the state's text (spam, aggressive, "sortcapy-e2e-unsure"); registrations are "bot" for disposable domains such as mailinator.com, "bot" at 0.7 for "sortcapy-e2e-suspicious", otherwise "legit"; posts get the first term whose name appears in the title or the text, otherwise "none". A question "i{n}_{k}" about a list of items (bulk jobs) is answered from items[n-1]. Noul questions get 0.97. Cloudflare (api.cloudflare.com) gets its own shapes: Jev's body wrapped in "input", answers in the REST envelope {result, success, errors} without cost, errors as {errors: [{code, message}]}. The sortcapy_e2e_constant cookie defines SORTCAPY_VERCEL_API_KEY, as wp-config.php would; the sortcapy_e2e_locale=fr_FR cookie switches the locale to French.
 * License: GPL-2.0-or-later
 *
 * @package SortCapy
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// PHPUnit runs on the same site and scripts its own responses. DIR_TESTDATA is
// defined by the WordPress test bootstrap only (WP_TESTS_DOMAIN is not a good
// signal: wp-env defines it in the test site's wp-config.php).
if ( defined( 'DIR_TESTDATA' ) ) {
	return;
}

// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- Read-only test switch.
if ( isset( $_COOKIE['sortcapy_e2e_constant'] ) && ! defined( 'SORTCAPY_VERCEL_API_KEY' ) ) {
	define( 'SORTCAPY_VERCEL_API_KEY', 'vck-e2e-valid-constant-key-from-wp-config' );
}

// The sortcapy_e2e_wp_register cookie keeps wp-login.php's registration form:
// BuddyPress redirects it to its own registration page whenever
// registrations are open (bp_core_wpsignup_redirect() on bp_init).
// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- Read-only test switch.
if ( isset( $_COOKIE['sortcapy_e2e_wp_register'] ) ) {
	add_action(
		'plugins_loaded',
		static function (): void {
			remove_action( 'bp_init', 'bp_core_wpsignup_redirect' );
		},
		99
	);
}

// The sortcapy_e2e_locale cookie switches the locale (fr_FR only), as a user
// language would, without installing WordPress' own language pack: SortCapy's
// screens are then in French, the rest of wp-admin stays in English.
// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- Read-only test switch, compared with a fixed value.
if ( isset( $_COOKIE['sortcapy_e2e_locale'] ) && 'fr_FR' === $_COOKIE['sortcapy_e2e_locale'] ) {
	add_filter( 'determine_locale', static fn () => 'fr_FR', 99 );
	add_filter( 'locale', static fn () => 'fr_FR', 99 );
}

add_filter(
	'pre_http_request',
	static function ( $preempt, array $args, string $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! in_array( $host, array( 'openrouter.ai', 'api.typesafe.ai', 'ai-gateway.vercel.sh', 'api.cloudflare.com', 'generativelanguage.googleapis.com' ), true ) ) {
			return $preempt;
		}

		$authorization = (string) ( $args['headers']['Authorization'] ?? '' );
		$body          = json_decode( (string) ( $args['body'] ?? '' ), true );
		$cloudflare    = 'api.cloudflare.com' === $host;
		// Google's Decisions API: the key in x-goog-api-key, the
		// state as text in `input` (a JSON state serialised), no model nor cost
		// in the answer. Keys starting with "AIza-e2e-valid" succeed.
		$google = 'generativelanguage.googleapis.com' === $host;
		if ( $google ) {
			$authorization = 'Bearer ' . (string) ( $args['headers']['x-goog-api-key'] ?? '' );
			if ( is_array( $body ) && isset( $body['input'] ) && is_string( $body['input'] ) ) {
				$decoded       = json_decode( $body['input'], true );
				$body['state'] = is_array( $decoded ) ? $decoded : $body['input'];
			}
			if ( ! str_starts_with( $authorization, 'Bearer AIza-e2e-valid' ) ) {
				return array(
					'headers'  => array(),
					'body'     => (string) wp_json_encode(
						array(
							'error' => array(
								'code'    => 'authentication',
								'message' => 'API key not valid. Please pass a valid API key.',
							),
						)
					),
					'response' => array(
						'code'    => 401,
						'message' => get_status_header_desc( 401 ),
					),
					'cookies'  => array(),
					'filename' => null,
				);
			}
			$authorization = 'Bearer sk-e2e-valid';
		}
		// Jev on Cloudflare's universal endpoint: {model, input: {state, questions}}.
		if ( $cloudflare && is_array( $body ) && isset( $body['input'] ) && is_array( $body['input'] ) ) {
			$body = array( 'model' => $body['model'] ?? 'unknown' ) + $body['input'];
		}

		// Images, in each provider's shape. Google's blocks and
		// OpenRouter's state array become the text state again; only base64
		// data URLs are read (a URL gets a 400, as the providers answer).
		$images = array();
		if ( is_array( $body ) && isset( $body['input'] ) && is_array( $body['input'] ) && array_is_list( $body['input'] ) ) {
			foreach ( $body['input'] as $block ) {
				if ( 'text' === ( $block['type'] ?? '' ) ) {
					$decoded       = json_decode( (string) $block['text'], true );
					$body['state'] = is_array( $decoded ) ? $decoded : $block['text'];
				} elseif ( 'image' === ( $block['type'] ?? '' ) ) {
					$images[] = 'data:' . (string) ( $block['mime_type'] ?? '' ) . ';base64,' . (string) ( $block['data'] ?? '' );
				}
			}
		}
		if ( is_array( $body ) && isset( $body['state'] ) && is_array( $body['state'] ) && array_is_list( $body['state'] ) && is_string( $body['state'][0] ?? null ) ) {
			$parts         = $body['state'];
			$decoded       = json_decode( (string) array_shift( $parts ), true );
			$body['state'] = is_array( $decoded ) ? $decoded : array();
			foreach ( $parts as $part ) {
				$images[] = (string) ( $part['image_url']['url'] ?? '' );
			}
		}
		if ( is_array( $body ) && isset( $body['images'] ) && is_array( $body['images'] ) ) {
			$images = array_merge( $images, array_map( 'strval', $body['images'] ) );
		}
		if ( array() !== $images ) {
			foreach ( $images as $image ) {
				if ( ! str_starts_with( $image, 'data:image/' ) ) {
					return array(
						'headers'  => array(),
						'body'     => (string) wp_json_encode( array( 'error' => array( 'message' => 'Images must be base64 data URLs.' ) ) ),
						'response' => array(
							'code'    => 400,
							'message' => 'Bad Request',
						),
						'cookies'  => array(),
						'filename' => null,
					);
				}
			}
			// What the last request with images carried, for the E2E checks.
			update_option(
				'sortcapy_e2e_last_images',
				array(
					'host'   => $host,
					'model'  => is_array( $body ) ? (string) ( $body['model'] ?? '' ) : '',
					'count'  => count( $images ),
					'bytes'  => array_sum( array_map( 'strlen', $images ) ),
					'is_url' => false,
				),
				false
			);
		}
		$model     = is_array( $body ) && isset( $body['model'] ) ? (string) $body['model'] : 'unknown';
		$questions = is_array( $body ) && isset( $body['questions'] ) && is_array( $body['questions'] ) ? $body['questions'] : array();
		$text      = is_array( $body ) && isset( $body['state']['text'] ) && is_string( $body['state']['text'] ) ? $body['state']['text'] : '';

		$respond = static function ( int $code, array $data, array $headers = array() ): array {
			return array(
				'headers'  => $headers,
				'body'     => (string) wp_json_encode( $data ),
				'response' => array(
					'code'    => $code,
					'message' => get_status_header_desc( $code ),
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};

		if ( str_starts_with( $authorization, 'Bearer sk-e2e-ratelimit' ) ) {
			return $respond(
				429,
				array(
					'error' => array(
						'code'    => 429,
						'message' => 'Rate limit exceeded',
					),
				)
			);
		}

		// An account without credit, refused on every request.
		if ( str_starts_with( $authorization, 'Bearer sk-e2e-nocredit' ) ) {
			return $respond(
				402,
				array(
					'error' => array(
						'code'    => 402,
						'message' => 'Insufficient credits. Add more using https://openrouter.ai/settings/credits',
					),
				)
			);
		}

		if ( str_starts_with( $authorization, 'Bearer sk-e2e-down' ) ) {
			return $respond(
				503,
				array(
					'error' => array(
						'code'    => 503,
						'message' => 'Service temporarily unavailable',
					),
				)
			);
		}

		if ( $cloudflare && ! str_starts_with( $authorization, 'Bearer cf-e2e-valid' ) ) {
			return $respond(
				401,
				array(
					'result'   => null,
					'success'  => false,
					'errors'   => array(
						array(
							'code'    => 10000,
							'message' => 'Authentication error',
						),
					),
					'messages' => array(),
				)
			);
		}

		if ( ! $cloudflare && ! str_starts_with( $authorization, 'Bearer sk-e2e-valid' ) && ! str_starts_with( $authorization, 'Bearer vck-e2e-valid' ) ) {
			return $respond(
				401,
				array(
					'error' => array(
						'code'    => 401,
						'message' => 'User not found.',
					),
				)
			);
		}

		$answers = array();
		foreach ( $questions as $id => $question ) {
			if ( is_array( $question ) && 'choice' === ( $question['type'] ?? '' ) ) {
				$criteria = (array) ( $question['criteria'] ?? array() );
				$labels   = array_keys( $criteria );
				$choice   = 'ham';
				$score    = 0.95;
				$state    = is_array( $body ) && is_array( $body['state'] ?? null ) ? $body['state'] : array();
				// Several items in one request (bulk jobs): question "i3_0" is
				// about items[2], plus the fields every item shares.
				if ( isset( $state['items'] ) && is_array( $state['items'] ) && 1 === preg_match( '/^i(\d+)_/', (string) $id, $match ) ) {
					$item  = $state['items'][ (int) $match[1] - 1 ] ?? array();
					$state = ( is_array( $item ) ? $item : array() ) + array_diff_key( $state, array( 'items' => true ) );
					$text  = is_string( $state['text'] ?? null ) ? $state['text'] : '';
				}
				$all_text = strtolower( (string) wp_json_encode( $state ) );
				if ( in_array( 'bot', $labels, true ) ) {
					// Registrations: the username, e-mail domain and website host.
					$choice = 'legit';
					if ( 1 === preg_match( '/mailinator|tempmail|guerrilla|casino|viagra|seo-?links|xxbot/', $all_text ) ) {
						$choice = 'bot';
						$score  = 0.96;
					} elseif ( str_contains( $all_text, 'sortcapy-e2e-suspicious' ) ) {
						// Suggested band: held for approval.
						$choice = 'bot';
						$score  = 0.7;
					} elseif ( str_contains( $all_text, 'sortcapy-e2e-unsure' ) ) {
						$score = 0.4;
					}
				} elseif ( in_array( 'normal', $labels, true ) && in_array( 'suspicious', $labels, true ) ) {
					// Orders: a throwaway e-mail domain or countries that differ.
					$choice = 'normal';
					$score  = 0.95;
					if ( 'disposable' === ( $state['email_domain'] ?? '' ) || false === ( $state['countries_match'] ?? null ) ) {
						$choice = 'suspicious';
						$score  = 0.94;
					}
				} elseif ( in_array( 'none', $labels, true ) ) {
					// Posts: the first term whose name appears in the title or the text.
					$choice  = 'none';
					$score   = 0.9;
					$content = strtolower( ( is_string( $state['title'] ?? null ) ? $state['title'] : '' ) . ' ' . $text );
					foreach ( $criteria as $label => $description ) {
						$name = (string) strstr( (string) $description, ':', true );
						// A child term ("Parent › Child"): its own name.
						$path = explode( '›', $name );
						$name = strtolower( trim( (string) end( $path ) ) );
						if ( 'none' !== $label && '' !== $name && str_contains( $content, $name ) ) {
							$choice = (string) $label;
							$score  = 0.93;
							break;
						}
					}
					if ( str_contains( $content, 'sortcapy-e2e-unsure' ) ) {
						$score = 0.4;
					}
				} elseif ( in_array( 'quote', $labels, true ) ) {
					// Form messages: the fields, personal ones already "[provided]".
					$choice = 'other';
					$score  = 0.9;
					if ( 1 === preg_match( '/backlink|bitcoin|casino|seo offer/', $all_text ) ) {
						$choice = 'spam';
						$score  = 0.97;
					} elseif ( str_contains( $all_text, 'sortcapy-e2e-unsure' ) ) {
						$score = 0.4;
					} elseif ( 1 === preg_match( '/price|quote|devis/', $all_text ) ) {
						$choice = 'quote';
						$score  = 0.95;
					} elseif ( 1 === preg_match( '/help|problem|broken/', $all_text ) ) {
						$choice = 'support';
						$score  = 0.93;
					}
				} elseif ( 1 === preg_match( '/backlink|bitcoin|btc|viagra|cialis|gagnez|replica|casino/i', $text ) ) {
					$choice = 'spam';
					$score  = 0.97;
				} elseif ( 1 === preg_match( '/idiot|incompetent|incapable|stupid|useless/i', $text ) ) {
					$choice = 'toxic';
					$score  = 0.93;
				} elseif ( str_contains( $text, 'sortcapy-e2e-unsure' ) ) {
					$score = 0.4;
				}
				// Shadow model: Gemini Decision disagrees about a marked text, so
				// the shadow model comparison has a disagreement to show.
				if ( str_contains( $model, 'gemini' ) && str_contains( $text, 'sortcapy-e2e-shadow-differs' ) ) {
					$choice = 'ham';
					$score  = 0.8;
				}
				// Images: the photo of a marked review is spam, which only a
				// model that received the image can see.
				if ( array() !== $images && str_contains( $text, 'sortcapy-e2e-photo' ) ) {
					$choice = 'spam';
					$score  = 0.97;
				}
				if ( ! in_array( $choice, $labels, true ) ) {
					$choice = (string) ( $labels[0] ?? 'ham' );
				}
				$probabilities = array();
				foreach ( $labels as $label ) {
					$probabilities[ $label ] = $label === $choice ? $score : round( ( 1 - $score ) / max( 1, count( $labels ) - 1 ), 4 );
				}
				$answers[ $id ] = array(
					'type'          => 'choice',
					'choice'        => $choice,
					'confidence'    => $score,
					'probabilities' => $probabilities,
				);
				continue;
			}
			// Labels: yes when the customer's note of an
			// order, or the fields of a form message, and the label's
			// sentence share a theme.
			if ( str_starts_with( (string) $id, 'flag_' ) && is_array( $question ) ) {
				$state    = is_array( $body ) && is_array( $body['state'] ?? null ) ? $body['state'] : array();
				$fields   = is_array( $state['fields'] ?? null ) ? implode( ' ', array_filter( $state['fields'], 'is_string' ) ) : '';
				$note     = strtolower( is_string( $state['customer_note'] ?? null ) ? $state['customer_note'] : $fields );
				$sentence = strtolower( is_string( $question['instructions'] ?? null ) ? $question['instructions'] : '' );
				$yes      = false;
				foreach ( array( '/gift/', '/urgent|fast|hurry|asap/', '/company|invoice|vat/', '/instruction|leave|door|ring/' ) as $theme ) {
					$yes = $yes || ( 1 === preg_match( $theme, $note ) && 1 === preg_match( $theme, $sentence ) );
				}
				$answers[ $id ] = array(
					'type' => 'noul',
					'noul' => $yes ? 0.94 : 0.04,
				);
				continue;
			}
			$answers[ $id ] = array(
				'type' => 'noul',
				'noul' => 0.97,
			);
		}

		$tokens = 120 + intdiv( strlen( (string) wp_json_encode( is_array( $body ) ? ( $body['state'] ?? '' ) : '' ) ), 4 );

		if ( $google ) {
			return $respond(
				200,
				array(
					'answers' => $answers,
					'usage'   => array(
						'total_input_tokens'       => $tokens,
						'input_tokens_by_modality' => array(
							array(
								'modality' => 'text',
								'tokens'   => $tokens,
							),
						),
						'total_output_tokens'      => 0,
						'total_tokens'             => $tokens,
					),
				)
			);
		}

		if ( $cloudflare ) {
			// No cost: SortCapy prices the tokens with the model's price.
			return $respond(
				200,
				array(
					'result'   => array(
						'model'   => 'typesafe/jev-1.14.0' === $model ? 'jev-1.14.0' : $model,
						'answers' => $answers,
						'usage'   => array(
							'input_tokens'  => $tokens,
							'output_tokens' => 21,
						),
					),
					'success'  => true,
					'errors'   => array(),
					'messages' => array(),
				)
			);
		}

		// OpenRouter names the dated snapshot that answered.
		$snapshots = array(
			'typesafe/jev-1.16'        => '-20261216',
			'google/gemini-decision-2' => '-20261215',
			'google/gemini-decision-1' => '-20261111',
		);

		return $respond(
			200,
			array(
				'model'   => 'openrouter.ai' === $host ? $model . ( $snapshots[ $model ] ?? '-20261014' ) : $model,
				'answers' => $answers,
				// Billed by length, like the real model: the bulk estimate
				// has something to measure (0.042 USD per million tokens).
				'usage'   => array(
					'input_tokens'  => $tokens,
					'output_tokens' => 21,
					'cost'          => round( $tokens * 0.042 / 1e6, 12 ),
				),
			)
		);
	},
	1,
	3
);
