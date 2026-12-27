<?php
/**
 * Claim invitations: one-off emails to businesses that have an unclaimed
 * directory listing, sent through the SmartSite Mail SMTP account.
 *
 * - Only listings marked unclaimed (meta _awd_unclaimed) are eligible.
 * - Every email carries a claim link, a "remove my listing" link and an
 *   unsubscribe link (also as List-Unsubscribe headers).
 * - Unsubscribed addresses are never emailed again.
 * - A daily limit protects the mailbox from spam flags.
 * - Each listing gets one invitation unless a resend is asked for explicitly.
 *
 * Admin screen: Settings → Claim invitations. Abilities (for assistants):
 * smartsite-mail/claim-status, claim-list, claim-set-email, claim-preview, claim-send.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SSM_CLAIM_OPT', 'ssm_claim_settings' );
define( 'SSM_CLAIM_OPTOUT', 'ssm_claim_optout' );
define( 'SSM_CLAIM_LOG', 'ssm_claim_log' );

function ssm_claim_post_type() {
	return apply_filters( 'ssm_claim_post_type', 'awenly_practitioner' );
}

function ssm_claim_defaults() {
	$site = get_bloginfo( 'name' );
	return array(
		'subject' => '{business} is listed on ' . $site . ' – claim your free listing',
		'body'    => "Hello {business} team,\n\n"
			. "We run {site}, a community for holistic practitioners, wellbeing centres and the people who look for them. We have added {business} to our free directory, using the information you publish about your business, so people looking for {category} in {location} can find you:\n\n"
			. "{listing_url}\n\n"
			. "The listing is free and always will be. If you claim it, you can add your own photos, services, prices and booking link, receive enquiries directly and share your events and workshops with the community.\n\n"
			. "To claim it, just reply to this email or use the button below.\n\n"
			. "If you would rather not be listed, tell us here and we will remove it: {remove_url}\n\n"
			. "Kind regards,\n{sender}",
		'address' => '',
		'logo'    => '',
		'limit'   => 20,
	);
}

function ssm_claim_logo_url() {
	$c = (array) get_option( SSM_CLAIM_OPT, array() );
	if ( ! empty( $c['logo'] ) ) {
		return $c['logo'];
	}
	if ( function_exists( 'buddyboss_theme_get_option' ) ) {
		$bb = buddyboss_theme_get_option( 'logo' );
		if ( is_array( $bb ) && ! empty( $bb['id'] ) && ( $u = wp_get_attachment_image_url( (int) $bb['id'], 'medium_large' ) ) ) {
			return $u;
		}
		if ( is_array( $bb ) && ! empty( $bb['url'] ) ) {
			return $bb['url'];
		}
	}
	$id = (int) get_theme_mod( 'custom_logo' );
	if ( $id && ( $u = wp_get_attachment_image_url( $id, 'medium' ) ) ) {
		return $u;
	}
	$u = get_site_icon_url( 192 );
	return $u ? $u : '';
}

function ssm_claim_get() {
	return wp_parse_args( (array) get_option( SSM_CLAIM_OPT, array() ), ssm_claim_defaults() );
}

/* ------------------------------------------------------------------ *
 * Data
 * ------------------------------------------------------------------ */

function ssm_claim_is_listing( $id ) {
	$id = absint( $id );
	return $id && ssm_claim_post_type() === get_post_type( $id ) && get_post_meta( $id, '_awd_unclaimed', true );
}

function ssm_claim_token( $id ) {
	$t = (string) get_post_meta( $id, '_ssm_claim_token', true );
	if ( ! $t ) {
		$t = wp_generate_password( 24, false );
		update_post_meta( $id, '_ssm_claim_token', $t );
	}
	return $t;
}

function ssm_claim_optouts() {
	return (array) get_option( SSM_CLAIM_OPTOUT, array() );
}

function ssm_claim_hash( $email ) {
	return hash( 'sha256', strtolower( trim( $email ) ) );
}

function ssm_claim_is_optout( $email ) {
	return in_array( ssm_claim_hash( $email ), ssm_claim_optouts(), true );
}

function ssm_claim_add_optout( $email ) {
	$list   = ssm_claim_optouts();
	$list[] = ssm_claim_hash( $email );
	update_option( SSM_CLAIM_OPTOUT, array_values( array_unique( $list ) ), false );
}

function ssm_claim_row( $id ) {
	$post = get_post( $id );
	$terms = wp_get_post_terms( $id, 'awenly_specialty', array( 'fields' => 'names' ) );
	return array(
		'id'         => (int) $id,
		'name'       => html_entity_decode( get_the_title( $post ), ENT_QUOTES ),
		'location'   => (string) get_post_meta( $id, '_awenly_location', true ),
		'website'    => (string) get_post_meta( $id, '_awenly_website', true ),
		'url'        => get_permalink( $post ),
		'category'   => is_wp_error( $terms ) ? '' : html_entity_decode( implode( ', ', $terms ), ENT_QUOTES ),
		'email'      => (string) get_post_meta( $id, '_ssm_claim_email', true ),
		'email_note' => (string) get_post_meta( $id, '_ssm_claim_email_note', true ),
		'status'     => (string) get_post_meta( $id, '_ssm_claim_status', true ),
		'sent_at'    => (string) get_post_meta( $id, '_ssm_claim_sent', true ),
		'remove_req' => (bool) get_post_meta( $id, '_ssm_claim_remove_requested', true ),
	);
}

function ssm_claim_query( $args = array() ) {
	$args = wp_parse_args( $args, array( 'filter' => 'all', 'search' => '', 'per_page' => 50, 'page' => 1 ) );
	$meta = array( array( 'key' => '_awd_unclaimed', 'compare' => 'EXISTS' ) );
	switch ( $args['filter'] ) {
		case 'no_email':
			$meta[] = array( 'key' => '_ssm_claim_email', 'compare' => 'NOT EXISTS' );
			break;
		case 'ready':
			$meta[] = array( 'key' => '_ssm_claim_email', 'compare' => 'EXISTS' );
			$meta[] = array( 'key' => '_ssm_claim_status', 'compare' => 'NOT EXISTS' );
			break;
		case 'sent':
			$meta[] = array( 'key' => '_ssm_claim_status', 'value' => 'sent' );
			break;
		case 'failed':
			$meta[] = array( 'key' => '_ssm_claim_status', 'value' => 'failed' );
			break;
		case 'optout':
			$meta[] = array( 'key' => '_ssm_claim_status', 'value' => 'optout' );
			break;
	}
	$q = new WP_Query( array(
		'post_type'      => ssm_claim_post_type(),
		'post_status'    => 'publish',
		'posts_per_page' => max( 1, min( 200, (int) $args['per_page'] ) ),
		'paged'          => max( 1, (int) $args['page'] ),
		's'              => (string) $args['search'],
		'meta_query'     => $meta, // phpcs:ignore
		'orderby'        => 'title',
		'order'          => 'ASC',
		'fields'         => 'ids',
		'no_found_rows'  => false,
	) );
	return array(
		'total' => (int) $q->found_posts,
		'pages' => (int) $q->max_num_pages,
		'items' => array_map( 'ssm_claim_row', $q->posts ),
	);
}

