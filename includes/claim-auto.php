<?php
/**
 * Automatic listing claims, verified by email.
 *
 * - Invitation link (?ssm_claim=claim&l=&t=): the invite went to the business
 *   address, so the link proves control of that mailbox. Logged-in users get the
 *   listing at once; others log in or join first and it is assigned afterwards.
 * - "Claim this listing" on the page (?ssm_claim=start&l=): the visitor enters a
 *   business email. If it matches the website's domain or the invited address we
 *   send a verification link (?ssm_claim=verify&l=&v=). Any other address goes to
 *   the admin, who approves with one click (the link is then sent to that address).
 * - Every claim emails the admin; claims can be undone by editing the listing's author.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function ssm_ca_page( $title, $body_html ) {
	do_action( 'litespeed_control_set_nocache', 'ssm claim page' );
	status_header( 200 );
	nocache_headers();
	echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( $title ) . '</title>'
		. '<style>body{margin:0;background:#f6f3fc;font-family:Arial,Helvetica,sans-serif;color:#2f2a45}.b{max-width:540px;margin:50px auto;background:#fff;border-radius:14px;padding:30px 28px;line-height:1.6}h1{font-size:22px;margin:0 0 12px;color:#1d1537}.btn{background:#c8ec3f;color:#1d1537;text-decoration:none;font-weight:700;padding:11px 20px;border-radius:10px;display:inline-block;border:0;font-size:15px;cursor:pointer}.btn2{background:#5b2bb5;color:#fff}input[type=email],input[type=text]{width:100%;box-sizing:border-box;padding:11px 12px;border:1px solid #cfc3ea;border-radius:10px;font-size:15px;margin:4px 0 14px}label{font-weight:600;font-size:14px}.muted{color:#6b6585;font-size:14px}.err{background:#fde8e8;color:#8a1f1f;padding:10px 12px;border-radius:10px}</style></head>'
		. '<body><div class="b"><h1>' . esc_html( $title ) . '</h1>' . $body_html
		. '<p class="muted" style="margin-top:22px"><a href="' . esc_url( home_url( '/' ) ) . '" style="color:#5b2bb5">' . esc_html( get_bloginfo( 'name' ) ) . '</a></p></div></body></html>';
	exit;
}

function ssm_ca_url( $args ) {
	return add_query_arg( $args, home_url( '/' ) );
}

function ssm_ca_name( $id ) {
	return html_entity_decode( get_the_title( $id ), ENT_QUOTES );
}

function ssm_ca_host( $url ) {
	$h = wp_parse_url( (string) $url, PHP_URL_HOST );
	return $h ? preg_replace( '/^www\./', '', strtolower( $h ) ) : '';
}

/** Does this email belong to the business: the invited address, or the website's own domain. */
function ssm_ca_email_matches( $id, $email ) {
	$email = strtolower( trim( $email ) );
	$inv   = strtolower( trim( (string) get_post_meta( $id, '_ssm_claim_email', true ) ) );
	if ( $inv && $email === $inv ) {
		return true;
	}
	$host = ssm_ca_host( get_post_meta( $id, '_awenly_website', true ) );
	$dom  = substr( strrchr( $email, '@' ), 1 );
	if ( ! $host || ! $dom ) {
		return false;
	}
	return $dom === $host || substr( $dom, -strlen( '.' . $host ) ) === '.' . $host || substr( $host, -strlen( '.' . $dom ) ) === '.' . $dom;
}

function ssm_ca_mail( $to, $subject, $html, $text ) {
	$GLOBALS['ssm_force']      = true;
	$GLOBALS['ssm_last_error'] = '';
	$alt = function ( $mailer ) use ( $text ) {
		$mailer->AltBody = $text;
	};
	add_action( 'phpmailer_init', $alt, 20 );
	$ok = wp_mail( $to, $subject, $html, array( 'Content-Type: text/html; charset=UTF-8', 'Reply-To: ' . ssm_from_address() ) );
	remove_action( 'phpmailer_init', $alt, 20 );
	$GLOBALS['ssm_force'] = false;
	return $ok;
}

