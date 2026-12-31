<?php
/**
 * Claim invitations: bulk tools on the admin page.
 * - Send to all ready listings (batches of 20, stops at the daily limit).
 * - Find missing emails on the businesses' own websites (batches of 4),
 *   with the same consent rules as the finder (personal addresses in consent
 *   countries get PERSONAL-NO-SEND and later only the plain notice).
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function ssm_bulk_check() {
	if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'ssm_claim_bulk', 'nonce', false ) ) {
		wp_send_json_error( 'Not allowed.' );
	}
}

add_action( 'wp_ajax_ssm_claim_bulk_send', function () {
	ssm_bulk_check();
	$left = max( 0, (int) ssm_claim_get()['limit'] - ssm_claim_sent_today() );
	if ( ! $left ) {
		wp_send_json_success( array( 'done' => true, 'sent' => 0, 'lines' => array(), 'remaining' => ssm_claim_query( array( 'filter' => 'ready', 'per_page' => 1 ) )['total'], 'reason' => 'Daily limit reached – the rest will go tomorrow.' ) );
	}
	$skip_key = 'ssm_bulk_skip_' . get_current_user_id();
	$skip     = ! empty( $_POST['first'] ) ? array() : (array) get_transient( $skip_key );
	$ids      = get_posts( array(
		'post_type'      => ssm_claim_post_type(),
		'post_status'    => 'publish',
		'posts_per_page' => min( 20, $left ),
		'fields'         => 'ids',
		'orderby'        => 'title',
		'order'          => 'ASC',
		'post__not_in'   => $skip, // phpcs:ignore
		'meta_query'     => array( // phpcs:ignore
			array( 'key' => '_awd_unclaimed', 'compare' => 'EXISTS' ),
			array( 'key' => '_ssm_claim_email', 'compare' => 'EXISTS' ),
			array( 'key' => '_ssm_claim_status', 'compare' => 'NOT EXISTS' ),
		),
	) );
	if ( ! $ids ) {
		wp_send_json_success( array( 'done' => true, 'sent' => 0, 'lines' => array(), 'remaining' => 0, 'reason' => 'Nothing left to send.' ) );
	}
	$res   = ssm_claim_send( $ids, array( 'via' => 'admin-bulk' ) );
	if ( ! empty( $res['error'] ) ) {
		wp_send_json_error( $res['error'] );
	}
	$sent  = 0;
	$lines = array();
	foreach ( (array) ( $res['results'] ?? array() ) as $r ) {
		$ok = 'sent' === (string) $r['result'];
		$sent += $ok ? 1 : 0;
		if ( ! $ok ) {
			$skip[] = (int) $r['id'];
		}
		$lines[] = ( $ok ? '✓ ' : '– ' ) . ( $r['name'] ?? ( '#' . $r['id'] ) ) . ': ' . $r['result'];
	}
	set_transient( $skip_key, array_values( array_unique( $skip ) ), HOUR_IN_SECONDS );
	$remaining = max( 0, ssm_claim_query( array( 'filter' => 'ready', 'per_page' => 1 ) )['total'] - count( $skip ) );
	$limit_hit = ssm_claim_sent_today() >= (int) ssm_claim_get()['limit'];
	wp_send_json_success( array( 'done' => ( ! $remaining || $limit_hit ), 'sent' => $sent, 'lines' => $lines, 'remaining' => $remaining, 'reason' => $limit_hit ? 'Daily limit reached – the rest will go tomorrow.' : '' ) );
} );

function ssm_bulk_find_query( $count = false ) {
	$q = new WP_Query( array(
		'post_type'      => ssm_claim_post_type(),
		'post_status'    => 'publish',
		'posts_per_page' => $count ? 1 : 8,
		'fields'         => 'ids',
		'orderby'        => 'ID',
		'order'          => 'DESC',
		'no_found_rows'  => ! $count,
		'meta_query'     => array( // phpcs:ignore
			array( 'key' => '_awd_unclaimed', 'compare' => 'EXISTS' ),
			array( 'key' => '_ssm_claim_email', 'compare' => 'NOT EXISTS' ),
			array( 'key' => '_awenly_website', 'value' => '', 'compare' => '!=' ),
			array( 'key' => '_ssm_email_checked', 'compare' => 'NOT EXISTS' ),
		),
	) );
	return $count ? (int) $q->found_posts : $q->posts;
}

add_action( 'wp_ajax_ssm_claim_bulk_find', function () {
	ssm_bulk_check();
	wp_send_json_success( ssm_bulk_find_step( 22 ) );
} );

/** One batch of "find missing emails"; also used by the claim-find-emails ability. */
function ssm_bulk_find_step( $budget = 22 ) {
	$deadline = time() + max( 5, min( 50, (int) $budget ) );
	$lines    = array();
	$found    = 0;
	foreach ( ssm_bulk_find_query() as $id ) {
		if ( time() >= $deadline ) {
			break;
		}
		$name = html_entity_decode( get_the_title( $id ), ENT_QUOTES );
		$site = (string) get_post_meta( $id, '_awenly_website', true );
		$f    = ssm_business_find_email( $site, $deadline + 6, $name );
		update_post_meta( $id, '_ssm_email_checked', time() );
		if ( function_exists( 'ssm_business_save_extras' ) ) {
			ssm_business_save_extras( $id, array( 'socials' => $f['socials'] ?? array(), 'phone' => $f['phone'] ?? '', 'kind' => $f['kind'] ?? '' ) );
		}
		if ( empty( $f['email'] ) ) {
			$lines[] = '– ' . $name . ': no email on the website';
			continue;
		}
		$loc      = (string) get_post_meta( $id, '_awenly_location', true );
		$personal = 'generic' !== ( $f['kind'] ?? '' );
		$note     = 'Found on business website ' . ( $f['source'] ?? $site );
		if ( 'other' === ( $f['kind'] ?? '' ) ) {
			$note = 'CHECK: address on another domain | ' . $note;
		} elseif ( $personal && function_exists( 'ssm_business_is_consent_country' ) && ssm_business_is_consent_country( $loc ) ) {
			$note = 'PERSONAL-NO-SEND | ' . $note;
		}
		$r = ssm_claim_set_email( $id, $f['email'], $note );
		if ( ! is_wp_error( $r ) ) {
			$found++;
			$lines[] = '✓ ' . $name . ': ' . $f['email'] . ( 0 === strpos( $note, 'PERSONAL' ) ? ' (personal – plain notice only)' : ( 0 === strpos( $note, 'CHECK' ) ? ' (other domain – check before sending)' : '' ) );
		}
	}
	$remaining = ssm_bulk_find_query( true );
	return array( 'done' => ! $remaining, 'found' => $found, 'lines' => $lines, 'remaining' => $remaining );
}

