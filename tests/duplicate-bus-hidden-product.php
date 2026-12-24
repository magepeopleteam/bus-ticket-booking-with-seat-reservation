<?php
/**
 * A duplicated bus sells through its own hidden product, never the original's.
 *
 * Regression up to 6.0.4: "Duplicate" on the bus list copied link_wc_product and
 * check_if_run_once with the rest of the meta. The copy sold through the original's product,
 * whose link_wbtm_bus points at the original, so bookings landed on the original bus: sold
 * seats stayed free on the copy's seat map and were then refused as already booked.
 *
 * Run: wp eval-file wp-content/plugins/bus-ticket-booking-with-seat-reservation/tests/duplicate-bus-hidden-product.php
 * Self-cleaning: the fixture buses, hidden products, booking and user are deleted.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }

$checks   = 0;
$ids      = array();
$user_id  = 0;
$previous = get_current_user_id();
$request  = array( $_GET, $_POST, $_REQUEST );
$assert   = static function( $ok, $message ) use ( &$checks ) { if ( ! $ok ) { throw new RuntimeException( $message ); } ++$checks; };
$failed   = false;
$die      = static function() { return static function( $message ) { throw new DomainException( wp_strip_all_tags( is_scalar( $message ) ? (string) $message : 'wp_die' ) ); }; };
$redirect = static function( $location ) { throw new LogicException( $location ); };

try {
	if ( ! class_exists( 'WBTM_Bus_List' ) ) { require_once WBTM_PLUGIN_DIR . '/admin/WBTM_Bus_List.php'; }
	$list = ( new ReflectionClass( 'WBTM_Bus_List' ) )->newInstanceWithoutConstructor();

	// ---- Fixture: a published bus with its own product and two bookable seats. ----
	$bus = wp_insert_post( array( 'post_type' => WBTM_Functions::get_cpt(), 'post_status' => 'publish', 'post_title' => 'Duplicate product fixture' ), true );
	if ( is_wp_error( $bus ) ) { throw new RuntimeException( 'Fixture insert failed.' ); }
	$ids[]   = $bus;
	$product = (int) get_post_meta( $bus, 'link_wc_product', true );
	$assert( $product && $bus === (int) get_post_meta( $product, 'link_wbtm_bus', true ), 'Original bus owns its hidden product.' );
	$route = array( 'Dup Stop A', 'Dup Stop B' );
	$seats = array( array( 'seat1' => 'Sn1', 'seat2' => 'Sn2' ) );
	update_post_meta( $bus, 'wbtm_route_direction', $route );
	update_post_meta( $bus, 'wbtm_bus_seats_info', $seats );
	update_post_meta( $bus, 'wbtm_bus_no', 'O\'Dup \\ 01' );

	// ---- Rejected requests create nothing. ----
	add_filter( 'wp_die_handler', $die, 99 );
	add_filter( 'wp_redirect', $redirect, 99 );
	$count = static function() { return (int) array_sum( (array) wp_count_posts( WBTM_Functions::get_cpt() ) ); };
	$call  = static function( $nonce ) use ( $list, $bus ) {
		$_GET = $_REQUEST = array( 'post' => (string) $bus, '_wpnonce' => $nonce );
		try { $list->handle_duplicate(); } catch ( DomainException $e ) { return 'died'; } catch ( LogicException $e ) { return $e->getMessage(); }
		return 'returned';
	};
	$before = $count();
	wp_set_current_user( 0 );
	$assert( 'died' === $call( wp_create_nonce( 'wbtm_duplicate_bus_' . $bus ) ) && $before === $count(), 'Anonymous request is refused.' );
	$user_id = wp_insert_user( array( 'user_login' => 'wbtm-dup-' . wp_generate_password( 8, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	if ( is_wp_error( $user_id ) ) { $user_id = 0; throw new RuntimeException( 'User insert failed.' ); }
	wp_set_current_user( $user_id );
	$assert( 'died' === $call( wp_create_nonce( 'wbtm_duplicate_bus_' . $bus ) ) && $before === $count(), 'Subscriber is refused.' );
	( new WP_User( $user_id ) )->add_cap( 'edit_wbtm_buses' );
	clean_user_cache( $user_id );
	wp_set_current_user( 0 );
	wp_set_current_user( $user_id );
	$assert( 'died' === $call( 'bad-nonce' ) && $before === $count(), 'Invalid nonce is refused.' );

	// ---- Permitted request: a draft copy that carries the settings but not the product. ----
	$assert( false !== strpos( $call( wp_create_nonce( 'wbtm_duplicate_bus_' . $bus ) ), 'action=edit' ), 'Permitted user is sent to the copy.' );
	$found = get_posts( array( 'post_type' => WBTM_Functions::get_cpt(), 'post_status' => 'draft', 'author' => $user_id, 'fields' => 'ids', 'posts_per_page' => 2 ) );
	$assert( 1 === count( $found ), 'Exactly one draft copy is created.' );
	$copy  = (int) $found[0];
	$ids[] = $copy;
	$assert( $route === get_post_meta( $copy, 'wbtm_route_direction', true ) && $seats === get_post_meta( $copy, 'wbtm_bus_seats_info', true ), 'Route and seat plan are copied.' );
	$assert( get_post_meta( $bus, 'wbtm_bus_no', true ) === get_post_meta( $copy, 'wbtm_bus_no', true ), 'Text settings are copied unchanged.' );
	$assert( ! metadata_exists( 'post', $copy, 'link_wc_product' ), 'Copy does not inherit the original\'s product.' );
	$assert( ! metadata_exists( 'post', $copy, 'check_if_run_once' ), 'Copy does not inherit the product-created marker.' );

	// ---- Publishing the copy gives it a product of its own. ----
	wp_update_post( array( 'ID' => $copy, 'post_status' => 'publish', 'post_title' => 'Duplicate product fixture copy' ) );
	$copy_product = (int) get_post_meta( $copy, 'link_wc_product', true );
	$assert( $copy_product && $copy_product !== $product, 'Published copy has its own product.' );
	$assert( $copy === (int) get_post_meta( $copy_product, 'link_wbtm_bus', true ), 'The copy\'s product points back at the copy.' );
	$assert( wc_get_product( $copy_product )->is_purchasable(), 'The copy\'s product can be bought.' );
	$assert( $product === (int) get_post_meta( $bus, 'link_wc_product', true ) && $bus === (int) get_post_meta( $product, 'link_wbtm_bus', true ), 'The original keeps its product.' );
	wp_update_post( array( 'ID' => $copy, 'post_title' => 'Duplicate product fixture copy 2' ) );
	$assert( $copy_product === (int) get_post_meta( $copy, 'link_wc_product', true ), 'Saving the copy again keeps its product.' );

	// ---- A sale through the copy's product is taken on the copy and free on the original. ----
	$day     = gmdate( 'Y-m-d', strtotime( '+5 days' ) );
	$sold_on = (int) get_post_meta( $copy_product, 'link_wbtm_bus', true ); // How add_cart_item_data() resolves the bus.
	$booking = wp_insert_post( array( 'post_type' => 'wbtm_bus_booking', 'post_status' => 'publish', 'post_title' => 'Duplicate product booking' ), true );
	if ( is_wp_error( $booking ) ) { throw new RuntimeException( 'Booking insert failed.' ); }
	$ids[] = $booking;
	foreach ( array( 'wbtm_bus_id' => $sold_on, 'wbtm_order_status' => 'completed', 'wbtm_boarding_point' => $route[0], 'wbtm_dropping_point' => $route[1], 'wbtm_start_time' => $day . ' 10:00', 'wbtm_seat' => 'Sn2' ) as $key => $value ) {
		update_post_meta( $booking, $key, $value );
	}
	$assert( array( 'Sn2' ) === WBTM_Query::query_seat_booked( $copy, $route[0], $route[1], $day ), 'Sold seat shows as booked on the copy.' );
	$assert( 1 === WBTM_Query::query_total_booked( $copy, $route[0], $route[1], $day, '', 'Sn2' ), 'Booking check agrees on the copy.' );
	$assert( array() === WBTM_Query::query_seat_booked( $bus, $route[0], $route[1], $day ), 'The seat stays free on the original.' );
} catch ( Throwable $e ) {
	$failed = $e->getMessage();
} finally {
	remove_filter( 'wp_die_handler', $die, 99 );
	remove_filter( 'wp_redirect', $redirect, 99 );
	list( $_GET, $_POST, $_REQUEST ) = $request;
	wp_set_current_user( $previous );
	if ( $user_id ) {
		$ids = array_merge( $ids, get_posts( array( 'post_type' => 'wbtm_bus', 'post_status' => 'any', 'author' => $user_id, 'fields' => 'ids', 'posts_per_page' => -1 ) ) );
	}
	foreach ( array_unique( $ids ) as $id ) {
		$linked = get_posts( array( 'post_type' => 'product', 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1, 'meta_key' => 'link_wbtm_bus', 'meta_value' => $id ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		foreach ( $linked as $product_id ) { wp_delete_post( $product_id, true ); }
		wp_delete_post( $id, true );
	}
	if ( $user_id ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $user_id );
	}
}
if ( false !== $failed ) { WP_CLI::error( "After {$checks} checks: {$failed}" ); }
WP_CLI::success( "duplicate-bus-hidden-product: {$checks} checks passed." );
