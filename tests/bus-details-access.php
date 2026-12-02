<?php
/**
 * Bus details popup + single bus description: no other post types, no password bypass.
 *
 * Regression for the Patchstack report "Bus Ticket Booking with Seat Reservation <= 6.0.1
 * Broken Access Control": the public AJAX action wbtm_load_bus_details printed the raw body
 * of any post ID (password-protected posts and pages included) to anonymous visitors.
 *
 * Run: wp eval-file wp-content/plugins/bus-ticket-booking-with-seat-reservation/tests/bus-details-access.php
 * Self-cleaning: every fixture post is deleted and request globals are restored.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }

final class WBTM_Bus_Details_Access_Test_Die extends Exception {}

$checks   = 0;
$ids      = array();
$saved    = array( $_POST, $_REQUEST, $_COOKIE, get_current_user_id() );
$assert   = static function( $ok, $message ) use ( &$checks ) { if ( ! $ok ) { throw new RuntimeException( $message ); } ++$checks; };
$die_with = static function() { return static function( $message = '' ) { throw new WBTM_Bus_Details_Access_Test_Die( is_scalar( $message ) ? (string) $message : '' ); }; };
$make     = static function( $type, $marker, $status = 'publish', $password = '' ) use ( &$ids ) {
	$id = wp_insert_post( array( 'post_type' => $type, 'post_title' => 'Access fixture ' . $marker, 'post_content' => $marker . ' fixture body.', 'post_status' => $status, 'post_password' => $password, 'post_author' => 1 ), true );
	if ( is_wp_error( $id ) ) { throw new RuntimeException( 'Fixture insert failed: ' . $id->get_error_message() ); }
	$ids[] = $id;
	return $id;
};
// One AJAX request to wbtm_load_bus_details exactly as admin-ajax.php runs it; returns the response body.
$ajax = static function( $post_id, $nonce = null ) {
	$_POST    = array( 'action' => 'wbtm_load_bus_details', 'post_id' => (string) $post_id, 'nonce' => $nonce ?? wp_create_nonce( 'wtbm_ajax_nonce' ) );
	$_REQUEST = $_POST;
	$handler  = new WBTM_Single_Bus_Details();
	ob_start();
	try {
		$handler->wbtm_load_bus_details();
		$died = '';
	} catch ( WBTM_Bus_Details_Access_Test_Die $e ) {
		$died = $e->getMessage();
	}
	return ob_get_clean() . $died;
};

add_filter( 'wp_doing_ajax', '__return_true' );
add_filter( 'wp_die_ajax_handler', $die_with );
add_filter( 'wp_die_handler', $die_with );
try {
	$cpt = WBTM_Functions::get_cpt();
	$assert( 'wbtm_bus' === $cpt, 'Bus post type is wbtm_bus.' );

	$bus        = $make( $cpt, 'ACCBUS-1001' );
	$locked_bus = $make( $cpt, 'ACCBUSLOCK-1002', 'publish', 'bus-pass' );
	$draft_bus  = $make( $cpt, 'ACCBUSDRAFT-1003', 'draft' );
	$private    = $make( $cpt, 'ACCBUSPRIV-1004', 'private' );
	$pw_post    = $make( 'post', 'ACCPASS-2001', 'publish', 's3cret-board' );
	$pw_page    = $make( 'page', 'ACCPAGE-2002', 'publish', 'drivers-2026' );
	$plain_post = $make( 'post', 'ACCPUBLIC-2003' );

	// Anonymous visitor, no password cookie.
	wp_set_current_user( 0 );
	unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );

	$out = $ajax( $bus );
	$assert( false !== strpos( $out, 'ACCBUS-1001 fixture body' ) && false !== strpos( $out, 'Access fixture ACCBUS-1001' ), 'A published bus still renders its full details popup.' );
	$assert( false !== strpos( $out, 'class="mp_wp_editor"' ) && false === strpos( $out, 'post_password' ), 'The public bus popup shows its body, not a password form.' );

	foreach ( array( 'password-protected post' => array( $pw_post, 'ACCPASS-2001' ), 'password-protected page' => array( $pw_page, 'ACCPAGE-2002' ), 'ordinary public post' => array( $plain_post, 'ACCPUBLIC-2003' ) ) as $label => $case ) {
		$out = $ajax( $case[0] );
		$assert( '' === $out, "A {$label} is refused: the endpoint only renders buses (got " . strlen( $out ) . ' bytes).' );
	}
	$assert( '' === $ajax( $locked_bus ), 'A password-protected bus is refused without the password cookie.' );
	$assert( '' === $ajax( $private ), 'A private bus is refused to anonymous visitors.' );
	$assert( '' === $ajax( $draft_bus ), 'A draft bus is refused to anonymous visitors.' );
	foreach ( array( 0, -1 * $bus, 99999999 ) as $bad_id ) {
		$assert( '' === $ajax( $bad_id ), "Post ID {$bad_id} is refused." );
	}
	$assert( '-1' === $ajax( $bus, 'not-a-nonce' ), 'A bad nonce is still refused by check_ajax_referer().' );

	// Wrong password cookie, then the correct one minted exactly like wp-login.php?action=postpass.
	require_once ABSPATH . WPINC . '/class-phpass.php';
	$hasher = new PasswordHash( 8, true );
	$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = $hasher->HashPassword( 'wrong-pass' );
	$assert( '' === $ajax( $locked_bus ), 'A wrong post password does not unlock the bus.' );
	$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = $hasher->HashPassword( 'bus-pass' );
	$assert( false !== strpos( $ajax( $locked_bus ), 'ACCBUSLOCK-1002 fixture body' ), 'A visitor who entered the bus password sees its details.' );
	$assert( '' === $ajax( $pw_post ), 'A bus password cookie never opens other post types.' );
	unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );

	// Shared description helper used by the popup and the single bus template.
	$html = WBTM_Single_Bus_Details::description_html( $locked_bus );
	$assert( false === strpos( $html, 'ACCBUSLOCK-1002 fixture body' ) && false !== strpos( $html, 'post_password' ), 'description_html() returns the core password form for a locked bus.' );
	$assert( false !== strpos( WBTM_Single_Bus_Details::description_html( $bus ), 'ACCBUS-1001 fixture body' ), 'description_html() returns the body of a public bus.' );
	$assert( '' === WBTM_Single_Bus_Details::description_html( 99999999 ), 'description_html() returns nothing for a missing post.' );

	// Single bus page / [wbtm-bus-booking] template.
	$render_template = static function( $post_id ) { ob_start(); require WBTM_Functions::template_path( 'layout/single_bus_details.php' ); return ob_get_clean(); };
	$page = $render_template( $locked_bus );
	$assert( false === strpos( $page, 'ACCBUSLOCK-1002 fixture body' ) && false !== strpos( $page, 'post_password' ), 'The single bus template shows the password form, not the locked body.' );
	$assert( false !== strpos( $render_template( $bus ), 'ACCBUS-1001 fixture body' ), 'The single bus template still prints a public bus description.' );

	// Direct callers of the public static renderer cannot render non-bus posts either.
	ob_start(); WBTM_Single_Bus_Details::wbtm_render_bus_details_popup( $pw_post ); $direct = ob_get_clean();
	$assert( '' === $direct, 'wbtm_render_bus_details_popup() renders nothing for a non-bus post.' );

	// Existing staff access is unchanged: an editor of the bus still previews drafts and private buses.
	wp_set_current_user( 1 );
	$assert( false !== strpos( $ajax( $draft_bus ), 'ACCBUSDRAFT-1003 fixture body' ), 'An administrator still sees a draft bus in the popup.' );
	$assert( false !== strpos( $ajax( $private ), 'ACCBUSPRIV-1004 fixture body' ), 'An administrator still sees a private bus in the popup.' );
	$assert( '' === $ajax( $pw_post ), 'Even an administrator cannot render a non-bus post through the endpoint.' );

	WP_CLI::success( $checks . ' bus details access checks passed.' );
} finally {
	remove_filter( 'wp_doing_ajax', '__return_true' );
	remove_filter( 'wp_die_ajax_handler', $die_with );
	remove_filter( 'wp_die_handler', $die_with );
	foreach ( $ids as $id ) {
		// Publishing a bus creates its hidden WooCommerce product; deleting the bus leaves it behind.
		$linked = get_posts( array( 'post_type' => 'product', 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1, 'meta_key' => 'link_wbtm_bus', 'meta_value' => $id ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		foreach ( array_unique( array_filter( array_merge( $linked, array( (int) get_post_meta( $id, 'link_wc_product', true ) ) ) ) ) as $product_id ) { wp_delete_post( $product_id, true ); }
		wp_delete_post( $id, true );
	}
	list( $_POST, $_REQUEST, $_COOKIE, $user ) = $saved;
	wp_set_current_user( $user );
}
