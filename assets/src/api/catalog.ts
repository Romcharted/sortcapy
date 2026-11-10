/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/** Install state of a plugin (src/Catalog/SourcePlugins.php). */
export type PluginState = 'not_installed' | 'inactive' | 'active';

/** A plugin a catalog entry works with; `state` is '' when it has no slug. */
export interface Integration {
	name: string;
	slug: string;
	state: PluginState | '';
}

/** One curated plugin of GET /sortcapy/v1/catalog. */
export interface CatalogEntry {
	slug: string;
	name: string;
	description: string;
	author: string;
	sources: string[];
	integrates_with: Integration[];
	min_api: string;
	tags: string[];
	/** Its page on WordPress.org. */
	url: string;
	state: PluginState;
	/** Identifier of core's /wp/v2/plugins routes, '' when not installed. */
	plugin: string;
	/** This site's Source API is recent enough. */
	api_ok: boolean;
}

/** A Source of an installed plugin. */
export interface PluginSource {
	id: string;
	label: string;
	available: boolean;
	missing: Array< { plugin: string; message: string } >;
}

/** An installed plugin that adds Sources. */
export interface InstalledPlugin {
	plugin: string;
	name: string;
	version: string;
	author: string;
	state: PluginState;
	/** Listed in the catalog. */
	listed: boolean;
	sources: PluginSource[];
	/** Sources SortCapy refused, and why. */
	rejected: Array< { id: string; reason: string } >;
	/** Plugins of its `Requires Plugins` header, SortCapy left out. */
	dependencies: Array< { slug: string; name: string; state: PluginState } >;
}

export interface CatalogPermissions {
	can_install: boolean;
	can_activate: boolean;
	/** False with DISALLOW_FILE_MODS. */
	file_mods_allowed: boolean;
	multisite: boolean;
}

export interface CatalogResponse {
	entries: CatalogEntry[];
	installed: InstalledPlugin[];
	/** Sources SortCapy comes with. */
	built_in: number;
	api_version: string;
	permissions: CatalogPermissions;
}

/** A plugin of core's /wp/v2/plugins routes (the fields used here). */
export interface CorePlugin {
	plugin: string;
	status: 'inactive' | 'active' | 'network-active';
	name: string;
}

export function fetchCatalog(): Promise< CatalogResponse > {
	return apiFetch< CatalogResponse >( { path: '/sortcapy/v1/catalog' } );
}

/**
 * Installs a plugin from WordPress.org through WordPress' own route, which
 * checks install_plugins (refused with DISALLOW_FILE_MODS, and to anyone but
 * a super admin on a network). Never activates it.
 *
 * @param slug WordPress.org slug.
 */
export function installPlugin( slug: string ): Promise< CorePlugin > {
	return apiFetch< CorePlugin >( {
		path: '/wp/v2/plugins',
		method: 'POST',
		data: { slug, status: 'inactive' },
	} );
}

/**
 * Activates an installed plugin on this site (WordPress checks
 * activate_plugins and the `Requires Plugins` header).
 *
 * @param plugin Plugin identifier (folder/file, without ".php").
 */
export function activatePlugin( plugin: string ): Promise< CorePlugin > {
	return apiFetch< CorePlugin >( {
		path: `/wp/v2/plugins/${ plugin }`,
		method: 'POST',
		data: { status: 'active' },
	} );
}
