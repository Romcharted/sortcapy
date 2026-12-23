<?php
/**
 * The weekly summary e-mail, in HTML and plain text.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Digest;

use DateTimeZone;

/**
 * Turns the figures of a week into the e-mail: a subject, an HTML part in the
 * SortCapy design and a plain-text part with the same content. Both parts
 * come from the same figures and strings, so they cannot drift apart.
 *
 * The HTML is written for mail clients, not browsers: layout tables, styles
 * inline on every element, a 600 px column that shrinks, one image (the
 * logo, embedded in the message), no script, no web font, no remote
 * resource and no tracking. Every value is escaped where it is written.
 *
 * @phpstan-import-type Figures from WeeklyFigures
 * @phpstan-type Links array{site_name: string, site_url: string, review_url: string, dashboard_url: string, settings_url: string, manage_url: string, unsubscribe_url: string|null, logo_src: string}
 * @phpstan-type Problem array{severity: 'critical'|'recommended', text: string}
 */
final class DigestRenderer {

	/**
	 * Builds the e-mail.
	 *
	 * @param array<string, mixed> $figures  Figures of the week.
	 * @param array<int, mixed>    $problems Problems, most serious first.
	 * @param array<string, mixed> $links    Links and names.
	 * @param bool                 $test     A test send (subject and banner say so).
	 * @phpstan-param Figures $figures
	 * @phpstan-param list<Problem> $problems
	 * @phpstan-param Links $links
	 * @return array{subject: string, preheader: string, html: string, text: string}
	 */
	public function render( array $figures, array $problems, array $links, bool $test = false ): array {
		$subject = sprintf(
			/* translators: 1: site name, 2: number of spam messages stopped, 3: number of items to review. */
			__( '[%1$s] SortCapy, your week: %2$s spam stopped, %3$s to review', 'sortcapy' ),
			$links['site_name'],
			number_format_i18n( $figures['spam']['stopped'] ),
			number_format_i18n( $figures['queue']['size'] )
		);
		if ( $test ) {
			/* translators: %s: subject of the weekly summary. */
			$subject = sprintf( __( '[Test] %s', 'sortcapy' ), $subject );
		}

		$preheader = self::quiet( $figures )
			? __( 'A quiet week: SortCapy had nothing to sort.', 'sortcapy' )
			: sprintf(
				/* translators: 1: number of decisions, 2: period. */
				_n( '%1$s decision from %2$s.', '%1$s decisions from %2$s.', $figures['decisions'], 'sortcapy' ),
				number_format_i18n( $figures['decisions'] ),
				self::period( $figures )
			);

		return array(
			'subject'   => $subject,
			'preheader' => $preheader,
			'html'      => $this->html( $figures, $problems, $links, $test, $subject, $preheader ),
			'text'      => $this->text( $figures, $problems, $links, $test ),
		);
	}