add_action( 'admin_footer', function () {
	if ( 'ssm-claims' !== ( $_GET['page'] ?? '' ) ) { // phpcs:ignore
		return;
	}
	$ready   = ssm_claim_query( array( 'filter' => 'ready', 'per_page' => 1 ) )['total'];
	$tocheck = ssm_bulk_find_query( true );
	$left    = max( 0, (int) ssm_claim_get()['limit'] - ssm_claim_sent_today() );
	?>
	<div id="ssm-bulk" style="background:#fff;border:1px solid #c3c4c7;border-left:4px solid #5b2bb5;padding:12px 16px;margin:14px 0">
		<strong>Bulk tools</strong>
		<p style="margin:8px 0">
			<button type="button" class="button button-primary" id="ssm-bulk-send"<?php disabled( ! $ready || ! $left ); ?>>Send to all ready (<?php echo (int) $ready; ?>)</button>
			<span class="description">up to today's limit – <?php echo (int) $left; ?> left today; the rest can go tomorrow.</span>
		</p>
		<p style="margin:8px 0">
			<button type="button" class="button" id="ssm-bulk-find"<?php disabled( ! $tocheck ); ?>>Find missing emails (<?php echo (int) $tocheck; ?> websites to check)</button>
			<span class="description">checks each business website once; nothing is sent.</span>
		</p>
		<div id="ssm-bulk-log" style="display:none;max-height:260px;overflow:auto;background:#f6f7f7;padding:8px 10px;font:12px/1.5 monospace;white-space:pre-wrap"></div>
	</div>
	<script>
	(function () {
		var box = document.getElementById('ssm-bulk'), wrap = document.querySelector('.wrap h1');
		if (wrap && wrap.parentNode) { wrap.parentNode.insertBefore(box, wrap.nextSibling); }
		var log = document.getElementById('ssm-bulk-log'), nonce = <?php echo wp_json_encode( wp_create_nonce( 'ssm_claim_bulk' ) ); ?>;
		function say(t) { log.style.display = 'block'; log.textContent += t + '\n'; log.scrollTop = log.scrollHeight; }
		function run(action, btn, total) {
			btn.disabled = true; var done = 0, first = true;
			(function step() {
				var fd = new FormData(); fd.append('action', action); fd.append('nonce', nonce); if (first) { fd.append('first', '1'); first = false; }
				fetch(ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
					if (!j.success) { say('✗ ' + j.data); btn.disabled = false; return; }
					(j.data.lines || []).forEach(say);
					done += (j.data.sent || j.data.found || 0);
					say('… ' + (action === 'ssm_claim_bulk_send' ? 'sent so far: ' : 'emails found so far: ') + done + ', remaining: ' + j.data.remaining);
					if (j.data.done) { say('■ Finished. ' + (j.data.reason || '') + ' Reload the page to see the list.'); return; }
					setTimeout(step, 800);
				}).catch(function () { say('✗ connection problem – click the button again to continue.'); btn.disabled = false; });
			})();
		}
		document.getElementById('ssm-bulk-send').addEventListener('click', function () {
			if (confirm('Send the invitation to all listings that are ready (up to today\'s limit)?')) { run('ssm_claim_bulk_send', this); }
		});
		document.getElementById('ssm-bulk-find').addEventListener('click', function () { run('ssm_claim_bulk_find', this); });
	})();
	</script>
	<?php
} );

