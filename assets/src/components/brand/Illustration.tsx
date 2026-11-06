/**
 * Internal dependencies
 */
import { cn } from '@/lib/utils';
import apiError from '../../../brand/illustrations/api-error.svg';
import bulk from '../../../brand/illustrations/bulk.svg';
import demo from '../../../brand/illustrations/demo.svg';
import reviewEmpty from '../../../brand/illustrations/review-empty.svg';
import stats from '../../../brand/illustrations/stats.svg';
import success from '../../../brand/illustrations/success.svg';
import welcome from '../../../brand/illustrations/welcome.svg';

/**
 * Capy's state illustrations (assets/brand/illustrations, lot 2), bundled as
 * data URIs so they need no extra request.
 */
const SOURCES = {
	welcome,
	'review-empty': reviewEmpty,
	success,
	'api-error': apiError,
	bulk,
	demo,
	stats,
} as const;

export type IllustrationName = keyof typeof SOURCES;

/**
 * A decorative illustration: the text next to it carries the meaning, so it
 * is hidden from assistive technologies. Size it with a class (default
 * 96 px).
 * @param root0
 * @param root0.name
 * @param root0.className
 */
export function Illustration( {
	name,
	className,
}: {
	name: IllustrationName;
	className?: string;
} ) {
	return (
		<img
			src={ SOURCES[ name ] }
			alt=""
			aria-hidden="true"
			draggable={ false }
			data-illustration={ name }
			className={ cn(
				'sc:size-24 sc:shrink-0 sc:select-none',
				className
			) }
		/>
	);
}

/**
 * Sets an illustration beside a block, typically an Alert.
 * @param root0
 * @param root0.name
 * @param root0.className
 * @param root0.children
 */
export function WithIllustration( {
	name,
	className,
	children,
}: {
	name: IllustrationName;
	className?: string;
	children: React.ReactNode;
} ) {
	return (
		<div className={ cn( 'sc:flex sc:items-center sc:gap-4', className ) }>
			<Illustration name={ name } />
			<div className="sc:min-w-0 sc:flex-1">{ children }</div>
		</div>
	);
}
