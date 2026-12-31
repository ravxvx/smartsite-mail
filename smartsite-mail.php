<?php
/**
 * Plugin Name: SmartSite Mail Form
 * Description: Contact form, SMTP sending (Gmail app password or your own domain mailbox) and claim invitations for unclaimed directory listings. Shortcode: [smartsite_form]
 * Version: 1.6.5
 * Author: SmartSite
 * Author URI: https://smartsite.ie
 * License: GPL-2.0-or-later
 * Text Domain: smartsite-mail
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SSM_VERSION', '1.6.5' );
define( 'SSM_OPT', 'ssm_settings' );
define( 'SSM_LOG', 'ssm_messages' );

/* ------------------------------------------------------------------ *
 * Settings helpers
 * ------------------------------------------------------------------ */

function ssm_defaults() {
	return array(
		'provider'   => 'gmail',   // gmail | outlook | custom
		'host'       => 'smtp.gmail.com',
		'port'       => 587,
		'secure'     => 'tls',     // tls | ssl | none
		'user'       => '',
		'pass'       => '',        // stored encrypted
		'from_email' => '',
		'from_name'  => get_bloginfo( 'name' ),
		'to'         => get_option( 'admin_email' ),
		'smtp_all'   => 0,         // 1 = route all site emails through SMTP too
		'success'    => 'Thank you! Your message has been sent. We will get back to you soon.',
		'consent'    => 'I agree that my details are used to reply to my enquiry.',
	);
}

function ssm_get() {
	return wp_parse_args( (array) get_option( SSM_OPT, array() ), ssm_defaults() );
}

function ssm_key() {
	return hash( 'sha256', wp_salt( 'secure_auth' ) . 'ssm', true );
}

function ssm_encrypt( $plain ) {
	if ( '' === $plain || ! function_exists( 'openssl_encrypt' ) ) {
		return $plain;
	}
	$iv  = random_bytes( 16 );
	$enc = openssl_encrypt( $plain, 'aes-256-cbc', ssm_key(), OPENSSL_RAW_DATA, $iv );
	return 'enc:' . base64_encode( $iv . $enc );
}

function ssm_decrypt( $stored ) {
	if ( 0 !== strpos( (string) $stored, 'enc:' ) || ! function_exists( 'openssl_decrypt' ) ) {
		return (string) $stored;
	}
	$raw = base64_decode( substr( $stored, 4 ) );
	$out = openssl_decrypt( substr( $raw, 16 ), 'aes-256-cbc', ssm_key(), OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );
	return false === $out ? '' : $out;
}

function ssm_ready() {
	$s = ssm_get();
	return $s['host'] && $s['user'] && $s['pass'];
}

// 1.1.0: SmartSite Mail sends its own emails (form, claim invitations) only;
// normal site notifications keep using the site's usual mailer.
add_action( 'init', function () {
	if ( get_option( 'ssm_version' ) === SSM_VERSION ) {
		return;
	}
	$s = get_option( SSM_OPT );
	if ( is_array( $s ) && version_compare( (string) get_option( 'ssm_version', '1.0.0' ), '1.1.0', '<' ) ) {
		$s['smtp_all'] = 0;
		update_option( SSM_OPT, $s, false );
	}
	update_option( 'ssm_version', SSM_VERSION, false );
} );

require_once __DIR__ . '/includes/claims.php';
require_once __DIR__ . '/includes/claim-auto.php';
require_once __DIR__ . '/includes/finder-osm.php';
require_once __DIR__ . '/includes/finder-serp.php';
require_once __DIR__ . '/includes/claim-bulk.php';

/* ------------------------------------------------------------------ *
 * SMTP: hook PHPMailer
 * ------------------------------------------------------------------ */

$GLOBALS['ssm_force'] = false;

