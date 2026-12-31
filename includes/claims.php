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

define( 'SSM_CLAIM_PITCH_OLD', 'The listing is free and always will be. If you claim it, you can add your own photos, services, prices and booking link, receive enquiries directly and share your events and workshops with the community.' );
define( 'SSM_CLAIM_PITCH', "{site} is more than a directory: it works like a friendly social network for the holistic community. Members have their own profiles, send each other private messages, join and run groups, and share events, workshops and retreats with everyone. It is all free and always will be.\n\nWhen you claim your listing, you can add your photos, opening hours, prices per session, WhatsApp, a Zoom link for online sessions, an intro video and a booking link, get enquiries straight to your inbox, and start your own group for your clients." );

// 1.4.1: saved messages that still use the old pitch paragraph get the new one.
add_action( 'init', function () {
	$o = get_option( SSM_CLAIM_OPT );
	if ( is_array( $o ) && ! empty( $o['body'] ) && false !== strpos( $o['body'], SSM_CLAIM_PITCH_OLD ) ) {
		$o['body'] = str_replace( SSM_CLAIM_PITCH_OLD, SSM_CLAIM_PITCH, $o['body'] );
		update_option( SSM_CLAIM_OPT, $o, false );
	}
}, 5 );

function ssm_claim_defaults() {
	$site = get_bloginfo( 'name' );
	return array(
		'subject' => '{business} is listed on ' . $site . ' – claim your free listing',
		'body'    => "Hello {business} team,\n\n"
			. "We run {site}, a community for holistic practitioners, wellbeing centres and the people who look for them. We have added {business} to our free directory, using the information you publish about your business, so people looking for {category} in {location} can find you:\n\n"
			. "{listing_url}\n\n"
			. SSM_CLAIM_PITCH . "\n\n"
			. "To claim it, just reply to this email or use the button below.\n\n"
			. "If you would rather not be listed, tell us here and we will remove it: {remove_url}\n\n"
			. "Kind regards,\n{sender}",
		'address' => '',
		'logo'    => '',
		'limit'   => 20,
		// Plain GDPR Art. 14 notice for personal addresses in consent countries (no promotion).
		'notice_subject' => '{business} is listed on ' . $site,
		'notice_body'    => "Hello,\n\n"
			. "We are {site} ({home_url}), an online community and free directory of holistic practitioners, wellbeing centres, classes and events. Members can find practitioners, follow their events, join groups and send them messages.\n\n"
			. "We have listed {business} in the directory under {category} in {location}, using the contact details you have published online, so that people looking for {category} near them can find you:\n"
			. "{listing_url}\n\n"
			. "It is up to you what happens next:\n"
			. "- Keep it as it is: you do not need to do anything.\n"
			. "- Claim it for free to edit it and add your own photos, prices, opening hours and booking link: {claim_url}\n"
			. "- Remove it straight away: {remove_url}\n\n"
			. "More about {site}: {about_url}\n\n"
			. "We only show business details you have made public, on the basis of our legitimate interest in running the directory (GDPR Art. 6(1)(f)). You can ask us at any time what we hold, ask us to correct or delete it, or complain to your data protection authority. Just reply to this email ({reply}). We will not send you marketing emails unless you claim the listing or join.\n\n"
			. "Kind regards,\n{sender}",
	);
}

/** Personal address in a consent country: gets the plain notice, not the invitation. */
function ssm_claim_is_notice( $id ) {
	return 0 === strpos( (string) get_post_meta( $id, '_ssm_claim_email_note', true ), 'PERSONAL-NO-SEND' );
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
		'claim'  => add_query_arg( array( 'ssm_claim' => 'claim', 'l' => $id, 't' => $t ), $base ),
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
		'{home_url}'    => preg_replace( '#^https?://#', '', untrailingslashit( home_url() ) ),
		'{about_url}'   => home_url( '/about/' ),
		'{reply}'       => ssm_from_address(),
	);
	$notice  = ssm_claim_is_notice( $id );
	$subject = strtr( $notice ? $c['notice_subject'] : $c['subject'], $map );
	$text    = strtr( $notice ? $c['notice_body'] : $c['body'], $map );

	$html_body = '';
	foreach ( preg_split( "/\n{2,}/", trim( $text ) ) as $para ) {
		$p = esc_html( $para );
		$p = preg_replace( '#(https?://[^\s<]+)#', '<a href="$1" style="color:#5b2bb5">$1</a>', $p );
		$html_body .= '<p style="margin:0 0 14px">' . nl2br( $p ) . '</p>';
	}
	$button = '<p style="margin:18px 0 22px"><a href="' . esc_url( $lnk['claim'] ) . '" style="background:#c8ec3f;color:#1d1537;text-decoration:none;font-weight:700;padding:12px 22px;border-radius:10px;display:inline-block">Claim my free listing</a></p>';
	if ( ! $notice ) {
		$html_body = preg_replace( '#(<p[^>]*>[^<]*use the button below\.</p>)#i', '$1' . $button, $html_body, 1, $done );
		if ( ! $done ) {
			$html_body .= $button;
		}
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
	return array( 'to' => $row['email'], 'subject' => $subject, 'html' => $html, 'text' => $plain, 'links' => $lnk, 'type' => $notice ? 'notice' : 'invitation' );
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
			} elseif ( false !== strpos( (string) get_post_meta( $id, '_ssm_claim_email_note', true ), 'CHECK: address on another domain' ) ) {
				$r['result'] = 'skipped: address on another domain, check it first (edit the email to confirm)';
			} elseif ( $row['remove_req'] ) {
				$r['result'] = 'skipped: removal requested';
			} elseif ( 'sent' === $row['status'] && ! $args['resend'] ) {
				$r['result'] = 'skipped: already sent ' . $row['sent_at'];
			} elseif ( $left <= 0 ) {
				$r['result'] = 'skipped: daily limit reached';
			} elseif ( $args['dry_run'] ) {
				$m = ssm_claim_render( $id );
				$r['result']  = 'would send';
				$r['type']    = $m['type'];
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
				$r['type']   = $m['type'];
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
		ssm_claim_block_listing( $id );
		do_action( 'litespeed_purge_all' );
		wp_mail( get_option( 'admin_email' ), 'Listing removed on request: ' . $name, "The owner asked to remove \"" . $name . "\". It has been moved to the bin, blocked from being added again, and the address was unsubscribed." );
		ssm_claim_public_page( 'Listing removed', $name . ' has been taken offline. Sorry for the trouble, and thank you for letting us know.' );
	}
}



/* ------------------------------------------------------------------ *
 * Google Business Finder
 * ------------------------------------------------------------------ */

/**
 * Countries where unsolicited marketing email to individuals / sole traders
 * needs prior consent (UK PECR, EU ePrivacy and the Crown Dependencies).
 */
function ssm_business_is_consent_country( $location ) {
	$loc = strtolower( (string) $location );
	foreach ( array( 'united kingdom', ' uk', ',uk', 'england', 'scotland', 'wales', 'northern ireland', 'ireland', 'malta', 'gibraltar', 'isle of man', 'jersey', 'guernsey' ) as $c ) {
		if ( false !== strpos( $loc, $c ) ) {
			return true;
		}
	}
	return (bool) preg_match( '/\b(uk|éire)\b/i', $loc );
}

/** True for role addresses such as info@, hello@, bookings@. */
function ssm_business_is_generic_local( $local ) {
	return (bool) preg_match( '/^(info|hello|hi|enquiries|enquiry|inquiries|inquiry|contact|contactus|studio|bookings?|appointments?|admin|office|reception|team|mail|welcome|frontdesk|clinic|centre|center|support|care|therapies|wellness|wellbeing|yoga|members|events|retreats?|general|namaste|smile|love|peace|connect|book|enquire|sessions|classes|hq|shop|accounts|studios)([._-].*)?$/i', $local );
}

/** Decodes Cloudflare email protection (data-cfemail / #hex). */
function ssm_business_cf_decode( $hex ) {
	$hex = preg_replace( '/[^0-9a-f]/i', '', (string) $hex );
	if ( strlen( $hex ) < 4 || strlen( $hex ) % 2 ) {
		return '';
	}
	$key = hexdec( substr( $hex, 0, 2 ) );
	$out = '';
	for ( $i = 2; $i < strlen( $hex ); $i += 2 ) {
		$out .= chr( hexdec( substr( $hex, $i, 2 ) ) ^ $key );
	}
	return $out;
}

/** The site's own short description (meta description / og:description), plain text, max 300 chars. */
function ssm_business_meta_description( $html ) {
	$d = '';
	foreach ( array( '/<meta[^>]+(?:name|property)=["\'](?:description|og:description)["\'][^>]*content=["\']([^"\']{20,})["\']/i', '/<meta[^>]+content=["\']([^"\']{20,})["\'][^>]*(?:name|property)=["\'](?:description|og:description)["\']/i' ) as $re ) {
		if ( preg_match( $re, $html, $m ) ) {
			$d = $m[1];
			break;
		}
	}
	$d = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( html_entity_decode( $d, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) );
	if ( preg_match( '/^(just another wordpress site|home|welcome|coming soon)/i', $d ) ) {
		return '';
	}
	if ( strlen( $d ) > 300 ) {
		$d = rtrim( substr( $d, 0, 297 ), " ,.;:-" ) . '…';
	}
	return $d;
}