/* ------------------------------------------------------------------ *
 * 1.6.5: find websites for listings with no website and no email,
 * via SerpApi Google Maps (1 search per listing, each listing once).
 * ------------------------------------------------------------------ */
function ssm_bulk_site_query( $count = false ) {
	$q = new WP_Query( array(
		'post_type'      => ssm_claim_post_type(),
		'post_status'    => 'publish',
		'posts_per_page' => $count ? 1 : 6,
		'fields'         => 'ids',
		'orderby'        => 'ID',
		'order'          => 'DESC',
		'no_found_rows'  => ! $count,
		'meta_query'     => array( // phpcs:ignore
			array( 'key' => '_awd_unclaimed', 'compare' => 'EXISTS' ),
			array( 'key' => '_ssm_claim_email', 'compare' => 'NOT EXISTS' ),
			array( 'key' => '_ssm_site_looked_up', 'compare' => 'NOT EXISTS' ),
			array(
				'relation' => 'OR',
				array( 'key' => '_awenly_website', 'compare' => 'NOT EXISTS' ),
				array( 'key' => '_awenly_website', 'value' => '' ),
			),
		),
	) );
	return $count ? (int) $q->found_posts : $q->posts;
}

function ssm_bulk_name_key( $s ) {
	$s = strtolower( remove_accents( html_entity_decode( (string) $s, ENT_QUOTES ) ) );
	$s = preg_replace( '/\b(the|and|ltd|limited|clinic|centre|center|studio|studios|cic)\b/', ' ', $s );
	return trim( preg_replace( '/[^a-z0-9]+/', ' ', $s ) );
}

function ssm_bulk_same_business( $a, $b ) {
	$a = ssm_bulk_name_key( $a );
	$b = ssm_bulk_name_key( $b );
	if ( '' === $a || '' === $b ) {
		return false;
	}
	if ( false !== strpos( $a, $b ) || false !== strpos( $b, $a ) ) {
		return true;
	}
	similar_text( $a, $b, $pct );
	return $pct >= 70;
}