add_action( 'phpmailer_init', function ( $mailer ) {
	$s = ssm_get();
	if ( ! ssm_ready() || ( ! $s['smtp_all'] && ! $GLOBALS['ssm_force'] ) ) {
		return;
	}
	$mailer->isSMTP();
	$mailer->Host       = $s['host'];
	$mailer->Port       = (int) $s['port'];
	$mailer->SMTPAuth   = true;
	$mailer->Username   = $s['user'];
	$mailer->Password   = ssm_decrypt( $s['pass'] );
	$mailer->SMTPSecure = 'none' === $s['secure'] ? '' : $s['secure'];
	$mailer->SMTPAutoTLS = 'none' !== $s['secure'];
	$mailer->Timeout    = 20;
	// Gmail/Outlook rewrite foreign From addresses; keep From = mailbox to avoid spam flags.
	$from = ssm_from_address();
	$mailer->setFrom( $from, $s['from_name'], false );
	$mailer->Sender = $from;
} );

function ssm_from_address() {
	$s = ssm_get();
	return ( 'custom' === $s['provider'] && $s['from_email'] ) ? $s['from_email'] : $s['user'];
}

add_filter( 'wp_mail_from', function ( $from ) {
	$s = ssm_get();
	if ( ssm_ready() && ( $s['smtp_all'] || $GLOBALS['ssm_force'] ) && is_email( ssm_from_address() ) ) {
		return ssm_from_address();
	}
	return $from;
}, 99 );

add_filter( 'wp_mail_from_name', function ( $name ) {
	$s = ssm_get();
	if ( ssm_ready() && ( $s['smtp_all'] || $GLOBALS['ssm_force'] ) && $s['from_name'] ) {
		return $s['from_name'];
	}
	return $name;
}, 99 );

$GLOBALS['ssm_last_error'] = '';
add_action( 'wp_mail_failed', function ( $err ) {
	$GLOBALS['ssm_last_error'] = $err->get_error_message();
} );

/* ------------------------------------------------------------------ *
 * Admin page
 * ------------------------------------------------------------------ */

add_action( 'admin_menu', function () {
	add_options_page( 'SmartSite Mail', 'SmartSite Mail', 'manage_options', 'smartsite-mail', 'ssm_admin_page' );
} );

add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $links ) {
	array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=smartsite-mail' ) ) . '">Settings</a>' );
	return $links;
} );

add_action( 'admin_post_ssm_save', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Forbidden' );
	}
	check_admin_referer( 'ssm_save' );
	$old = ssm_get();
	$in  = wp_unslash( $_POST );
	$s   = array(
		'provider'   => in_array( $in['provider'] ?? '', array( 'gmail', 'outlook', 'custom' ), true ) ? $in['provider'] : 'gmail',
		'host'       => sanitize_text_field( $in['host'] ?? '' ),
		'port'       => absint( $in['port'] ?? 587 ),
		'secure'     => in_array( $in['secure'] ?? '', array( 'tls', 'ssl', 'none' ), true ) ? $in['secure'] : 'tls',
		'user'       => sanitize_text_field( $in['user'] ?? '' ),
		'from_email' => sanitize_email( $in['from_email'] ?? '' ),
		'from_name'  => sanitize_text_field( $in['from_name'] ?? '' ),
		'to'         => sanitize_text_field( $in['to'] ?? '' ),
		'smtp_all'   => empty( $in['smtp_all'] ) ? 0 : 1,
		'success'    => sanitize_textarea_field( $in['success'] ?? '' ),
		'consent'    => sanitize_text_field( $in['consent'] ?? '' ),
	);
	if ( 'gmail' === $s['provider'] ) {
		$s['host'] = 'smtp.gmail.com';
		$s['port'] = 587;
		$s['secure'] = 'tls';
	} elseif ( 'outlook' === $s['provider'] ) {
		$s['host'] = 'smtp.office365.com';
		$s['port'] = 587;
		$s['secure'] = 'tls';
	}
	$pass = isset( $in['pass'] ) ? trim( preg_replace( '/\s+/', '', $in['pass'] ) ) : '';
	$s['pass'] = '' === $pass ? $old['pass'] : ssm_encrypt( $pass );
	update_option( SSM_OPT, $s, false );

	$msg = 'saved';
	if ( ! empty( $in['send_test'] ) ) {
		$GLOBALS['ssm_force'] = true;
		$ok  = wp_mail( ssm_recipients( $s['to'] ), 'SmartSite Mail – test', "This is a test email from " . home_url() . ".\n\nIf you can read this, sending works." );
		$msg = $ok ? 'test_ok' : 'test_fail';
		if ( ! $ok ) {
			set_transient( 'ssm_err', $GLOBALS['ssm_last_error'], 300 );
		}
	}
	wp_safe_redirect( admin_url( 'options-general.php?page=smartsite-mail&ssm=' . $msg ) );
	exit;
} );