/**
 * Public, privacy-friendly location from a full Google address: drops the street,
 * house number, unit and postcode. "14 Wellmount Green, Finglas West, Dublin,
 * D11 C5R7, Ireland" -> "Finglas West, Dublin, Ireland".
 */
function ssm_business_short_location( $address ) {
	$parts = array_values( array_filter( array_map( 'trim', explode( ',', (string) $address ) ) ) );
	$out   = array();
	foreach ( $parts as $i => $p ) {
		$last = ( $i === count( $parts ) - 1 );
		// Postcodes: Irish Eircode, UK postcode, US "TX 78701", Canada "ON M5V 2T6".
		$p = preg_replace( '/\b[AC-FHKNPRTV-Y]\d[\dW]\s?[0-9AC-FHKNPRTV-Y]{4}\b/i', '', $p );
		$p = preg_replace( '/\b[A-Z]{1,2}\d[A-Z\d]?\s?\d[A-Z]{2}\b/i', '', $p );
		$p = preg_replace( '/\b([A-Z]{2})\s+\d{5}(-\d{4})?\b/', '$1', $p );
		$p = preg_replace( '/\b([A-Z]{2})\s+[A-Z]\d[A-Z]\s?\d[A-Z]\d\b/', '$1', $p );
		$p = trim( $p, " ,-" );
		if ( '' === $p ) {
			continue;
		}
		if ( ! $last && ( preg_match( '/\d/', $p ) || preg_match( '/\b(unit|block|floor|suite|apt|building|park|estate|centre|center|mall|plaza|hotel|room|house|court|complex|campus|studios?)\b/i', $p ) || preg_match( '/^(city )?(centre|center|downtown)$/i', $p ) ) ) {
			continue; // Street address, unit, building or "Centre".
		}
		$out[] = $p;
	}
	// A leading street name without a number (e.g. "Monahan Rd") when enough parts remain.
	$street = '/\b(rd|road|st|street|ave|avenue|ln|lane|quay|terrace|tce|drive|dr|way|place|pl|square|sq|close|crescent|walk|row|blvd|boulevard|hwy|highway|parade|mews|grove|gardens|gdns)\.?$/i';
	while ( count( $out ) > 2 && preg_match( $street, $out[0] ) ) {
		array_shift( $out );
	}
	// Keep at most area, city, region/state and country.
	if ( count( $out ) > 4 ) {
		$out = array_slice( $out, -4 );
	}
	return $out ? implode( ', ', $out ) : sanitize_text_field( $address );
}

/** "Area, City" for sentences (no country, no state code). */
function ssm_business_area_label( $short ) {
	$parts = array_values( array_filter( array_map( 'trim', explode( ',', (string) $short ) ) ) );
	$countries = array( 'ireland', 'uk', 'united kingdom', 'england', 'scotland', 'wales', 'northern ireland', 'usa', 'united states', 'canada', 'malta', 'gibraltar', 'isle of man', 'jersey', 'guernsey' );
	while ( count( $parts ) > 1 && ( in_array( strtolower( end( $parts ) ), $countries, true ) || preg_match( '/^[A-Z]{2}$/', end( $parts ) ) ) ) {
		array_pop( $parts );
	}
	if ( count( $parts ) > 2 ) {
		$parts = array_slice( $parts, 0, 2 );
	}
	return $parts ? implode( ', ', $parts ) : 'your area';
}

/** Listing body for an imported business. */
function ssm_business_listing_content( $name, $category, $area, $description = '', $website = '' ) {
	$out = '<p>' . esc_html( $name ) . ' offers ' . esc_html( strtolower( $category ) ) . ' in ' . esc_html( $area ) . '.</p>';
	if ( $description ) {
		$out .= '<p><strong>From their website:</strong> “' . esc_html( $description ) . '”</p>';
	}
	if ( $website ) {
		$out .= '<p>Website: <a href="' . esc_url( $website ) . '" target="_blank" rel="noopener nofollow">' . esc_html( preg_replace( '#^https?://(www\.)?#i', '', untrailingslashit( $website ) ) ) . '</a></p>';
	}
	$out .= '<p>The owner can claim this free listing on ' . esc_html( get_bloginfo( 'name' ) ) . ' to add photos, services, prices and a booking link.</p>';
	return $out;
}

/**
 * Finds the contact email a business publishes on its own website.
 * Returns array( 'email' => '', 'kind' => 'generic'|'personal'|'', 'source' => url ).
 * Generic role addresses on the business's own domain win, then other
 * addresses on that domain, then free-mail addresses (gmail etc.).
 */
