<?php
/**
 * Spam protection shared by the message and appointment forms, on top of their
 * nonce and honeypot:
 *
 * - a signed, single-use token, so each page load sends once and not instantly;
 * - no web links and no mostly-Cyrillic text (what the spam bots send);
 * - a limit per visitor per hour;
 * - a limit on notification emails per hour: past it, entries are still saved
 *   in the dashboard but the clinic's mailbox is not flooded;
 * - Cloudflare Turnstile, once its keys are entered in Settings → Tristate.
 *
 * A refused visitor is always told why, so a real patient can still get through.
 *
 * @package tristate
 */

defined( 'ABSPATH' ) || exit;

const TRISTATE_FORM_MIN_SECONDS = 3;  // Nobody fills in a form faster than this.
const TRISTATE_FORM_MAX_PER_IP  = 10; // Per hour. Not lower: mobile networks share addresses.
const TRISTATE_FORM_MAX_EMAILS  = 30; // Notification emails per form per hour.

/** Turnstile keys, or an empty array when it is not set up. */
function tristate_turnstile_keys() {
	$site   = trim( (string) get_option( 'tristate_turnstile_site_key' ) );
	$secret = trim( (string) get_option( 'tristate_turnstile_secret_key' ) );
	return $site && $secret ? array( 'site' => $site, 'secret' => $secret ) : array();
}

/** Signature for a form token. */
function tristate_form_signature( $form, $time, $id ) {
	return wp_hash( "tristate_form|$form|$time|$id", 'nonce' );
}

/** Print the hidden token; goes right after the form's nonce field. */
function tristate_form_token_field( $form ) {
	$time = time();
	$id   = wp_generate_password( 12, false );
	printf(
		'<input type="hidden" name="form_token" value="%s">',
		esc_attr( implode( '.', array( $time, $id, tristate_form_signature( $form, $time, $id ) ) ) )
	);
}

/** Print the Turnstile box, when set up; goes just above the submit button. */
function tristate_turnstile_field() {
	$keys = tristate_turnstile_keys();
	if ( $keys ) {
		printf( '<div class="cf-turnstile" data-sitekey="%s" data-theme="light"></div>', esc_attr( $keys['site'] ) );
	}
}

add_action( 'wp_enqueue_scripts', function () {
	if ( tristate_turnstile_keys() && ( is_front_page() || 'contact' === tristate_landing_template() ) ) {
		wp_enqueue_script( 'turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', array(), null, array( 'strategy' => 'defer' ) );
	}
} );

/** Count one more use of $key in the current clock hour; returns the new total. */
function tristate_hourly_count( $key ) {
	$key   = 'tristate_n_' . md5( $key . gmdate( 'YmdH' ) );
	$count = (int) get_transient( $key ) + 1;
	set_transient( $key, $count, HOUR_IN_SECONDS );
	return $count;
}

/** The visitor's IP address. */
function tristate_visitor_ip() {
	return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
}

/** Whether text has a web link in it, or is mostly Cyrillic. */
function tristate_is_spam_text( $text ) {
	if ( preg_match( '~https?:|www\.|\[url|\b[a-z0-9-]+\.[a-z]{2,}/\S~i', $text ) ) {
		return true;
	}
	$letters  = (int) preg_match_all( '/\p{L}/u', $text );
	$cyrillic = (int) preg_match_all( '/\p{Cyrillic}/u', $text );
	return $cyrillic * 3 > $letters;
}