function ssm_claim_set_email( $id, $email, $note = '' ) {
	if ( ! ssm_claim_is_listing( $id ) ) {
		return new WP_Error( 'ssm_not_listing', 'Not an unclaimed listing.' );
	}
	$email = sanitize_email( $email );
	if ( '' === $email ) {
		delete_post_meta( $id, '_ssm_claim_email' );
		delete_post_meta( $id, '_ssm_claim_email_note' );
		return true;
	}
	if ( ! is_email( $email ) ) {
		return new WP_Error( 'ssm_bad_email', 'Invalid email address.' );
	}
	update_post_meta( $id, '_ssm_claim_email', $email );
	update_post_meta( $id, '_ssm_claim_email_note', sanitize_text_field( $note ) );
	return true;
}

/* ------------------------------------------------------------------ *
 * Rendering
 * ------------------------------------------------------------------ */

function ssm_claim_links( $id ) {
	$t = ssm_claim_token( $id );
	$base = home_url( '/' );
	return array(
		'claim'  => get_permalink( $id ) . '#awu-claim',
		'remove' => add_query_arg( array( 'ssm_claim' => 'remove', 'l' => $id, 't' => $t ), $base ),
		'unsub'  => add_query_arg( array( 'ssm_claim' => 'unsub', 'l' => $id, 't' => $t ), $base ),
	);
}

/** Town from a location like "Charles Street, Bath, UK" or "Mission Hills, San Diego, California, USA". */
function ssm_claim_town( $location ) {
	$parts = array_values( array_filter( array_map( 'trim', explode( ',', (string) $location ) ) ) );
	if ( ! $parts ) {
		return 'your area';
	}
	$countries = array( 'uk', 'united kingdom', 'england', 'scotland', 'wales', 'northern ireland', 'ireland', 'usa', 'united states', 'us', 'canada', 'malta', 'gibraltar', 'isle of man', 'jersey', 'guernsey' );
	$state     = false;
	while ( count( $parts ) > 1 && in_array( strtolower( end( $parts ) ), $countries, true ) ) {
		$c = strtolower( array_pop( $parts ) );
		if ( in_array( $c, array( 'usa', 'united states', 'us', 'canada' ), true ) ) {
			$state = true;
		}
	}
	if ( $state && count( $parts ) > 1 ) {
		array_pop( $parts );
	}
	return end( $parts );
}

function ssm_claim_render( $id ) {
	$c    = ssm_claim_get();
	$s    = ssm_get();
	$row  = ssm_claim_row( $id );
	$lnk  = ssm_claim_links( $id );
	$cat  = $row['category'] ? strtolower( strtok( $row['category'], ',' ) ) : 'holistic wellbeing';
	$loc  = ssm_claim_town( $row['location'] );
	$send = $s['from_name'] ? $s['from_name'] : get_bloginfo( 'name' );
	$map  = array(
		'{business}'    => $row['name'],
		'{site}'        => get_bloginfo( 'name' ),
		'{listing_url}' => $row['url'],
		'{claim_url}'   => $lnk['claim'],
		'{remove_url}'  => $lnk['remove'],
		'{unsub_url}'   => $lnk['unsub'],
		'{category}'    => $cat,
		'{location}'    => $loc,
		'{sender}'      => $send,
	);
	$subject = strtr( $c['subject'], $map );
	$text    = strtr( $c['body'], $map );

	$html_body = '';
	foreach ( preg_split( "/\n{2,}/", trim( $text ) ) as $para ) {
		$p = esc_html( $para );
		$p = preg_replace( '#(https?://[^\s<]+)#', '<a href="$1" style="color:#5b2bb5">$1</a>', $p );
		$html_body .= '<p style="margin:0 0 14px">' . nl2br( $p ) . '</p>';
	}
	$button = '<p style="margin:18px 0 22px"><a href="' . esc_url( $lnk['claim'] ) . '" style="background:#c8ec3f;color:#1d1537;text-decoration:none;font-weight:700;padding:12px 22px;border-radius:10px;display:inline-block">Claim my free listing</a></p>';
	$html_body = preg_replace( '#(<p[^>]*>[^<]*use the button below\.</p>)#i', '$1' . $button, $html_body, 1, $done );
	if ( ! $done ) {
		$html_body .= $button;
	}
	$footer = '<p style="margin:24px 0 0;font-size:12px;color:#777;line-height:1.5">You are receiving this one-off email because your business details are publicly available and listed on '
		. esc_html( get_bloginfo( 'name' ) ) . '. We will not email you again unless you reply. '
		. '<a href="' . esc_url( $lnk['unsub'] ) . '" style="color:#777">Unsubscribe</a> · '
		. '<a href="' . esc_url( $lnk['remove'] ) . '" style="color:#777">Remove my listing</a>'
		. ( $c['address'] ? '<br>' . esc_html( $c['address'] ) : '' ) . '</p>';
	$logo = ssm_claim_logo_url();
	$head = '<div style="text-align:center;margin:0 0 20px"><a href="' . esc_url( home_url( '/' ) ) . '" style="text-decoration:none;color:#3b2a6b;font-weight:700;font-size:20px">'
		. ( $logo ? '<img src="' . esc_url( $logo ) . '" alt="' . esc_attr( get_bloginfo( 'name' ) ) . '" style="max-height:64px;max-width:220px;height:auto;border:0">' : esc_html( get_bloginfo( 'name' ) ) )
		. '</a></div>';
	$html = '<!DOCTYPE html><html><body style="margin:0;background:#f6f3fc;padding:24px 12px;font-family:Arial,Helvetica,sans-serif;color:#2f2a45;font-size:15px;line-height:1.6">'
		. '<div style="max-width:560px;margin:0 auto;background:#fff;border-radius:14px;padding:28px 26px">' . $head . $html_body . $footer . '</div></body></html>';

	$plain = $text . "\n\nClaim: " . $lnk['claim'] . "\nUnsubscribe: " . $lnk['unsub'] . ( $c['address'] ? "\n" . $c['address'] : '' );
	return array( 'to' => $row['email'], 'subject' => $subject, 'html' => $html, 'text' => $plain, 'links' => $lnk );
}

/* ------------------------------------------------------------------ *
 * Sending
 * ------------------------------------------------------------------ */

function ssm_claim_sent_today() {
	$n   = 0;
	$day = gmdate( 'Y-m-d' );
	foreach ( (array) get_option( SSM_CLAIM_LOG, array() ) as $e ) {
		if ( isset( $e['ok'], $e['at'] ) && $e['ok'] && 0 === strpos( $e['at'], $day ) ) {
			$n++;
		}
	}
	return $n;
}

function ssm_claim_status() {
	$c = ssm_claim_get();
	$s = ssm_get();
	return array(
		'smtp_ready'     => ssm_ready(),
		'from'           => ssm_ready() ? ssm_from_address() : '',
		'daily_limit'    => (int) $c['limit'],
		'sent_today'     => ssm_claim_sent_today(),
		'left_today'     => max( 0, (int) $c['limit'] - ssm_claim_sent_today() ),
		'address_set'    => '' !== trim( $c['address'] ),
		'site_mail_smtp' => (bool) $s['smtp_all'],
		'counts'         => array(
			'unclaimed' => ssm_claim_query( array( 'per_page' => 1 ) )['total'],
			'ready'     => ssm_claim_query( array( 'filter' => 'ready', 'per_page' => 1 ) )['total'],
			'sent'      => ssm_claim_query( array( 'filter' => 'sent', 'per_page' => 1 ) )['total'],
			'optout'    => ssm_claim_query( array( 'filter' => 'optout', 'per_page' => 1 ) )['total'],
		),
	);
}