	/**
	 * The four headline figures, shared by both parts.
	 *
	 * @param array<string, mixed> $figures Figures.
	 * @phpstan-param Figures $figures
	 * @return list<array{label: string, value: string, lines: list<string>}>
	 */
	public static function tiles( array $figures ): array {
		$spam     = $figures['spam'];
		$queue    = $figures['queue'];
		$accuracy = $figures['accuracy'];
		$cost     = $figures['cost'];

		$spam_lines = array( self::trend( $spam['stopped'], $figures['previous_spam']['stopped'] ) );
		if ( $spam['held'] > 0 ) {
			array_unshift(
				$spam_lines,
				sprintf(
					/* translators: %s: number of spam messages held for a person. */
					_n( '+ %s held for a person', '+ %s held for a person', $spam['held'], 'sortcapy' ),
					number_format_i18n( $spam['held'] )
				)
			);
		}

		$queue_lines = array();
		if ( 0 === $queue['size'] ) {
			$queue_lines[] = __( 'Nothing waiting', 'sortcapy' );
		} elseif ( null !== $queue['oldest'] ) {
			$queue_lines[] = sprintf(
				/* translators: %s: how long, e.g. "2 days". */
				__( 'The oldest has waited %s', 'sortcapy' ),
				human_time_diff( (int) strtotime( $queue['oldest'] ), $figures['generated_at'] )
			);
		}

		if ( null === $accuracy['rate'] ) {
			$accuracy_value = '—';
			$accuracy_lines = array(
				0 === $accuracy['checked']
					? __( 'No item checked by a person this week', 'sortcapy' )
					: sprintf(
						/* translators: 1: number of items a person checked, 2: fewest needed. */
						_n( 'Only %1$s item checked this week (%2$s needed)', 'Only %1$s items checked this week (%2$s needed)', $accuracy['checked'], 'sortcapy' ),
						number_format_i18n( $accuracy['checked'] ),
						number_format_i18n( WeeklyFigures::MIN_CHECKED )
					),
			);
		} else {
			$accuracy_value = self::percent( $accuracy['rate'] );
			$accuracy_lines = array(
				sprintf(
					/* translators: %s: number of items a person checked. */
					_n( 'On %s item a person checked', 'On %s items a person checked', $accuracy['checked'], 'sortcapy' ),
					number_format_i18n( $accuracy['checked'] )
				),
			);
			if ( null !== $figures['previous_accuracy'] ) {
				$accuracy_lines[] = self::points( $accuracy['rate'], $figures['previous_accuracy'] );
			}
		}//end if

		$cost_lines = array(
			/* translators: %s: amount in USD. */
			sprintf( __( 'This month so far: %s', 'sortcapy' ), self::money( $cost['month'] ) ),
			/* translators: %s: amount in USD. */
			sprintf( __( 'Last week: %s', 'sortcapy' ), self::money( $cost['previous'] ) ),
		);
		if ( null !== $cost['per_1000'] ) {
			/* translators: %s: amount in USD. */
			$cost_lines[] = sprintf( __( '%s per 1,000 decisions', 'sortcapy' ), self::money( $cost['per_1000'] ) );
		}
		if ( null !== $cost['shadow_month'] ) {
			/* translators: %s: amount in USD. */
			$cost_lines[] = sprintf( __( 'Shadow model this month: %s', 'sortcapy' ), self::money( $cost['shadow_month'] ) );
		}

		return array(
			array(
				'label' => __( 'Spam stopped', 'sortcapy' ),
				'value' => number_format_i18n( $spam['stopped'] ),
				'lines' => $spam_lines,
			),
			array(
				'label' => __( 'To review', 'sortcapy' ),
				'value' => number_format_i18n( $queue['size'] ),
				'lines' => $queue_lines,
			),
			array(
				'label' => __( 'Accuracy', 'sortcapy' ),
				'value' => $accuracy_value,
				'lines' => $accuracy_lines,
			),
			array(
				'label' => __( 'Cost', 'sortcapy' ),
				'value' => self::money( $cost['week'] ),
				'lines' => $cost_lines,
			),
		);
	}

	/**
	 * An amount in nanodollars, with the decimals that make it readable
	 * (as `formatCost` in the admin: a call costs about $0.00002).
	 *
	 * @param int $nanos Nanodollars.
	 */
	public static function money( int $nanos ): string {
		$dollars = $nanos / 1e9;
		$digits  = 2;
		if ( $dollars > 0 && $dollars < 0.01 ) {
			$digits = 5;
		} elseif ( $dollars > 0 && $dollars < 1 ) {
			$digits = 4;
		}
		return '$' . number_format_i18n( $dollars, $digits );
	}

	/**
	 * The week, e.g. "November 2 – November 8, 2026".
	 *
	 * @param array<string, mixed> $figures Figures.
	 * @phpstan-param Figures $figures
	 */
	public static function period( array $figures ): string {
		$utc = new DateTimeZone( 'UTC' );
		return sprintf(
			/* translators: 1: first day of the week, 2: last day of the week. */
			__( '%1$s – %2$s', 'sortcapy' ),
			(string) wp_date( _x( 'F j', 'first day of the weekly summary', 'sortcapy' ), (int) strtotime( $figures['period']['first'] . ' 12:00:00 UTC' ), $utc ),
			(string) wp_date( (string) get_option( 'date_format', 'F j, Y' ), (int) strtotime( $figures['period']['last'] . ' 12:00:00 UTC' ), $utc )
		);
	}

