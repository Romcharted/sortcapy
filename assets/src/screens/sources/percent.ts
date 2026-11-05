/**
 * A confidence between 0 and 1 as a whole percentage, e.g. 0.85 → "85%".
 *
 * @param value Confidence.
 */
export function percent( value: number ): string {
	return `${ Math.round( value * 100 ) }%`;
}