function ssm_claim_log( $id, $email, $ok, $err, $via ) {
	$log   = (array) get_option( SSM_CLAIM_LOG, array() );
	$log[] = array( 'at' => gmdate( 'Y-m-d H:i:s' ), 'id' => (int) $id, 'email' => $email, 'ok' => (bool) $ok, 'err' => (string) $err, 'via' => $via );
	update_option( SSM_CLAIM_LOG, array_slice( $log, -1000 ), false );
}

/**
 * Send (or dry-run) invitations.
 *
 * @return array Per-listing results plus totals.
 */
function ssm_claim_send( $ids, $args = array() ) {
	$args  = wp_parse_args( $args, array( 'dry_run' => false, 'resend' => false, 'via' => 'admin' ) );
	$out   = array();
	$left  = max( 0, (int) ssm_claim_get()['limit'] - ssm_claim_sent_today() );
	if ( ! $args['dry_run'] && ! ssm_ready() ) {
		return array( 'error' => 'SmartSite Mail is not configured yet (Settings → SmartSite Mail).', 'results' => array() );
	}
	foreach ( array_slice( array_unique( array_map( 'absint', (array) $ids ) ), 0, 100 ) as $id ) {
		$r = array( 'id' => $id, 'result' => '' );
		if ( ! ssm_claim_is_listing( $id ) ) {
			$r['result'] = 'skipped: not an unclaimed listing';
		} else {
			$row = ssm_claim_row( $id );
			$r['name']  = $row['name'];
			$r['email'] = $row['email'];
			if ( ! $row['email'] ) {
				$r['result'] = 'skipped: no email';
			} elseif ( ssm_claim_is_optout( $row['email'] ) || 'optout' === $row['status'] ) {
				$r['result'] = 'skipped: unsubscribed';
			} elseif ( $row['remove_req'] ) {
				$r['result'] = 'skipped: removal requested';
			} elseif ( 'sent' === $row['status'] && ! $args['resend'] ) {
				$r['result'] = 'skipped: already sent ' . $row['sent_at'];
			} elseif ( $left <= 0 ) {
				$r['result'] = 'skipped: daily limit reached';
			} elseif ( $args['dry_run'] ) {
				$m = ssm_claim_render( $id );
				$r['result']  = 'would send';
				$r['subject'] = $m['subject'];
				$left--;
			} else {
				$m = ssm_claim_render( $id );
				$GLOBALS['ssm_force']      = true;
				$GLOBALS['ssm_last_error'] = '';
				$alt = function ( $mailer ) use ( $m ) {
					$mailer->AltBody = $m['text'];
				};
				add_action( 'phpmailer_init', $alt, 20 );
				$headers = array(
					'Content-Type: text/html; charset=UTF-8',
					'Reply-To: ' . ssm_from_address(),
					'List-Unsubscribe: <' . $m['links']['unsub'] . '>',
					'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
				);
				$ok = wp_mail( $m['to'], $m['subject'], $m['html'], $headers );
				remove_action( 'phpmailer_init', $alt, 20 );
				$GLOBALS['ssm_force'] = false;
				update_post_meta( $id, '_ssm_claim_status', $ok ? 'sent' : 'failed' );
				update_post_meta( $id, '_ssm_claim_sent', current_time( 'mysql' ) );
				ssm_claim_log( $id, $m['to'], $ok, $ok ? '' : $GLOBALS['ssm_last_error'], $args['via'] );
				$r['result'] = $ok ? 'sent' : 'failed: ' . $GLOBALS['ssm_last_error'];
				if ( $ok ) {
					$left--;
				}
			}
		}
		$out[] = $r;
	}
	return array(
		'dry_run'    => (bool) $args['dry_run'],
		'sent'       => count( array_filter( $out, function ( $r ) { return 'sent' === $r['result']; } ) ),
		'left_today' => $left,
		'results'    => $out,
	);
}

/* ------------------------------------------------------------------ *
 * Public links: unsubscribe / remove request
 * ------------------------------------------------------------------ */

function ssm_claim_public_page( $title, $text ) {
	status_header( 200 );
	nocache_headers();
	echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( $title ) . '</title></head>'
		. '<body style="margin:0;background:#f6f3fc;font-family:Arial,Helvetica,sans-serif;color:#2f2a45"><div style="max-width:520px;margin:60px auto;background:#fff;border-radius:14px;padding:30px 28px;line-height:1.6">'
		. '<h1 style="font-size:22px;margin:0 0 12px">' . esc_html( $title ) . '</h1><p>' . esc_html( $text ) . '</p>'
		. '<p><a href="' . esc_url( home_url( '/' ) ) . '" style="color:#5b2bb5">' . esc_html( get_bloginfo( 'name' ) ) . '</a></p></div></body></html>';
	exit;
}