function ssm_ca_email_html( $title, $intro, $btn_url, $btn_text, $after = '' ) {
	$logo = function_exists( 'ssm_claim_logo_url' ) ? ssm_claim_logo_url() : '';
	return '<div style="background:#f6f3fc;padding:24px 12px;font-family:Arial,Helvetica,sans-serif;color:#2f2a45"><div style="max-width:560px;margin:0 auto;background:#fff;border-radius:14px;padding:26px 26px 22px;line-height:1.6">'
		. ( $logo ? '<p style="margin:0 0 16px"><img src="' . esc_url( $logo ) . '" alt="' . esc_attr( get_bloginfo( 'name' ) ) . '" style="max-height:44px;width:auto"></p>' : '' )
		. '<h2 style="margin:0 0 10px;font-size:20px;color:#1d1537">' . esc_html( $title ) . '</h2><p>' . esc_html( $intro ) . '</p>'
		. '<p style="margin:18px 0 22px"><a href="' . esc_url( $btn_url ) . '" style="background:#c8ec3f;color:#1d1537;text-decoration:none;font-weight:700;padding:12px 22px;border-radius:10px;display:inline-block">' . esc_html( $btn_text ) . '</a></p>'
		. ( $after ? '<p style="color:#6b6585;font-size:13px">' . esc_html( $after ) . '</p>' : '' )
		. '</div></div>';
}

/** Send the verification link for a claim to an address. */
function ssm_ca_send_verify( $id, $email ) {
	$v    = wp_generate_password( 28, false );
	$list = get_post_meta( $id, '_ssm_claim_v', true );
	$list = is_array( $list ) ? $list : array();
	$now  = time();
	$list = array_filter( $list, function ( $e ) use ( $now ) { return ( $e['exp'] ?? 0 ) > $now; } );
	$list[] = array( 'h' => wp_hash( $v ), 'email' => $email, 'exp' => $now + 7 * DAY_IN_SECONDS );
	update_post_meta( $id, '_ssm_claim_v', array_slice( array_values( $list ), -5 ) );
	$url  = ssm_ca_url( array( 'ssm_claim' => 'verify', 'l' => $id, 'v' => $v ) );
	$name = ssm_ca_name( $id );
	$html = ssm_ca_email_html( 'Confirm your listing: ' . $name, 'Click the button to confirm that you manage ' . $name . ' and add the listing to your free ' . get_bloginfo( 'name' ) . ' account.', $url, 'Confirm and claim my listing', 'The link works for 7 days. If you did not ask for this, ignore this email.' );
	return ssm_ca_mail( $email, 'Confirm your listing: ' . $name, $html, "Confirm that you manage {$name}:\n{$url}\n\nThe link works for 7 days. If you did not ask for this, ignore this email." );
}

function ssm_ca_check_v( $id, $v ) {
	$list = get_post_meta( $id, '_ssm_claim_v', true );
	if ( ! is_array( $list ) || ! $v ) {
		return '';
	}
	foreach ( $list as $e ) {
		if ( ( $e['exp'] ?? 0 ) > time() && hash_equals( (string) $e['h'], wp_hash( $v ) ) ) {
			return (string) $e['email'];
		}
	}
	return '';
}

/** Give an unclaimed listing to a user. */
function ssm_ca_assign( $id, $user_id, $via, $email = '' ) {
	if ( ! ssm_claim_is_listing( $id ) ) {
		$owner = (int) get_post_field( 'post_author', $id );
		return $owner === (int) $user_id ? true : new WP_Error( 'claimed', 'This listing has already been claimed.' );
	}
	global $wpdb;
	$wpdb->update( $wpdb->posts, array( 'post_author' => (int) $user_id ), array( 'ID' => $id ) );
	delete_post_meta( $id, '_awd_unclaimed' );
	update_post_meta( $id, '_awd_claimed_by', (int) $user_id );
	update_post_meta( $id, '_awd_claimed_at', current_time( 'mysql' ) );
	update_post_meta( $id, '_awd_claimed_via', $via . ( $email ? ' (' . $email . ')' : '' ) );
	update_post_meta( $id, '_ssm_claim_status', 'claimed' );
	delete_post_meta( $id, '_ssm_claim_v' );
	clean_post_cache( $id );
	do_action( 'litespeed_purge_all' );
	do_action( 'ssm_listing_claimed', $id, $user_id );
	$u = get_userdata( $user_id );
	wp_mail( get_option( 'admin_email' ), 'Listing claimed: ' . ssm_ca_name( $id ), 'Listing "' . ssm_ca_name( $id ) . '" was claimed by ' . ( $u ? $u->display_name . ' <' . $u->user_email . '>' : 'user #' . $user_id ) . ' via ' . $via . ( $email ? ' (verified ' . $email . ')' : '' ) . ".\n\nTo undo, change the listing's author:\n" . admin_url( 'post.php?post=' . $id . '&action=edit' ) );
	return true;
}