	/**
	 * Whether nothing happened: no decision and nothing waiting.
	 *
	 * @param array<string, mixed> $figures Figures.
	 * @phpstan-param Figures $figures
	 */
	private static function quiet( array $figures ): bool {
		return 0 === $figures['decisions'] && 0 === $figures['queue']['size'];
	}

	/**
	 * A count compared with last week, in words (the arrow is decoration).
	 *
	 * @param int $now    This week.
	 * @param int $before Last week.
	 */
	private static function trend( int $now, int $before ): string {
		$change = $now - $before;
		if ( 0 === $change ) {
			return __( '= Same as last week', 'sortcapy' );
		}
		if ( $change > 0 ) {
			/* translators: %s: how many more than last week. */
			return sprintf( __( '▲ %s more than last week', 'sortcapy' ), number_format_i18n( $change ) );
		}
		/* translators: %s: how many fewer than last week. */
		return sprintf( __( '▼ %s fewer than last week', 'sortcapy' ), number_format_i18n( -$change ) );
	}

	/**
	 * An accuracy compared with last week, in percentage points.
	 *
	 * @param float $now    This week, 0 to 1.
	 * @param float $before Last week, 0 to 1.
	 */
	private static function points( float $now, float $before ): string {
		$change = (int) round( 100 * $now ) - (int) round( 100 * $before );
		if ( 0 === $change ) {
			return __( '= Same as last week', 'sortcapy' );
		}
		if ( $change > 0 ) {
			/* translators: %s: percentage points gained since last week. */
			return sprintf( _n( '▲ %s point up from last week', '▲ %s points up from last week', $change, 'sortcapy' ), number_format_i18n( $change ) );
		}
		/* translators: %s: percentage points lost since last week. */
		return sprintf( _n( '▼ %s point down from last week', '▼ %s points down from last week', -$change, 'sortcapy' ), number_format_i18n( -$change ) );
	}

	/**
	 * A ratio as a whole percentage.
	 *
	 * @param float $ratio 0 to 1.
	 */
	private static function percent( float $ratio ): string {
		return number_format_i18n( 100 * $ratio ) . '%';
	}

	/**
	 * Inline style of a text element.
	 *
	 * @param string $size   Font size, e.g. "15px".
	 * @param string $color  Palette token.
	 * @param string $extra  More declarations.
	 */
	private static function font( string $size, string $color = 'foreground', string $extra = '' ): string {
		return sprintf( 'margin:0;font-family:%s;font-size:%s;line-height:1.5;color:%s;%s', Palette::FONT, $size, Palette::color( $color ), $extra );
	}