add_action( 'template_redirect', 'ssm_claim_handle_link', 1 );
add_action( 'init', function () {
	// One-click unsubscribe (RFC 8058) arrives as POST.
	if ( isset( $_GET['ssm_claim'] ) && 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { // phpcs:ignore
		ssm_claim_handle_link( true );
	}
}, 5 );

function ssm_claim_handle_link( $one_click = false ) {
	if ( empty( $_GET['ssm_claim'] ) ) { // phpcs:ignore
		return;
	}
	$act = sanitize_key( wp_unslash( $_GET['ssm_claim'] ) ); // phpcs:ignore
	$id  = absint( $_GET['l'] ?? 0 ); // phpcs:ignore
	$t   = sanitize_text_field( wp_unslash( $_GET['t'] ?? '' ) ); // phpcs:ignore
	if ( ! $id || ! $t || ! hash_equals( (string) get_post_meta( $id, '_ssm_claim_token', true ), $t ) ) {
		ssm_claim_public_page( 'Link not valid', 'This link is not valid or has expired. Please reply to our email and we will help.' );
	}
	$email = (string) get_post_meta( $id, '_ssm_claim_email', true );
	$name  = html_entity_decode( get_the_title( $id ), ENT_QUOTES );
	if ( 'unsub' === $act ) {
		if ( $email ) {
			ssm_claim_add_optout( $email );
		}
		update_post_meta( $id, '_ssm_claim_status', 'optout' );
		if ( $one_click ) {
			status_header( 200 );
			exit;
		}
		ssm_claim_public_page( 'You are unsubscribed', 'We will not send any more emails to this address about ' . $name . '.' );
	}
	if ( 'remove' === $act ) {
		$confirmed = isset( $_GET['confirm'] ); // phpcs:ignore
		if ( ! $confirmed ) {
			$url = add_query_arg( 'confirm', 1 );
			status_header( 200 );
			nocache_headers();
			echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Remove listing</title></head><body style="margin:0;background:#f6f3fc;font-family:Arial,Helvetica,sans-serif;color:#2f2a45"><div style="max-width:520px;margin:60px auto;background:#fff;border-radius:14px;padding:30px 28px;line-height:1.6"><h1 style="font-size:22px;margin:0 0 12px">Remove ' . esc_html( $name ) . '?</h1><p>We will take the listing offline and stop emailing you.</p><p><a href="' . esc_url( $url ) . '" style="background:#5b2bb5;color:#fff;text-decoration:none;padding:11px 20px;border-radius:10px;display:inline-block;font-weight:700">Yes, remove my listing</a></p></div></body></html>';
			exit;
		}
		update_post_meta( $id, '_ssm_claim_remove_requested', current_time( 'mysql' ) );
		if ( $email ) {
			ssm_claim_add_optout( $email );
		}
		update_post_meta( $id, '_ssm_claim_status', 'optout' );
		wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_author' => 0 ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		do_action( 'litespeed_purge_all' );
		wp_mail( get_option( 'admin_email' ), 'Listing removed on request: ' . $name, "The owner asked to remove \"" . $name . "\". It has been set to draft and the address was unsubscribed.\n\n" . admin_url( 'post.php?post=' . $id . '&action=edit' ) );
		ssm_claim_public_page( 'Listing removed', $name . ' has been taken offline. Sorry for the trouble, and thank you for letting us know.' );
	}
}



/* ------------------------------------------------------------------ *
 * Google Business Finder
 * ------------------------------------------------------------------ */

function ssm_business_find_email( $url ) {
	$url = esc_url_raw( $url );
	if ( ! $url || ! wp_http_validate_url( $url ) ) {
		return '';
	}
	$parts = wp_parse_url( $url );
	if ( empty( $parts['host'] ) ) {
		return '';
	}
	$scheme = ! empty( $parts['scheme'] ) ? $parts['scheme'] : 'https';
	$home = $scheme . '://' . $parts['host'] . ( ! empty( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) . '/';
	$urls = array(
		$url,
		$home,
		$home . 'contact/',
		$home . 'contact-us/',
		$home . 'about/',
		$home . 'about-us/',
	);
	$urls = array_values( array_unique( $urls ) );
	$found = array();
	$placeholder_domains = array( 'example.com', 'domain.com', 'yourdomain.com', 'email.com', 'test.com', 'example.org', 'example.net' );
	$placeholder_local = '/^(user|username|yourname|name|email|you|test|demo|sample|noreply|no-reply|donotreply)([+._-].*)?$/i';
	$checked = array();
	$max_pages = 12;

	while ( $urls && count( $checked ) < $max_pages ) {
		$candidate = esc_url_raw( array_shift( $urls ) );
		if ( ! $candidate || isset( $checked[ $candidate ] ) ) {
			continue;
		}
		$candidate_parts = wp_parse_url( $candidate );
		if ( empty( $candidate_parts['host'] ) || strtolower( $candidate_parts['host'] ) !== strtolower( $parts['host'] ) ) {
			continue;
		}
		$checked[ $candidate ] = true;
		$res = wp_safe_remote_get( $candidate, array(
			'timeout'             => 15,
			'redirection'         => 5,
			'limit_response_size' => 3145728,
			'user-agent'          => 'Mozilla/5.0 (compatible; SmartSiteMail/1.4; ' . home_url( '/' ) . ')',
		) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			continue;
		}
		$html = (string) wp_remote_retrieve_body( $res );
		$html = html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		// Follow contact/about links found in the actual page; many sites use
		// custom paths instead of /contact/ or /contact-us/.
		if ( preg_match_all( '/<a\\b[^>]*href\\s*=\\s*["\\']([^"\\']+)["\\'][^>]*>/i', $html, $links ) ) {
			foreach ( $links[1] as $href ) {
				$label = strtolower( wp_strip_all_tags( $href ) );
				if ( ! preg_match( '/contact|about|enquir|connect/i', $href . ' ' . $label ) ) {
					continue;
				}
				$absolute = esc_url_raw( html_entity_decode( $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				if ( 0 === strpos( $absolute, '/' ) ) {
					$absolute = untrailingslashit( $home ) . $absolute;
				} elseif ( ! preg_match( '#^https?://#i', $absolute ) ) {
					$absolute = trailingslashit( $home ) . ltrim( $absolute, '/' );
				}
				$link_parts = wp_parse_url( $absolute );
				if ( ! empty( $link_parts['host'] ) && strtolower( $link_parts['host'] ) === strtolower( $parts['host'] ) && ! isset( $checked[ $absolute ] ) ) {
					$urls[] = $absolute;
				}
			}
		}

		// Match visible addresses and mailto links in the page source.
		if ( preg_match_all( '/(?:mailto:)?([a-zA-Z0-9._%+\\-]+@[a-zA-Z0-9.\\-]+\\.[a-zA-Z]{2,})/i', $html, $matches ) ) {
			foreach ( $matches[1] as $email ) {
				$email = sanitize_email( trim( $email, " \\t\\n\\r\\0\\x0B<>\\\"'.,;:" ) );
				if ( ! is_email( $email ) ) {
					continue;
				}
				$email_parts = explode( '@', strtolower( $email ) );
				$local = $email_parts[0];
				$domain = $email_parts[1];
				if ( in_array( $domain, $placeholder_domains, true ) || preg_match( $placeholder_local, $local ) ) {
					continue;
				}
				$found[ strtolower( $email ) ] = $email;
			}
		}
	}
	return $found ? reset( $found ) : '';
}

function ssm_business_search_google( $query, $api_key ) {
	$response = wp_remote_post( 'https://places.googleapis.com/v1/places:searchText', array(
		'timeout' => 25,
		'headers' => array(
			'Content-Type' => 'application/json',
			'X-Goog-Api-Key' => $api_key,
			'X-Goog-FieldMask' => 'places.id,places.displayName,places.formattedAddress,places.websiteUri,places.nationalPhoneNumber,places.googleMapsUri',
		),
		'body' => wp_json_encode( array( 'textQuery' => $query, 'pageSize' => 20 ) ),
	) );
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( $code < 200 || $code >= 300 ) {
		$message = isset( $data['error']['message'] ) ? $data['error']['message'] : 'Google Places API error (HTTP ' . $code . ').';
		return new WP_Error( 'ssm_google_api', $message );
	}
	$items = array();
	foreach ( (array) ( $data['places'] ?? array() ) as $place ) {
		$name = sanitize_text_field( $place['displayName']['text'] ?? '' );
		$site = esc_url_raw( $place['websiteUri'] ?? '' );
		if ( ! $name ) {
			continue;
		}
		$items[] = array(
			'place_id' => sanitize_text_field( $place['id'] ?? '' ),
			'name' => $name,
			'location' => sanitize_text_field( $place['formattedAddress'] ?? '' ),
			'website' => $site,
			'phone' => sanitize_text_field( $place['nationalPhoneNumber'] ?? '' ),
			'maps' => esc_url_raw( $place['googleMapsUri'] ?? '' ),
			'email' => $site ? ssm_business_find_email( $site ) : '',
		);
	}
	return $items;
}

add_action( 'admin_post_ssm_business_search', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Forbidden' );
	}
	check_admin_referer( 'ssm_business_search' );
	$category = sanitize_text_field( wp_unslash( $_POST['category'] ?? '' ) );
	$location = sanitize_text_field( wp_unslash( $_POST['location'] ?? '' ) );
	$key = trim( (string) ( wp_unslash( $_POST['google_api_key'] ?? '' ) ) );
	$settings = (array) get_option( SSM_CLAIM_OPT, array() );
	if ( $key ) {
		$settings['google_api_key'] = $key;
		update_option( SSM_CLAIM_OPT, $settings, false );
	} else {
		$key = (string) ( $settings['google_api_key'] ?? '' );
	}
	$back = admin_url( 'options-general.php?page=ssm-claims&tab=find' );
	if ( ! $category || ! $location || ! $key ) {
		wp_safe_redirect( add_query_arg( 'find_msg', 'missing', $back ) );
		exit;
	}
	$results = ssm_business_search_google( $category . ' in ' . $location, $key );
	if ( is_wp_error( $results ) ) {
		set_transient( 'ssm_business_error_' . get_current_user_id(), $results->get_error_message(), 300 );
		wp_safe_redirect( add_query_arg( 'find_msg', 'error', $back ) );
		exit;
	}
	set_transient( 'ssm_business_results_' . get_current_user_id(), array(
		'category' => $category,
		'location' => $location,
		'items' => $results,
	), 15 * MINUTE_IN_SECONDS );
	wp_safe_redirect( add_query_arg( 'find_msg', 'found', $back ) );
	exit;
} );

add_action( 'admin_post_ssm_business_import', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Forbidden' );
	}
	check_admin_referer( 'ssm_business_import' );
	$payload = get_transient( 'ssm_business_results_' . get_current_user_id() );
	$selected = array_map( 'absint', (array) ( $_POST['businesses'] ?? array() ) );
	$custom_category = sanitize_text_field( wp_unslash( $_POST['custom_category'] ?? '' ) );
	$category = $custom_category ? $custom_category : sanitize_text_field( $payload['category'] ?? '' );
	$back = admin_url( 'options-general.php?page=ssm-claims&tab=find' );
	if ( ! $payload || ! $selected || ! $category ) {
		wp_safe_redirect( add_query_arg( 'find_msg', 'noselect', $back ) );
		exit;
	}
	$term = term_exists( $category, 'awenly_specialty' );
	if ( ! $term ) {
		$term = wp_insert_term( $category, 'awenly_specialty' );
	}
	$term_id = is_array( $term ) ? (int) $term['term_id'] : ( is_int( $term ) ? $term : 0 );
	$created = 0;
	$duplicates = 0;
	foreach ( $selected as $index ) {
		if ( ! isset( $payload['items'][ $index ] ) ) {
			continue;
		}
		$item = $payload['items'][ $index ];
		$name = sanitize_text_field( $item['name'] ?? '' );
		$website = esc_url_raw( $item['website'] ?? '' );
		$place_id = sanitize_text_field( $item['place_id'] ?? '' );
		if ( ! $name ) {
			continue;
		}
		$duplicate = false;
		if ( $website ) {
			$existing = get_posts( array( 'post_type' => ssm_claim_post_type(), 'post_status' => 'any', 'numberposts' => 1, 'meta_key' => '_awenly_website', 'meta_value' => $website, 'fields' => 'ids' ) );
			$duplicate = ! empty( $existing );
		}
		if ( ! $duplicate ) {
			$existing = get_posts( array( 'post_type' => ssm_claim_post_type(), 'post_status' => 'any', 'title' => $name, 'numberposts' => 1, 'fields' => 'ids' ) );
			$duplicate = ! empty( $existing );
		}
		if ( $duplicate ) {
			$duplicates++;
			continue;
		}
		$id = wp_insert_post( array(
			'post_type' => ssm_claim_post_type(),
			'post_status' => 'publish',
			'post_title' => $name,
		), true );
		if ( is_wp_error( $id ) ) {
			continue;
		}
		update_post_meta( $id, '_awd_unclaimed', 1 );
		update_post_meta( $id, '_awenly_location', sanitize_text_field( $item['location'] ?? '' ) );
		update_post_meta( $id, '_awenly_website', $website );
		update_post_meta( $id, '_ssm_claim_email', sanitize_email( $item['email'] ?? '' ) );
		update_post_meta( $id, '_ssm_claim_email_note', ! empty( $item['email'] ) ? 'Found on business website' : '' );
		update_post_meta( $id, '_ssm_google_place_id', $place_id );
		if ( $term_id ) {
			wp_set_object_terms( $id, array( $term_id ), 'awenly_specialty', false );
		}
		$created++;
	}
	delete_transient( 'ssm_business_results_' . get_current_user_id() );
	wp_safe_redirect( add_query_arg( array( 'find_msg' => 'imported', 'created' => $created, 'duplicates' => $duplicates ), $back ) );
	exit;
} );

function ssm_business_finder_page() {
	$c = ssm_claim_get();
	$payload = get_transient( 'ssm_business_results_' . get_current_user_id() );
	$msg = sanitize_key( $_GET['find_msg'] ?? '' ); // phpcs:ignore
	echo '<div class="wrap"><h1>Find Businesses</h1><p>Search Google Maps for businesses by category and location. The finder checks public business websites for a published contact email. Results are not emailed automatically.</p>';
	if ( 'missing' === $msg ) {
		echo '<div class="notice notice-error"><p>Enter a category, location and Google Places API key.</p></div>';
	} elseif ( 'error' === $msg ) {
		echo '<div class="notice notice-error"><p>' . esc_html( get_transient( 'ssm_business_error_' . get_current_user_id() ) ?: 'Google search failed.' ) . '</p></div>';
	} elseif ( 'found' === $msg ) {
		echo '<div class="notice notice-success"><p>Search complete. Review the businesses below and select the ones to import.</p></div>';
	} elseif ( 'imported' === $msg ) {
		echo '<div class="notice notice-success"><p>Imported ' . absint( $_GET['created'] ?? 0 ) . ' businesses. Skipped duplicates: ' . absint( $_GET['duplicates'] ?? 0 ) . '.</p></div>';
	} elseif ( 'noselect' === $msg ) {
		echo '<div class="notice notice-warning"><p>Select at least one business and enter a category.</p></div>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="max-width:760px;background:#fff;border:1px solid #dcdcde;padding:18px;margin:18px 0">';
	wp_nonce_field( 'ssm_business_search' );
	echo '<input type="hidden" name="action" value="ssm_business_search"><table class="form-table"><tr><th><label for="ssm-category">Business category</label></th><td><input id="ssm-category" name="category" class="regular-text" required placeholder="e.g. Reiki practitioners"></td></tr><tr><th><label for="ssm-location">Location</label></th><td><input id="ssm-location" name="location" class="regular-text" required placeholder="e.g. Galway, Ireland"></td></tr><tr><th><label for="ssm-google-key">Google Places API key</label></th><td><input id="ssm-google-key" type="password" name="google_api_key" class="regular-text" value="' . esc_attr( $c['google_api_key'] ?? '' ) . '" autocomplete="new-password"><p class="description">Requires Google Places API (New) enabled in a Google Cloud project with billing. The key is saved in WordPress settings.</p></td></tr></table><p><button class="button button-primary">Search businesses</button></p></form>';
	if ( $payload && ! empty( $payload['items'] ) ) {
		echo '<h2>Search results (' . count( $payload['items'] ) . ')</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'ssm_business_import' );
		echo '<input type="hidden" name="action" value="ssm_business_import"><p>Category for imported listings: <input name="custom_category" value="' . esc_attr( $payload['category'] ) . '" class="regular-text"> <span class="description">Edit this to create/use a different directory category.</span></p><table class="widefat striped"><thead><tr><td><input type="checkbox" onclick="document.querySelectorAll(\'.ssm-business-cb\').forEach(function(c){c.checked=this.checked}.bind(this))"></td><th>Business</th><th>Location</th><th>Website</th><th>Email found</th></tr></thead><tbody>';
		foreach ( $payload['items'] as $i => $item ) {
			echo '<tr><td><input class="ssm-business-cb" type="checkbox" name="businesses[]" value="' . (int) $i . '"></td><td>' . esc_html( $item['name'] ) . '</td><td>' . esc_html( $item['location'] ) . '</td><td>' . ( $item['website'] ? '<a href="' . esc_url( $item['website'] ) . '" target="_blank" rel="noopener">Website</a>' : '—' ) . '</td><td>' . ( $item['email'] ? '<a href="mailto:' . esc_attr( $item['email'] ) . '">' . esc_html( $item['email'] ) . '</a>' : '<span style="color:#996b00">Not found</span>' ) . '</td></tr>';
		}
		echo '</tbody></table><p><button class="button button-primary">Import selected into Claim invitations</button></p></form>';
	} elseif ( $payload ) {
		echo '<p>No businesses were returned. Try a broader category or nearby location.</p>';
	}
	echo '</div>';
}

/* ------------------------------------------------------------------ *
 * Admin screen
 * ------------------------------------------------------------------ */

add_action( 'admin_menu', function () {
	add_options_page( 'Claim invitations', 'Claim invitations', 'manage_options', 'ssm-claims', 'ssm_claim_admin_page' );
} );

// The page lives as a tab inside Settings > SmartSite Mail, so keep it out of the sidebar.
add_action( 'admin_menu', function () {
	remove_submenu_page( 'options-general.php', 'ssm-claims' );
}, 99 );

add_filter( 'submenu_file', function ( $file ) {
	return ( isset( $_GET['page'] ) && 'ssm-claims' === $_GET['page'] ) ? 'smartsite-mail' : $file; // phpcs:ignore WordPress.Security.NonceVerification
} );

add_action( 'admin_post_ssm_claim_save', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Forbidden' );
	}
	check_admin_referer( 'ssm_claim' );
	$in = wp_unslash( $_POST );
	$back = wp_get_referer() ? wp_get_referer() : admin_url( 'options-general.php?page=ssm-claims' );
	$back = remove_query_arg( array( 'done', 'sent', 'msg' ), $back );

	if ( ! empty( $in['save_settings'] ) ) {
		update_option( SSM_CLAIM_OPT, array(
			'subject' => sanitize_text_field( $in['subject'] ?? '' ),
			'body'    => sanitize_textarea_field( $in['body'] ?? '' ),
			'address' => sanitize_text_field( $in['address'] ?? '' ),
			'logo'    => esc_url_raw( $in['logo'] ?? '' ),
			'limit'   => max( 1, min( 200, absint( $in['limit'] ?? 20 ) ) ),
		), false );
		wp_safe_redirect( add_query_arg( 'msg', 'settings', $back ) );
		exit;
	}
	foreach ( (array) ( $in['email'] ?? array() ) as $id => $email ) {
		$id = absint( $id );
		if ( ssm_claim_is_listing( $id ) && (string) $email !== (string) get_post_meta( $id, '_ssm_claim_email', true ) ) {
			ssm_claim_set_email( $id, $email, 'admin' );
		}
	}
	if ( ! empty( $in['send'] ) && empty( $in['ids'] ) ) {
		wp_safe_redirect( add_query_arg( 'msg', 'noselect', $back ) );
		exit;
	}
	if ( ! empty( $in['send'] ) && ! empty( $in['ids'] ) ) {
		$res = ssm_claim_send( (array) $in['ids'], array( 'resend' => ! empty( $in['resend'] ), 'via' => 'admin' ) );
		set_transient( 'ssm_claim_last_' . get_current_user_id(), $res, 600 );
		wp_safe_redirect( add_query_arg( 'msg', 'sent', $back ) );
		exit;
	}
	wp_safe_redirect( add_query_arg( 'msg', 'saved', $back ) );
	exit;
} );

