/**
 * Nexus - Power outage map: outage data on nexusenergy.au + honest refresh wording (16 Dec 2026)
 *
 * Replaces snippet 3435 (meta desc + Dataset JSON-LD), kept inactive as the rollback.
 * Deactivate this snippet and reactivate 3435 to go back.
 *
 * What it does on /power-outage-map/ (page 3424):
 * - Copies the outage feed from github.io into WordPress every 15 minutes (WP-Cron,
 *   conditional GET, last good copy kept if GitHub is down).
 * - Prints a visible H1, a "last updated" stamp and a crawlable list of planned
 *   outages by day and suburb, so the content lives on nexusenergy.au, not github.io.
 * - Meta description, og and twitter text say "updated daily" (the feed refreshes
 *   1 to 3 times a day; it never did every 10 minutes).
 * - Dataset JSON-LD with real dateModified and temporalCoverage, distribution on
 *   this domain at /wp-json/nexus/v1/outages.
 * - Clears this one URL from Breeze's file cache and Varnish when the feed changes
 *   and at midnight Melbourne time.
 */
if ( ! defined( 'ABSPATH' ) ) {
	return;
}

if ( ! defined( 'NX_PO_PAGE_ID' ) ) {
	define( 'NX_PO_PAGE_ID', 3424 );
	define( 'NX_PO_FEED', 'https://nexus-energy393.github.io/outage-map/data/outages.json' );
	define( 'NX_PO_OPT', 'nx_po_feed_v1' );
	define( 'NX_PO_DAYS', 14 );
	define( 'NX_PO_DESC', 'Map of planned and unplanned power outages across Victoria from Powercor, CitiPower, AusNet, United Energy and Jemena. Updated daily, last update time shown.' );
}