	/**
	 * The HTML part.
	 *
	 * @param array<string, mixed> $figures   Figures.
	 * @param array<int, mixed>    $problems  Problems.
	 * @param array<string, mixed> $links     Links.
	 * @param bool                 $test      A test send.
	 * @param string               $subject   Subject (the document title).
	 * @param string               $preheader Hidden summary shown by inboxes.
	 * @phpstan-param Figures $figures
	 * @phpstan-param list<Problem> $problems
	 * @phpstan-param Links $links
	 */
	private function html( array $figures, array $problems, array $links, bool $test, string $subject, string $preheader ): string {
		$card    = Palette::color( 'card' );
		$border  = Palette::color( 'border' );
		$page    = Palette::color( 'background' );
		$primary = Palette::color( 'primary' );

		$banners = '';
		if ( $figures['sample'] ) {
			$banners .= self::banner( __( 'Sample figures: SortCapy is in demo mode, so nothing real happened on this site yet.', 'sortcapy' ) );
		}
		if ( $test ) {
			$banners .= self::banner( __( 'This is a test sent from SortCapy > Settings. The figures are those of last week.', 'sortcapy' ) );
		}

		$body = self::quiet( $figures )
			? sprintf( '<p style="%s">%s</p>', esc_attr( self::font( '15px', 'foreground', 'padding:8px 0 24px;' ) ), esc_html__( 'A quiet week: SortCapy had nothing to sort and nothing waits for a person.', 'sortcapy' ) )
			: $this->tiles_html( $figures ) . $this->button( $figures, $links ) . $this->sources_html( $figures );

		$footer = sprintf(
			/* translators: %s: site name. */
			esc_html__( 'You get this e-mail because you are on the list of the SortCapy weekly summary of %s.', 'sortcapy' ),
			sprintf( '<a href="%s" style="color:%s;">%s</a>', esc_url( $links['site_url'] ), esc_attr( Palette::color( 'muted-foreground' ) ), esc_html( $links['site_name'] ) )
		);
		$footer_links = sprintf( '<a href="%s" style="color:%s;">%s</a>', esc_url( $links['manage_url'] ), esc_attr( $primary ), esc_html__( 'Manage the weekly summary', 'sortcapy' ) );
		if ( null !== $links['unsubscribe_url'] ) {
			$footer_links .= ' &middot; ' . sprintf( '<a href="%s" style="color:%s;">%s</a>', esc_url( $links['unsubscribe_url'] ), esc_attr( $primary ), esc_html__( 'Unsubscribe', 'sortcapy' ) );
		}

		$html  = '<!DOCTYPE html>';
		$html .= sprintf( '<html lang="%s" dir="%s">', esc_attr( str_replace( '_', '-', get_locale() ) ), is_rtl() ? 'rtl' : 'ltr' );
		$html .= '<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="x-apple-disable-message-reformatting">';
		$html .= '<meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light">';
		$html .= '<title>' . esc_html( $subject ) . '</title>';
		$html .= '<style>@media (max-width:520px){.sc-tile{display:block!important;width:100%!important;padding:0 0 12px!important}.sc-pad{padding-left:20px!important;padding-right:20px!important}}</style>';
		$html .= '</head>';
		$html .= sprintf( '<body style="margin:0;padding:0;background-color:%s;">', esc_attr( $page ) );
		$html .= sprintf( '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">%s</div>', esc_html( $preheader ) );
		$html .= sprintf( '<table role="presentation" width="100%%" cellpadding="0" cellspacing="0" border="0" style="background-color:%1$s;"><tr><td align="center" style="padding:24px 12px;">', esc_attr( $page ) );
		$html .= '<!--[if mso]><table role="presentation" width="600" align="center" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->';
		$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;">';

		// Logo: the colour lockup, 32 px high (docs/brand.md: at least 24).
		$html .= sprintf(
			'<tr><td style="padding:0 4px 16px;"><a href="%1$s" style="text-decoration:none;"><img src="%2$s" width="154" height="32" alt="SortCapy" style="display:block;border:0;height:32px;width:154px;%3$s"></a></td></tr>',
			esc_url( $links['dashboard_url'] ),
			esc_attr( $links['logo_src'] ),
			esc_attr( self::font( '20px', 'foreground', 'font-weight:700;' ) )
		);

		$html .= sprintf(
			'<tr><td class="sc-pad" style="background-color:%1$s;border:1px solid %2$s;border-radius:%3$dpx;padding:28px 32px;">',
			esc_attr( $card ),
			esc_attr( $border ),
			Palette::RADIUS
		);
		$html .= sprintf( '<h1 style="%s">%s</h1>', esc_attr( self::font( '22px', 'foreground', 'font-weight:700;line-height:1.3;' ) ), esc_html__( 'Your week with SortCapy', 'sortcapy' ) );
		$html .= sprintf(
			'<p style="%s">%s &middot; %s</p>',
			esc_attr( self::font( '14px', 'muted-foreground', 'padding:4px 0 20px;' ) ),
			esc_html( self::period( $figures ) ),
			esc_html( $links['site_name'] )
		);
		$html .= $banners . $body . $this->problems_html( $problems, $links );
		$html .= '</td></tr>';

		$html .= sprintf(
			'<tr><td style="padding:20px 8px 0;"><p style="%1$s">%2$s</p><p style="%1$s">%3$s</p></td></tr>',
			esc_attr( self::font( '13px', 'muted-foreground', 'padding:0 0 8px;' ) ),
			$footer,
			$footer_links
		);
		$html .= '</table><!--[if mso]></td></tr></table><![endif]--></td></tr></table></body></html>';

		return $html;
	}

