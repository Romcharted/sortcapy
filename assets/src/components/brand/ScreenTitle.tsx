/**
 * Internal dependencies
 */
import symbol from '../../../brand/logo/symbol.svg';

/**
 * The title of a SortCapy screen, led by the logo symbol (Capy in the pond).
 * The symbol is decorative: the heading text names the screen.
 * @param root0
 * @param root0.children
 */
export function ScreenTitle( { children }: { children: React.ReactNode } ) {
	return (
		<h1 className="sc:flex sc:items-center sc:gap-3 sc:text-2xl sc:font-semibold sc:tracking-tight">
			<img
				src={ symbol }
				alt=""
				aria-hidden="true"
				draggable={ false }
				data-testid="sortcapy-logo"
				className="sc:size-9 sc:shrink-0 sc:select-none"
			/>
			{ children }
		</h1>
	);
}
