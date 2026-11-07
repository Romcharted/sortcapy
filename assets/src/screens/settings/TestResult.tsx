/**
 * External dependencies
 */
import { CircleAlert, CircleCheck } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { KeyTestResult } from '@/api/settings';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { WithIllustration } from '@/components/brand/Illustration';

export function TestResult( { result }: { result: KeyTestResult } ) {
	if ( ! result.ok ) {
		return (
			<WithIllustration name="api-error">
				<Alert variant="destructive" data-testid="sortcapy-test-result">
					<CircleAlert aria-hidden="true" />
					<AlertTitle>
						{ __( 'Connection failed', 'sortcapy' ) }
					</AlertTitle>
					<AlertDescription>
						<p>{ result.error?.message }</p>
						{ result.error && result.error.upstream_status > 0 && (
							<p className="sc:text-xs">
								{ sprintf(
									/* translators: 1: error code, 2: HTTP status. */
									__( 'Code: %1$s (HTTP %2$d)', 'sortcapy' ),
									result.error.code,
									result.error.upstream_status
								) }
							</p>
						) }
					</AlertDescription>
				</Alert>
			</WithIllustration>
		);
	}

	return (
		<Alert data-testid="sortcapy-test-result">
			<CircleCheck aria-hidden="true" />
			<AlertTitle>
				{ __( 'Connected to the model', 'sortcapy' ) }
			</AlertTitle>
			<AlertDescription>
				<p>
					{ sprintf(
						/* translators: 1: model identifier, 2: duration in milliseconds. */
						__( 'Answered by %1$s in %2$d ms.', 'sortcapy' ),
						result.model_served ?? result.model_requested,
						result.latency_ms
					) }
				</p>
				{ result.usage && (
					<p className="sc:text-xs">
						{ result.usage.cost !== null
							? sprintf(
									/* translators: 1: number of tokens, 2: cost in US dollars. */
									__(
										'%1$d input tokens, $%2$s.',
										'sortcapy'
									),
									result.usage.input_tokens,
									result.usage.cost.toFixed( 6 )
								)
							: sprintf(
									/* translators: %d: number of tokens. */
									__( '%d input tokens.', 'sortcapy' ),
									result.usage.input_tokens
								) }
					</p>
				) }
			</AlertDescription>
		</Alert>
	);
}