add_action( 'admin_post_ssm_clear', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Forbidden' );
	}
	check_admin_referer( 'ssm_clear' );
	delete_option( SSM_LOG );
	wp_safe_redirect( admin_url( 'options-general.php?page=smartsite-mail&tab=messages' ) );
	exit;
} );

function ssm_recipients( $to ) {
	$list = array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', (string) $to ) ) ) );
	return $list ? $list : array( get_option( 'admin_email' ) );
}

function ssm_admin_page() {
	$s   = ssm_get();
	$tab = isset( $_GET['tab'] ) && 'messages' === $_GET['tab'] ? 'messages' : 'settings'; // phpcs:ignore
	$st  = isset( $_GET['ssm'] ) ? sanitize_key( $_GET['ssm'] ) : ''; // phpcs:ignore
	?>
	<div class="wrap">
		<h1>SmartSite Mail Form</h1>
		<nav class="nav-tab-wrapper">
			<a class="nav-tab <?php echo 'settings' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'options-general.php?page=smartsite-mail' ) ); ?>">Settings</a>
			<a class="nav-tab <?php echo 'messages' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'options-general.php?page=smartsite-mail&tab=messages' ) ); ?>">Messages</a>
			<a class="nav-tab" href="<?php echo esc_url( admin_url( 'options-general.php?page=ssm-claims' ) ); ?>">Claim invitations</a>
			<a class="nav-tab" href="<?php echo esc_url( admin_url( 'options-general.php?page=ssm-claims&tab=find' ) ); ?>">Find Businesses</a>
		</nav>
		<?php if ( 'saved' === $st ) : ?>
			<div class="notice notice-success"><p>Settings saved.</p></div>
		<?php elseif ( 'test_ok' === $st ) : ?>
			<div class="notice notice-success"><p>✅ Test email sent. Check the inbox of <?php echo esc_html( $s['to'] ); ?>.</p></div>
		<?php elseif ( 'test_fail' === $st ) : ?>
			<div class="notice notice-error"><p>❌ Test failed: <?php echo esc_html( get_transient( 'ssm_err' ) ?: 'unknown error' ); ?></p>
			<p>Gmail: make sure 2-Step Verification is on and you used an <strong>app password</strong>, not your normal password.</p></div>
		<?php endif; ?>

		<?php if ( 'messages' === $tab ) : ssm_admin_messages(); else : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="ssm_save">
			<?php wp_nonce_field( 'ssm_save' ); ?>
			<table class="form-table" role="presentation">
				<tr><th>Mailbox</th><td>
					<label><input type="radio" name="provider" value="gmail" <?php checked( $s['provider'], 'gmail' ); ?>> Gmail / Google Workspace</label><br>
					<label><input type="radio" name="provider" value="outlook" <?php checked( $s['provider'], 'outlook' ); ?>> Outlook / Microsoft 365</label><br>
					<label><input type="radio" name="provider" value="custom" <?php checked( $s['provider'], 'custom' ); ?>> My own domain (cPanel, CyberPanel, Zoho…)</label>
				</td></tr>
				<tr class="ssm-custom"><th>SMTP server</th><td>
					<input name="host" value="<?php echo esc_attr( $s['host'] ); ?>" class="regular-text" placeholder="mail.yourdomain.ie">
					Port <input name="port" value="<?php echo esc_attr( $s['port'] ); ?>" size="4">
					<select name="secure">
						<option value="tls" <?php selected( $s['secure'], 'tls' ); ?>>TLS (587)</option>
						<option value="ssl" <?php selected( $s['secure'], 'ssl' ); ?>>SSL (465)</option>
						<option value="none" <?php selected( $s['secure'], 'none' ); ?>>None</option>
					</select>
				</td></tr>
				<tr><th>Email address (login)</th><td><input name="user" value="<?php echo esc_attr( $s['user'] ); ?>" class="regular-text" placeholder="you@gmail.com"></td></tr>
				<tr><th>Password</th><td>
					<input type="password" name="pass" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo $s['pass'] ? '•••••••• (saved – leave empty to keep)' : ''; ?>">
					<p class="description ssm-gmail-help">Gmail: use a 16-character <strong>app password</strong>, not your normal password.
					Turn on 2-Step Verification, then create one at <a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener">myaccount.google.com/apppasswords</a>. Stored encrypted.</p>
				</td></tr>
				<tr class="ssm-custom"><th>From address</th><td><input name="from_email" value="<?php echo esc_attr( $s['from_email'] ); ?>" class="regular-text" placeholder="same as login"></td></tr>
				<tr><th>From name</th><td><input name="from_name" value="<?php echo esc_attr( $s['from_name'] ); ?>" class="regular-text"></td></tr>
				<tr><th>Send form messages to</th><td><input name="to" value="<?php echo esc_attr( $s['to'] ); ?>" class="regular-text"><p class="description">Separate several addresses with commas.</p></td></tr>
				<tr><th>All site emails</th><td><label><input type="checkbox" name="smtp_all" value="1" <?php checked( $s['smtp_all'], 1 ); ?>> Send every WordPress email (orders, password resets…) through this mailbox</label></td></tr>
				<tr><th>Thank-you message</th><td><textarea name="success" rows="2" class="large-text"><?php echo esc_textarea( $s['success'] ); ?></textarea></td></tr>
				<tr><th>Consent text</th><td><input name="consent" value="<?php echo esc_attr( $s['consent'] ); ?>" class="large-text"></td></tr>
			</table>
			<p>
				<button class="button button-primary" type="submit">Save</button>
				<button class="button" type="submit" name="send_test" value="1">Save &amp; send test email</button>
			</p>
			<p>Put the form on any page with the shortcode <code>[smartsite_form]</code>.</p>
		</form>
		<script>
		(function(){var r=document.querySelectorAll('input[name=provider]');function u(){var v=document.querySelector('input[name=provider]:checked').value;document.querySelectorAll('.ssm-custom').forEach(function(e){e.style.display=v==='custom'?'':'none'});document.querySelector('.ssm-gmail-help').style.display=v==='gmail'?'':'none';}r.forEach(function(e){e.addEventListener('change',u)});u();})();
		</script>
		<?php endif; ?>
	</div>
	<?php
}

