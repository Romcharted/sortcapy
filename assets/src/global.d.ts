// Stylesheets are handled by webpack (css-loader + PostCSS).
declare module '*.css';

// SVG images (assets/brand): @wordpress/scripts runs them through
// @svgr/webpack + url-loader, whose default export is a data URI; Vitest
// returns a URL string.
declare module '*.svg' {
	const src: string;
	export default src;
}
