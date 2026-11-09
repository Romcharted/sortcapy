<?php
/**
 * Plugin Name: SortCapy E2E OpenAI mock
 * Description: Test environment only (mapped by .wp-env.test.json). Answers the requests of the "AI Provider for OpenAI" plugin (the WordPress AI connector, lot 18) without reaching api.openai.com. Keys starting with "sk-e2e-openai-valid" succeed, any other gets a 401. GET /v1/models lists one text model; POST /v1/responses answers the JSON schema SortCapy sends: the "spam" option when the item mentions spam or backlinks, otherwise the first option, with a declared confidence of 0.97.
 * License: GPL-2.0-or-later
 *
 * @package SortCapy
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// PHPUnit runs on the same site and has its own fake provider.
if ( defined( 'DIR_TESTDATA' ) ) {
	return;
}

add_filter(
	'pre_http_request',
	static function ( $preempt, array $args, string $url ) {
		if ( 'api.openai.com' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
			return $preempt;
		}
		$reply = static fn ( int $status, array $body ): array => array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => (string) wp_json_encode( $body ),
			'response' => array(
				'code'    => $status,
				'message' => 200 === $status ? 'OK' : 'Error',
			),
			'cookies'  => array(),
			'filename' => null,
		);

		$headers       = array_change_key_case( (array) ( $args['headers'] ?? array() ) );
		$authorization = (string) ( $headers['authorization'] ?? '' );
		if ( ! str_starts_with( $authorization, 'Bearer sk-e2e-openai-valid' ) ) {
			return $reply(
				401,
				array(
					'error' => array(
						'message' => 'Incorrect API key provided.',
						'type'    => 'invalid_request_error',
					),
				)
			);
		}

		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( str_ends_with( $path, '/models' ) ) {
			return $reply(
				200,
				array(
					'object' => 'list',
					'data'   => array(
						array(
							'id'       => 'gpt-4.1-mini',
							'object'   => 'model',
							'created'  => 1744243200,
							'owned_by' => 'system',
						),
					),
				)
			);
		}

		$body   = json_decode( (string) ( $args['body'] ?? '' ), true );
		$body   = is_array( $body ) ? $body : array();
		$schema = $body['text']['format']['schema'] ?? array();
		$input  = strtolower( (string) wp_json_encode( $body['input'] ?? array() ) );
		$spammy = str_contains( $input, 'spam' ) || str_contains( $input, 'backlinks' );

		$answer = array();
		foreach ( (array) ( $schema['properties'] ?? array() ) as $id => $property ) {
			$fields = (array) ( $property['properties'] ?? array() );
			if ( isset( $fields['choice']['enum'] ) && is_array( $fields['choice']['enum'] ) ) {
				$options       = array_values( $fields['choice']['enum'] );
				$answer[ $id ] = array(
					'choice'     => $spammy && in_array( 'spam', $options, true ) ? 'spam' : $options[0],
					'confidence' => 0.97,
				);
			} elseif ( isset( $fields['level'] ) ) {
				$answer[ $id ] = array(
					'level'      => 0,
					'confidence' => 0.97,
				);
			} else {
				$answer[ $id ] = array( 'yes_probability' => 0.1 );
			}
		}

		return $reply(
			200,
			array(
				'id'     => 'resp_e2e_' . wp_generate_password( 8, false ),
				'object' => 'response',
				'status' => 'completed',
				'model'  => 'gpt-4.1-mini',
				'output' => array(
					array(
						'type'    => 'message',
						'id'      => 'msg_e2e',
						'status'  => 'completed',
						'role'    => 'assistant',
						'content' => array(
							array(
								'type'        => 'output_text',
								'text'        => (string) wp_json_encode( (object) $answer ),
								'annotations' => array(),
							),
						),
					),
				),
				'usage'  => array(
					'input_tokens'  => 120,
					'output_tokens' => 18,
					'total_tokens'  => 138,
				),
			)
		);
	},
	10,
	3
);
