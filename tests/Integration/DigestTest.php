<?php
/**
 * The weekly summary e-mail.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use SortCapy\Capabilities;
use SortCapy\Db\Schema;
use SortCapy\Digest\DigestScheduler;
use SortCapy\Digest\DigestStore;
use SortCapy\Digest\Unsubscribe;
use SortCapy\Digest\WeeklyFigures;
use SortCapy\Digest\WeeklySummary;
use SortCapy\Jev\ProviderId;
use SortCapy\Plugin;
use SortCapy\Rest\DigestController;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\Settings;
use SortCapy\Stats\DailyRollup;
use SortCapy\Tests\Integration\Support\SourceTestCase;
use WP_REST_Request;
use WPDieException;

require_once __DIR__ . '/Support/SourceTestCase.php';

// phpcs:disable WordPress.DB -- Fixtures in the plugin's own tables.

/**
 * A known week in Paris: Monday 9 to Sunday 15 November 2026, sent on Monday
 * 16 at 8:00 (07:00 UTC).
 *
 * @covers \SortCapy\Digest\WeeklySummary
 * @covers \SortCapy\Digest\WeeklyFigures
 * @covers \SortCapy\Digest\DigestStore
 * @covers \SortCapy\Digest\DigestScheduler
 * @covers \SortCapy\Digest\Unsubscribe
 * @covers \SortCapy\Digest\Problems
 * @covers \SortCapy\Rest\DigestController
 */
final class DigestTest extends SourceTestCase {

	/**
	 * Personal data that must never reach the e-mail.
	 */
	private const SECRET_TEXT   = 'Zyxwv unique comment text about blue llamas';
	private const SECRET_NAME   = 'Quentin Zebulon-Quux';
	private const SECRET_EMAIL  = 'zebulon.quux@private-person.example';
	private const SECRET_IP     = '203.0.113.77';
	private const ADMIN_ADDRESS = 'ada@example.org';

	private int $admin;

	private int $other_admin;

	/**
	 * Why wp_mail() failed, if it did.
	 *
	 * @var list<string>
	 */
	private array $mail_errors = array();