	/**
	 * A banner above the figures (sample, test).
	 *
	 * @param string $text Text.
	 */
	private static function banner( string $text ): string {
		return sprintf(
			'<table role="presentation" width="100%%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 20px;"><tr><td style="background-color:%1$s;border-radius:8px;padding:10px 14px;"><p style="%2$s">%3$s</p></td></tr></table>',
			esc_attr( Palette::color( 'secondary' ) ),
			esc_attr( self::font( '14px', 'secondary-foreground' ) ),
			esc_html( $text )
		);
	}

	/**
	 * The four figures, two by two (one per row on a phone).
	 *
	 * @param array<string, mixed> $figures Figures.
	 * @phpstan-param Figures $figures
	 */
	private function tiles_html( array $figures ): string {
		$cells = array();
		foreach ( self::tiles( $figures ) as $tile ) {
			$lines = '';
			foreach ( $tile['lines'] as $line ) {
				$lines .= sprintf( '<p style="%s">%s</p>', esc_attr( self::font( '13px', 'muted-foreground' ) ), esc_html( $line ) );
			}
			$cells[] = sprintf(
				'<td class="sc-tile" width="50%%" valign="top" style="padding:0 6px 12px;"><table role="presentation" width="100%%" cellpadding="0" cellspacing="0" border="0"><tr><td style="background-color:%1$s;border-radius:10px;padding:16px 18px;"><p style="%2$s">%3$s</p><p style="%4$s">%5$s</p>%6$s</td></tr></table></td>',
				esc_attr( Palette::color( 'muted' ) ),
				esc_attr( self::font( '13px', 'muted-foreground', 'font-weight:600;' ) ),
				esc_html( $tile['label'] ),
				esc_attr( self::font( '28px', 'foreground', 'font-weight:700;line-height:1.25;padding:2px 0 4px;' ) ),
				esc_html( $tile['value'] ),
				$lines
			);
		}
		return sprintf(
			'<table role="presentation" width="100%%" cellpadding="0" cellspacing="0" border="0"><tr>%s%s</tr><tr>%s%s</tr></table>',
			$cells[0],
			$cells[1],
			$cells[2],
			$cells[3]
		);
	}

	/**
	 * The call to action: the review queue when something waits, the
	 * Dashboard otherwise. A coloured cell around the link, so it shows as a
	 * button even where padding on links is ignored.
	 *
	 * @param array<string, mixed> $figures Figures.
	 * @param array<string, mixed> $links   Links.
	 * @phpstan-param Figures $figures
	 * @phpstan-param Links $links
	 */
	private function button( array $figures, array $links ): string {
		$waiting = $figures['queue']['size'] > 0;
		$primary = Palette::color( 'primary' );
		return sprintf(
			'<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:8px 0 24px;"><tr><td bgcolor="%1$s" style="background-color:%1$s;border-radius:8px;"><a href="%2$s" style="%3$s">%4$s</a></td></tr></table>',
			esc_attr( $primary ),
			esc_url( $waiting ? $links['review_url'] : $links['dashboard_url'] ),
			esc_attr( self::font( '15px', 'primary-foreground', 'display:inline-block;padding:12px 22px;font-weight:600;text-decoration:none;border-radius:8px;' ) ),
			esc_html( $waiting ? __( 'See the items to review', 'sortcapy' ) : __( 'Open SortCapy', 'sortcapy' ) )
		);
	}