function ssm_bulk_site_step( $budget = 15 ) {
	$key = function_exists( 'ssm_serp_key' ) ? ssm_serp_key() : '';
	if ( ! $key ) {
		return array( 'done' => true, 'found' => 0, 'lines' => array( '✗ No SerpApi key saved (Events → Google events import).' ), 'remaining' => ssm_bulk_site_query( true ) );
	}
	$deadline = time() + max( 5, min( 50, (int) $budget ) );
	$lines    = array();
	$found    = 0;
	foreach ( ssm_bulk_site_query() as $id ) {
		if ( time() >= $deadline ) {
			break;
		}
		$name = html_entity_decode( get_the_title( $id ), ENT_QUOTES );
		$loc  = (string) get_post_meta( $id, '_awenly_location', true );
		$res  = wp_remote_get( add_query_arg( array_map( 'rawurlencode', array( 'engine' => 'google_maps', 'type' => 'search', 'q' => $name . ', ' . $loc, 'hl' => 'en', 'api_key' => $key ) ), 'https://serpapi.com/search.json' ), array( 'timeout' => 25 ) );
		if ( function_exists( 'awd_gi_count' ) ) {
			awd_gi_count( 1 );
		}
		update_post_meta( $id, '_ssm_site_looked_up', time() );
		if ( is_wp_error( $res ) ) {
			$lines[] = '– ' . $name . ': search failed (' . $res->get_error_message() . ')';
			continue;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! empty( $data['error'] ) && false === stripos( $data['error'], "hasn't returned any results" ) ) {
			delete_post_meta( $id, '_ssm_site_looked_up' );
			return array( 'done' => true, 'found' => $found, 'lines' => array_merge( $lines, array( '✗ SerpApi: ' . $data['error'] ) ), 'remaining' => ssm_bulk_site_query( true ) );
		}
		$cands = array();
		if ( ! empty( $data['place_results'] ) ) {
			$cands[] = $data['place_results'];
		}
		$cands = array_merge( $cands, array_slice( (array) ( $data['local_results'] ?? array() ), 0, 5 ) );
		$hit   = null;
		foreach ( $cands as $c ) {
			if ( ! empty( $c['title'] ) && ssm_bulk_same_business( $name, $c['title'] ) ) {
				$hit = $c;
				break;
			}
		}
		if ( ! $hit || empty( $hit['website'] ) ) {
			$lines[] = '– ' . $name . ': ' . ( $hit ? 'found on Google, but no website' : 'not found on Google Maps' );
			continue;
		}
		$site = esc_url_raw( $hit['website'] );
		update_post_meta( $id, '_awenly_website', $site );
		delete_post_meta( $id, '_ssm_email_checked' );
		$found++;
		$lines[] = '✓ ' . $name . ': ' . $site;
	}
	$remaining = ssm_bulk_site_query( true );
	return array( 'done' => ! $remaining, 'found' => $found, 'lines' => $lines, 'remaining' => $remaining );
}

add_action( 'wp_ajax_ssm_claim_bulk_sites', function () {
	ssm_bulk_check();
	wp_send_json_success( ssm_bulk_site_step( 20 ) );
} );

add_action( 'admin_footer', function () {
	if ( 'ssm-claims' !== ( $_GET['page'] ?? '' ) ) { // phpcs:ignore
		return;
	}
	$n = ssm_bulk_site_query( true );
	?>
	<script>
	(function () {
		var box = document.getElementById('ssm-bulk'); if (!box) { return; }
		var p = document.createElement('p'); p.style.margin = '8px 0';
		p.innerHTML = '<button type="button" class="button" id="ssm-bulk-sites"<?php echo $n ? '' : ' disabled'; ?>>Find websites via SerpApi (<?php echo (int) $n; ?> listings without a website)</button> <span class="description">1 SerpApi search per listing; then run "Find missing emails".</span>';
		box.insertBefore(p, document.getElementById('ssm-bulk-log'));
		document.getElementById('ssm-bulk-sites').addEventListener('click', function () {
			var btn = this, log = document.getElementById('ssm-bulk-log'), nonce = <?php echo wp_json_encode( wp_create_nonce( 'ssm_claim_bulk' ) ); ?>, total = 0;
			btn.disabled = true;
			function say(t) { log.style.display = 'block'; log.textContent += t + '\n'; log.scrollTop = log.scrollHeight; }
			(function step() {
				var fd = new FormData(); fd.append('action', 'ssm_claim_bulk_sites'); fd.append('nonce', nonce);
				fetch(ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
					if (!j.success) { say('✗ ' + j.data); btn.disabled = false; return; }
					(j.data.lines || []).forEach(say); total += j.data.found || 0;
					say('… websites found so far: ' + total + ', remaining: ' + j.data.remaining);
					if (j.data.done) { say('■ Finished. Now click "Find missing emails".'); return; }
					setTimeout(step, 800);
				}).catch(function () { say('✗ connection problem – click again to continue.'); btn.disabled = false; });
			})();
		});
	})();
	</script>
	<?php
}, 20 );