	public function set_up(): void {
		parent::set_up();
		global $wpdb, $wp_rest_server;
		// Other tests take the capabilities away from the roles.
		( new Capabilities() )->grant_to_administrators();
		// A REST server with this test's controllers (and clock).
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		update_option( 'timezone_string', 'Europe/Paris' );
		update_option( 'blogname', 'Llama Shop' );
		delete_option( DailyRollup::OPTION );
		delete_option( DigestStore::OPTION );
		delete_option( DigestStore::LAST_OPTION );
		$wpdb->query( 'DELETE FROM ' . Schema::decisions_table() );
		$wpdb->query( 'DELETE FROM ' . Schema::feedback_table() );
		$wpdb->query( 'DELETE FROM ' . Schema::stats_daily_table() );
		reset_phpmailer_instance();
		// The test site's default sender (wordpress@localhost) is not a valid address.
		add_filter( 'wp_mail_from', static fn (): string => 'site-robot@example.org' );
		add_action(
			'wp_mail_failed',
			function ( $error ): void {
				$this->mail_errors[] = $error instanceof \WP_Error ? $error->get_error_message() : 'unknown';
			}
		);

		$this->admin       = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_email' => self::ADMIN_ADDRESS,
			)
		);
		$this->other_admin = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_email' => 'grace@example.org',
				'locale'     => 'fr_FR',
			)
		);

		// Monday 16 November 2026, 8:00:30 in Paris.
		$this->clock->time = (float) $this->paris( '2026-11-16 08:00:30' );
		$this->seed();
	}

	public function tear_down(): void {
		delete_option( DigestStore::OPTION );
		delete_option( DigestStore::LAST_OPTION );
		update_option( 'timezone_string', '' );
		unset( $_REQUEST['user'], $_REQUEST['token'], $_SERVER['REQUEST_METHOD'] );
		reset_phpmailer_instance();
		parent::tear_down();
	}

	/**
	 * Unix time of a wall-clock time in Paris.
	 *
	 * @param string $local Local date and time.
	 */
	private function paris( string $local ): int {
		return ( new DateTimeImmutable( $local, new DateTimeZone( 'Europe/Paris' ) ) )->getTimestamp();
	}

	/**
	 * Decisions of the week, of the week before and of today, and feedback.
	 */
	private function seed(): void {
		global $wpdb;
		$comment = wp_insert_comment(
			array(
				'comment_post_ID'      => $this->post_id,
				'comment_content'      => self::SECRET_TEXT,
				'comment_author'       => self::SECRET_NAME,
				'comment_author_email' => self::SECRET_EMAIL,
				'comment_author_IP'    => self::SECRET_IP,
				'comment_approved'     => '0',
			)
		);

		// local time => status, label, cost.
		$rows = array(
			// Monday 9, 00:30 in Paris is still Sunday 8 in UTC: in the week.
			'2026-11-09 00:30' => array( 'auto', 'spam', 1000 ),
			'2026-11-10 12:00' => array( 'auto', 'spam', 1000 ),
			'2026-11-12 12:00' => array( 'auto', 'spam', 1000 ),
			'2026-11-13 12:00' => array( 'auto', 'ham', 1000 ),
			'2026-11-14 12:00' => array( 'suggested', 'spam', 1000 ),
			'2026-11-15 23:30' => array( 'pending_review', 'ham', 1000 ),
			'2026-11-15 12:00' => array( 'error', null, 0 ),
			// The week before.
			'2026-11-03 12:00' => array( 'auto', 'spam', 500 ),
			'2026-11-04 12:00' => array( 'auto', 'spam', 500 ),
			// Today (Monday 16, 00:30): the next week.
			'2026-11-16 00:30' => array( 'auto', 'spam', 9000 ),
		);
		$ids = array();
		foreach ( $rows as $local => $row ) {
			$wpdb->insert(
				Schema::decisions_table(),
				array(
					'source'         => 'comments',
					'object_type'    => 'comment',
					'object_id'      => (int) $comment + count( $ids ),
					'context'        => 'realtime',
					'prompt_version' => 'pv',
					'label'          => $row[1],
					'confidence'     => null === $row[1] ? null : 0.9,
					'provider'       => 'openrouter',
					'model'          => 'm1',
					'cost_nanos'     => $row[2],
					'latency_ms'     => 300,
					'status'         => $row[0],
					'error_code'     => 'error' === $row[0] ? 'network' : null,
					'created_at'     => gmdate( 'Y-m-d H:i:s', $this->paris( $local ) ),
				)
			);
			$ids[] = (int) $wpdb->insert_id;
		}

		// Ten checks in the week, nine right; two the week before, both right.
		foreach ( range( 0, 11 ) as $index ) {
			$wpdb->insert(
				Schema::feedback_table(),
				array(
					'decision_id'    => 0,
					'source'         => 'comments',
					'model'          => 'm1',
					'prompt_version' => 'pv',
					'predicted'      => 'spam',
					'label'          => 0 === $index ? 'ham' : 'spam',
					'confidence'     => 0.9,
					'is_correct'     => 0 === $index ? 0 : 1,
					'feedback_type'  => 'confirmed',
					'created_at'     => gmdate( 'Y-m-d H:i:s', $this->paris( $index < 10 ? '2026-11-11 10:00' : '2026-11-05 10:00' ) ),
				)
			);
		}
	}

	private function summary(): WeeklySummary {
		return $this->container_get( WeeklySummary::class );
	}

	/**
	 * Turns the summary on for some people.
	 *
	 * @param list<int> $recipients User IDs.
	 * @param int       $day        Day of the week.
	 */
	private function enable_digest( array $recipients, int $day = 1 ): void {
		$this->container_get( DigestStore::class )->save(
			array(
				'enabled'    => true,
				'day'        => $day,
				'recipients' => $recipients,
			)
		);
	}

	/**
	 * Every e-mail sent since the last reset.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function sent(): array {
		$this->assertSame( array(), $this->mail_errors, 'wp_mail() failed.' );
		return array_values( tests_retrieve_phpmailer_instance()->mock_sent );
	}

	/**
	 * A decoded part of a MIME message.
	 *
	 * @param array<string, mixed> $mail Sent e-mail.
	 * @param string               $type MIME type of the part.
	 */
	private static function part( array $mail, string $type ): string {
		$pattern = '/Content-Type: ' . preg_quote( $type, '/' ) . '; charset=UTF-8\r?\nContent-Transfer-Encoding: (\S+)\r?\n\r?\n(.*?)\r?\n--b/s';
		if ( 1 !== preg_match( $pattern, (string) $mail['body'], $match ) ) {
			return '';
		}
		if ( 'base64' === $match[1] ) {
			return (string) base64_decode( $match[2] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A MIME part.
		}
		return 'quoted-printable' === $match[1] ? quoted_printable_decode( $match[2] ) : $match[2];
	}

	public function test_figures_of_a_local_week(): void {
		$this->assertSame( '2026-11-09', $this->summary()->last_week() );
		$figures = $this->container_get( WeeklyFigures::class )->week( '2026-11-09' );

		$this->assertSame(
			array(
				'first' => '2026-11-09',
				'last'  => '2026-11-15',
			),
			$figures['period']
		);
		$this->assertSame( 7, $figures['decisions'] );
		$this->assertSame( 2, $figures['previous_decisions'] );
		$this->assertSame( 1, $figures['errors'] );
		$this->assertSame(
			array(
				'stopped' => 3,
				'held'    => 1,
			),
			$figures['spam']
		);
		$this->assertSame( 2, $figures['previous_spam']['stopped'] );
		$this->assertSame(
			array(
				'checked' => 10,
				'correct' => 9,
				'rate'    => 0.9,
			),
			$figures['accuracy']
		);
		// Two checks the week before: too few for an accuracy.
		$this->assertNull( $figures['previous_accuracy'] );
		$this->assertSame( 6000, $figures['cost']['week'] );
		$this->assertSame( 1000, $figures['cost']['previous'] );
		$this->assertSame( 7000, $figures['cost']['month'] );
		$this->assertSame( '2026-11-01', $figures['cost']['month_first'] );
		// The queue holds what waits for a person: the pending item and the failed call.
		$this->assertSame( 2, $figures['queue']['size'] );
		$this->assertSame( 'Comments', $figures['sources'][0]['label'] );
		$this->assertSame( 4, $figures['sources'][0]['auto'] );
		$this->assertSame( 2, $figures['sources'][0]['waiting'] );
	}

	public function test_the_figures_are_the_same_from_the_daily_table(): void {
		$raw = $this->container_get( WeeklyFigures::class )->week( '2026-11-09' );
		$this->container_get( DailyRollup::class )->run();
		$this->assertNotFalse( get_option( DailyRollup::OPTION ) );

		$stored = $this->container_get( WeeklyFigures::class )->week( '2026-11-09' );
		foreach ( array( 'decisions', 'previous_decisions', 'errors', 'spam', 'previous_spam', 'cost', 'sources' ) as $field ) {
			$this->assertSame( $raw[ $field ], $stored[ $field ], $field );
		}
	}

	public function test_turning_it_on_plans_the_next_send_at_eight_in_paris(): void {
		$this->assertNull( $this->container_get( DigestScheduler::class )->next() );
		$this->assertFalse( as_has_scheduled_action( DigestScheduler::HOOK, array(), Plugin::ACTION_GROUP ) );

		$this->enable_digest( array( $this->admin ) );
		$this->assertSame( $this->paris( '2026-11-23 08:00' ), as_next_scheduled_action( DigestScheduler::HOOK, array(), Plugin::ACTION_GROUP ) );

		// Another day: planned again, once.
		$this->container_get( DigestStore::class )->save( array( 'day' => 3 ) );
		$this->assertSame( $this->paris( '2026-11-18 08:00' ), as_next_scheduled_action( DigestScheduler::HOOK, array(), Plugin::ACTION_GROUP ) );
		$this->assertCount(
			1,
			as_get_scheduled_actions(
				array(
					'hook'   => DigestScheduler::HOOK,
					'status' => \ActionScheduler_Store::STATUS_PENDING,
				),
				'ids'
			)
		);

		// A new recipient changes nothing to the date.
		$this->container_get( DigestStore::class )->save( array( 'recipients' => array( $this->admin, $this->other_admin ) ) );
		$this->assertSame( $this->paris( '2026-11-18 08:00' ), as_next_scheduled_action( DigestScheduler::HOOK, array(), Plugin::ACTION_GROUP ) );

		// Another time zone: 8:00 there.
		update_option( 'timezone_string', 'America/New_York' );
		$expected = ( new DateTimeImmutable( '2026-11-18 08:00', new DateTimeZone( 'America/New_York' ) ) )->getTimestamp();
		$this->assertSame( $expected, as_next_scheduled_action( DigestScheduler::HOOK, array(), Plugin::ACTION_GROUP ) );
		update_option( 'timezone_string', 'Europe/Paris' );

		$this->container_get( DigestStore::class )->save( array( 'enabled' => false ) );
		$this->assertFalse( as_has_scheduled_action( DigestScheduler::HOOK, array(), Plugin::ACTION_GROUP ) );
	}

	public function test_the_weekly_send_goes_once_to_each_recipient_in_their_language(): void {
		$this->enable_digest( array( $this->admin, $this->other_admin ) );
		reset_phpmailer_instance();
		// Through SMTP, as most sites send mail.
		$smtp = static function ( $mailer ): void {
			$mailer->Mailer = 'smtp'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's property.
		};
		add_action( 'phpmailer_init', $smtp, 1 );
		// The test site has no language pack: make French available to the
		// locale switcher, which lists the languages once at boot.
		$languages = new \ReflectionProperty( \WP_Locale_Switcher::class, 'available_languages' );
		$languages->setAccessible( true );
		$installed = $languages->getValue( $GLOBALS['wp_locale_switcher'] );
		$languages->setValue( $GLOBALS['wp_locale_switcher'], array_merge( (array) $installed, array( 'fr_FR' ) ) );

		$this->summary()->run();

		$sent = $this->sent();
		$this->assertCount( 2, $sent );
		$this->assertSame( self::ADMIN_ADDRESS, $sent[0]['to'][0][0] );
		$this->assertSame( 'grace@example.org', $sent[1]['to'][0][0] );

		foreach ( $sent as $mail ) {
			$this->assertStringContainsString( '[Llama Shop] SortCapy', (string) $mail['subject'] );
			$this->assertStringContainsString( 'multipart/alternative', (string) $mail['header'] );
			$this->assertStringContainsString( 'List-Unsubscribe: <http://', (string) $mail['header'] );
			$this->assertStringContainsString( 'List-Unsubscribe-Post: List-Unsubscribe=One-Click', (string) $mail['header'] );
			$this->assertStringContainsString( 'Auto-Submitted: auto-generated', (string) $mail['header'] );
			// The logo is part of the message, referenced by its Content-ID.
			$this->assertStringContainsString( 'Content-ID: <sortcapy-logo>', (string) $mail['body'] );
			$this->assertStringContainsString( 'cid:sortcapy-logo', (string) $mail['body'] );
			// Both parts.
			$this->assertStringContainsString( 'Content-Type: text/plain', (string) $mail['body'] );
			$this->assertStringContainsString( 'Content-Type: text/html', (string) $mail['body'] );
		}
		// Each in their own language and with their own link.
		$this->assertStringContainsString( '<html lang="fr-FR"', self::part( $sent[1], 'text/html' ) );
		$this->assertStringContainsString( '<html lang="en-US"', self::part( $sent[0], 'text/html' ) );
		$this->assertStringContainsString( 'Spam stopped', self::part( $sent[0], 'text/plain' ) );
		$unsubscribe = $this->container_get( Unsubscribe::class );
		$this->assertStringContainsString( $unsubscribe->token( $this->admin ), (string) $sent[0]['header'] );
		$this->assertStringContainsString( $unsubscribe->token( $this->other_admin ), (string) $sent[1]['header'] );

		$last = $this->container_get( DigestStore::class )->last();
		$this->assertSame( '2026-11-09', $last['week'] ?? null );
		$this->assertSame( 2, $last['sent'] ?? null );

		// Run again (a retried action, a second worker): nothing more.
		$this->summary()->run();
		$this->assertCount( 2, $this->sent() );
		// The next one is planned.
		$this->assertSame( $this->paris( '2026-11-23 08:00' ), as_next_scheduled_action( DigestScheduler::HOOK, array(), Plugin::ACTION_GROUP ) );
		remove_action( 'phpmailer_init', $smtp, 1 );
		$languages->setValue( $GLOBALS['wp_locale_switcher'], $installed );
	}

	public function test_no_encoded_unsubscribe_header_through_php_mail(): void {
		$this->enable_digest( array( $this->admin ) );
		reset_phpmailer_instance();
		// PHP's mail(): PHPMailer would encode the long header, which mail clients cannot read.
		$this->summary()->run();

		$mail = $this->sent()[0];
		$this->assertStringNotContainsString( 'List-Unsubscribe', (string) $mail['header'] );
		// The link is still in the message.
		$this->assertStringContainsString( 'sortcapy_digest_unsubscribe', self::part( $mail, 'text/plain' ) );
	}

	public function test_no_personal_data_in_the_email(): void {
		$this->enable_digest( array( $this->admin ) );
		reset_phpmailer_instance();
		$this->summary()->run();

		$mail = $this->sent()[0];
		$all  = self::part( $mail, 'text/html' ) . self::part( $mail, 'text/plain' ) . (string) $mail['subject'] . (string) $mail['header'];
		foreach ( array( self::SECRET_TEXT, self::SECRET_NAME, self::SECRET_EMAIL, self::SECRET_IP, 'blue llamas', 'Zebulon' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $all );
		}
		$this->assertStringContainsString( 'Spam stopped', $all );
	}

	public function test_a_recipient_who_lost_access_gets_nothing_and_leaves_the_list(): void {
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		// Saved while they could review, then demoted.
		update_option(
			DigestStore::OPTION,
			array(
				'enabled'    => true,
				'day'        => 1,
				'recipients' => array( $subscriber, $this->admin ),
			)
		);
		reset_phpmailer_instance();
		$this->summary()->run();

		$this->assertCount( 1, $this->sent() );
		$this->assertSame( array( $this->admin ), $this->container_get( DigestStore::class )->get()->recipients );
	}

	public function test_only_accounts_that_can_review_may_be_chosen(): void {
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->expectException( \InvalidArgumentException::class );
		$this->enable_digest( array( $this->admin, $subscriber ) );
	}

	public function test_a_week_found_too_late_is_skipped(): void {
		$this->enable_digest( array( $this->admin ) );
		reset_phpmailer_instance();
		// Thursday: the site had no visit since Monday 8:00.
		$this->clock->time = (float) $this->paris( '2026-11-19 09:00' );
		$this->summary()->run();

		$this->assertCount( 0, $this->sent() );
		$this->assertSame( 'late', $this->container_get( DigestStore::class )->last()['skipped'] ?? null );
	}

	public function test_nothing_is_sent_in_demo_mode(): void {
		$this->container_get( ApiKeyStore::class )->delete( ProviderId::OpenRouter );
		$this->container_get( Settings::class )->update_data( null, true );
		$this->enable_digest( array( $this->admin ) );
		reset_phpmailer_instance();
		$this->summary()->run();

		$this->assertCount( 0, $this->sent() );
		$this->assertSame( 'demo', $this->container_get( DigestStore::class )->last()['skipped'] ?? null );
		// The preview shows sample figures.
		$this->assertTrue( $this->summary()->compose( null )['figures']['sample'] );
	}

	/**
	 * A REST request as the given user.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route under /sortcapy/v1.
	 * @param array<string, mixed> $body   Body.
	 */
	private function rest( string $method, string $route, array $body = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, '/sortcapy/v1' . $route );
		foreach ( $body as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_rest_routes_need_manage_sortcapy(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->rest( 'GET', '/digest' )->get_status() );
		$this->assertSame( 403, $this->rest( 'GET', '/digest/preview' )->get_status() );
		$this->assertSame( 403, $this->rest( 'POST', '/digest/test' )->get_status() );
		$this->assertSame( 403, $this->rest( 'POST', '/digest', array( 'enabled' => false ) )->get_status() );
	}

	public function test_rest_setting_and_preview(): void {
		wp_set_current_user( $this->admin );

		$data = $this->rest( 'GET', '/digest' )->get_data();
		$this->assertFalse( $data['enabled'] );
		$this->assertSame( 8, $data['hour'] );
		$this->assertNull( $data['next'] );
		$ids = array_column( $data['candidates'], 'id' );
		$this->assertContains( $this->admin, $ids );
		$this->assertContains( $this->other_admin, $ids );
		// Names only: no address of the other people.
		$this->assertStringNotContainsString( 'grace@example.org', (string) wp_json_encode( $data ) );

		$response = $this->rest(
			'POST',
			'/digest',
			array(
				'enabled'    => true,
				'day'        => 2,
				'recipients' => array( $this->admin ),
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['enabled'] );
		$this->assertSame( gmdate( 'c', $this->paris( '2026-11-17 08:00' ) ), $response->get_data()['next'] );

		$this->assertSame( 400, $this->rest( 'POST', '/digest', array( 'recipients' => array() ) )->get_status() );

		$preview = $this->rest( 'GET', '/digest/preview' )->get_data();
		$this->assertStringContainsString( 'Your week with SortCapy', $preview['html'] );
		$this->assertStringContainsString( 'data:image/png;base64,', $preview['html'] );
		$this->assertStringContainsString( 'Spam stopped: 3', $preview['text'] );
		$this->assertFalse( $preview['sample'] );
	}

	public function test_rest_test_send_goes_to_me_only_five_times_an_hour(): void {
		wp_set_current_user( $this->admin );
		$this->enable_digest( array( $this->admin, $this->other_admin ) );
		reset_phpmailer_instance();

		$response = $this->rest( 'POST', '/digest/test' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( self::ADMIN_ADDRESS, $response->get_data()['to'] );
		$sent = $this->sent();
		$this->assertCount( 1, $sent );
		$this->assertSame( self::ADMIN_ADDRESS, $sent[0]['to'][0][0] );
		$this->assertStringStartsWith( '[Test] ', (string) $sent[0]['subject'] );
		$this->assertStringNotContainsString( 'List-Unsubscribe', (string) $sent[0]['header'] );

		for ( $i = 2; $i <= DigestController::TESTS_PER_HOUR; $i++ ) {
			$this->assertSame( 200, $this->rest( 'POST', '/digest/test' )->get_status() );
		}
		$refused = $this->rest( 'POST', '/digest/test' );
		$this->assertSame( 429, $refused->get_status() );
		$this->assertCount( DigestController::TESTS_PER_HOUR, $this->sent() );

		// An hour later.
		$this->clock->time += HOUR_IN_SECONDS + 1;
		$this->assertSame( 200, $this->rest( 'POST', '/digest/test' )->get_status() );
		delete_transient( DigestController::TESTS_TRANSIENT . $this->admin );
	}

	public function test_rest_test_send_is_refused_in_demo_mode(): void {
		$this->container_get( ApiKeyStore::class )->delete( ProviderId::OpenRouter );
		$this->container_get( Settings::class )->update_data( null, true );
		wp_set_current_user( $this->admin );
		reset_phpmailer_instance();

		$this->assertSame( 409, $this->rest( 'POST', '/digest/test' )->get_status() );
		$this->assertTrue( $this->rest( 'GET', '/digest' )->get_data()['demo'] );
		$this->assertTrue( $this->rest( 'GET', '/digest/preview' )->get_data()['sample'] );
		$this->assertCount( 0, $this->sent() );
	}

	/**
	 * Runs the unsubscribe handler.
	 *
	 * @param string $method Request method.
	 * @param int    $user   User ID in the link.
	 * @param string $token  Token in the link.
	 * @return array{code: int, message: string}
	 */
	private function unsubscribe( string $method, int $user, string $token ): array {
		$_REQUEST['user']          = (string) $user;
		$_REQUEST['token']         = $token;
		$_SERVER['REQUEST_METHOD'] = $method;
		try {
			$this->container_get( Unsubscribe::class )->handle();
		} catch ( WPDieException $page ) {
			return array(
				'code'    => (int) $page->getCode(),
				'message' => $page->getMessage(),
			);
		}
		$this->fail( 'The handler must answer with a page.' );
	}

	public function test_unsubscribe_confirms_on_get_and_acts_on_post(): void {
		$this->enable_digest( array( $this->admin, $this->other_admin ) );
		$links = $this->container_get( Unsubscribe::class );
		$token = $links->token( $this->admin );

		$this->assertStringContainsString( 'action=sortcapy_digest_unsubscribe', $links->url( $this->admin ) );

		// A mail scanner opens the link: nothing changes.
		$page = $this->unsubscribe( 'GET', $this->admin, $token );
		$this->assertSame( 200, $page['code'] );
		$this->assertStringContainsString( '<form method="post"', $page['message'] );
		$this->assertContains( $this->admin, $this->container_get( DigestStore::class )->get()->recipients );

		// Another person's token, or none: refused.
		$this->assertSame( 403, $this->unsubscribe( 'POST', $this->admin, $links->token( $this->other_admin ) )['code'] );
		$this->assertSame( 403, $this->unsubscribe( 'POST', $this->admin, '' )['code'] );
		$this->assertContains( $this->admin, $this->container_get( DigestStore::class )->get()->recipients );

		// The button, or the one-click unsubscribe of the mail client.
		$this->assertSame( 200, $this->unsubscribe( 'POST', $this->admin, $token )['code'] );
		$this->assertSame( array( $this->other_admin ), $this->container_get( DigestStore::class )->get()->recipients );
		$this->assertTrue( $this->container_get( DigestStore::class )->get()->enabled );

		// The last one: the summary stops and nothing stays planned.
		$this->unsubscribe( 'POST', $this->other_admin, $links->token( $this->other_admin ) );
		$this->assertFalse( $this->container_get( DigestStore::class )->get()->enabled );
		$this->assertFalse( as_has_scheduled_action( DigestScheduler::HOOK, array(), Plugin::ACTION_GROUP ) );
	}

	public function test_deactivation_removes_the_planned_send(): void {
		$this->enable_digest( array( $this->admin ) );
		$this->assertTrue( as_has_scheduled_action( DigestScheduler::HOOK, array(), Plugin::ACTION_GROUP ) );

		Plugin::instance()->deactivate();
		$this->assertFalse( as_has_scheduled_action( DigestScheduler::HOOK, array(), Plugin::ACTION_GROUP ) );
	}
}
