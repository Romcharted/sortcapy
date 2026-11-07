/**
 * Page-level actions, in one place so that tests can replace them.
 */
export const page = {
	/** Reloads the screen (the demo middleware is installed at load time). */
	reload(): void {
		window.location.reload();
	},
	/**
	 * Goes to another wp-admin page.
	 *
	 * @param url Relative admin URL.
	 */
	go( url: string ): void {
		window.location.assign( url );
	},
};