if ( ! function_exists( 'nx_po_tz' ) ) {

	function nx_po_tz() {
		static $tz = null;
		if ( null === $tz ) {
			$tz = new DateTimeZone( 'Australia/Melbourne' );
		}
		return $tz;
	}

	/** Parse the feed's mixed time formats. Times without an offset are Melbourne local. */
	function nx_po_parse_time( $s ) {
		if ( ! is_string( $s ) || '' === trim( $s ) ) {
			return null;
		}
		$s  = trim( $s );
		$tz = nx_po_tz();
		// AusNet: "2026-12-18 08:45AM"
		if ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{1,2}:\d{2}\s?[AP]M$/i', $s ) ) {
			$d = DateTimeImmutable::createFromFormat( '!Y-m-d g:iA', str_replace( ' AM', 'AM', str_replace( ' PM', 'PM', strtoupper( $s ) ) ), $tz );
			return $d ? $d : null;
		}
		// "2025-09-03 18:11:02.492417 Australia/Melbourne"
		$s = preg_replace( '#\s+[A-Za-z]+/[A-Za-z_]+$#', '', $s );
		try {
			$d = new DateTimeImmutable( $s, $tz );
			return $d->setTimezone( $tz );
		} catch ( Exception $e ) {
			return null;
		}
	}

	function nx_po_iso( $s ) {
		$d = nx_po_parse_time( $s );
		return $d ? $d->format( 'c' ) : null;
	}

	/** Keep what the page and the API need; drop polygons (most of the 400 KB). */
	function nx_po_trim( array $feed ) {
		$out = array(
			'generatedAt' => (string) $feed['generatedAt'],
			'outages'     => array(),
		);
		foreach ( (array) $feed['outages'] as $o ) {
			if ( ! is_array( $o ) ) {
				continue;
			}
			$out['outages'][] = array(
				'id'          => isset( $o['id'] ) ? (string) $o['id'] : '',
				'type'        => isset( $o['type'] ) ? strtolower( (string) $o['type'] ) : '',
				'distributor' => isset( $o['distributor'] ) ? (string) $o['distributor'] : '',
				'status'      => isset( $o['status'] ) ? (string) $o['status'] : '',
				'suburb'      => isset( $o['suburb'] ) ? (string) $o['suburb'] : '',
				'postcode'    => isset( $o['postcode'] ) ? (string) $o['postcode'] : '',
				'area'        => isset( $o['areaDescription'] ) ? (string) $o['areaDescription'] : '',
				'customers'   => isset( $o['customersAffected'] ) ? (int) $o['customersAffected'] : 0,
				'start'       => nx_po_iso( isset( $o['reportedAt'] ) ? $o['reportedAt'] : null ),
				'end'         => nx_po_iso( isset( $o['estimatedRestoration'] ) ? $o['estimatedRestoration'] : null ),
				'lat'         => isset( $o['latitude'] ) ? round( (float) $o['latitude'], 5 ) : null,
				'lng'         => isset( $o['longitude'] ) ? round( (float) $o['longitude'], 5 ) : null,
			);
		}
		return $out;
	}

	function nx_po_log( $msg ) {
		update_option( 'nx_po_last_error', gmdate( 'c' ) . ' ' . $msg, false );
	}

	/**
	 * Fetch the feed. Returns true when new data was stored.
	 * Never replaces good data with bad, and never goes back to an older feed.
	 */
	function nx_po_refresh( $force = false ) {
		$stored  = get_option( NX_PO_OPT );
		$headers = array( 'Accept' => 'application/json' );
		if ( ! $force && is_array( $stored ) && ! empty( $stored['etag'] ) ) {
			$headers['If-None-Match'] = $stored['etag'];
		}
		$r = wp_remote_get(
			NX_PO_FEED,
			array(
				'timeout'    => 12,
				'headers'    => $headers,
				'user-agent' => 'nexusenergy.au power-outage-map',
			)
		);
		if ( is_wp_error( $r ) ) {
			nx_po_log( 'fetch failed: ' . $r->get_error_message() );
			return false;
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		if ( 304 === $code && is_array( $stored ) ) {
			$stored['checkedAt'] = time();
			update_option( NX_PO_OPT, $stored, false );
			return false;
		}
		if ( 200 !== $code ) {
			nx_po_log( 'feed HTTP ' . $code );
			return false;
		}
		$feed = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( ! is_array( $feed ) || empty( $feed['generatedAt'] ) || ! isset( $feed['outages'] ) || ! is_array( $feed['outages'] ) || false === strtotime( $feed['generatedAt'] ) ) {
			nx_po_log( 'feed unreadable' );
			return false;
		}
		$old_at = ( is_array( $stored ) && ! empty( $stored['generatedAt'] ) ) ? strtotime( $stored['generatedAt'] ) : 0;
		$new_at = strtotime( $feed['generatedAt'] );
		if ( $old_at && $new_at < $old_at ) {
			$stored['checkedAt'] = time();
			update_option( NX_PO_OPT, $stored, false );
			return false;
		}
		$new              = nx_po_trim( $feed );
		$new['etag']      = (string) wp_remote_retrieve_header( $r, 'etag' );
		$new['checkedAt'] = time();
		update_option( NX_PO_OPT, $new, false );
		delete_option( 'nx_po_last_error' );
		if ( $new_at !== $old_at ) {
			nx_po_purge_page();
			return true;
		}
		return false;
	}

	/**
	 * Clear just this page from Breeze's file cache and from Cloudways Varnish
	 * (the URLPURGE call Breeze itself uses for one URL; a plain PURGE would empty
	 * Varnish for the whole site).
	 */
	function nx_po_purge_page() {
		$url = get_permalink( NX_PO_PAGE_ID );
		if ( ! $url ) {
			return;
		}
		if ( function_exists( 'breeze_purge_local_cache_for_urls' ) && function_exists( 'breeze_get_cache_base_path' ) ) {
			try {
				breeze_purge_local_cache_for_urls( array( $url ), breeze_get_cache_base_path() );
			} catch ( Throwable $e ) {
				nx_po_log( 'breeze purge failed: ' . $e->getMessage() );
			}
		}
		$p    = wp_parse_url( $url );
		$path = isset( $p['path'] ) ? $p['path'] : '/';
		foreach ( array( 'http', 'https' ) as $scheme ) {
			wp_remote_request(
				$scheme . '://127.0.0.1' . $path,
				array(
					'method'    => 'URLPURGE',
					'headers'   => array( 'Host' => $p['host'] ),
					'sslverify' => false,
					'timeout'   => 3,
					'blocking'  => false,
				)
			);
		}
		update_option( 'nx_po_last_purge', gmdate( 'c' ), false );
	}

	/** Stored data, fetching once if there is none or the scheduler has stalled. */
	function nx_po_data() {
		$d     = get_option( NX_PO_OPT );
		$stale = ! is_array( $d ) || empty( $d['checkedAt'] ) || ( time() - (int) $d['checkedAt'] ) > 1800;
		if ( $stale && ! get_transient( 'nx_po_lock' ) ) {
			set_transient( 'nx_po_lock', 1, 120 );
			nx_po_refresh( ! is_array( $d ) );
			$d = get_option( NX_PO_OPT );
		}
		return ( is_array( $d ) && ! empty( $d['generatedAt'] ) ) ? $d : null;
	}

	function nx_po_suburb_name( $s ) {
		$s = trim( preg_replace( '/\s+/', ' ', (string) $s ) );
		if ( $s === strtoupper( $s ) ) {
			$s = ucwords( strtolower( $s ), " -'" );
		}
		return $s;
	}

	function nx_po_clock( DateTimeImmutable $d ) {
		return $d->format( 'g:i a' );
	}

	/** Planned outages that have not finished and start within NX_PO_DAYS, grouped by day then suburb. */
	function nx_po_upcoming( array $d ) {
		$tz    = nx_po_tz();
		$now   = new DateTimeImmutable( 'now', $tz );
		$today = $now->setTime( 0, 0 );
		$limit = $today->modify( '+' . NX_PO_DAYS . ' days' );
		$days  = array();
		$stats = array(
			'outages'   => 0,
			'customers' => 0,
			'suburbs'   => array(),
			'last'      => null,
		);
		foreach ( $d['outages'] as $o ) {
			if ( 'planned' !== $o['type'] || (int) $o['customers'] <= 1 || '' === trim( $o['suburb'] ) || empty( $o['start'] ) ) {
				continue; // Single-customer outages are left off, as they are on the map.
			}
			try {
				$start = new DateTimeImmutable( $o['start'] );
				$start = $start->setTimezone( $tz );
				$end   = empty( $o['end'] ) ? null : ( new DateTimeImmutable( $o['end'] ) )->setTimezone( $tz );
			} catch ( Exception $e ) {
				continue;
			}
			if ( $end && $end <= $start ) {
				$end = null;
			}
			$finish = $end ? $end : $start->modify( '+4 hours' );
			if ( $finish < $now || $start >= $limit ) {
				continue;
			}
			$day  = ( $start < $today ? $today : $start )->format( 'Y-m-d' );
			$name = nx_po_suburb_name( $o['suburb'] );
			$key  = strtolower( $name ) . '|' . $o['postcode'];
			if ( ! isset( $days[ $day ][ $key ] ) ) {
				$days[ $day ][ $key ] = array(
					'suburb'    => $name,
					'postcode'  => $o['postcode'],
					'count'     => 0,
					'customers' => 0,
					'start'     => $start,
					'end'       => $end,
					'dist'      => array(),
				);
			}
			$g = $days[ $day ][ $key ];
			++$g['count'];
			$g['customers'] += (int) $o['customers'];
			if ( $start < $g['start'] ) {
				$g['start'] = $start;
			}
			if ( $end && ( ! $g['end'] || $end > $g['end'] ) ) {
				$g['end'] = $end;
			}
			$g['dist'][ $o['distributor'] ] = true;
			$days[ $day ][ $key ]           = $g;

			++$stats['outages'];
			$stats['customers']       += (int) $o['customers'];
			$stats['suburbs'][ $key ] = true;
			if ( ! $stats['last'] || $start > $stats['last'] ) {
				$stats['last'] = $start;
			}
		}
		ksort( $days );
		foreach ( $days as $k => $groups ) {
			uasort(
				$groups,
				function ( $a, $b ) {
					return strcasecmp( $a['suburb'], $b['suburb'] ) ?: ( $a['start'] <=> $b['start'] );
				}
			);
			$days[ $k ] = $groups;
		}
		$stats['suburbs'] = count( $stats['suburbs'] );
		return array(
			'days'  => $days,
			'stats' => $stats,
			'today' => $today,
		);
	}

	function nx_po_stamp( $d ) {
		if ( ! $d ) {
			return '';
		}
		$at = ( new DateTimeImmutable( $d['generatedAt'] ) )->setTimezone( nx_po_tz() );
		return '<time datetime="' . esc_attr( gmdate( 'c', $at->getTimestamp() ) ) . '">' . esc_html( $at->format( 'D j M, g:i a' ) ) . '</time>';
	}

	function nx_po_is_old( $d ) {
		return $d && ( time() - strtotime( $d['generatedAt'] ) ) > 48 * HOUR_IN_SECONDS;
	}

	function nx_po_css() {
		return '<style id="nx-po-css">
.nx-po-top{margin:8px 0 18px;max-width:880px}
.nx-po-top .nx-po-h1{font-size:28px;line-height:1.15;font-weight:700;color:#1E2224;margin:0 0 8px;letter-spacing:-.01em}
.nx-po-lede{font-size:16px;line-height:1.55;color:#3a4044;margin:0 0 12px}
.nx-po-stamp{display:flex;flex-wrap:wrap;align-items:center;gap:6px 14px;font-size:14px;line-height:1.4;color:#3a4044;margin:0}
.nx-po-stamp strong{color:#1E2224;font-weight:600}
.nx-po-jump{color:#087A43;font-weight:600;text-decoration:underline;text-underline-offset:3px;min-height:44px;display:inline-flex;align-items:center}
.nx-po-warn{background:#FFF6E5;border-left:4px solid #B76E00;padding:10px 12px;margin:12px 0 0;font-size:14px;color:#1E2224}
.nx-po{margin:28px 0 8px;scroll-margin-top:90px}
.nx-po h2{font-size:22px;line-height:1.2;font-weight:700;color:#1E2224;margin:0 0 6px}
.nx-po-sum{font-size:15px;line-height:1.5;color:#3a4044;margin:0 0 16px}
.nx-po-day{border:1px solid #DFE1DD;border-radius:8px;margin:0 0 10px;background:#fff}
.nx-po-day>summary{list-style:none;cursor:pointer;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:4px 12px;min-height:52px;padding:10px 44px 10px 14px;position:relative;font-weight:600;color:#1E2224}
.nx-po-day>summary::-webkit-details-marker{display:none}
.nx-po-day>summary::after{content:"";position:absolute;right:18px;top:50%;width:9px;height:9px;border-right:2px solid #1E2224;border-bottom:2px solid #1E2224;transform:translateY(-70%) rotate(45deg);transition:transform .15s}
.nx-po-day[open]>summary::after{transform:translateY(-30%) rotate(-135deg)}
.nx-po-day>summary:focus-visible{outline:2px solid #087A43;outline-offset:2px;border-radius:8px}
.nx-po-day>summary span{font-weight:400;font-size:14px;color:#4a5157}
.nx-po-list{list-style:none;margin:0;padding:0 14px 6px;border-top:1px solid #ECEDE9}
.nx-po-list li{display:grid;grid-template-columns:1fr auto;gap:2px 12px;padding:10px 0;border-bottom:1px solid #ECEDE9;font-size:15px;line-height:1.4;margin:0}
.nx-po-list li:last-child{border-bottom:0}
.nx-po-list b{font-weight:600;color:#1E2224}
.nx-po-list b i{font-style:normal;font-weight:400;color:#5c6368;margin-left:6px}
.nx-po-list li>span{color:#1E2224;text-align:right;white-space:nowrap}
.nx-po-list li>small{grid-column:1/-1;font-size:13px;color:#5c6368}
.nx-po-cta{background:#1E2224;color:#fff;border-radius:8px;padding:20px 18px;margin:22px 0 14px}
.nx-po-cta h3{color:#fff;font-size:20px;line-height:1.25;margin:0 0 6px;font-weight:700}
.nx-po-cta p{color:#D9DCDE;margin:0 0 14px;font-size:15px;line-height:1.55}
.nx-po-btns{display:flex;flex-wrap:wrap;gap:10px}
.nx-po-btns a{display:inline-flex;align-items:center;justify-content:center;min-height:46px;padding:10px 16px;border-radius:4px;font-weight:600;font-size:15px;text-decoration:none!important;flex:1 1 200px}
.nx-po-btns .nx-po-go{background:#08844A;color:#fff!important;border:2px solid #08844A}
.nx-po-btns .nx-po-go:hover{background:#066B3C;border-color:#066B3C}
.nx-po-btns .nx-po-call{background:transparent;color:#fff!important;border:2px solid rgba(255,255,255,.7)}
.nx-po-note{font-size:13px;line-height:1.55;color:#5c6368;margin:0 0 6px}
.nx-po-note a{color:#087A43}
@media (min-width:768px){.nx-po-top .nx-po-h1{font-size:34px}.nx-po h2{font-size:26px}.nx-po-list li{grid-template-columns:minmax(0,1.3fr) minmax(0,1fr) auto}.nx-po-list li>small{grid-column:auto;text-align:left;font-size:14px}.nx-po-list li>span{order:3}.nx-po-btns a{flex:0 0 auto}}
</style>';
	}

	/** Hides days that have passed, labels today and tomorrow (Melbourne), opens the first day left. */
	function nx_po_day_script() {
		return '<script>(function(){try{var f=new Intl.DateTimeFormat("en-CA",{timeZone:"Australia/Melbourne",year:"numeric",month:"2-digit",day:"2-digit"}),t=f.format(new Date()),m=f.format(new Date(Date.now()+864e5)),ds=document.querySelectorAll("#planned-outages .nx-po-day[data-day]"),first=true;for(var i=0;i<ds.length;i++){var d=ds[i],k=d.getAttribute("data-day"),s=d.querySelector("summary");if(k<t){d.hidden=true;d.open=false;continue;}if(k===t||k===m){s.insertBefore(document.createTextNode(k===t?"Today, ":"Tomorrow, "),s.firstChild);}if(first){d.open=true;first=false;}else if(d.hasAttribute("data-first")){d.open=false;}}}catch(e){}})();</script>';
	}

	function nx_po_render_top( $d ) {
		$h  = nx_po_css();
		$h .= '<div class="nx-po-top">';
		$h .= '<h1 class="nx-po-h1">Power outage map for Victoria</h1>';
		$h .= '<p class="nx-po-lede">Planned and unplanned power outages from all five Victorian electricity distributors on one map. Search your suburb or postcode, or see the planned outages listed by day below the map.</p>';
		$h .= '<p class="nx-po-stamp">';
		if ( $d ) {
			$h .= '<span>Updated daily. Last update <strong>' . nx_po_stamp( $d ) . '</strong> Melbourne time.</span>';
		} else {
			$h .= '<span>Updated daily.</span>';
		}
		$h .= '<a class="nx-po-jump" href="#planned-outages">Planned outages by suburb</a></p>';
		if ( nx_po_is_old( $d ) ) {
			$h .= '<p class="nx-po-warn">This data is older than usual. Check your distributor\'s outage page before you plan around it.</p>';
		}
		$h .= '</div>';
		return $h;
	}

	function nx_po_render_list( $d ) {
		$h = '<section class="nx-po" id="planned-outages" aria-labelledby="nx-po-h">';
		$h .= '<h2 id="nx-po-h">Planned power outages in Victoria, next ' . (int) NX_PO_DAYS . ' days</h2>';

		if ( ! $d ) {
			$h .= '<p class="nx-po-sum">The planned outage list is not available right now. The map above loads the same data directly, or check your distributor\'s outage page below.</p>';
		} else {
			$u = nx_po_upcoming( $d );
			$s = $u['stats'];
			if ( ! $u['days'] ) {
				$h .= '<p class="nx-po-sum">No planned outages are listed for the next ' . (int) NX_PO_DAYS . ' days. Distributors post planned works as they schedule them, so check back. Last update ' . nx_po_stamp( $d ) . '.</p>';
			} else {
				$h .= '<p class="nx-po-sum">' . number_format_i18n( $s['outages'] ) . ' planned outages in ' . number_format_i18n( $s['suburbs'] ) . ' areas, affecting ' . number_format_i18n( $s['customers'] ) . ' customers. Last update ' . nx_po_stamp( $d ) . ' Melbourne time.</p>';
				$first    = true;
				foreach ( $u['days'] as $day => $groups ) {
					// Dates only in the HTML: a cached copy must never call yesterday "today".
					// The script below adds Today / Tomorrow in the visitor's browser.
					$dt    = new DateTimeImmutable( $day, nx_po_tz() );
					$label = $dt->format( 'D j M' );
					$n_out = 0;
					foreach ( $groups as $g ) {
						$n_out += $g['count'];
					}
					$h .= '<details class="nx-po-day" data-day="' . esc_attr( $day ) . '"' . ( $first ? ' open data-first' : '' ) . '><summary>' . esc_html( $label ) . ' <span>' . count( $groups ) . ( 1 === count( $groups ) ? ' area' : ' areas' ) . ', ' . $n_out . ( 1 === $n_out ? ' outage' : ' outages' ) . '</span></summary><ul class="nx-po-list">';
					foreach ( $groups as $g ) {
						$time = nx_po_clock( $g['start'] );
						if ( $g['end'] ) {
							$time .= ' to ' . nx_po_clock( $g['end'] );
							if ( $g['end']->format( 'Y-m-d' ) !== $g['start']->format( 'Y-m-d' ) ) {
								$time .= ' ' . $g['end']->format( 'D' );
							}
						} else {
							$time = 'From ' . $time;
						}
						$meta = implode( ', ', array_keys( $g['dist'] ) ) . ', ' . number_format_i18n( $g['customers'] ) . ' customers';
						if ( $g['count'] > 1 ) {
							$meta .= ', ' . $g['count'] . ' outages';
						}
						$h .= '<li><b>' . esc_html( $g['suburb'] ) . ( $g['postcode'] ? '<i>' . esc_html( $g['postcode'] ) . '</i>' : '' ) . '</b><span>' . esc_html( $time ) . '</span><small>' . esc_html( $meta ) . '</small></li>';
					}
					$h    .= '</ul></details>';
					$first = false;
				}
				$h .= nx_po_day_script();
			}
		}

		$h .= '<div class="nx-po-cta"><h3>Planned outage at your site?</h3><p>Victorian distributors have to give affected customers written notice at least four business days before planned works. That is enough time for Nexus to have a generator delivered, connected and running before the power goes off, so your business keeps trading.</p><div class="nx-po-btns"><a class="nx-po-go" href="' . esc_url( home_url( '/planned-power-outage-generator-hire/' ) ) . '">Plan generator backup</a><a class="nx-po-call" href="tel:1300639500">Call 1300 639 500</a></div></div>';

		$h .= '<p class="nx-po-note">Collected by Nexus from the outage listings of <a href="https://www.powercor.com.au/power-outages-and-emergencies/live-outage-map/" rel="nofollow noopener">Powercor</a>, <a href="https://www.citipower.com.au/power-outages-and-emergencies/live-outage-map/" rel="nofollow noopener">CitiPower</a>, <a href="https://www.outagetracker.com.au/" rel="nofollow noopener">AusNet</a>, <a href="https://www.unitedenergy.com.au/outage-map/" rel="nofollow noopener">United Energy</a> and <a href="https://poweroutages.jemena.com.au/" rel="nofollow noopener">Jemena</a>, and updated daily. Times are the distributor\'s estimates and can change, so confirm with your distributor. Outages affecting a single customer are not listed. Unplanned faults show on the map above. For fallen powerlines or a life support emergency, call your distributor or 000.</p>';
		$h .= '</section>';
		return $h;
	}

	function nx_po_dataset( $d ) {
		$ds = array(
			'@context'            => 'https://schema.org',
			'@type'               => 'Dataset',
			'name'                => 'Victorian power outages: planned and unplanned',
			'description'         => 'Planned and unplanned electricity outages across Victoria, Australia, collected from the Powercor, CitiPower, AusNet, United Energy and Jemena outage listings. Each record gives the distributor, suburb, postcode, scheduled or reported start, estimated restoration time and customers affected. Updated daily.',
			'url'                 => get_permalink( NX_PO_PAGE_ID ),
			'keywords'            => array( 'power outage', 'planned power outage', 'electricity', 'Victoria', 'Australia', 'Powercor', 'CitiPower', 'AusNet', 'United Energy', 'Jemena' ),
			'isAccessibleForFree' => true,
			'spatialCoverage'     => array(
				'@type' => 'Place',
				'name'  => 'Victoria, Australia',
			),
			'creator'             => array(
				'@type' => 'Organization',
				'name'  => 'Nexus Generator Hire & Electrical',
				'url'   => home_url( '/' ),
			),
			'distribution'        => array(
				array(
					'@type'          => 'DataDownload',
					'encodingFormat' => 'application/json',
					'contentUrl'     => rest_url( 'nexus/v1/outages' ),
				),
			),
		);
		if ( $d ) {
			$ds['dateModified'] = gmdate( 'c', strtotime( $d['generatedAt'] ) );
			$u                  = nx_po_upcoming( $d );
			if ( $u['stats']['last'] ) {
				$ds['temporalCoverage'] = $u['today']->format( 'Y-m-d' ) . '/' . $u['stats']['last']->format( 'Y-m-d' );
			}
		}
		return $ds;
	}
}

// Schedule: every 15 minutes (conditional GET, so most checks are a 304).
add_filter(
	'cron_schedules',
	function ( $s ) {
		if ( ! isset( $s['nx_po_15min'] ) ) {
			$s['nx_po_15min'] = array(
				'interval' => 900,
				'display'  => 'Every 15 minutes (outage feed)',
			);
		}
		return $s;
	}
);
add_action(
	'nx_po_refresh_event',
	function () {
		$changed = nx_po_refresh( false );
		// New day in Melbourne: re-render so the list drops yesterday's outages.
		$today = ( new DateTimeImmutable( 'now', nx_po_tz() ) )->format( 'Y-m-d' );
		if ( get_option( 'nx_po_purge_day' ) !== $today ) {
			if ( ! $changed ) {
				nx_po_purge_page();
			}
			update_option( 'nx_po_purge_day', $today, false );
		}
	}
);
add_action(
	'init',
	function () {
		if ( ! wp_next_scheduled( 'nx_po_refresh_event' ) ) {
			wp_schedule_event( time() + 60, 'nx_po_15min', 'nx_po_refresh_event' );
		}
	}
);

// Head: meta description, og and twitter text, Dataset JSON-LD.
add_action(
	'wp_head',
	function () {
		if ( ! is_page( NX_PO_PAGE_ID ) ) {
			return;
		}
		$d = nx_po_data();
		echo '<meta name="description" content="' . esc_attr( NX_PO_DESC ) . '" data-source="nexus-outage-map" />' . "\n";
		echo '<meta property="og:description" content="' . esc_attr( NX_PO_DESC ) . '" data-source="nexus-outage-map" />' . "\n";
		echo '<meta name="twitter:description" content="' . esc_attr( NX_PO_DESC ) . '" data-source="nexus-outage-map" />' . "\n";
		echo '<script type="application/ld+json" data-source="nexus-outage-map">' . wp_json_encode( nx_po_dataset( $d ), JSON_UNESCAPED_SLASHES ) . '</script>' . "\n";
	},
	5
);

// Page: visible H1 and stamp above the map, planned outage list below it.
add_filter(
	'the_content',
	function ( $c ) {
		static $done = false;
		if ( $done || ! is_page( NX_PO_PAGE_ID ) || ! in_the_loop() || ! is_main_query() ) {
			return $c;
		}
		$done = true;
		$d    = nx_po_data();
		return nx_po_render_top( $d ) . $c . nx_po_render_list( $d );
	},
	20
);

// The theme's hidden "Power Outage Map" H1 goes; the visible one above replaces it.
add_filter(
	'astra_the_title_enabled',
	function ( $on ) {
		return is_page( NX_PO_PAGE_ID ) ? false : $on;
	}
);

// Cache hints and a header to check which feed a cached copy holds.
add_action(
	'template_redirect',
	function () {
		if ( ! is_page( NX_PO_PAGE_ID ) || headers_sent() ) {
			return;
		}
		$d = get_option( NX_PO_OPT );
		header( 'Cache-Control: public, max-age=0, s-maxage=1800' );
		if ( is_array( $d ) && ! empty( $d['generatedAt'] ) ) {
			header( 'X-Nexus-Outage-Data: ' . preg_replace( '/[^0-9T:.+\-Z]/', '', $d['generatedAt'] ) );
		}
	},
	99
);

// The feed on this domain: /wp-json/nexus/v1/outages
add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'nexus/v1',
			'/outages',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => function () {
					$d = nx_po_data();
					if ( ! $d ) {
						return new WP_Error( 'nx_po_unavailable', 'Outage data is not available right now.', array( 'status' => 503 ) );
					}
					$res = new WP_REST_Response(
						array(
							'generatedAt'     => gmdate( 'c', strtotime( $d['generatedAt'] ) ),
							'checkedAt'       => empty( $d['checkedAt'] ) ? null : gmdate( 'c', (int) $d['checkedAt'] ),
							'updateFrequency' => 'daily',
							'page'            => get_permalink( NX_PO_PAGE_ID ),
							'publisher'       => 'Nexus Generator Hire & Electrical',
							'count'           => count( $d['outages'] ),
							'outages'         => $d['outages'],
						)
					);
					$res->header( 'Cache-Control', 'public, max-age=600' );
					return $res;
				},
			)
		);
	}
);