function ssm_business_find_email( $url, $deadline = 0, $business_name = '' ) {
	$none = array( 'email' => '', 'kind' => '', 'source' => '', 'all' => array(), 'description' => '' );
	$url  = esc_url_raw( $url );
	if ( ! $url || ! wp_http_validate_url( $url ) ) {
		return $none;
	}
	$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	if ( ! $host ) {
		return $none;
	}
	$site_domain = preg_replace( '/^www\./', '', $host );
	// Link pages, social networks and booking platforms are not the business's own domain.
	$platforms = '/(^|\.)(linktr\.ee|linktree\.com|facebook\.com|fb\.com|instagram\.com|tiktok\.com|youtube\.com|linkedin\.com|twitter\.com|x\.com|google\.com|business\.site|baluu\.co\.uk|baluu\.com|fresha\.com|treatwell\.co\.uk|treatwell\.ie|booksy\.com|setmore\.com|calendly\.com|janeapp\.com|janeapp\.co\.uk|mindbodyonline\.com|momence\.com|wellnessliving\.com|eventbrite\.[a-z.]+|bark\.com|whatclinic\.com|carrd\.co|beacons\.ai|bio\.link|squarespace\.com|wixsite\.com|wix\.com|wordpress\.com|godaddysites\.com|square\.site)$/i';
	if ( preg_match( $platforms, $site_domain ) ) {
		$site_domain = '#none#';
	}
	// Distinctive words of the business name / domain, to recognise free-mail
	// addresses named after the business (e.g. collectivecork@gmail.com).
	$common = array( 'healing', 'therapy', 'therapies', 'holistic', 'wellness', 'wellbeing', 'massage', 'studio', 'centre', 'center', 'clinic', 'yoga', 'reiki', 'pilates', 'health', 'natural', 'meditation', 'acupuncture', 'school', 'space', 'ireland', 'irish', 'london', 'dublin', 'cork', 'with', 'the', 'and' );
	$tokens = array();
	foreach ( preg_split( '/[^a-z0-9]+/', strtolower( remove_accents( $business_name ) . ' ' . ( '#none#' === $site_domain ? '' : preg_replace( '/\.[a-z.]+$/', '', $site_domain ) ) ) ) as $w ) {
		if ( strlen( $w ) >= 5 && ! in_array( $w, $common, true ) ) {
			$tokens[] = $w;
		}
	}
	$scheme      = wp_parse_url( $url, PHP_URL_SCHEME ) ?: 'https';
	$root        = $scheme . '://' . $host;
	$urls        = array_values( array_unique( array(
		untrailingslashit( $url ),
		$root . '/contact/',
		$root . '/contact-us/',
		$root . '/contact.html',
		$root . '/contact-us.html',
		$root . '/get-in-touch/',
		$root . '/about/',
		$root . '/about-us/',
		$root . '/privacy-policy/',
	) ) );
	$placeholder_domains = array( 'example.com', 'domain.com', 'yourdomain.com', 'email.com', 'test.com', 'example.org', 'example.net', 'sentry.io', 'wixpress.com', 'sentry-next.wixpress.com', 'godaddy.com', 'squarespace.com', 'wordpress.com', 'mysite.com', 'site.com', 'company.com' );
	$placeholder_local   = '/^(user|username|yourname|your|name|email|you|test|demo|sample|noreply|no-reply|donotreply|do-not-reply|johndoe|john\.doe|janedoe|filler|lorem)([+._-].*)?$/i';
	$free_mail           = '/(^|\.)(gmail|googlemail|hotmail|outlook|live|yahoo|icloud|me|mac|aol|protonmail|proton|btinternet|sky|virginmedia|eircom|talktalk)\.[a-z.]+$/i';
	$best        = array(); // email => array( score, source, generic ).
	$checked     = array();
	$description = '';

	while ( $urls && count( $checked ) < 14 && ! ( $deadline && $checked && time() >= $deadline ) ) {
		$candidate = esc_url_raw( array_shift( $urls ) );
		$c_host    = strtolower( (string) wp_parse_url( $candidate, PHP_URL_HOST ) );
		if ( ! $candidate || isset( $checked[ $candidate ] ) || $c_host !== $host ) {
			continue;
		}
		$checked[ $candidate ] = true;
		$res = wp_safe_remote_get( $candidate, array(
			'timeout'             => 6,
			'redirection'         => 4,
			'limit_response_size' => 1572864,
			'user-agent'          => 'Mozilla/5.0 (compatible; SmartSiteMail/' . SSM_VERSION . '; ' . home_url( '/' ) . ')',
		) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			continue;
		}
		$html = (string) wp_remote_retrieve_body( $res );
		if ( '' === $description ) {
			$description = ssm_business_meta_description( $html );
		}
		$socials = ( isset( $socials ) ? $socials : array() ) + ssm_business_socials( $html );
		if ( empty( $phone ) && preg_match( '#href=["\']tel:([+0-9 ()\-.]{7,20})["\']#i', $html, $tm ) ) {
			$phone = trim( $tm[1] );
		}
		// Follow contact/about links found on the page: many sites use custom paths.
		if ( preg_match_all( '/<a\\b[^>]*href\\s*=\\s*["\']([^"\'#]+)["\'][^>]*>(.*?)<\/a>/is', $html, $links, PREG_SET_ORDER ) ) {
			foreach ( $links as $link ) {
				if ( ! preg_match( '/contact|about|enquir|connect|find-us|visit|touch|reach/i', $link[1] . ' ' . wp_strip_all_tags( $link[2] ) ) ) {
					continue;
				}
				$abs = html_entity_decode( $link[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				if ( 0 === stripos( $abs, 'mailto:' ) || 0 === stripos( $abs, 'tel:' ) ) {
					continue;
				}
				if ( 0 === strpos( $abs, '//' ) ) {
					$abs = $scheme . ':' . $abs;
				} elseif ( 0 === strpos( $abs, '/' ) ) {
					$abs = $root . $abs;
				} elseif ( ! preg_match( '#^https?://#i', $abs ) ) {
					$abs = $root . '/' . ltrim( $abs, './' );
				}
				$abs = esc_url_raw( $abs );
				if ( $abs && ! isset( $checked[ $abs ] ) && strtolower( (string) wp_parse_url( $abs, PHP_URL_HOST ) ) === $host ) {
					$urls[] = $abs;
				}
			}
		}
		$emails = array();
		// Cloudflare-protected addresses.
		if ( preg_match_all( '/(?:data-cfemail="|email-protection#)([0-9a-f]{6,})/i', $html, $cf ) ) {
			foreach ( $cf[1] as $hex ) {
				$emails[] = ssm_business_cf_decode( $hex );
			}
		}
		$text = html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_ireplace( array( '%40', ' [at] ', '(at)', '[at]' ), array( '@', '@', '@', '@' ), $text );
		if ( preg_match_all( '/([a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,})/', $text, $m ) ) {
			$emails = array_merge( $emails, $m[1] );
		}
		foreach ( $emails as $email ) {
			$email = sanitize_email( trim( (string) $email, " \t\n\r\0\x0B<>\"'.,;:" ) );
			if ( ! $email || ! is_email( $email ) ) {
				continue;
			}
			$email = strtolower( $email );
			list( $local, $domain ) = explode( '@', $email );
			if ( in_array( $domain, $placeholder_domains, true ) || preg_match( $placeholder_local, $local ) || preg_match( '/\.(png|jpe?g|gif|webp|svg)$/', $domain ) || preg_match( $platforms, $domain ) ) {
				continue;
			}
			$own     = ( $domain === $site_domain || substr( $domain, -strlen( '.' . $site_domain ) ) === '.' . $site_domain );
			$generic = ssm_business_is_generic_local( $local );
			$free    = (bool) preg_match( $free_mail, $domain );
			if ( $free && ! $generic ) {
				foreach ( $tokens as $t ) {
					if ( false !== strpos( $local, $t ) ) {
						$generic = true; // Free-mail address named after the business.
						break;
					}
				}
			}
			// Sister domain: same name, other ending (shop.co.uk / shop.com).
			$label  = function ( $d ) {
				$p = explode( '.', preg_replace( '/\.(co|org|com|net|ac|gov)\.[a-z]{2}$/', '.x', $d ) );
				return count( $p ) > 1 ? $p[ count( $p ) - 2 ] : $d;
			};
			$sister = ! $own && ! $free && $label( $domain ) === $label( $site_domain );
			// Ranking: own generic 6, sister generic 5, own other 4, sister other 3,
			// free-mail 2, unrelated domain 1 (kept, chosen only if nothing else).
			if ( $own ) {
				$score = $generic ? 6 : 4;
			} elseif ( $sister ) {
				$score = $generic ? 5 : 3;
			} else {
				$score = $free ? 2 : 1;
			}
			if ( ! isset( $best[ $email ] ) || $best[ $email ][0] < $score ) {
				$best[ $email ] = array( $score, $candidate, $generic );
			}
		}
		if ( $best && max( wp_list_pluck( $best, 0 ) ) >= 6 && count( $checked ) >= 3 ) {
			break; // A generic address on the business's own domain: good enough.
		}
	}
	foreach ( array_keys( (array) $best ) as $bk ) {
		if ( preg_match( '/@([a-z0-9-]+\.)*(sentry\.io|wixpress\.com|sentry-next\.wixpress\.com|example\.com|domain\.com|email\.com)$/i', $bk ) || preg_match( '/^[0-9a-f]{24,}@/i', $bk ) ) {
			unset( $best[ $bk ] );
		}
	}
	if ( ! $best ) {
		$none['description'] = $description;
		$none['socials']     = isset( $socials ) ? $socials : array();
		$none['phone']       = isset( $phone ) ? $phone : '';
		return $none;
	}
	uasort( $best, function ( $a, $b ) {
		return $b[0] <=> $a[0];
	} );
	$email = (string) key( $best );
	$info  = reset( $best );
	return array(
		'email'  => $email,
		'kind'   => 1 === $info[0] ? 'other' : ( $info[2] ? 'generic' : 'personal' ),
		'source' => $info[1],
		'all'    => array_values( array_filter( array_keys( $best ), function ( $e ) {
			return ! preg_match( '/@([a-z0-9-]+\.)*(sentry\.io|wixpress\.com|sentry-next\.wixpress\.com|example\.com)$/i', $e ) && ! preg_match( '/^[0-9a-f]{24,}@/i', $e );
		} ) ),
		'description' => $description,
		'socials'     => isset( $socials ) ? $socials : array(),
		'phone'       => isset( $phone ) ? $phone : '',
	);
}

/** Business social profiles linked from a page (not share buttons). */
function ssm_business_socials( $html ) {
	$out = array();
	if ( ! preg_match_all( '#href=["\'](https?://(?:www\.|m\.|[a-z]{2}\.)?(facebook\.com|instagram\.com|linkedin\.com|youtube\.com|tiktok\.com|x\.com|twitter\.com)/[^"\'\s<>]+)["\']#i', (string) $html, $m, PREG_SET_ORDER ) ) {
		return $out;
	}
	$nets = array( 'facebook.com' => 'facebook', 'instagram.com' => 'instagram', 'linkedin.com' => 'linkedin', 'youtube.com' => 'youtube', 'tiktok.com' => 'tiktok', 'x.com' => 'x', 'twitter.com' => 'x' );
	foreach ( $m as $hit ) {
		$url = html_entity_decode( $hit[1], ENT_QUOTES );
		if ( preg_match( '#/(sharer|share|intent|dialog|plugins|tr\?|watch\?|embed/|hashtag/|p/|reel/|posts/|status/|shareArticle)#i', $url ) ) {
			continue;
		}
		$net = $nets[ strtolower( $hit[2] ) ];
		if ( 'linkedin' === $net && ! preg_match( '#linkedin\.com/(company|in|school)/#i', $url ) ) {
			continue;
		}
		if ( ! isset( $out[ $net ] ) ) {
			$clean = strtok( $url, '?' );
			if ( preg_match( '#profile\.php\?(?:[^"]*&)?id=(\d+)#i', $url, $pid ) ) {
				$clean .= '?id=' . $pid[1];
			}
			$out[ $net ] = esc_url_raw( $clean );
		}
	}
	return $out;
}

function ssm_business_is_duplicate( $name, $website, $place_id ) {
	global $wpdb;
	if ( $website ) {
		$bare = preg_replace( '#^https?://(www\.)?#i', '', untrailingslashit( $website ) );
		if ( $bare && $wpdb->get_var( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = %s AND p.post_status <> 'trash' AND m.meta_key = '_awenly_website' AND m.meta_value LIKE %s LIMIT 1", ssm_claim_post_type(), '%' . $wpdb->esc_like( $bare ) . '%' ) ) ) {
			return true;
		}
	}
	if ( $place_id && $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_ssm_google_place_id' AND meta_value = %s LIMIT 1", $place_id ) ) ) {
		return true;
	}
	return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status <> 'trash' AND post_title = %s LIMIT 1", ssm_claim_post_type(), $name ) );
}

/**
 * $opts: find_emails (bool), deadline (unix time; websites not checked after it
 * are returned with not_checked=true), skip_duplicates (bool, checked before
 * any website is fetched).
 */
function ssm_business_search_google( $query, $api_key, $max = 20, $opts = array() ) {
	$opts = wp_parse_args( is_array( $opts ) ? $opts : array( 'find_emails' => (bool) $opts ), array( 'find_emails' => true, 'deadline' => 0, 'skip_duplicates' => true ) );
	$max    = max( 1, min( 60, (int) $max ) );
	$places = array();
	$token  = '';
	for ( $page = 0; $page < 3 && count( $places ) < $max; $page++ ) {
		$body = array( 'textQuery' => $query, 'pageSize' => min( 20, $max - count( $places ) ) );
		if ( $token ) {
			$body['pageToken'] = $token;
		}
		$response = wp_remote_post( 'https://places.googleapis.com/v1/places:searchText', array(
			'timeout' => 25,
			'headers' => array(
				'Content-Type'     => 'application/json',
				'X-Goog-Api-Key'   => $api_key,
				'X-Goog-FieldMask' => 'places.id,places.displayName,places.formattedAddress,places.websiteUri,places.location,places.businessStatus,nextPageToken',
			),
			'body'    => wp_json_encode( $body ),
		) );
		if ( is_wp_error( $response ) ) {
			if ( $places ) {
				break;
			}
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 ) {
			if ( $places ) {
				break;
			}
			$message = isset( $data['error']['message'] ) ? $data['error']['message'] : 'Google Places API error (HTTP ' . $code . ').';
			$why     = array();
			foreach ( (array) ( $data['error']['details'] ?? array() ) as $det ) {
				if ( ! empty( $det['reason'] ) ) {
					$why[] = $det['reason'];
				}
				foreach ( (array) ( $det['metadata'] ?? array() ) as $mk => $mv ) {
					if ( in_array( $mk, array( 'service', 'consumer', 'activationUrl', 'containerInfo' ), true ) ) {
						$why[] = $mk . ': ' . $mv;
					}
				}
				foreach ( (array) ( $det['links'] ?? array() ) as $ln ) {
					if ( ! empty( $ln['url'] ) ) {
						$why[] = $ln['url'];
					}
				}
			}
			if ( $why ) {
				$message .= ' [' . implode( ' | ', array_unique( $why ) ) . ']';
			}
			return new WP_Error( 'ssm_google_api', $message );
		}
		$places = array_merge( $places, (array) ( $data['places'] ?? array() ) );
		$token  = (string) ( $data['nextPageToken'] ?? '' );
		if ( ! $token ) {
			break;
		}
	}
	$data = array( 'places' => array_slice( $places, 0, $max ) );
	$items = array();
	foreach ( (array) ( $data['places'] ?? array() ) as $place ) {
		$name = sanitize_text_field( $place['displayName']['text'] ?? '' );
		$site = esc_url_raw( $place['websiteUri'] ?? '' );
		if ( ! $name || ( isset( $place['businessStatus'] ) && 'OPERATIONAL' !== $place['businessStatus'] ) ) {
			continue; // Skip closed businesses.
		}
		$location    = sanitize_text_field( $place['formattedAddress'] ?? '' );
		$place_id    = sanitize_text_field( $place['id'] ?? '' );
		$duplicate   = $opts['skip_duplicates'] && ssm_business_is_duplicate( $name, $site, $place_id );
		$not_checked = ! $duplicate && $site && $opts['find_emails'] && $opts['deadline'] && time() >= $opts['deadline'];
		$found       = ( $site && $opts['find_emails'] && ! $duplicate && ! $not_checked ) ? ssm_business_find_email( $site, $opts['deadline'] ? $opts['deadline'] + 8 : 0, $name ) : array( 'email' => '', 'kind' => '', 'source' => '', 'all' => array(), 'description' => '' );
		$items[]     = array(
			'duplicate'   => $duplicate,
			'not_checked' => $not_checked,
			'place_id' => $place_id,
			'name'     => $name,
			'location' => $location,
			'website'  => $site,
			'lat'      => isset( $place['location']['latitude'] ) ? round( (float) $place['location']['latitude'], 4 ) : '',
			'lng'      => isset( $place['location']['longitude'] ) ? round( (float) $place['location']['longitude'], 4 ) : '',
			'email'    => $found['email'],
			'kind'     => $found['kind'],
			'source'   => $found['source'],
			'all'      => $found['all'],
			'description' => $found['description'],
			'socials'  => $found['socials'] ?? array(),
			'phone'    => $found['phone'] ?? '',
			'no_send'  => ( $found['email'] && 'personal' === $found['kind'] && ssm_business_is_consent_country( $location ) ),
		);
	}
	return $items;
}

/**
 * Searches several comma-separated categories in one location (up to 60 each)
 * and merges the results without duplicates, up to $max (1-200) businesses.
 * Each item gets 'category' = the category it was found under.
 */
function ssm_business_search_multi( $categories, $location, $api_key, $max = 60, $opts = array() ) {
	$max  = max( 1, min( 200, (int) $max ) );
	$cats = array_values( array_filter( array_map( 'trim', explode( ',', (string) $categories ) ) ) );
	$all  = array();
	$seen = array();
	foreach ( $cats as $cat ) {
		if ( count( $all ) >= $max ) {
			break;
		}
		$src = $opts['source'] ?? 'google';
		if ( 'osm' === $src && function_exists( 'ssm_business_search_osm' ) ) {
			$res = ssm_business_search_osm( $cat, $location, $max - count( $all ), $opts );
		} elseif ( 'serp' === $src && function_exists( 'ssm_business_search_serp' ) ) {
			$res = ssm_business_search_serp( $cat, $location, min( 60, $max - count( $all ) ), $opts );
		} else {
			$res = ssm_business_search_google( $cat . ' in ' . $location, $api_key, min( 60, $max - count( $all ) ), $opts );
		}
		if ( is_wp_error( $res ) ) {
			if ( $all ) {
				continue;
			}
			return $res;
		}
		foreach ( $res as $item ) {
			$k = $item['place_id'] ? $item['place_id'] : strtolower( $item['name'] );
			if ( isset( $seen[ $k ] ) ) {
				continue;
			}
			$seen[ $k ]       = true;
			$item['category'] = $cat;
			$all[]            = $item;
		}
	}
	return array_slice( $all, 0, $max );
}

/**
 * Creates unclaimed directory listings from finder results.
 * Returns array( created, duplicates, skipped_no_email, ids ).
 */
function ssm_business_import_items( $items, $category, $only_with_email = false ) {
	$term = term_exists( $category, 'awenly_specialty' );
	if ( ! $term ) {
		$term = wp_insert_term( $category, 'awenly_specialty' );
	}
	$term_id = is_array( $term ) ? (int) $term['term_id'] : ( is_int( $term ) ? $term : 0 );
	$out     = array( 'created' => 0, 'duplicates' => 0, 'skipped_no_email' => 0, 'remaining' => 0, 'ids' => array() );
	global $wpdb;
	$term_ids = array();
	foreach ( (array) $items as $item ) {
		$item_cat = ! empty( $item['category'] ) ? sanitize_text_field( $item['category'] ) : $category;
		if ( ! isset( $term_ids[ $item_cat ] ) ) {
			$t = term_exists( $item_cat, 'awenly_specialty' );
			if ( ! $t ) {
				$t = wp_insert_term( $item_cat, 'awenly_specialty' );
			}
			$term_ids[ $item_cat ] = is_array( $t ) ? (int) $t['term_id'] : ( is_int( $t ) ? $t : 0 );
		}
		$name    = sanitize_text_field( $item['name'] ?? '' );
		$website = esc_url_raw( $item['website'] ?? '' );
		$email   = sanitize_email( $item['email'] ?? '' );
		if ( ! $name ) {
			continue;
		}
		if ( ! empty( $item['not_checked'] ) ) {
			$out['remaining']++;
			continue;
		}
		$duplicate = ! empty( $item['duplicate'] ) || ssm_business_is_duplicate( $name, $website, (string) ( $item['place_id'] ?? '' ) );
		if ( $duplicate ) {
			$out['duplicates']++;
			continue;
		}
		if ( $only_with_email && ! $email ) {
			$out['skipped_no_email']++;
			continue;
		}
		$location = ssm_business_short_location( sanitize_text_field( $item['location'] ?? '' ) );
		$town     = ssm_business_area_label( $location );
		$note     = '';
		if ( $email ) {
			$others = array_diff( (array) ( $item['all'] ?? array() ), array( $email ) );
			$note   = ( ! empty( $item['no_send'] ) ? 'PERSONAL-NO-SEND | ' : '' ) . ( 'other' === ( $item['kind'] ?? '' ) ? 'CHECK: address on another domain | ' : '' ) . 'Found on business website ' . esc_url_raw( $item['source'] ?? $website ) . ( $others ? ' | Also found: ' . implode( ', ', array_slice( $others, 0, 5 ) ) : '' );
		}
		$id = wp_insert_post( array(
			'post_type'    => ssm_claim_post_type(),
			'post_status'  => 'publish',
			'post_title'   => $name,
			'post_author'  => 0,
			'post_content' => ssm_business_listing_content( $name, $item_cat, $town, (string) ( $item['description'] ?? '' ), $website ) . ( ! empty( $item['osm'] ) ? "\n\n<p class=\"ssm-osm-credit\"><small>Basic details from <a href=\"https://www.openstreetmap.org/copyright\" rel=\"nofollow noopener\" target=\"_blank\">OpenStreetMap</a> (© OpenStreetMap contributors, ODbL).</small></p>" : '' ),
			'post_excerpt' => $name . ' offers ' . strtolower( $item_cat ) . ' in ' . $town . '.',
			'meta_input'   => array(
				'_awd_type'               => 'centre',
				'_awenly_location'        => $location,
				'_awenly_mode'            => 'In person',
				'_awenly_website'         => $website,
				// Rounded to about 1 km: the map shows the area, not a home address.
				'_awd_lat'                => '' !== (string) ( $item['lat'] ?? '' ) ? (string) round( (float) $item['lat'], 2 ) : '',
				'_awd_lng'                => '' !== (string) ( $item['lng'] ?? '' ) ? (string) round( (float) $item['lng'], 2 ) : '',
				'_awd_geo_for'            => $location . '|In person',
				'_awd_approved'           => 1,
				'_awd_unclaimed'          => 1,
				'_awd_activity_posted'    => 'skipped-import',
				'_ssm_google_place_id'    => sanitize_text_field( $item['place_id'] ?? '' ),
				'_ssm_data_source'        => ! empty( $item['osm'] ) ? 'openstreetmap' : 'google',
				'_awenly_hours'           => (string) ( $item['hours'] ?? '' ),
				'rank_math_title'         => $name . ' – ' . $item_cat . ' in ' . $town . ' %sep% %sitename%',
				'rank_math_description'   => $name . ' offers ' . strtolower( $item_cat ) . ' in ' . $town . '. Details on ' . get_bloginfo( 'name' ) . '.',
				'rank_math_focus_keyword' => strtolower( $item_cat ) . ' ' . $town,
			),
		), true );
		if ( is_wp_error( $id ) || ! $id ) {
			continue;
		}
		$wpdb->update( $wpdb->posts, array( 'post_author' => 0 ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		if ( $email ) {
			update_post_meta( $id, '_ssm_claim_email', $email );
			update_post_meta( $id, '_ssm_claim_email_note', $note );
		}
		if ( ! empty( $term_ids[ $item_cat ] ) ) {
			wp_set_object_terms( $id, array( $term_ids[ $item_cat ] ), 'awenly_specialty', false );
		}
		ssm_business_save_extras( $id, $item );
		$out['created']++;
		$out['ids'][] = (int) $id;
	}
	if ( $out['created'] ) {
		do_action( 'litespeed_purge_url', function_exists( 'awd_directory_url' ) ? awd_directory_url() : home_url( '/practitioners/' ) );
	}
	return $out;
}

/**
 * Re-applies the current listing format to unclaimed listings imported by the
 * finder (they have a Google place id): short public location, coordinates
 * rounded to ~1 km, fixed sentence, and the site's own description.
 * Never touches claimed listings or saved emails.
 */
function ssm_business_refresh( $ids = array(), $time_budget = 40 ) {
	$deadline = time() + max( 10, min( 120, (int) $time_budget ) );
	$q = array( 'post_type' => ssm_claim_post_type(), 'post_status' => 'publish', 'numberposts' => 500, 'fields' => 'ids', 'meta_query' => array( array( 'key' => '_ssm_google_place_id', 'compare' => 'EXISTS' ), array( 'key' => '_awd_unclaimed', 'value' => '1' ) ) );
	if ( $ids ) {
		$q['post__in'] = array_map( 'absint', (array) $ids );
	}
	$out = array( 'updated' => 0, 'with_description' => 0, 'remaining' => 0, 'items' => array() );
	foreach ( get_posts( $q ) as $id ) {
		if ( get_post_meta( $id, '_ssm_refreshed', true ) === SSM_VERSION && ! $ids ) {
			continue;
		}
		if ( time() >= $deadline ) {
			$out['remaining']++;
			continue;
		}
		$name     = get_the_title( $id );
		$website  = (string) get_post_meta( $id, '_awenly_website', true );
		$location = ssm_business_short_location( (string) get_post_meta( $id, '_awenly_location', true ) );
		$area     = ssm_business_area_label( $location );
		$terms    = wp_get_object_terms( $id, 'awenly_specialty', array( 'fields' => 'names' ) );
		$cat      = ( ! is_wp_error( $terms ) && $terms ) ? $terms[0] : 'holistic therapies';
		$desc     = '';
		if ( $website ) {
			$f    = ssm_business_find_email( $website, $deadline + 8, $name );
			$desc = $f['description'];
			$em   = (string) get_post_meta( $id, '_ssm_claim_email', true );
			ssm_business_save_extras( $id, array( 'socials' => $f['socials'] ?? array(), 'phone' => $f['phone'] ?? '', 'kind' => ( $em && 0 !== strpos( (string) get_post_meta( $id, '_ssm_claim_email_note', true ), 'PERSONAL' ) && 'personal' !== $f['kind'] ) ? 'generic' : 'personal' ) );
		}
		update_post_meta( $id, '_awenly_location', $location );
		update_post_meta( $id, '_awd_geo_for', $location . '|In person' );
		foreach ( array( '_awd_lat', '_awd_lng' ) as $k ) {
			$v = (string) get_post_meta( $id, $k, true );
			if ( '' !== $v ) {
				update_post_meta( $id, $k, (string) round( (float) $v, 2 ) );
			}
		}
		wp_update_post( array(
			'ID'           => $id,
			'post_content' => ssm_business_listing_content( $name, $cat, $area, $desc, $website ) . ( 'openstreetmap' === get_post_meta( $id, '_ssm_data_source', true ) ? "\n\n<p class=\"ssm-osm-credit\"><small>Basic details from <a href=\"https://www.openstreetmap.org/copyright\" rel=\"nofollow noopener\" target=\"_blank\">OpenStreetMap</a> (© OpenStreetMap contributors, ODbL).</small></p>" : '' ),
			'post_excerpt' => $name . ' offers ' . strtolower( $cat ) . ' in ' . $area . '.',
		) );
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_author' => 0 ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		update_post_meta( $id, 'rank_math_title', $name . ' – ' . $cat . ' in ' . $area . ' %sep% %sitename%' );
		update_post_meta( $id, 'rank_math_description', $name . ' offers ' . strtolower( $cat ) . ' in ' . $area . '. Details on ' . get_bloginfo( 'name' ) . '.' );
		update_post_meta( $id, 'rank_math_focus_keyword', strtolower( $cat ) . ' ' . ssm_claim_town( $location ) );
		update_post_meta( $id, '_ssm_refreshed', SSM_VERSION );
		$out['updated']++;
		if ( $desc ) {
			$out['with_description']++;
		}
		$out['items'][] = array( 'id' => $id, 'name' => $name, 'location' => $location, 'description' => $desc );
	}
	if ( $out['updated'] ) {
		do_action( 'litespeed_purge_url', function_exists( 'awd_directory_url' ) ? awd_directory_url() : home_url( '/practitioners/' ) );
	}
	return $out;
}

add_action( 'admin_post_ssm_business_search', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Forbidden' );
	}
	check_admin_referer( 'ssm_business_search' );
	$category = sanitize_text_field( wp_unslash( $_POST['category'] ?? '' ) );
	$location = sanitize_text_field( wp_unslash( $_POST['location'] ?? '' ) );
	$key      = trim( (string) wp_unslash( $_POST['google_api_key'] ?? '' ) );
	$source   = sanitize_key( wp_unslash( $_POST['source'] ?? '' ) );
	$source   = in_array( $source, array( 'osm', 'serp' ), true ) ? $source : 'google';
	$settings = (array) get_option( SSM_CLAIM_OPT, array() );
	$settings['finder_source'] = $source;
	if ( $key ) {
		$settings['google_api_key'] = sanitize_text_field( $key );
	} else {
		$key = (string) ( $settings['google_api_key'] ?? '' );
	}
	$settings['auto_import']            = ! empty( $_POST['auto_import'] ) ? 1 : 0;
	$settings['auto_import_only_email'] = ! empty( $_POST['auto_import_only_email'] ) ? 1 : 0;
	update_option( SSM_CLAIM_OPT, $settings, false );
	$back = admin_url( 'options-general.php?page=ssm-claims&tab=find' );
	if ( ! $category || ! $location || ( 'google' === $source && ! $key ) ) {
		wp_safe_redirect( add_query_arg( 'find_msg', 'missing', $back ) );
		exit;
	}
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 300 ); // phpcs:ignore
	}
	$max_results = max( 1, min( 200, absint( $_POST['max_results'] ?? 60 ) ) );
	$settings['max_results'] = $max_results;
	update_option( SSM_CLAIM_OPT, $settings, false );
	$results = ssm_business_search_multi( $category, $location, $key, $max_results, array( 'deadline' => time() + 270, 'source' => $source ) );
	if ( is_wp_error( $results ) ) {
		set_transient( 'ssm_business_error_' . get_current_user_id(), $results->get_error_message(), 300 );
		wp_safe_redirect( add_query_arg( 'find_msg', 'error', $back ) );
		exit;
	}
	if ( ! empty( $settings['auto_import'] ) ) {
		$r = ssm_business_import_items( $results, $category, ! empty( $settings['auto_import_only_email'] ) );
		delete_transient( 'ssm_business_results_' . get_current_user_id() );
		wp_safe_redirect( add_query_arg( array( 'find_msg' => 'imported', 'created' => $r['created'], 'duplicates' => $r['duplicates'], 'noemail' => $r['skipped_no_email'], 'remaining' => $r['remaining'], 'found' => count( $results ) ), $back ) );
		exit;
	}
	set_transient( 'ssm_business_results_' . get_current_user_id(), array(
		'category' => $category,
		'location' => $location,
		'items'    => $results,
	), 15 * MINUTE_IN_SECONDS );
	wp_safe_redirect( add_query_arg( 'find_msg', 'found', $back ) );
	exit;
} );

add_action( 'admin_post_ssm_business_import', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Forbidden' );
	}
	check_admin_referer( 'ssm_business_import' );
	$payload         = get_transient( 'ssm_business_results_' . get_current_user_id() );
	$selected        = array_map( 'absint', (array) ( $_POST['businesses'] ?? array() ) );
	$custom_category = sanitize_text_field( wp_unslash( $_POST['custom_category'] ?? '' ) );
	$category        = $custom_category ? $custom_category : sanitize_text_field( $payload['category'] ?? '' );
	$back            = admin_url( 'options-general.php?page=ssm-claims&tab=find' );
	if ( ! $payload || ! $selected || ! $category ) {
		wp_safe_redirect( add_query_arg( 'find_msg', 'noselect', $back ) );
		exit;
	}
	$items = array();
	foreach ( $selected as $index ) {
		if ( isset( $payload['items'][ $index ] ) ) {
			$items[] = $payload['items'][ $index ];
		}
	}
	if ( $custom_category && $custom_category !== ( $payload['category'] ?? '' ) ) {
		foreach ( $items as &$it ) {
			unset( $it['category'] ); // An edited category applies to all selected.
		}
		unset( $it );
	}
	$r = ssm_business_import_items( $items, $category, false );
	delete_transient( 'ssm_business_results_' . get_current_user_id() );
	wp_safe_redirect( add_query_arg( array( 'find_msg' => 'imported', 'created' => $r['created'], 'duplicates' => $r['duplicates'] ), $back ) );
	exit;
} );