/** Ask Cloudflare whether the visitor passed. If it can't be reached, let them through. */
function tristate_turnstile_passed() {
	$keys = tristate_turnstile_keys();
	if ( ! $keys ) {
		return true;
	}
	$answer = isset( $_POST['cf-turnstile-response'] ) ? sanitize_text_field( wp_unslash( $_POST['cf-turnstile-response'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- verified by the form handler.
	if ( '' === $answer ) {
		return false;
	}
	$response = wp_remote_post( 'https://challenges.cloudflare.com/turnstile/v0/siteverify', array(
		'timeout' => 8,
		'body'    => array(
			'secret'   => $keys['secret'],
			'response' => $answer,
			'remoteip' => tristate_visitor_ip(),
		),
	) );
	$result   = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
	return ! is_array( $result ) || ! empty( $result['success'] );
}

/**
 * Check a valid submission before it is saved. Returns '' when it may go
 * through, or the reason it may not (a key of tristate_form_error()).
 *
 * @param string $form Form name, as given to tristate_form_token_field().
 * @param string $text Everything the visitor typed freely.
 */
function tristate_form_refusal( $form, $text ) {
	$token = isset( $_POST['form_token'] ) ? sanitize_text_field( wp_unslash( $_POST['form_token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- verified by the form handler.
	$parts = explode( '.', $token );
	if ( 3 !== count( $parts ) || ! hash_equals( tristate_form_signature( $form, $parts[0], $parts[1] ), $parts[2] ) ) {
		return 'expired';
	}
	$age  = time() - (int) $parts[0];
	$used = 'tristate_used_' . $parts[1];
	if ( $age > DAY_IN_SECONDS || get_transient( $used ) ) {
		return 'expired';
	}
	if ( $age < TRISTATE_FORM_MIN_SECONDS ) {
		return 'check';
	}
	if ( tristate_is_spam_text( $text ) ) {
		return 'content';
	}
	if ( tristate_hourly_count( "ip|$form|" . tristate_visitor_ip() ) > TRISTATE_FORM_MAX_PER_IP ) {
		return 'busy';
	}
	if ( ! tristate_turnstile_passed() ) {
		return 'check';
	}
	set_transient( $used, 1, DAY_IN_SECONDS );
	return '';
}

/** What to tell the visitor for a refusal reason, or '' for an unknown one. */
function tristate_form_error( $reason ) {
	$email  = tristate_contact( 'email' );
	$errors = array(
		'content' => __( 'Please write in English and remove any web links, then send it again.', 'tristate' ),
		/* translators: %s: email address */
		'busy'    => sprintf( __( 'Too many requests have come from your connection. Please try again in an hour or email %s.', 'tristate' ), $email ),
		/* translators: %s: email address */
		'check'   => sprintf( __( 'We could not confirm that you are not a robot. Please wait a moment and try again, or email %s.', 'tristate' ), $email ),
		/* translators: %s: email address */
		'expired' => sprintf( __( 'This form has expired. Please copy your text, reload the page and try again, or email %s.', 'tristate' ), $email ),
	);
	return isset( $errors[ $reason ] ) ? $errors[ $reason ] : '';
}

/**
 * Whether a saved entry may send emails: true until the form's hourly limit.
 * Past it, staff get one alert a day pointing them to the dashboard.
 */
function tristate_may_email_entry( $form, $list_url ) {
	if ( tristate_hourly_count( "emails|$form" ) <= TRISTATE_FORM_MAX_EMAILS ) {
		return true;
	}
	if ( ! get_transient( "tristate_flood_$form" ) ) {
		set_transient( "tristate_flood_$form", 1, DAY_IN_SECONDS );
		tristate_send_mail( array(
			'to'      => tristate_notify_email(),
			'subject' => 'Unusual number of website submissions',
			'heading' => 'Email notifications are being limited',
			'paras'   => array( sprintf( 'The website %s form has received more than %d submissions in an hour, which usually means spam. To protect this mailbox, further ones are saved in the dashboard without an email until the next hour. Please check there for genuine requests.', $form, TRISTATE_FORM_MAX_EMAILS ) ),
			'button'  => array( 'Open the dashboard list', $list_url ),
		) );
	}
	return false;
}

add_action( 'admin_init', function () {
	foreach ( array( 'tristate_turnstile_site_key', 'tristate_turnstile_secret_key' ) as $option ) {
		register_setting( 'tristate', $option, array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => '',
		) );
	}
} );