function ssm_ca_done_page( $id ) {
	$my = function_exists( 'bp_loggedin_user_domain' ) ? trailingslashit( bp_loggedin_user_domain() ) . 'my-practice/' : get_permalink( $id );
	ssm_ca_page( 'It\'s yours!', '<p><strong>' . esc_html( ssm_ca_name( $id ) ) . '</strong> is now linked to your account. Add photos, services, prices and opening hours so people can find and book you.</p><p><a class="btn" href="' . esc_url( $my ) . '">Edit my listing</a> &nbsp; <a href="' . esc_url( get_permalink( $id ) ) . '" style="color:#5b2bb5">View listing</a></p>' );
}

/** Not logged in: remember the claim and ask to log in or join. */
function ssm_ca_need_login( $id, $kind, $secret, $email = '' ) {
	setcookie( 'ssm_pending_claim', $id . '|' . $kind . '|' . $secret, time() + 30 * DAY_IN_SECONDS, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), true );
	$back  = ssm_ca_url( 'm' === $kind ? array( 'ssm_claim' => 'claim', 'l' => $id, 't' => $secret ) : array( 'ssm_claim' => 'verify', 'l' => $id, 'v' => $secret ) );
	$join  = function_exists( 'bp_get_signup_page' ) ? bp_get_signup_page() : wp_registration_url();
	ssm_ca_page( 'Claim ' . ssm_ca_name( $id ), '<p>Your email is confirmed. One last step: log in, or create your free ' . esc_html( get_bloginfo( 'name' ) ) . ' account, and the listing will be added to it automatically.</p>'
		. ( $email ? '<p class="muted">Tip: use ' . esc_html( $email ) . ' when you join.</p>' : '' )
		. '<p><a class="btn" href="' . esc_url( $join ) . '">Create free account</a> &nbsp; <a class="btn btn2" href="' . esc_url( wp_login_url( $back ) ) . '">Log in</a></p>'
		. '<p class="muted">If you join with a new account, confirm your email, log in, and the listing is assigned when you sign in on this device. Or simply open this link again after logging in.</p>' );
}

/** Pending claim from the cookie, applied once the visitor is logged in. */
function ssm_ca_apply_pending( $user_id ) {
	if ( empty( $_COOKIE['ssm_pending_claim'] ) || ! $user_id ) {
		return;
	}
	$parts = explode( '|', sanitize_text_field( wp_unslash( $_COOKIE['ssm_pending_claim'] ) ) );
	setcookie( 'ssm_pending_claim', '', time() - 3600, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), true );
	if ( 3 !== count( $parts ) ) {
		return;
	}
	list( $id, $kind, $secret ) = $parts;
	$id = absint( $id );
	if ( 'm' === $kind && hash_equals( (string) get_post_meta( $id, '_ssm_claim_token', true ), $secret ) ) {
		ssm_ca_assign( $id, $user_id, 'invitation link', (string) get_post_meta( $id, '_ssm_claim_email', true ) );
	} elseif ( 'v' === $kind && ( $email = ssm_ca_check_v( $id, $secret ) ) ) {
		ssm_ca_assign( $id, $user_id, 'email verification', $email );
	}
}
add_action( 'wp_login', function ( $login, $user ) {
	ssm_ca_apply_pending( $user->ID );
}, 10, 2 );
add_action( 'init', function () {
	if ( ! empty( $_COOKIE['ssm_pending_claim'] ) && is_user_logged_in() ) {
		ssm_ca_apply_pending( get_current_user_id() );
	}
}, 20 );