function ssm_admin_messages() {
	$log = array_reverse( (array) get_option( SSM_LOG, array() ) );
	echo '<p>Every form message is also kept here, so nothing is lost if an email fails.</p>';
	if ( ! $log ) {
		echo '<p><em>No messages yet.</em></p>';
		return;
	}
	echo '<table class="widefat striped"><thead><tr><th>Date</th><th>Name</th><th>Email</th><th>Phone</th><th>Message</th><th>Sent</th></tr></thead><tbody>';
	foreach ( $log as $m ) {
		printf(
			'<tr><td>%s</td><td>%s</td><td><a href="mailto:%3$s">%3$s</a></td><td>%4$s</td><td>%5$s</td><td>%6$s</td></tr>',
			esc_html( $m['date'] ),
			esc_html( $m['name'] ),
			esc_attr( $m['email'] ),
			esc_html( $m['phone'] ),
			nl2br( esc_html( $m['message'] ) ),
			$m['sent'] ? '✅' : '❌'
		);
	}
	echo '</tbody></table>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:12px"><input type="hidden" name="action" value="ssm_clear">';
	wp_nonce_field( 'ssm_clear' );
	echo '<button class="button" onclick="return confirm(\'Delete all stored messages?\')">Delete all</button></form>';
}

add_action( 'admin_notices', function () {
	if ( ! current_user_can( 'manage_options' ) || ssm_ready() ) {
		return;
	}
	$screen = get_current_screen();
	if ( $screen && 'settings_page_smartsite-mail' === $screen->id ) {
		return;
	}
	echo '<div class="notice notice-warning"><p><strong>SmartSite Mail:</strong> connect a mailbox so your contact form can send emails. <a href="' . esc_url( admin_url( 'options-general.php?page=smartsite-mail' ) ) . '">Set it up</a></p></div>';
} );