	/**
	 * Decisions per Source.
	 *
	 * @param array<string, mixed> $figures Figures.
	 * @phpstan-param Figures $figures
	 */
	private function sources_html( array $figures ): string {
		if ( array() === $figures['sources'] ) {
			return '';
		}
		$border = Palette::color( 'border' );
		$head   = self::font( '12px', 'muted-foreground', 'font-weight:600;padding:8px 0;border-bottom:1px solid ' . $border . ';' );
		$cell   = self::font( '14px', 'foreground', 'padding:8px 0;border-bottom:1px solid ' . $border . ';' );

		$rows = '';
		foreach ( $figures['sources'] as $source ) {
			$rows .= sprintf(
				'<tr><th scope="row" align="left" style="%1$sfont-weight:400;">%2$s</th><td align="right" style="%1$s">%3$s</td><td align="right" style="%1$s">%4$s</td><td align="right" style="%1$s">%5$s</td></tr>',
				esc_attr( $cell ),
				esc_html( $source['label'] ),
				esc_html( number_format_i18n( $source['decisions'] ) ),
				esc_html( number_format_i18n( $source['auto'] ) ),
				esc_html( number_format_i18n( $source['waiting'] ) )
			);
		}
		if ( $figures['more_sources'] > 0 ) {
			$rows .= sprintf(
				'<tr><td colspan="4" style="%s">%s</td></tr>',
				esc_attr( self::font( '13px', 'muted-foreground', 'padding:8px 0;' ) ),
				esc_html(
					sprintf(
						/* translators: %s: number of other Sources. */
						_n( 'And %s more integration, on the Overview.', 'And %s more integrations, on the Overview.', $figures['more_sources'], 'sortcapy' ),
						number_format_i18n( $figures['more_sources'] )
					)
				)
			);
		}

		return sprintf(
			'<h2 style="%1$s">%2$s</h2><table role="presentation" width="100%%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;margin:0 0 8px;"><tr><th scope="col" align="left" style="%3$s">%4$s</th><th scope="col" align="right" style="%3$s">%5$s</th><th scope="col" align="right" style="%3$s">%6$s</th><th scope="col" align="right" style="%3$s">%7$s</th></tr>%8$s</table>',
			esc_attr( self::font( '16px', 'foreground', 'font-weight:700;padding:0 0 4px;' ) ),
			esc_html__( 'By integration', 'sortcapy' ),
			esc_attr( $head ),
			esc_html__( 'Integration', 'sortcapy' ),
			esc_html__( 'Decisions', 'sortcapy' ),
			esc_html__( 'Automatic', 'sortcapy' ),
			esc_html__( 'For a person', 'sortcapy' ),
			$rows
		);
	}

	/**
	 * What needs the owner's attention: a red edge and plain words, never
	 * colour alone.
	 *
	 * @param array<int, mixed>    $problems Problems.
	 * @param array<string, mixed> $links    Links.
	 * @phpstan-param list<Problem> $problems
	 * @phpstan-param Links $links
	 */
	private function problems_html( array $problems, array $links ): string {
		if ( array() === $problems ) {
			return '';
		}
		$items = '';
		foreach ( $problems as $problem ) {
			$items .= sprintf(
				'<tr><td style="border-left:4px solid %1$s;background-color:%2$s;border-radius:4px;padding:10px 14px;"><p style="%3$s">%4$s</p></td></tr><tr><td style="height:8px;line-height:8px;font-size:0;">&nbsp;</td></tr>',
				esc_attr( Palette::color( 'critical' === $problem['severity'] ? 'destructive' : 'muted-foreground' ) ),
				esc_attr( Palette::color( 'background' ) ),
				esc_attr( self::font( '14px', 'foreground' ) ),
				esc_html( $problem['text'] )
			);
		}
		return sprintf(
			'<h2 style="%1$s">%2$s</h2><table role="presentation" width="100%%" cellpadding="0" cellspacing="0" border="0">%3$s</table><p style="%4$s"><a href="%5$s" style="color:%6$s;">%7$s</a></p>',
			esc_attr( self::font( '16px', 'foreground', 'font-weight:700;padding:20px 0 8px;' ) ),
			esc_html__( 'Needs your attention', 'sortcapy' ),
			$items,
			esc_attr( self::font( '14px' ) ),
			esc_url( $links['settings_url'] ),
			esc_attr( Palette::color( 'primary' ) ),
			esc_html__( 'Open the SortCapy settings', 'sortcapy' )
		);
	}

