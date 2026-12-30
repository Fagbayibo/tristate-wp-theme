<?php
/**
 * Contact page: office locations, and the message form, whose submissions are
 * stored as a private post type (Dashboard → Messages) and emailed to the
 * clinic, like appointment requests. Works with and without JavaScript.
 *
 * @package tristate
 */

defined( 'ABSPATH' ) || exit;

/**
 * The two hospitals, keyed for the appointment form: name, short name, area,
 * address (shown as selectable text and used for the map and directions), and
 * the same address in parts for search engines (inc/seo.php).
 */
function tristate_locations() {
	return array(
		'lekki'  => array(
			'name'     => 'Tristate Hospital Lekki',
			'short'    => 'Lekki',
			'area'     => 'Lekki, Lagos',
			'address'  => 'Plot 6, Block 1A The Rock Dr, Lekki Phase 1, Lekki 106104, Lagos.',
			'street'   => 'Plot 6, Block 1A The Rock Dr, Lekki Phase 1',
			'locality' => 'Lekki',
			'region'   => 'Lagos',
			'postcode' => '106104',
		),
		'ibadan' => array(
			'name'     => 'Tristate Hospital Ibadan',
			'short'    => 'Ibadan',
			'area'     => 'Idi-Ape, Ibadan',
			'address'  => 'Tristate Hospital, American Quarters, Idi-Ape, Ibadan.',
			'street'   => 'American Quarters, Idi-Ape',
			'locality' => 'Ibadan',
			'region'   => 'Oyo',
			'postcode' => '',
		),
	);
}

/** Google Maps embed and directions links for an address. */
function tristate_map_url( $address ) {
	return 'https://maps.google.com/maps?q=' . rawurlencode( $address ) . '&t=m&z=15&output=embed';
}

function tristate_directions_url( $address ) {
	return 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode( $address );
}

/** What the visitor is writing about. */
function tristate_message_topics() {
	return array( 'General enquiry', 'HMO cover', 'Appointments', 'Billing & payments', 'Medical records', 'Feedback', 'Partnerships' );
}

add_action( 'init', function () {
	register_post_type( 'tristate_message', array(
		'labels'          => array(
			'name'          => __( 'Messages', 'tristate' ),
			'singular_name' => __( 'Message', 'tristate' ),
		),
		'public'          => false,
		'show_ui'         => true,
		'show_in_menu'    => true,
		'menu_icon'       => 'dashicons-email-alt',
		'menu_position'   => 26,
		'supports'        => array( 'title', 'editor' ),
		'capability_type' => 'post',
		'capabilities'    => array( 'create_posts' => 'do_not_allow' ), // Created by the form only.
		'map_meta_cap'    => true,
	) );
} );

/** Handle the form post (logged-in and anonymous visitors). */
function tristate_handle_message() {
	$wants_json = isset( $_SERVER['HTTP_ACCEPT'] ) && false !== strpos( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ), 'application/json' );
	$back       = wp_get_referer() ? wp_get_referer() : home_url( '/' );

	$respond = function ( $ok, $status = 200, $reason = 'error' ) use ( $wants_json, $back ) {
		if ( $wants_json ) {
			wp_send_json( array( 'success' => $ok, 'message' => $ok ? '' : tristate_form_error( $reason ) ), $status );
		}
		wp_safe_redirect( add_query_arg( 'message', $ok ? 'sent' : $reason, remove_query_arg( 'message', $back ) ) . '#contact-form' );
		exit;
	};

	if ( ! isset( $_POST['tristate_message_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['tristate_message_nonce'] ), 'tristate_message' ) ) {
		$respond( false, 403 );
	}

	// Honeypot: bots fill every field. Pretend success so they move on.
	if ( ! empty( $_POST['website'] ) ) {
		$respond( true );
	}

	$name    = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
	$email   = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
	$phone   = isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';
	$topic   = isset( $_POST['topic'] ) ? sanitize_text_field( wp_unslash( $_POST['topic'] ) ) : '';
	$message = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';

	$valid_phone = '' === $phone || (bool) preg_match( '/^[0-9+()\s-]{7,20}$/', $phone );
	$valid_topic = in_array( $topic, tristate_message_topics(), true );

	if ( mb_strlen( $name ) < 2 || ! is_email( $email ) || ! $valid_phone || ! $valid_topic || mb_strlen( $message ) < 10 ) {
		$respond( false, 422 );
	}

	$refusal = tristate_form_refusal( 'message', $name . ' ' . $message );
	if ( $refusal ) {
		$respond( false, 422, $refusal );
	}

	$post_id = wp_insert_post( array(
		'post_type'    => 'tristate_message',
		'post_status'  => 'private',
		'post_title'   => sprintf( '%s — %s', $name, $topic ),
		'post_content' => $message,
		'meta_input'   => array(
			'_msg_name'  => $name,
			'_msg_email' => $email,
			'_msg_phone' => $phone,
			'_msg_topic' => $topic,
		),
	) );

	// Saved either way; during a flood the emails stop.
	if ( $post_id && ! tristate_may_email_entry( 'message', admin_url( 'edit.php?post_type=tristate_message' ) ) ) {
		$respond( true );
	}

	// To staff; replying goes straight to the sender.
	$sent = tristate_send_mail( array(
		'to'       => tristate_notify_email(),
		'subject'  => sprintf( 'Website message: %s, from %s', $topic, $name ),
		'heading'  => 'New message from the website',
		'rows'     => array(
			'Name'    => $name,
			'Email'   => $email,
			'Phone'   => $phone,
			'Topic'   => $topic,
			'Message' => $message,
		),
		'button'   => array( 'Open messages', admin_url( 'edit.php?post_type=tristate_message' ) ),
		'note'     => 'Reply to this email to answer the sender directly.',
		'reply_to' => $email,
	) );
	tristate_flag_mail_failure( $post_id, $sent );

	// To the sender.
	if ( $post_id && tristate_may_confirm( $email ) ) {
		tristate_send_mail( array(
			'to'       => $email,
			'subject'  => 'We have received your message',
			'heading'  => 'Thank you for reaching out',
			// Nothing the visitor typed is echoed back: the address is unverified.
			'paras'    => array(
				'Hello,',
				'We have received your message and our team will get back to you by email or phone.',
			),
			'note'     => 'For emergencies, seek immediate medical care.',
			'reply_to' => tristate_notify_email(),
		) );
	}

	$respond( (bool) $post_id );
}
add_action( 'admin_post_tristate_message', 'tristate_handle_message' );
add_action( 'admin_post_nopriv_tristate_message', 'tristate_handle_message' );

/** Admin list columns. */
add_filter( 'manage_tristate_message_posts_columns', function () {
	return array(
		'cb'    => '<input type="checkbox" />',
		'title' => __( 'Message', 'tristate' ),
		'email' => __( 'Email', 'tristate' ),
		'phone' => __( 'Phone', 'tristate' ),
		'date'  => __( 'Received', 'tristate' ),
	);
} );

add_action( 'manage_tristate_message_posts_custom_column', function ( $column, $post_id ) {
	if ( 'email' === $column ) {
		$email = get_post_meta( $post_id, '_msg_email', true );
		printf( '<a href="mailto:%1$s">%1$s</a>', esc_attr( $email ) );
		tristate_mail_failed_label( $post_id );
	} elseif ( 'phone' === $column ) {
		$phone = get_post_meta( $post_id, '_msg_phone', true );
		echo $phone ? sprintf( '<a href="tel:%1$s">%1$s</a>', esc_attr( $phone ) ) : '—';
	}
}, 10, 2 );