/* ------------------------------------------------------------------ *
 * Front-end form
 * ------------------------------------------------------------------ */

function ssm_sign( $t ) {
	return hash_hmac( 'sha256', (string) $t, wp_salt( 'nonce' ) . 'ssm-form' );
}

add_shortcode( 'smartsite_form', function ( $atts ) {
	$a = shortcode_atts( array( 'button' => 'Send message', 'phone' => 'yes' ), $atts );
	$s = ssm_get();
	$t = time();
	ob_start();
	?>
	<form class="ssm-form" novalidate>
		<div class="ssm-row"><label>Name<input type="text" name="name" required maxlength="100" autocomplete="name"></label></div>
		<div class="ssm-row"><label>Email<input type="email" name="email" required maxlength="150" autocomplete="email"></label></div>
		<?php if ( 'yes' === $a['phone'] ) : ?>
		<div class="ssm-row"><label>Phone (optional)<input type="tel" name="phone" maxlength="40" autocomplete="tel"></label></div>
		<?php endif; ?>
		<div class="ssm-row"><label>Message<textarea name="message" rows="5" required maxlength="5000"></textarea></label></div>
		<div class="ssm-hp" aria-hidden="true"><label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
		<div class="ssm-row ssm-consent"><label><input type="checkbox" name="consent" value="1" required> <?php echo esc_html( $s['consent'] ); ?></label></div>
		<input type="hidden" name="t" value="<?php echo esc_attr( $t ); ?>">
		<input type="hidden" name="sig" value="<?php echo esc_attr( ssm_sign( $t ) ); ?>">
		<button type="submit"><?php echo esc_html( $a['button'] ); ?></button>
		<div class="ssm-status" role="status" aria-live="polite"></div>
	</form>
	<?php
	return ob_get_clean();
} );

add_action( 'wp_enqueue_scripts', function () {
	global $post;
	if ( ! $post || ! has_shortcode( (string) $post->post_content, 'smartsite_form' ) ) {
		return;
	}
	wp_register_style( 'ssm', false, array(), SSM_VERSION );
	wp_enqueue_style( 'ssm' );
	wp_add_inline_style( 'ssm', '.ssm-form{max-width:560px}.ssm-form .ssm-row{margin:0 0 14px}.ssm-form label{display:block;font-weight:600}.ssm-form input[type=text],.ssm-form input[type=email],.ssm-form input[type=tel],.ssm-form textarea{display:block;width:100%;margin-top:6px;padding:10px 12px;border:1px solid #c9cfd4;border-radius:8px;font:inherit;box-sizing:border-box}.ssm-form .ssm-consent label{font-weight:400}.ssm-form button{padding:12px 22px;border:0;border-radius:8px;background:#1f6f5c;color:#fff;font-weight:600;cursor:pointer}.ssm-form button[disabled]{opacity:.6}.ssm-hp{position:absolute!important;left:-9999px!important}.ssm-status{margin-top:12px}.ssm-status.ok{color:#1f6f5c;font-weight:600}.ssm-status.err{color:#b42318}' );
	wp_register_script( 'ssm', false, array(), SSM_VERSION, true );
	wp_enqueue_script( 'ssm' );
	wp_add_inline_script( 'ssm', 'document.addEventListener("submit",function(e){var f=e.target;if(!f.classList||!f.classList.contains("ssm-form"))return;e.preventDefault();var st=f.querySelector(".ssm-status"),b=f.querySelector("button");if(!f.checkValidity()){f.reportValidity();return;}b.disabled=true;st.className="ssm-status";st.textContent="Sending…";var d=new FormData(f);d.append("action","ssm_submit");fetch(' . wp_json_encode( admin_url( 'admin-ajax.php' ) ) . ',{method:"POST",body:d,credentials:"same-origin"}).then(function(r){return r.json()}).then(function(j){st.className="ssm-status "+(j.success?"ok":"err");st.textContent=j.data&&j.data.msg?j.data.msg:"Something went wrong.";if(j.success)f.reset();}).catch(function(){st.className="ssm-status err";st.textContent="Network error, please try again.";}).finally(function(){b.disabled=false;});});' );
} );

