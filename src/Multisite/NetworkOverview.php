<?php
/**
 * One row per site of the network, for Network Admin > SortCapy.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Multisite;

use SortCapy\Db\DecisionQuery;
use SortCapy\Db\DecisionRepository;
use SortCapy\Db\Migrator;
use SortCapy\Jev\ProviderId;
use SortCapy\Jev\ProviderProfiles;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\KeySource;
use SortCapy\Settings\Settings;

/**
 * Reads, for each site, its own options and tables only (after
 * switch_to_blog()): never the Source registry, which describes the site of
 * the request. A Source is therefore counted on a site as soon as it stored a
 * decision there in the period, whatever plugin declares it.
 *
 * Read-only: nothing here changes a site.
 */
final class NetworkOverview {

	/**
	 * Days covered by the counts.
	 */
	public const DAYS = 30;

	/**
	 * Largest page.
	 */
	public const MAX_PER_PAGE = 100;

	/**
	 * Builds the overview.
	 *
	 * @param Settings           $settings  Settings (read on the switched site).
	 * @param ApiKeyStore        $keys      Keys (read on the switched site, never decrypted).
	 * @param ProviderProfiles   $profiles  Providers.
	 * @param Migrator           $migrator  Schema version (read on the switched site).
	 * @param DecisionRepository $decisions Decisions (the switched site's table).
	 */
	public function __construct(
		private Settings $settings,
		private ApiKeyStore $keys,
		private ProviderProfiles $profiles,
		private Migrator $migrator,
		private DecisionRepository $decisions,
	) {
	}

	/**
	 * A page of sites of the current network.
	 *
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Sites per page.
	 * @param string $search   Words of the site address, '' for every site.
	 * @return array{sites: list<array<string, mixed>>, total: int, days: int}
	 */
	public function page( int $page, int $per_page, string $search = '' ): array {
		$per_page = max( 1, min( self::MAX_PER_PAGE, $per_page ) );
		$query    = array(
			'network_id' => get_current_network_id(),
			'orderby'    => 'id',
		);
		if ( '' !== $search ) {
			$query['search'] = $search;
		}
		$total = (int) get_sites( $query + array( 'count' => true ) );
		$ids   = get_sites(
			$query + array(
				'fields' => 'ids',
				'number' => $per_page,
				'offset' => ( max( 1, $page ) - 1 ) * $per_page,
			)
		);

		$network_active = Network::is_network_active();
		$since          = gmdate( 'Y-m-d H:i:s', time() - self::DAYS * DAY_IN_SECONDS );
		$sites          = array();
		foreach ( $ids as $id ) {
			switch_to_blog( (int) $id );
			try {
				$sites[] = $this->row( (int) $id, $network_active, $since );
			} finally {
				restore_current_blog();
			}
		}

		return array(
			'sites' => $sites,
			'total' => $total,
			'days'  => self::DAYS,
		);
	}

	/**
	 * The row of the current (switched) site.
	 *
	 * @param int    $id             Site identifier.
	 * @param bool   $network_active Whether SortCapy is active on the whole network.
	 * @param string $since          Start of the period, UTC.
	 * @return array<string, mixed>
	 */
	private function row( int $id, bool $network_active, string $since ): array {
		$active    = $network_active || in_array( plugin_basename( SORTCAPY_FILE ), (array) get_option( 'active_plugins', array() ), true );
		$installed = $this->migrator->installed_version() > 0;

		$row = array(
			'id'          => $id,
			'name'        => (string) get_option( 'blogname', '' ),
			'url'         => (string) home_url( '/' ),
			'admin_url'   => (string) admin_url( 'admin.php?page=sortcapy' ),
			'active'      => $active,
			'installed'   => $installed,
			'provider'    => null,
			'demo'        => false,
			'has_key'     => false,
			'sources'     => 0,
			'decisions'   => 0,
			'to_review'   => 0,
			'network_key' => false,
			'key_source'  => KeySource::None->value,
			'cost_nanos'  => 0,
		);
		if ( ! $installed ) {
			return $row;
		}

		$provider           = $this->settings->provider();
		$source             = $this->keys->source( $provider );
		$row['provider']    = array(
			'id'    => $provider->value,
			'label' => $this->profiles->get( $provider )->label,
		);
		$row['demo']        = $this->settings->demo();
		$row['has_key']     = KeySource::None !== $source;
		$row['network_key'] = KeySource::Constant === $source;
		$row['key_source']  = ProviderId::WpAiClient === $provider ? 'connector' : $source->value;
		$counts             = $this->counts( $since );
		$row['cost_nanos']  = $counts['cost_nanos'];
		$row['sources']     = $counts['sources'];
		$row['decisions']   = $counts['decisions'];
		$row['to_review']   = $this->decisions->search( DecisionQuery::queue( '', '', 1, 1 ) )['total'];
		return $row;
	}

	/**
	 * Decisions and distinct Sources of the current site since a date.
	 *
	 * @param string $since Start of the period, UTC.
	 * @return array{decisions: int, sources: int, cost_nanos: int}
	 */
	private function counts( string $since ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, read once per site and page.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS decisions, COUNT(DISTINCT source) AS sources, COALESCE(SUM(cost_nanos), 0) AS cost_nanos FROM {$wpdb->prefix}sortcapy_decisions WHERE created_at >= %s",
				$since
			),
			ARRAY_A
		);
		return array(
			'decisions'  => is_array( $row ) ? (int) $row['decisions'] : 0,
			'sources'    => is_array( $row ) ? (int) $row['sources'] : 0,
			'cost_nanos' => is_array( $row ) ? (int) $row['cost_nanos'] : 0,
		);
	}
}