/** Public routes; runs before the token check in ssm_claim_handle_link. */
add_action( 'template_redirect', function () {
	$act = isset( $_GET['ssm_claim'] ) ? sanitize_key( wp_unslash( $_GET['ssm_claim'] ) ) : ''; // phpcs:ignore
	if ( ! in_array( $act, array( 'claim', 'start', 'verify', 'approve' ), true ) ) {
		return;
	}
	$id = absint( $_GET['l'] ?? 0 ); // phpcs:ignore
	if ( ! $id || ssm_claim_post_type() !== get_post_type( $id ) || 'publish' !== get_post_status( $id ) ) {
		ssm_ca_page( 'Listing not found', '<p>This listing is not available any more.</p>' );
	}
	$name = ssm_ca_name( $id );
	if ( ! ssm_claim_is_listing( $id ) ) {
		if ( is_user_logged_in() && (int) get_post_field( 'post_author', $id ) === get_current_user_id() ) {
			ssm_ca_done_page( $id );
		}
		ssm_ca_page( 'Already claimed', '<p>' . esc_html( $name ) . ' has already been claimed. If you think this is a mistake, reply to any of our emails or write to ' . esc_html( ssm_from_address() ) . '.</p>' );
	}

	if ( 'claim' === $act ) {
		$t = sanitize_text_field( wp_unslash( $_GET['t'] ?? '' ) ); // phpcs:ignore
		if ( ! $t || ! hash_equals( (string) get_post_meta( $id, '_ssm_claim_token', true ), $t ) ) {
			wp_safe_redirect( ssm_ca_url( array( 'ssm_claim' => 'start', 'l' => $id ) ) );
			exit;
		}
		if ( ! is_user_logged_in() ) {
			ssm_ca_need_login( $id, 'm', $t, (string) get_post_meta( $id, '_ssm_claim_email', true ) );
		}
		$r = ssm_ca_assign( $id, get_current_user_id(), 'invitation link', (string) get_post_meta( $id, '_ssm_claim_email', true ) );
		is_wp_error( $r ) ? ssm_ca_page( 'Already claimed', '<p>' . esc_html( $r->get_error_message() ) . '</p>' ) : ssm_ca_done_page( $id );
	}

	if ( 'verify' === $act ) {
		$v     = sanitize_text_field( wp_unslash( $_GET['v'] ?? '' ) ); // phpcs:ignore
		$email = ssm_ca_check_v( $id, $v );
		if ( ! $email ) {
			ssm_ca_page( 'Link expired', '<p>This confirmation link is not valid or has expired.</p><p><a class="btn" href="' . esc_url( ssm_ca_url( array( 'ssm_claim' => 'start', 'l' => $id ) ) ) . '">Send a new link</a></p>' );
		}
		if ( ! is_user_logged_in() ) {
			ssm_ca_need_login( $id, 'v', $v, $email );
		}
		$r = ssm_ca_assign( $id, get_current_user_id(), 'email verification', $email );
		is_wp_error( $r ) ? ssm_ca_page( 'Already claimed', '<p>' . esc_html( $r->get_error_message() ) . '</p>' ) : ssm_ca_done_page( $id );
	}

	if ( 'approve' === $act ) {
		$email = sanitize_email( wp_unslash( $_GET['e'] ?? '' ) ); // phpcs:ignore
		$k     = sanitize_text_field( wp_unslash( $_GET['k'] ?? '' ) ); // phpcs:ignore
		if ( ! $email || ! hash_equals( wp_hash( 'approve|' . $id . '|' . $email ), $k ) ) {
			ssm_ca_page( 'Link not valid', '<p>This approval link is not valid.</p>' );
		}
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( add_query_arg( array() ) ) );
			exit;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			ssm_ca_page( 'Not allowed', '<p>Only an administrator can approve claims.</p>' );
		}
		$ok = ssm_ca_send_verify( $id, $email );
		ssm_ca_page( $ok ? 'Approved' : 'Could not send', '<p>' . ( $ok ? 'A claim link for ' . esc_html( $name ) . ' was sent to ' . esc_html( $email ) . '.' : 'The email to ' . esc_html( $email ) . ' could not be sent: ' . esc_html( $GLOBALS['ssm_last_error'] ?? '' ) ) . '</p>' );
	}

	// start: ask for the business email.
	$err = '';
	if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['ssm_ca_email'] ) ) { // phpcs:ignore
		$email = sanitize_email( wp_unslash( $_POST['ssm_ca_email'] ) ); // phpcs:ignore
		$who   = sanitize_text_field( wp_unslash( $_POST['ssm_ca_name'] ?? '' ) ); // phpcs:ignore
		$ipkey = 'ssm_ca_ip_' . md5( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) );
		$lkey  = 'ssm_ca_l_' . $id;
		if ( ! empty( $_POST['ssm_ca_hp'] ) ) { // phpcs:ignore
			ssm_ca_page( 'Thank you', '<p>We have received your request.</p>' );
		} elseif ( ! is_email( $email ) ) {
			$err = 'Please enter a valid email address.';
		} elseif ( (int) get_transient( $ipkey ) >= 6 || (int) get_transient( $lkey ) >= 5 ) {
			$err = 'Too many requests. Please try again later.';
		} else {
			set_transient( $ipkey, (int) get_transient( $ipkey ) + 1, HOUR_IN_SECONDS );
			set_transient( $lkey, (int) get_transient( $lkey ) + 1, DAY_IN_SECONDS );
			if ( ssm_ca_email_matches( $id, $email ) ) {
				$ok = ssm_ca_send_verify( $id, $email );
				ssm_ca_page( $ok ? 'Check your inbox' : 'Could not send', $ok ? '<p>We sent a confirmation link to <strong>' . esc_html( $email ) . '</strong>. Click it to add ' . esc_html( $name ) . ' to your account. Check spam if it does not arrive in a few minutes.</p>' : '<p>Sorry, the email could not be sent. Please write to ' . esc_html( ssm_from_address() ) . '.</p>' );
			}
			$approve = ssm_ca_url( array( 'ssm_claim' => 'approve', 'l' => $id, 'e' => $email, 'k' => wp_hash( 'approve|' . $id . '|' . $email ) ) );
			$log     = get_post_meta( $id, '_ssm_claim_requests', true );
			$log     = is_array( $log ) ? $log : array();
			$log[]   = array( 'email' => $email, 'name' => $who, 'at' => current_time( 'mysql' ) );
			update_post_meta( $id, '_ssm_claim_requests', array_slice( $log, -10 ) );
			wp_mail( get_option( 'admin_email' ), 'Claim request to check: ' . $name, "Someone asked to claim \"{$name}\" with an address that does not match the business website.\n\nName: {$who}\nEmail: {$email}\nWebsite: " . get_post_meta( $id, '_awenly_website', true ) . "\nInvited address: " . get_post_meta( $id, '_ssm_claim_email', true ) . "\nListing: " . get_permalink( $id ) . "\n\nApprove (sends them the claim link):\n{$approve}\n\nTo refuse, ignore this email." );
			ssm_ca_page( 'Request received', '<p>Thanks! Your address does not match the business website, so we will check your request by hand and email <strong>' . esc_html( $email ) . '</strong> a claim link, usually within a day.</p><p class="muted">Faster: use an email address on your business domain.</p>' );
		}
	}
	$host = ssm_ca_host( get_post_meta( $id, '_awenly_website', true ) );
	ssm_ca_page( 'Claim ' . $name, ( $err ? '<p class="err">' . esc_html( $err ) . '</p>' : '' )
		. '<p>Enter your business email. ' . ( $host ? 'If it is an address at <strong>' . esc_html( $host ) . '</strong>, you get a confirmation link straight away.' : 'We will email you a confirmation link.' ) . '</p>'
		. '<form method="post"><label for="n">Your name</label><input id="n" type="text" name="ssm_ca_name" autocomplete="name">'
		. '<label for="e">Business email</label><input id="e" type="email" name="ssm_ca_email" required autocomplete="email">'
		. '<input type="text" name="ssm_ca_hp" value="" style="display:none" tabindex="-1" autocomplete="off">'
		. '<button class="btn" type="submit">Send me the claim link</button></form>'
		. '<p class="muted">Claiming is free. You can edit the listing, add photos and services, and receive enquiries.</p>' );
}, 0 );