function ssm_business_finder_page() {
	$c = ssm_claim_get();
	$payload = get_transient( 'ssm_business_results_' . get_current_user_id() );
	$msg = sanitize_key( $_GET['find_msg'] ?? '' ); // phpcs:ignore
	echo '<div class="wrap"><h1>Find Businesses</h1><p>Search OpenStreetMap or Google Maps for businesses by category and location. The finder checks public business websites for a published contact email. Results are not emailed automatically. Personal addresses (a person\'s name or gmail etc.) found in the UK, Ireland, Malta and the islands are marked PERSONAL-NO-SEND: they get a plain notice that they are listed (no sales wording) instead of the claim invitation, because consent is needed before marketing to individuals there.</p>';
	if ( 'missing' === $msg ) {
		echo '<div class="notice notice-error"><p>Enter a category and location (and a Google Places API key for the Google source).</p></div>';
	} elseif ( 'error' === $msg ) {
		echo '<div class="notice notice-error"><p>' . esc_html( get_transient( 'ssm_business_error_' . get_current_user_id() ) ?: 'Google search failed.' ) . '</p></div>';
	} elseif ( 'found' === $msg ) {
		echo '<div class="notice notice-success"><p>Search complete. Review the businesses below and select the ones to import.</p></div>';
	} elseif ( 'imported' === $msg ) {
		echo '<div class="notice notice-success"><p>' . ( isset( $_GET['found'] ) ? 'Found ' . absint( $_GET['found'] ) . ' businesses and imported them automatically. ' : '' ) . 'Imported ' . absint( $_GET['created'] ?? 0 ) . ' businesses. Skipped duplicates: ' . absint( $_GET['duplicates'] ?? 0 ) . ( isset( $_GET['noemail'] ) ? '. Skipped without email: ' . absint( $_GET['noemail'] ) : '' ) . ( ! empty( $_GET['remaining'] ) ? '. Not checked in time: ' . absint( $_GET['remaining'] ) . ' (run the same search again to add them)' : '' ) . '. <a href="' . esc_url( admin_url( 'options-general.php?page=ssm-claims&filter=ready' ) ) . '">See them in Claim invitations</a>.</p></div>';
	} elseif ( 'noselect' === $msg ) {
		echo '<div class="notice notice-warning"><p>Select at least one business and enter a category.</p></div>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="max-width:760px;background:#fff;border:1px solid #dcdcde;padding:18px;margin:18px 0">';
	wp_nonce_field( 'ssm_business_search' );
	echo '<input type="hidden" name="action" value="ssm_business_search"><table class="form-table"><tr><th><label for="ssm-category">Business category</label></th><td><input id="ssm-category" name="category" class="regular-text" required placeholder="e.g. Yoga studio, Reiki, Holistic massage"></td></tr><tr><th><label for="ssm-location">Location</label></th><td><input id="ssm-location" name="location" class="regular-text" required placeholder="e.g. Galway, Ireland"></td></tr><tr><th>Source</th><td><label><input type="radio" name="source" value="osm"' . checked( 'osm', $c['finder_source'] ?? 'google', false ) . '> <strong>OpenStreetMap</strong> – free, no key needed</label><br><label><input type="radio" name="source" value="serp"' . checked( 'serp', $c['finder_source'] ?? 'google', false ) . '> <strong>Google Maps via SerpApi</strong> – uses the SerpApi key from the events import' . ( function_exists( 'ssm_serp_key' ) && ssm_serp_key() ? ' (key saved' . ( function_exists( 'awd_gi_used' ) ? ', ' . (int) awd_gi_used() . ' searches used this month' : '' ) . ')' : ' (<strong>no key saved yet</strong>)' ) . '; 1 search = up to 20 places</label><br><label><input type="radio" name="source" value="google"' . checked( ! in_array( $c['finder_source'] ?? 'google', array( 'osm', 'serp' ), true ), true, false ) . '> <strong>Google Maps</strong> – more businesses, needs an API key with billing (1,000 free requests a month)</label><p class="description">OpenStreetMap: use a town or county (e.g. "Kilkenny, Ireland") rather than a whole country. Listings get a small "© OpenStreetMap contributors" credit.</p></td></tr><tr><th><label for="ssm-google-key">Google Places API key</label></th><td><input id="ssm-google-key" type="password" name="google_api_key" class="regular-text" value="' . esc_attr( $c['google_api_key'] ?? '' ) . '" autocomplete="new-password"><p class="description">Only for the Google source. Requires Google Places API (New) enabled in a Google Cloud project with billing. The key is saved in WordPress settings.</p></td></tr><tr><th><label for="ssm-max">Number of results</label></th><td><input id="ssm-max" type="number" min="1" max="200" name="max_results" value="' . (int) ( $c['max_results'] ?? 60 ) . '"> <span class="description">Up to 200. Google gives at most 60 per category, so for more, enter several categories separated by commas (e.g. Yoga studio, Reiki, Holistic massage, Wellness centre).</span></td></tr><tr><th>Import</th><td><label><input type="checkbox" name="auto_import" value="1"' . checked( ! empty( $c['auto_import'] ), true, false ) . '> Import the results automatically (no review step)</label><br><label><input type="checkbox" name="auto_import_only_email" value="1"' . checked( ! empty( $c['auto_import_only_email'] ), true, false ) . '> Only import businesses with an email (off: import every open business)</label><p class="description">Closed businesses and listings already in the directory (same website, Google place or name) are always skipped.</p></td></tr></table><p><button class="button button-primary">Search businesses</button></p></form>';
	if ( $payload && ! empty( $payload['items'] ) ) {
		echo '<h2>Search results (' . count( $payload['items'] ) . ')</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'ssm_business_import' );
		echo '<input type="hidden" name="action" value="ssm_business_import"><p>Category for imported listings: <input name="custom_category" value="' . esc_attr( $payload['category'] ) . '" class="regular-text"> <span class="description">Edit this to create/use a different directory category.</span></p><table class="widefat striped"><thead><tr><td><input type="checkbox" onclick="document.querySelectorAll(\'.ssm-business-cb\').forEach(function(c){c.checked=this.checked}.bind(this))"></td><th>Business</th><th>Location</th><th>Website</th><th>Email found</th></tr></thead><tbody>';
		foreach ( $payload['items'] as $i => $item ) {
			echo '<tr><td><input class="ssm-business-cb" type="checkbox" name="businesses[]" value="' . (int) $i . '"></td><td>' . esc_html( $item['name'] ) . '</td><td>' . esc_html( $item['location'] ) . '</td><td>' . ( $item['website'] ? '<a href="' . esc_url( $item['website'] ) . '" target="_blank" rel="noopener">Website</a>' : '—' ) . '</td><td>' . ( $item['email'] ? '<a href="mailto:' . esc_attr( $item['email'] ) . '">' . esc_html( $item['email'] ) . '</a>' . ( ! empty( $item['no_send'] ) ? ' <span style="color:#b32d2e">(personal – no send)</span>' : ( 'personal' === ( $item['kind'] ?? '' ) ? ' <span style="color:#996b00">(personal)</span>' : '' ) ) . ( count( (array) ( $item['all'] ?? array() ) ) > 1 ? '<br><small>Also: ' . esc_html( implode( ', ', array_slice( array_diff( $item['all'], array( $item['email'] ) ), 0, 5 ) ) ) . '</small>' : '' ) : '<span style="color:#996b00">Not found</span>' ) . '</td></tr>';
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
		update_option( SSM_CLAIM_OPT, array_merge( (array) get_option( SSM_CLAIM_OPT, array() ), array(
			'subject' => sanitize_text_field( $in['subject'] ?? '' ),
			'body'    => sanitize_textarea_field( $in['body'] ?? '' ),
			'address' => sanitize_text_field( $in['address'] ?? '' ),
			'logo'    => esc_url_raw( $in['logo'] ?? '' ),
			'limit'   => max( 1, min( 200, absint( $in['limit'] ?? 20 ) ) ),
		) ), false );
		wp_safe_redirect( add_query_arg( 'msg', 'settings', $back ) );
		exit;
	}
	foreach ( (array) ( $in['email'] ?? array() ) as $id => $email ) {
		$id = absint( $id );
		if ( ssm_claim_is_listing( $id ) && (string) $email !== (string) get_post_meta( $id, '_ssm_claim_email', true ) ) {
			ssm_claim_set_email( $id, $email, ssm_claim_manual_note( $id, $email ) );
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
			. '<td>' . ( $r['website'] ? '<a href="' . esc_url( $r['website'] ) . '" target="_blank" rel="noopener">site</a><br>' : '' ) . '<a href="' . esc_url( 'https://www.google.com/search?q=' . rawurlencode( '"' . $r['name'] . '" ' . ssm_claim_town_of( $r['location'] ) . ' email' ) ) . '" target="_blank" rel="noopener">find email</a></td>'
			. '<td><input type="email" class="ssm-email-auto" data-id="' . (int) $r['id'] . '" name="email[' . (int) $r['id'] . ']" value="' . esc_attr( $r['email'] ) . '" style="width:100%" placeholder="paste the email – saves by itself"><small class="ssm-email-state"></small>' . ( $r['email_note'] && 'admin' !== $r['email_note'] ? '<br><small>' . esc_html( $r['email_note'] ) . '</small>' : '' ) . '</td>'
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
		wp_register_ability( 'smartsite-mail/claim-find-emails', array(
			'label'               => 'Claim invitations: find missing emails',
			'description'         => 'Checks the websites of unclaimed listings that have no email yet (each website once) and saves the contact email found there, with the usual consent notes (personal addresses in consent countries get PERSONAL-NO-SEND = plain notice). Sends nothing. Call again while remaining > 0.',
			'category'            => 'smartsite-mail',
			'input_schema'        => array( 'type' => 'object', 'properties' => array(
				'time_budget' => array( 'type' => 'integer', 'default' => 35, 'minimum' => 5, 'maximum' => 50 ),
				'mode'        => array( 'type' => 'string', 'enum' => array( 'emails', 'websites' ), 'default' => 'emails', 'description' => 'emails: check saved websites for an email. websites: find websites for listings without one via SerpApi Google Maps (1 search each).' ),
			) ),
			'execute_callback'    => function ( $in ) {
				return 'websites' === ( $in['mode'] ?? '' ) ? ssm_bulk_site_step( (int) ( $in['time_budget'] ?? 15 ) ) : ssm_bulk_find_step( (int) ( $in['time_budget'] ?? 35 ) );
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
				return array( 'to' => $m['to'], 'type' => $m['type'], 'subject' => $m['subject'], 'text' => $m['text'] );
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
		wp_register_ability( 'smartsite-mail/business-find', array(
			'label'               => 'Find businesses: search Google Maps or OpenStreetMap and import',
			'description'         => 'Searches Google Places for businesses (category + location, up to 60 = the Google maximum per search), skips closed ones, looks for the contact email each publishes on its own website (generic role addresses first; Cloudflare-protected addresses decoded) and, when import=true, creates unclaimed directory listings. Duplicates (same website, Google place or name) are skipped. Personal addresses in the UK, Ireland, Malta and the islands are saved with a PERSONAL-NO-SEND note and later get a plain listing notice instead of the invitation. Sends no email. Needs the Google Places API key saved on the Find Businesses tab.',
			'category'            => 'smartsite-mail',
			'input_schema'        => array( 'type' => 'object', 'properties' => array(
				'category'        => array( 'type' => 'string', 'description' => 'Directory category, or several separated by commas, e.g. "Yoga studio, Reiki, Holistic massage".' ),
				'location'        => array( 'type' => 'string', 'description' => 'City and country, e.g. "Galway, Ireland".' ),
				'import'          => array( 'type' => 'boolean', 'description' => 'Create listings from the results. Defaults to the "import automatically" setting.' ),
				'only_with_email' => array( 'type' => 'boolean', 'default' => false, 'description' => 'Skip businesses without an email. Default false: import every open business.' ),
				'max_results'     => array( 'type' => 'integer', 'default' => 60, 'minimum' => 1, 'maximum' => 200, 'description' => 'Up to 200. Google returns at most 60 per category; for more, pass several comma-separated categories.' ),
				'source'          => array( 'type' => 'string', 'enum' => array( 'google', 'osm', 'serp' ), 'description' => 'google (needs the saved API key) or osm (OpenStreetMap, free). Defaults to the source last used on the Find Businesses tab.' ),
				'time_budget'     => array( 'type' => 'integer', 'default' => 35, 'description' => 'Seconds to spend checking websites (10-120). Businesses not checked in time are not imported and are counted as remaining: call again with the same input to continue (already imported ones are skipped).' ),
			), 'required' => array( 'category', 'location' ) ),
			'execute_callback'    => function ( $in ) {
				$c      = ssm_claim_get();
				$key    = (string) ( $c['google_api_key'] ?? '' );
				$source = in_array( $in['source'] ?? '', array( 'google', 'osm', 'serp' ), true ) ? $in['source'] : ( in_array( $c['finder_source'] ?? '', array( 'osm', 'serp' ), true ) ? $c['finder_source'] : 'google' );
				if ( 'google' === $source && ! $key ) {
					return new WP_Error( 'ssm_no_key', 'No Google Places API key saved. Add it on Settings → SmartSite Mail → Find Businesses.' );
				}
				$category = sanitize_text_field( $in['category'] ?? '' );
				$location = sanitize_text_field( $in['location'] ?? '' );
				if ( ! $category || ! $location ) {
					return new WP_Error( 'ssm_missing', 'category and location are required.' );
				}
				if ( function_exists( 'set_time_limit' ) ) {
					@set_time_limit( 300 ); // phpcs:ignore
				}
				$items = ssm_business_search_multi( $category, $location, $key, (int) ( $in['max_results'] ?? 60 ), array( 'deadline' => time() + max( 10, min( 120, (int) ( $in['time_budget'] ?? 35 ) ) ), 'source' => $source ) );
				if ( is_wp_error( $items ) ) {
					return $items;
				}
				$import = isset( $in['import'] ) ? ! empty( $in['import'] ) : ! empty( $c['auto_import'] );
				$out    = array( 'found' => count( $items ), 'imported' => $import, 'items' => array_map( function ( $i ) {
					return array( 'duplicate' => $i['duplicate'], 'not_checked' => $i['not_checked'], 'name' => $i['name'], 'location' => $i['location'], 'website' => $i['website'], 'email' => $i['email'], 'email_kind' => $i['kind'], 'no_send' => $i['no_send'], 'email_source' => $i['source'], 'all_emails' => $i['all'] );
				}, $items ) );
				if ( $import ) {
					$out['result'] = ssm_business_import_items( $items, $category, ! empty( $in['only_with_email'] ) );
				}
				return $out;
			},
			'permission_callback' => $perm,
			'meta'                => $meta( false ),
		) );
		wp_register_ability( 'smartsite-mail/business-refresh', array(
			'label'               => 'Find businesses: refresh imported listings',
			'description'         => 'Re-applies the current format to unclaimed listings imported from Google (short public location without street or postcode, map position rounded to ~1 km, fixed text, short description from the business website). Never touches claimed listings or emails. Without ids it processes all not yet refreshed, within the time budget; call again while remaining > 0.',
			'category'            => 'smartsite-mail',
			'input_schema'        => array( 'type' => 'object', 'properties' => array(
				'ids'         => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ) ),
				'time_budget' => array( 'type' => 'integer', 'default' => 40 ),
			) ),
			'execute_callback'    => function ( $in ) {
				if ( function_exists( 'set_time_limit' ) ) {
					@set_time_limit( 300 ); // phpcs:ignore
				}
				return ssm_business_refresh( (array) ( $in['ids'] ?? array() ), (int) ( $in['time_budget'] ?? 40 ) );
			},
			'permission_callback' => $perm,
			'meta'                => $meta( false ),
		) );
	} catch ( \Throwable $e ) {
		// Abilities API missing or changed: the admin screen still works.
		return;
	}
} );


/* ------------------------------------------------------------------ *
 * Removed listings stay removed: block list (name + website host).
 * ------------------------------------------------------------------ */
function ssm_claim_block_key( $text ) {
	return trim( preg_replace( '/[^a-z0-9]+/', ' ', strtolower( remove_accents( (string) $text ) ) ) );
}

function ssm_claim_block_host( $url ) {
	$h = wp_parse_url( (string) $url, PHP_URL_HOST );
	return $h ? preg_replace( '/^www\./', '', strtolower( $h ) ) : '';
}

function ssm_claim_blocked() {
	$b = get_option( 'ssm_blocked_listings', array() );
	return is_array( $b ) ? $b + array( 'names' => array(), 'hosts' => array() ) : array( 'names' => array(), 'hosts' => array() );
}

function ssm_claim_block_listing( $id ) {
	$post = get_post( $id );
	if ( ! $post ) {
		return;
	}
	$b    = ssm_claim_blocked();
	$name = ssm_claim_block_key( $post->post_title );
	$host = ssm_claim_block_host( get_post_meta( $id, '_awenly_website', true ) );
	if ( $name && ! in_array( $name, $b['names'], true ) ) {
		$b['names'][] = $name;
	}
	if ( $host && ! in_array( $host, $b['hosts'], true ) ) {
		$b['hosts'][] = $host;
	}
	update_option( 'ssm_blocked_listings', $b, false );
	update_post_meta( $id, '_ssm_claim_blocked', current_time( 'mysql' ) );
	global $wpdb;
	$wpdb->update( $wpdb->posts, array( 'post_author' => 0 ), array( 'ID' => $id ) );
	clean_post_cache( $id );
	if ( 'trash' !== $post->post_status ) {
		wp_trash_post( $id );
	}
}

function ssm_claim_is_blocked( $title, $website = '' ) {
	$b    = ssm_claim_blocked();
	$name = ssm_claim_block_key( $title );
	$host = ssm_claim_block_host( $website );
	return ( $name && in_array( $name, $b['names'], true ) ) || ( $host && in_array( $host, $b['hosts'], true ) );
}

// Any new listing (import or manual) with a blocked name or website is not created.
add_filter( 'wp_insert_post_empty_content', function ( $maybe_empty, $postarr ) {
	if ( $maybe_empty || ! empty( $postarr['ID'] ) || ( $postarr['post_type'] ?? '' ) !== ssm_claim_post_type() ) {
		return $maybe_empty;
	}
	$web = $postarr['meta_input']['_awenly_website'] ?? '';
	return ssm_claim_is_blocked( wp_unslash( $postarr['post_title'] ?? '' ), $web ) ? true : $maybe_empty;
}, 10, 2 );

// 1.3.8: block and bin listings removed on request before the block list existed.
add_action( 'init', function () {
	if ( get_option( 'ssm_block_migrated' ) === '1.1.9' || ! post_type_exists( 'awenly_practitioner' ) ) {
		return;
	}
	global $wpdb;
	$ids = $wpdb->get_col( "SELECT DISTINCT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = 'awenly_practitioner' AND p.post_status <> 'trash' AND ( m.meta_key = '_ssm_claim_remove_requested' OR ( m.meta_key = '_ssm_claim_status' AND m.meta_value = 'optout' AND p.post_status = 'draft' ) )" );
	foreach ( $ids as $id ) {
		ssm_claim_block_listing( $id );
	}
	update_option( 'ssm_block_migrated', '1.1.9', false );
}, 30 );

// Any listing moved to the bin (by hand or on request) is blocked from being added again.
add_action( 'trashed_post', function ( $id ) {
	if ( get_post_type( $id ) !== ssm_claim_post_type() ) {
		return;
	}
	$b    = ssm_claim_blocked();
	$name = ssm_claim_block_key( get_the_title( $id ) );
	$host = ssm_claim_block_host( get_post_meta( $id, '_awenly_website', true ) );
	if ( $name && ! in_array( $name, $b['names'], true ) ) {
		$b['names'][] = $name;
	}
	if ( $host && ! in_array( $host, $b['hosts'], true ) ) {
		$b['hosts'][] = $host;
	}
	update_option( 'ssm_blocked_listings', $b, false );
} );


/* ------------------------------------------------------------------ *
 * 1.5.2: emails pasted by the admin (from a Google search) save by
 * themselves and get the same consent checks as found addresses.
 * ------------------------------------------------------------------ */
function ssm_claim_town_of( $location ) {
	$parts = array_map( 'trim', explode( ',', (string) $location ) );
	return count( $parts ) > 1 ? $parts[ count( $parts ) - 2 ] : (string) $location;
}

function ssm_claim_manual_note( $id, $email ) {
	$email = strtolower( trim( (string) $email ) );
	if ( ! $email ) {
		return '';
	}
	list( $local, $domain ) = array_pad( explode( '@', $email, 2 ), 2, '' );
	$free     = function_exists( 'ssm_osm_free_mail' ) ? ssm_osm_free_mail( $domain ) : (bool) preg_match( '/^(gmail|hotmail|outlook|yahoo|icloud|live|eircom)\./', $domain );
	$generic  = function_exists( 'ssm_business_is_generic_local' ) && ssm_business_is_generic_local( $local );
	$personal = $free || ! $generic;
	$location = (string) get_post_meta( $id, '_awenly_location', true );
	if ( $personal && function_exists( 'ssm_business_is_consent_country' ) && ssm_business_is_consent_country( $location ) ) {
		return 'PERSONAL-NO-SEND | added by admin (personal address)';
	}
	return $personal ? 'added by admin (personal address)' : 'admin';
}

add_action( 'wp_ajax_ssm_claim_email_auto', function () {
	if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'ssm_claim_email_auto', 'nonce', false ) ) {
		wp_send_json_error( 'Not allowed.' );
	}
	$id    = absint( $_POST['id'] ?? 0 );
	$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
	$note  = ssm_claim_manual_note( $id, $email );
	$r     = ssm_claim_set_email( $id, $email, $note );
	if ( is_wp_error( $r ) ) {
		wp_send_json_error( $r->get_error_message() );
	}
	wp_send_json_success( array( 'note' => $email ? ( 0 === strpos( $note, 'PERSONAL-NO-SEND' ) ? 'Saved – personal address: they get a plain listing notice, not the invitation' : 'Saved' ) : 'Removed' ) );
} );

add_action( 'admin_footer', function () {
	if ( 'ssm-claims' !== ( $_GET['page'] ?? '' ) ) { // phpcs:ignore
		return;
	}
	?>
	<script>
	(function () {
		var nonce = <?php echo wp_json_encode( wp_create_nonce( 'ssm_claim_email_auto' ) ); ?>;
		document.querySelectorAll('.ssm-email-auto').forEach(function (inp) {
			var last = inp.value;
			function save() {
				var v = inp.value.trim();
				if (v === last) { return; }
				var st = inp.parentNode.querySelector('.ssm-email-state');
				st.textContent = ' saving…'; st.style.color = '#646970';
				var fd = new FormData();
				fd.append('action', 'ssm_claim_email_auto'); fd.append('nonce', nonce); fd.append('id', inp.dataset.id); fd.append('email', v);
				fetch(ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
					if (j.success) { last = v; st.textContent = ' ✓ ' + j.data.note; st.style.color = /personal/.test(j.data.note) ? '#996b00' : '#1a7f37'; }
					else { st.textContent = ' ✗ ' + j.data; st.style.color = '#b32d2e'; }
				}).catch(function () { st.textContent = ' ✗ not saved'; st.style.color = '#b32d2e'; });
			}
			inp.addEventListener('change', save);
			inp.addEventListener('paste', function () { setTimeout(save, 50); });
		});
	})();
	</script>
	<?php
} );


/** Social links (always: public business profiles) and phone (only for business addresses). */
function ssm_business_save_extras( $id, $item ) {
	foreach ( (array) ( $item['socials'] ?? array() ) as $net => $url ) {
		$old = (string) get_post_meta( $id, '_awenly_' . $net, true );
		if ( in_array( $net, array( 'facebook', 'instagram', 'linkedin', 'youtube', 'tiktok', 'x' ), true ) && $url && ( ! $old || preg_match( '#/profile\.php$#', $old ) ) ) {
			update_post_meta( $id, '_awenly_' . $net, esc_url_raw( $url ) );
		}
	}
	$phone = sanitize_text_field( (string) ( $item['phone'] ?? '' ) );
	if ( $phone && 'generic' === ( $item['kind'] ?? '' ) && empty( $item['no_send'] ) && ! get_post_meta( $id, '_awenly_phone', true ) ) {
		update_post_meta( $id, '_awenly_phone', $phone );
	}
}