add_action( 'wp_ajax_ssm_submit', 'ssm_submit' );
add_action( 'wp_ajax_nopriv_ssm_submit', 'ssm_submit' );

function ssm_submit() {
	$s  = ssm_get();
	$in = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification -- pages may be cached; signed timestamp + honeypot used instead.
	$t  = (int) ( $in['t'] ?? 0 );

	// Spam checks: honeypot, signed timestamp, minimum fill time, rate limit.
	if ( ! empty( $in['website'] ) || ! hash_equals( ssm_sign( $t ), (string) ( $in['sig'] ?? '' ) ) || time() - $t < 3 ) {
		wp_send_json_success( array( 'msg' => $s['success'] ) ); // pretend success to bots
	}
	$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	$key = 'ssm_rl_' . md5( $ip );
	$n   = (int) get_transient( $key );
	if ( $n >= 5 ) {
		wp_send_json_error( array( 'msg' => 'Too many messages from your connection. Please try again later.' ) );
	}
	set_transient( $key, $n + 1, HOUR_IN_SECONDS );

	$name    = sanitize_text_field( $in['name'] ?? '' );
	$email   = sanitize_email( $in['email'] ?? '' );
	$phone   = sanitize_text_field( $in['phone'] ?? '' );
	$message = sanitize_textarea_field( $in['message'] ?? '' );
	if ( ! $name || ! is_email( $email ) || ! $message || empty( $in['consent'] ) ) {
		wp_send_json_error( array( 'msg' => 'Please fill in your name, a valid email, your message and tick the consent box.' ) );
	}
	if ( preg_match_all( '#https?://#i', $message ) > 3 ) {
		wp_send_json_error( array( 'msg' => 'Please remove some links from your message.' ) );
	}

	$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$subject = sprintf( 'New enquiry from %s – %s', $name, $site );
	$body    = "Name: $name\nEmail: $email\n" . ( $phone ? "Phone: $phone\n" : '' ) . "Page: " . esc_url_raw( wp_get_referer() ?: home_url() ) . "\n\n$message\n\n— Sent from the contact form on " . home_url() . "\nReply to this email to answer $name directly.";
	$headers = array( 'Reply-To: ' . $name . ' <' . $email . '>' );

	$GLOBALS['ssm_force'] = true;
	$sent = wp_mail( ssm_recipients( $s['to'] ), $subject, $body, $headers );
	$GLOBALS['ssm_force'] = false;

	$log   = (array) get_option( SSM_LOG, array() );
	$log[] = array(
		'date'    => current_time( 'Y-m-d H:i' ),
		'name'    => $name,
		'email'   => $email,
		'phone'   => $phone,
		'message' => $message,
		'sent'    => $sent ? 1 : 0,
	);
	update_option( SSM_LOG, array_slice( $log, -200 ), false );

	// The message is stored either way, so the visitor always gets a success reply.
	wp_send_json_success( array( 'msg' => $s['success'] ) );
}

register_uninstall_hook( __FILE__, 'ssm_uninstall' );
function ssm_uninstall() {
	delete_option( SSM_OPT );
	delete_option( SSM_LOG );
}
