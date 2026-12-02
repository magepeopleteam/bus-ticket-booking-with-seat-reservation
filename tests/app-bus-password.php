<?php
/**
 * Public app API GET /wbtm-app/v1/buses/<id> must not return the body of a password-protected bus.
 *
 * Same flaw as the wbtm_load_bus_details Patchstack report (<= 6.0.1): the route is
 * public (__return_true) and WBTM_App_Inventory::detail() returned raw post_content as "description".
 * Run: wp eval-file wp-content/plugins/bus-ticket-booking-with-seat-reservation/tests/app-bus-password.php. Self-cleaning.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }

$checks = 0;
$ids    = array();
$saved  = array( $_COOKIE, get_current_user_id() );
$assert = static function( $condition, $message ) use ( &$checks ) {
	$checks++;
	if ( ! $condition ) { throw new RuntimeException( 'Check failed: ' . $message ); }
};
$app_filter  = static function() { return array( 'app_enabled' => 'yes' ); };
$mode_filter = static function() { return array( 'wbtm_booking_mode' => 'woocommerce', 'wbtm_offline_enable' => 'on' ); };
add_filter( 'pre_option_wbtm_app_settings', $app_filter );
add_filter( 'pre_option_wbtm_payment_settings', $mode_filter );

try {
	$date = ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( '+7 days' )->format( 'Y-m-d' );
	$make = static function( $marker, $password = '' ) use ( &$ids, $date ) {
		$bus = wp_insert_post( array( 'post_type' => WBTM_Functions::get_cpt(), 'post_status' => 'publish', 'post_title' => 'App password fixture', 'post_content' => $marker . ' fixture body.', 'post_password' => $password ), true );
		if ( is_wp_error( $bus ) ) { throw new RuntimeException( $bus->get_error_message() ); }
		$ids[] = $bus;
		$meta = array(
			'wbtm_route_info'      => array( array( 'place' => 'Pw A', 'type' => 'bp', 'time' => '09:00' ), array( 'place' => 'Pw B', 'type' => 'dp', 'time' => '10:00' ) ),
			'wbtm_bus_bp_stops'    => array( 'Pw A' ), 'wbtm_bus_next_stops' => array( 'Pw B' ), 'wbtm_route_direction' => array( 'Pw A', 'Pw B' ),
			'wbtm_bus_prices'      => array( array( 'wbtm_bus_bp_price_stop' => 'Pw A', 'wbtm_bus_dp_price_stop' => 'Pw B', 'wbtm_bus_price' => '10' ) ),
			'wbtm_seat_type_conf'  => 'wbtm_without_seat_plan', 'wbtm_get_total_seat' => 10,
			'show_operational_on_day' => 'yes', 'wbtm_particular_dates' => array( $date ), 'wbtm_registration' => 'yes',
		);
		foreach ( $meta as $key => $value ) { update_post_meta( $bus, $key, $value ); }
		return $bus;
	};
	$get = static function( $bus ) use ( $date ) {
		$request = new WP_REST_Request( 'GET', '/wbtm-app/v1/buses/' . $bus );
		foreach ( array( 'id' => $bus, 'bus_id' => $bus, 'bp' => 'Pw A', 'dp' => 'Pw B', 'date' => $date ) as $key => $value ) { $request->set_param( $key, $value ); }
		$response = rest_do_request( $request );
		if ( $response->is_error() ) { throw new RuntimeException( 'REST error: ' . wp_json_encode( $response->get_data() ) ); }
		return $response->get_data();
	};

	$open   = $make( 'APPOPEN-3001' );
	$locked = $make( 'APPLOCK-3002', 'bus-pass' );

	// Anonymous app visitor, as the public route allows.
	wp_set_current_user( 0 );
	unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );
	$data = $get( $open );
	$assert( false !== strpos( (string) ( $data['description'] ?? '' ), 'APPOPEN-3001 fixture body' ), 'A public bus still returns its description to the app.' );
	$data = $get( $locked );
	$assert( (int) ( $data['id'] ?? 0 ) === $locked, 'A password-protected bus still returns its trip data (route, fares) as before.' );
	$assert( false === strpos( wp_json_encode( $data ), 'APPLOCK-3002' ), 'A password-protected bus body is not returned to an anonymous app caller.' );
	$assert( '' === ( $data['description'] ?? null ), 'The locked description is an empty string, so app clients keep the same field type.' );

	// A visitor holding the correct post-password cookie (core wp-login.php?action=postpass) sees it, like on the site.
	require_once ABSPATH . WPINC . '/class-phpass.php';
	$hasher = new PasswordHash( 8, true );
	$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = $hasher->HashPassword( 'wrong' );
	$assert( '' === ( $get( $locked )['description'] ?? null ), 'A wrong post password does not unlock the description.' );
	$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = $hasher->HashPassword( 'bus-pass' );
	$assert( false !== strpos( (string) ( $get( $locked )['description'] ?? '' ), 'APPLOCK-3002 fixture body' ), 'The correct post password unlocks the description.' );
	unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );

	// Staff who can edit the bus (MCP wbtm_departure_get, operator tools) keep the description, as in core REST.
	wp_set_current_user( 1 );
	$assert( false !== strpos( (string) ( WBTM_App_Inventory::detail( array( 'bus_id' => $locked, 'bp' => 'Pw A', 'dp' => 'Pw B', 'date' => $date ) )['description'] ?? '' ), 'APPLOCK-3002 fixture body' ), 'A user who can edit the bus still gets the description.' );

	WP_CLI::success( $checks . ' app bus password checks passed.' );
} finally {
	remove_filter( 'pre_option_wbtm_app_settings', $app_filter );
	remove_filter( 'pre_option_wbtm_payment_settings', $mode_filter );
	foreach ( $ids as $id ) {
		// Publishing a bus creates its hidden WooCommerce product; deleting the bus leaves it behind.
		$linked = get_posts( array( 'post_type' => 'product', 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1, 'meta_key' => 'link_wbtm_bus', 'meta_value' => $id ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		foreach ( array_unique( array_filter( array_merge( $linked, array( (int) get_post_meta( $id, 'link_wc_product', true ) ) ) ) ) as $product_id ) { wp_delete_post( $product_id, true ); }
		wp_delete_post( $id, true );
	}
	list( $_COOKIE, $user ) = $saved;
	wp_set_current_user( $user );
}
