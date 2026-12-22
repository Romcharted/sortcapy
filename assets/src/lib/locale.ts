/** A day of the week, 0 for Sunday. */
export type WeekDay = 0 | 1 | 2 | 3 | 4 | 5 | 6;

/**
 * Language of the admin page, for number and date formats.
 */
export function locale(): string | undefined {
	const lang =
		typeof document !== 'undefined'
			? document.documentElement.lang
			: undefined;
	return lang || undefined;
}

/**
 * First day of the week in Settings > General, which src/Admin/Menu.php
 * writes on the root (data-week-start). Monday when it is missing.
 */
export function weekStart(): WeekDay {
	const value = Number(
		document.getElementById( 'sortcapy-root' )?.dataset.weekStart || 1
	);
	return (
		Number.isInteger( value ) && value >= 0 && value <= 6 ? value : 1
	) as WeekDay;
}
