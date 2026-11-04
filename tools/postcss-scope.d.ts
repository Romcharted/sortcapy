import type { PluginCreator } from 'postcss';

declare const scope: PluginCreator< {
	scope?: string;
	unwrapLayers?: boolean;
} >;

export = scope;