function ssm_claim_admin_page() {
	$filter = sanitize_key( $_GET['filter'] ?? 'all' ); // phpcs:ignore
	$search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ); // phpcs:ignore
	$page   = max( 1, absint( $_GET['paged'] ?? 1 ) ); // phpcs:ignore
	$data   = ssm_claim_query( array( 'filter' => $filter, 'search' => $search, 'page' => $page ) );
	$st     = ssm_claim_status();
	$c      = ssm_claim_get();
	$msg    = sanitize_key( $_GET['msg'] ?? '' ); // phpcs:ignore
	$base   = admin_url( 'options-general.php?page=ssm-claims' );
	if ( isset( $_GET['tab'] ) && 'find' === sanitize_key( $_GET['tab'] ) ) { ssm_business_finder_page(); return; } // phpcs:ignore
	echo '<div class="wrap"><h1>SmartSite Mail</h1><nav class="nav-tab-wrapper"><a class="nav-tab" href="' . esc_url( admin_url( 'options-general.php?page=smartsite-mail' ) ) . '">Settings</a><a class="nav-tab" href="' . esc_url( admin_url( 'options-general.php?page=smartsite-mail&tab=messages' ) ) . '">Messages</a><a class="nav-tab nav-tab-active" href="' . esc_url( $base ) . '">Claim invitations</a><a class="nav-tab" href="' . esc_url( add_query_arg( 'tab', 'find', $base ) ) . '">Find Businesses</a></nav>';
	if ( ! $st['smtp_ready'] ) {
		echo '<div class="notice notice-warning"><p>SmartSite Mail is not set up yet. Add your mailbox and app password in <a href="' . esc_url( admin_url( 'options-general.php?page=smartsite-mail' ) ) . '">Settings → SmartSite Mail</a> before sending.</p></div>';
	}
	if ( ! $st['address_set'] ) {
		echo '<div class="notice notice-info"><p>Add a postal or business address for the email footer (required for emails to US businesses).</p></div>';
	}
	if ( 'noselect' === $msg ) {
		echo '<div class="notice notice-error" style="padding:12px 14px;font-size:15px"><p><strong>Nothing was sent.</strong> Tick the box next to at least one business first (tip: open the <em>Ready to send</em> filter).</p></div>';
	} elseif ( 'sent' === $msg && ( $res = get_transient( 'ssm_claim_last_' . get_current_user_id() ) ) ) {
		$n   = (int) ( $res['sent'] ?? 0 );
		$cls = $n ? 'notice-success' : 'notice-warning';
		echo '<div class="notice ' . $cls . '" style="padding:12px 14px;font-size:15px"><p><strong>' . ( $n ? 'Sent ' . $n . ' invitation' . ( 1 === $n ? '' : 's' ) . '.' : 'Nothing was sent.' ) . '</strong> Left today: ' . (int) ( $res['left_today'] ?? 0 ) . '.</p><ul style="margin-left:18px;list-style:disc">';
		foreach ( (array) ( $res['results'] ?? array() ) as $r ) {
			$ok = 'sent' === $r['result'];
			echo '<li style="color:' . ( $ok ? '#1a7f37' : '#8a6100' ) . '">' . ( $ok ? '✓ ' : '• ' ) . esc_html( ( $r['name'] ?? '#' . $r['id'] ) . ' – ' . $r['result'] ) . '</li>';
		}
		echo '</ul></div>';
		delete_transient( 'ssm_claim_last_' . get_current_user_id() );
	} elseif ( $msg ) {
		echo '<div class="notice notice-success"><p>Saved.</p></div>';
	}
	echo '<p>From: <strong>' . esc_html( $st['from'] ? $st['from'] : '—' ) . '</strong> · Sent today: <strong>' . (int) $st['sent_today'] . ' / ' . (int) $st['daily_limit'] . '</strong> · Unclaimed: ' . (int) $st['counts']['unclaimed'] . ' · Ready to send: ' . (int) $st['counts']['ready'] . ' · Sent: ' . (int) $st['counts']['sent'] . ' · Unsubscribed: ' . (int) $st['counts']['optout'] . '</p>';
	$filters = array( 'all' => 'All', 'no_email' => 'No email', 'ready' => 'Ready to send', 'sent' => 'Sent', 'failed' => 'Failed', 'optout' => 'Unsubscribed / removed' );
	echo '<ul class="subsubsub">';
	$i = 0;
	foreach ( $filters as $k => $label ) {
		echo '<li>' . ( $i++ ? ' | ' : '' ) . '<a href="' . esc_url( add_query_arg( 'filter', $k, $base ) ) . '"' . ( $k === $filter ? ' class="current"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
	}
	echo '</ul><form method="get" style="float:right"><input type="hidden" name="page" value="ssm-claims"><input type="hidden" name="filter" value="' . esc_attr( $filter ) . '"><input type="search" name="s" value="' . esc_attr( $search ) . '"> <button class="button">Search</button></form><div style="clear:both"></div>';

	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'ssm_claim' );
	echo '<input type="hidden" name="action" value="ssm_claim_save"><table class="widefat striped"><thead><tr><td style="width:24px"><input type="checkbox" onclick="document.querySelectorAll(\'.ssm-cb\').forEach(function(c){c.checked=this.checked}.bind(this))"></td><th>Business</th><th>Location</th><th>Website</th><th style="width:260px">Email</th><th>Status</th></tr></thead><tbody>';
	foreach ( $data['items'] as $r ) {
		$status = $r['status'] ? $r['status'] . ( $r['sent_at'] ? ' · ' . $r['sent_at'] : '' ) : '—';
		if ( $r['remove_req'] ) {
			$status = 'removed on request';
		}
		echo '<tr><th><input class="ssm-cb" type="checkbox" name="ids[]" value="' . (int) $r['id'] . '"></th>'
			. '<td><a href="' . esc_url( $r['url'] ) . '" target="_blank">' . esc_html( $r['name'] ) . '</a></td>'
			. '<td>' . esc_html( $r['location'] ) . '</td>'
			. '<td>' . ( $r['website'] ? '<a href="' . esc_url( $r['website'] ) . '" target="_blank" rel="noopener">site</a>' : '<a href="' . esc_url( 'https://www.google.com/search?q=' . rawurlencode( $r['name'] . ' ' . $r['location'] . ' email' ) ) . '" target="_blank" rel="noopener">search</a>' ) . '</td>'
			. '<td><input type="email" name="email[' . (int) $r['id'] . ']" value="' . esc_attr( $r['email'] ) . '" style="width:100%" placeholder="info@…">' . ( $r['email_note'] && 'admin' !== $r['email_note'] ? '<br><small>' . esc_html( $r['email_note'] ) . '</small>' : '' ) . '</td>'
			. '<td>' . ( 'sent' === $r['status'] ? '<span style="color:#1a7f37;font-weight:600">✓ ' . esc_html( $status ) . '</span>' : esc_html( $status ) ) . '</td></tr>';
	}
	if ( ! $data['items'] ) {
		echo '<tr><td colspan="6">Nothing here.</td></tr>';
	}
	echo '</tbody></table><p><button class="button" name="save" value="1">Save emails</button> &nbsp; <button class="button button-primary" name="send" value="1" onclick="return confirm(\'Send the invitation to the selected businesses?\')">Send invitation to selected</button> &nbsp; <label><input type="checkbox" name="resend" value="1"> allow resend</label></p>';
	if ( $data['pages'] > 1 ) {
		echo '<p>';
		for ( $p = 1; $p <= $data['pages']; $p++ ) {
			echo $p === $page ? ' <strong>' . (int) $p . '</strong>' : ' <a href="' . esc_url( add_query_arg( array( 'filter' => $filter, 's' => $search, 'paged' => $p ), $base ) ) . '">' . (int) $p . '</a>';
		}
		echo '</p>';
	}
	echo '</form>';

	echo '<hr><h2>Email template</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'ssm_claim' );
	echo '<input type="hidden" name="action" value="ssm_claim_save"><input type="hidden" name="save_settings" value="1"><table class="form-table">'
		. '<tr><th>Subject</th><td><input class="large-text" name="subject" value="' . esc_attr( $c['subject'] ) . '"></td></tr>'
		. '<tr><th>Message</th><td><textarea class="large-text" rows="14" name="body">' . esc_textarea( $c['body'] ) . '</textarea><p class="description">Placeholders: {business} {site} {listing_url} {claim_url} {remove_url} {unsub_url} {category} {location} {sender}. A "Claim my free listing" button and an unsubscribe footer are added automatically.</p></td></tr>'
		. '<tr><th>Footer address</th><td><input class="large-text" name="address" value="' . esc_attr( $c['address'] ) . '" placeholder="Business name, street, town, country"></td></tr>'
		. '<tr><th>Logo URL</th><td><input class="large-text" name="logo" value="' . esc_attr( $c['logo'] ) . '" placeholder="Leave empty to use the site logo"><p class="description">Shown at the top of the invitation. Empty = site logo / site icon.</p></td></tr>'
		. '<tr><th>Daily limit</th><td><input type="number" min="1" max="200" name="limit" value="' . (int) $c['limit'] . '"> emails per day</td></tr></table>'
		. '<p><button class="button button-primary">Save template</button></p></form>';
	if ( $data['items'] ) {
		$m = ssm_claim_render( $data['items'][0]['id'] );
		echo '<h2>Preview (' . esc_html( $data['items'][0]['name'] ) . ')</h2><p><strong>' . esc_html( $m['subject'] ) . '</strong></p><iframe style="width:100%;max-width:640px;height:560px;border:1px solid #ddd;border-radius:8px;background:#fff" srcdoc="' . esc_attr( $m['html'] ) . '"></iframe>';
	}
	echo '</div>';
}