	/**
	 * The plain-text part: the same content, links written out.
	 *
	 * @param array<string, mixed> $figures  Figures.
	 * @param array<int, mixed>    $problems Problems.
	 * @param array<string, mixed> $links    Links.
	 * @param bool                 $test     A test send.
	 * @phpstan-param Figures $figures
	 * @phpstan-param list<Problem> $problems
	 * @phpstan-param Links $links
	 */
	private function text( array $figures, array $problems, array $links, bool $test ): string {
		$lines   = array();
		$lines[] = __( 'Your week with SortCapy', 'sortcapy' );
		$lines[] = self::period( $figures ) . ' · ' . $links['site_name'];
		$lines[] = '';
		if ( $figures['sample'] ) {
			$lines[] = __( 'Sample figures: SortCapy is in demo mode, so nothing real happened on this site yet.', 'sortcapy' );
			$lines[] = '';
		}
		if ( $test ) {
			$lines[] = __( 'This is a test sent from SortCapy > Settings. The figures are those of last week.', 'sortcapy' );
			$lines[] = '';
		}

		if ( self::quiet( $figures ) ) {
			$lines[] = __( 'A quiet week: SortCapy had nothing to sort and nothing waits for a person.', 'sortcapy' );
			$lines[] = '';
		} else {
			foreach ( self::tiles( $figures ) as $tile ) {
				$lines[] = $tile['label'] . ': ' . $tile['value'];
				foreach ( $tile['lines'] as $line ) {
					$lines[] = '  ' . $line;
				}
				$lines[] = '';
			}
			$waiting = $figures['queue']['size'] > 0;
			$lines[] = ( $waiting ? __( 'See the items to review', 'sortcapy' ) : __( 'Open SortCapy', 'sortcapy' ) ) . ': ' . ( $waiting ? $links['review_url'] : $links['dashboard_url'] );
			$lines[] = '';

			if ( array() !== $figures['sources'] ) {
				$lines[] = __( 'By integration', 'sortcapy' );
				foreach ( $figures['sources'] as $source ) {
					$lines[] = '- ' . sprintf(
						/* translators: 1: Source name, 2: decisions, 3: decisions applied automatically, 4: decisions left for a person. */
						__( '%1$s: %2$s decisions, %3$s automatic, %4$s for a person', 'sortcapy' ),
						$source['label'],
						number_format_i18n( $source['decisions'] ),
						number_format_i18n( $source['auto'] ),
						number_format_i18n( $source['waiting'] )
					);
				}
				if ( $figures['more_sources'] > 0 ) {
					$lines[] = sprintf(
						/* translators: %s: number of other Sources. */
						_n( 'And %s more integration, on the Overview.', 'And %s more integrations, on the Overview.', $figures['more_sources'], 'sortcapy' ),
						number_format_i18n( $figures['more_sources'] )
					);
				}
				$lines[] = '';
			}//end if
		}//end if

		if ( array() !== $problems ) {
			$lines[] = __( 'Needs your attention', 'sortcapy' );
			foreach ( $problems as $problem ) {
				$lines[] = '- ' . $problem['text'];
			}
			$lines[] = __( 'Open the SortCapy settings', 'sortcapy' ) . ': ' . $links['settings_url'];
			$lines[] = '';
		}

		$lines[] = '--';
		$lines[] = sprintf(
			/* translators: %s: site name. */
			__( 'You get this e-mail because you are on the list of the SortCapy weekly summary of %s.', 'sortcapy' ),
			$links['site_name']
		);
		$lines[] = __( 'Manage the weekly summary', 'sortcapy' ) . ': ' . $links['manage_url'];
		if ( null !== $links['unsubscribe_url'] ) {
			$lines[] = __( 'Unsubscribe', 'sortcapy' ) . ': ' . $links['unsubscribe_url'];
		}

		return implode( "\n", $lines ) . "\n";
	}
}
