/**
 * External dependencies
 */
import { useState } from 'react';
import { Download } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { exportUrl } from '@/api/quality';
import { Button } from '@/components/ui/button';
import {
	Card,
	CardContent,
	CardDescription,
	CardFooter,
	CardHeader,
	CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
	Select,
	SelectContent,
	SelectItem,
	SelectTrigger,
	SelectValue,
} from '@/components/ui/select';

const ALL = 'all';

/**
 * Download of the labelled dataset: what the model said, what the human
 * said, and the context, never the text.
 *
 * @param props         Props.
 * @param props.base    admin-post.php link with its nonce (data-export-url).
 * @param props.sources Sources to filter on.
 */
export function ExportCard( {
	base,
	sources,
}: {
	base: string;
	sources: Array< { id: string; label: string } >;
} ) {
	const [ format, setFormat ] = useState< 'csv' | 'json' >( 'csv' );
	const [ source, setSource ] = useState( ALL );
	const [ since, setSince ] = useState( '' );
	const [ until, setUntil ] = useState( '' );
	const [ all, setAll ] = useState( false );
	const datesValid = ! since || ! until || since <= until;

	const href = exportUrl( base, {
		format,
		source: source === ALL ? '' : source,
		since,
		until,
		all_feedback: all,
	} );

	return (
		<Card data-testid="sortcapy-export">
			<CardHeader>
				<CardTitle>
					{ __( 'Export the labelled data', 'sortcapy' ) }
				</CardTitle>
				<CardDescription>
					{ __(
						'One row per decision a human checked (their latest word): source, object type, provider, model, question version, the model’s category and confidence, the human’s category, whether the model was right, cost and latency. Never the text, the object, the raw answers nor who reviewed.',
						'sortcapy'
					) }
				</CardDescription>
			</CardHeader>
			<CardContent className="sc:flex sc:flex-wrap sc:items-end sc:gap-4">
				<div className="sc:flex sc:flex-col sc:gap-1.5">
					<Label htmlFor="sortcapy-export-format">
						{ __( 'Format', 'sortcapy' ) }
					</Label>
					<Select
						value={ format }
						onValueChange={ ( value ) =>
							setFormat( value === 'json' ? 'json' : 'csv' )
						}
					>
						<SelectTrigger
							id="sortcapy-export-format"
							className="sc:w-32"
						>
							<SelectValue />
						</SelectTrigger>
						<SelectContent>
							<SelectItem value="csv">CSV</SelectItem>
							<SelectItem value="json">JSON</SelectItem>
						</SelectContent>
					</Select>
				</div>
				<div className="sc:flex sc:flex-col sc:gap-1.5">
					<Label htmlFor="sortcapy-export-source">
						{ __( 'Source', 'sortcapy' ) }
					</Label>
					<Select value={ source } onValueChange={ setSource }>
						<SelectTrigger
							id="sortcapy-export-source"
							className="sc:w-56"
						>
							<SelectValue />
						</SelectTrigger>
						<SelectContent>
							<SelectItem value={ ALL }>
								{ __( 'All sources', 'sortcapy' ) }
							</SelectItem>
							{ sources.map( ( item ) => (
								<SelectItem key={ item.id } value={ item.id }>
									{ item.label }
								</SelectItem>
							) ) }
						</SelectContent>
					</Select>
				</div>
				<div className="sc:flex sc:flex-col sc:gap-1.5">
					<Label htmlFor="sortcapy-export-since">
						{ __( 'Checked from', 'sortcapy' ) }
					</Label>
					<Input
						id="sortcapy-export-since"
						type="date"
						value={ since }
						onChange={ ( event ) => setSince( event.target.value ) }
					/>
				</div>
				<div className="sc:flex sc:flex-col sc:gap-1.5">
					<Label htmlFor="sortcapy-export-until">
						{ __( 'Checked until', 'sortcapy' ) }
					</Label>
					<Input
						id="sortcapy-export-until"
						type="date"
						value={ until }
						onChange={ ( event ) => setUntil( event.target.value ) }
					/>
				</div>
				<div className="sc:flex sc:items-center sc:gap-2 sc:pb-2">
					<Checkbox
						id="sortcapy-export-all"
						checked={ all }
						onCheckedChange={ ( checked ) =>
							setAll( checked === true )
						}
					/>
					<Label htmlFor="sortcapy-export-all">
						{ __(
							'Every feedback row, not only the latest',
							'sortcapy'
						) }
					</Label>
				</div>
			</CardContent>
			<CardFooter className="sc:flex sc:flex-wrap sc:items-center sc:gap-3">
				{ datesValid ? (
					<Button asChild>
						<a href={ href } data-testid="sortcapy-export-download">
							<Download aria-hidden="true" />
							{ __( 'Download', 'sortcapy' ) }
						</a>
					</Button>
				) : (
					<p className="sc:text-sm sc:text-destructive" role="alert">
						{ __(
							'The first date must not be after the second one.',
							'sortcapy'
						) }
					</p>
				) }
				<span className="sc:text-sm sc:text-muted-foreground">
					{ __(
						'Also from the command line: wp sortcapy export.',
						'sortcapy'
					) }
				</span>
			</CardFooter>
		</Card>
	);
}