/* ------------------------------------------------------------------ *
 * Abilities API (assistants such as Claude via Jetpack / MCP)
 * ------------------------------------------------------------------ */

add_action( 'wp_abilities_api_categories_init', function () {
	if ( function_exists( 'wp_register_ability_category' ) ) {
		wp_register_ability_category( 'smartsite-mail', array( 'label' => 'SmartSite Mail', 'description' => 'Claim invitations for unclaimed directory listings.' ) );
	}
} );

add_action( 'wp_abilities_api_init', function () {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}
	$perm = function () {
		return current_user_can( 'manage_options' );
	};
	$meta = function ( $readonly ) {
		return array( 'show_in_rest' => true, 'annotations' => array( 'readonly' => $readonly, 'destructive' => false, 'idempotent' => $readonly ) );
	};
	try {
		wp_register_ability( 'smartsite-mail/claim-status', array(
			'label'               => 'Claim invitations: status',
			'description'         => 'Whether SMTP is configured, sender address, daily limit, sent today and listing counts.',
			'category'            => 'smartsite-mail',
			'input_schema'        => array( 'type' => 'object', 'properties' => new stdClass() ),
			'execute_callback'    => function () { return ssm_claim_status(); },
			'permission_callback' => $perm,
			'meta'                => $meta( true ),
		) );
		wp_register_ability( 'smartsite-mail/claim-list', array(
			'label'               => 'Claim invitations: list listings',
			'description'         => 'Lists unclaimed listings with website, saved business email and invitation status. filter: all, no_email, ready, sent, failed, optout.',
			'category'            => 'smartsite-mail',
			'input_schema'        => array( 'type' => 'object', 'properties' => array(
				'filter'   => array( 'type' => 'string', 'enum' => array( 'all', 'no_email', 'ready', 'sent', 'failed', 'optout' ), 'default' => 'all' ),
				'search'   => array( 'type' => 'string' ),
				'per_page' => array( 'type' => 'integer', 'default' => 50 ),
				'page'     => array( 'type' => 'integer', 'default' => 1 ),
			) ),
			'execute_callback'    => function ( $in ) { return ssm_claim_query( is_array( $in ) ? $in : array() ); },
			'permission_callback' => $perm,
			'meta'                => $meta( true ),
		) );
		wp_register_ability( 'smartsite-mail/claim-set-email', array(
			'label'               => 'Claim invitations: save business emails',
			'description'         => 'Saves the generic business email (e.g. info@) for unclaimed listings, with a note on where it was found. An empty email clears it. Sends nothing.',
			'category'            => 'smartsite-mail',
			'input_schema'        => array( 'type' => 'object', 'properties' => array(
				'items' => array( 'type' => 'array', 'maxItems' => 200, 'items' => array( 'type' => 'object', 'properties' => array(
					'id'     => array( 'type' => 'integer' ),
					'email'  => array( 'type' => 'string' ),
					'source' => array( 'type' => 'string', 'description' => 'Where the address was published, e.g. a contact page URL.' ),
				), 'required' => array( 'id', 'email' ) ) ),
			), 'required' => array( 'items' ) ),
			'execute_callback'    => function ( $in ) {
				$out = array();
				foreach ( (array) ( $in['items'] ?? array() ) as $it ) {
					$r = ssm_claim_set_email( absint( $it['id'] ?? 0 ), (string) ( $it['email'] ?? '' ), (string) ( $it['source'] ?? '' ) );
					$out[] = array( 'id' => absint( $it['id'] ?? 0 ), 'ok' => ! is_wp_error( $r ), 'error' => is_wp_error( $r ) ? $r->get_error_message() : '' );
				}
				return array( 'results' => $out );
			},
			'permission_callback' => $perm,
			'meta'                => $meta( false ),
		) );
		wp_register_ability( 'smartsite-mail/claim-settings', array(
			'label'               => 'Claim invitations: update footer address or logo',
			'description'         => 'Updates the footer postal address and/or the logo URL used in claim invitations. Only the fields given are changed. Sends nothing.',
			'category'            => 'smartsite-mail',
			'input_schema'        => array( 'type' => 'object', 'properties' => array(
				'address' => array( 'type' => 'string' ),
				'logo'    => array( 'type' => 'string' ),
			) ),
			'execute_callback'    => function ( $in ) {
				$c = (array) get_option( SSM_CLAIM_OPT, array() );
				if ( isset( $in['address'] ) ) {
					$c['address'] = sanitize_text_field( $in['address'] );
				}
				if ( isset( $in['logo'] ) ) {
					$c['logo'] = esc_url_raw( $in['logo'] );
				}
				update_option( SSM_CLAIM_OPT, $c, false );
				$n = ssm_claim_get();
				return array( 'address' => $n['address'], 'logo' => $n['logo'], 'logo_used' => ssm_claim_logo_url() );
			},
			'permission_callback' => $perm,
			'meta'                => $meta( false ),
		) );
		wp_register_ability( 'smartsite-mail/claim-preview', array(
			'label'               => 'Claim invitations: preview one email',
			'description'         => 'Returns the recipient, subject and plain-text body that would be sent for one listing. Sends nothing.',
			'category'            => 'smartsite-mail',
			'input_schema'        => array( 'type' => 'object', 'properties' => array( 'id' => array( 'type' => 'integer' ) ), 'required' => array( 'id' ) ),
			'execute_callback'    => function ( $in ) {
				$id = absint( $in['id'] ?? 0 );
				if ( ! ssm_claim_is_listing( $id ) ) {
					return new WP_Error( 'ssm_not_listing', 'Not an unclaimed listing.' );
				}
				$m = ssm_claim_render( $id );
				return array( 'to' => $m['to'], 'subject' => $m['subject'], 'text' => $m['text'] );
			},
			'permission_callback' => $perm,
			'meta'                => $meta( true ),
		) );
		wp_register_ability( 'smartsite-mail/claim-send', array(
			'label'               => 'Claim invitations: send',
			'description'         => 'Sends the claim invitation to the given listings (max 100 per call) through SmartSite Mail. Skips listings without email, unsubscribed or removed addresses, already-invited listings (unless resend=true) and anything over the daily limit. Use dry_run=true first.',
			'category'            => 'smartsite-mail',
			'input_schema'        => array( 'type' => 'object', 'properties' => array(
				'ids'     => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ), 'maxItems' => 100 ),
				'dry_run' => array( 'type' => 'boolean', 'default' => true ),
				'resend'  => array( 'type' => 'boolean', 'default' => false ),
			), 'required' => array( 'ids' ) ),
			'execute_callback'    => function ( $in ) {
				return ssm_claim_send( (array) ( $in['ids'] ?? array() ), array(
					'dry_run' => ! isset( $in['dry_run'] ) || ! empty( $in['dry_run'] ),
					'resend'  => ! empty( $in['resend'] ),
					'via'     => 'ability',
				) );
			},
			'permission_callback' => $perm,
			'meta'                => $meta( false ),
		) );
	} catch ( \Throwable $e ) {
		// Abilities API missing or changed: the admin screen still works.
		return;
	}
} );
