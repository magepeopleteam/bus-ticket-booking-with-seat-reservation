<?php
/**
 * A ticket or extra-service quantity is a whole number of at least one, and a Standalone
 * booking is never charged less than the seats it holds.
 *
 * Regression for the Patchstack report "Bus Ticket Booking with Seat Reservation <= 6.0.3 is
 * vulnerable to Broken Access Control" (free ticket through wbtm_seat_qty[]=0.5): on a bus
 * without a seat plan the form's quantity was accepted on a loose `> 0` test, so a forged
 * "0.5" passed, intval() stored it as 0, and the Standalone (Custom Payment) flow priced the
 * booking at 0 while still creating one seat for it. Checkout then asked the gateway for 0.
 *
 * Runs against whichever Standalone engine is loaded: the free one, or Pro's when the Pro
 * addon is active. Run it once in each setup.
 *
 * Run: wp eval-file wp-content/plugins/bus-ticket-booking-with-seat-reservation/tests/fractional-ticket-qty.php
 * Self-cleaning: the fixture bus, its hidden product, its booking records and the subscriber
 * are deleted; request globals and the current user are restored.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }

$results = array();
$check   = static function( $ok, $message ) use ( &$results ) { $results[] = array( (bool) $ok, $message ); };
$saved   = array( $_POST, $_REQUEST, get_current_user_id() );
$bus     = 0;
$user_id = 0;

// wp_send_json_*() ends an AJAX request through wp_die(); turn that into a catchable exception.
$json_exit = static function() { return static function() { throw new UnderflowException( 'json-exit' ); }; };
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter( 'wp_die_ajax_handler', $json_exit );

try {
	// ---- Fixture: the plugin's first demo bus (Paris -> Berlin), switched to "without seat plan". ----
	$def = ( new WBTM_Dummy_Import() )->dummy_cpt()['custom_post']['wbtm_bus'][0];
	unset( $def['post_data']['feature_image'] );
	$bus = wp_insert_post( array( 'post_type' => WBTM_Functions::get_cpt(), 'post_status' => 'publish', 'post_title' => 'Fractional qty fixture' ), true );
	if ( is_wp_error( $bus ) ) { throw new RuntimeException( 'Fixture insert failed.' ); }
	foreach ( $def['post_data'] as $key => $value ) { update_post_meta( $bus, $key, $value ); }
	update_post_meta( $bus, 'wbtm_seat_type_conf', 'wbtm_without_seat_plan' );
	update_post_meta( $bus, 'wbtm_get_total_seat', 20 );
	// The demo fares are adult-only; price a child on Paris -> Berlin so two types can be mixed.
	$prices = (array) get_post_meta( $bus, 'wbtm_bus_prices', true );
	foreach ( $prices as $k => $row ) {
		if ( 'Paris' === ( $row['wbtm_bus_bp_price_stop'] ?? '' ) && 'Berlin' === ( $row['wbtm_bus_dp_price_stop'] ?? '' ) ) {
			$prices[ $k ]['wbtm_bus_child_price'] = 12;
		}
	}
	update_post_meta( $bus, 'wbtm_bus_prices', $prices );

	$trip = array();
	foreach ( WBTM_Functions::get_post_date( $bus ) as $d ) {
		$trip = WBTM_Functions::get_bus_all_info( $bus, gmdate( 'Y-m-d', strtotime( $d ) ), 'Paris', 'Berlin' );
		if ( ! empty( $trip ) && WBTM_Functions::is_ticket_sale_open( $trip['bp_time'], $bus ) ) { break; }
		$trip = array();
	}
	if ( empty( $trip ) ) { throw new RuntimeException( 'Fixture bus has no bookable Paris -> Berlin day.' ); }
	$fare = (float) WBTM_Functions::get_seat_price( $bus, 'Paris', 'Berlin', 'adult', false, 'outbound', '', null, $trip['bp_time'] );
	if ( $fare <= 0 ) { throw new RuntimeException( 'Fixture fare is not positive.' ); }
	$services = (array) get_post_meta( $bus, 'wbtm_extra_services', true );
	$service  = isset( $services[0]['option_name'] ) ? $services[0]['option_name'] : '';

	// The attacker in the report is a Subscriber; the same request also works logged out.
	$user_id = wp_insert_user( array( 'user_login' => 'wbtm_qty_' . strtolower( wp_generate_password( 6, false ) ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	if ( is_wp_error( $user_id ) ) { throw new RuntimeException( 'Fixture user insert failed.' ); }
	wp_set_current_user( $user_id );

	// The booking form, exactly as wbtm_global.js posts it for a bus without a seat plan.
	$form = static function( array $fields = array() ) use ( $bus, $trip ) {
		$_POST = wp_slash( array_merge( array(
			'wbtm_form_nonce'     => wp_create_nonce( 'wbtm_form_nonce' ),
			'wbtm_post_id'        => (string) $bus,
			'wbtm_bp_place'       => 'Paris',
			'wbtm_dp_place'       => 'Berlin',
			'wbtm_bp_time'        => $trip['bp_time'],
			'wbtm_dp_time'        => $trip['dp_time'],
			'wbtm_price_leg'      => 'outbound',
			'wbtm_journey_type'   => 'departure',
			'wbtm_booking_mode'   => 'seat',
			'wbtm_passenger_type' => array( 'adult' ),
			'wbtm_seat_qty'       => array( '1' ),
		), $fields ) );
		$_REQUEST = $_POST;
	};

	// ---- 1. Posted quantities: digits only. ----
	if ( method_exists( 'WBTM_Cart_Helper', 'posted_qty' ) ) {
		foreach ( array( '1' => 1, '12' => 12, ' 3 ' => 3, '0' => 0, '' => 0, '0.5' => 0, '1.5' => 0, '-1' => 0, '1e3' => 0, 'abc' => 0, '0x1A' => 0 ) as $raw => $want ) {
			$got = WBTM_Cart_Helper::posted_qty( (string) $raw );
			$check( $got === $want, sprintf( 'posted_qty(%s) is %d (got %s).', wp_json_encode( (string) $raw ), $want, var_export( $got, true ) ) );
		}
		$check( 2 === WBTM_Cart_Helper::posted_qty( 2 ) && 0 === WBTM_Cart_Helper::posted_qty( array( '1' ) ), 'posted_qty() keeps an int and refuses an array.' );
	} else {
		$check( false, 'WBTM_Cart_Helper::posted_qty() exists.' );
	}

	// ---- 2. Ticket rows: a fractional or forged quantity is dropped, a whole one is kept. ----
	foreach ( array( '0.5', 'abc', '0' ) as $raw ) {
		$form( array( 'wbtm_seat_qty' => array( $raw ) ) );
		$rows = WBTM_Cart_Helper::get_cart_ticket_info( $bus );
		$check( array() === $rows, sprintf( 'get_cart_ticket_info() drops wbtm_seat_qty[]=%s (got %s).', $raw, wp_json_encode( $rows ) ) );
	}
	$form( array( 'wbtm_passenger_type' => array( 'adult', 'child' ), 'wbtm_seat_qty' => array( '0.5', '2' ) ) );
	$rows = WBTM_Cart_Helper::get_cart_ticket_info( $bus );
	$check( 1 === count( $rows ) && 'child' === $rows[0]['ticket_type'] && 2 === $rows[0]['ticket_qty'], sprintf( 'A forged adult row is dropped while the genuine child row beside it keeps qty 2 (got %s).', wp_json_encode( $rows ) ) );

	// ---- 3. Extra services: same rule. ----
	if ( $service !== '' ) {
		$form( array( 'extra_service_name' => array( $service ), 'extra_service_qty' => array( '0.5' ) ) );
		$check( array() === WBTM_Cart_Helper::get_cart_extra_service_info( $bus ), 'get_cart_extra_service_info() drops extra_service_qty[]=0.5.' );
		$form( array( 'extra_service_name' => array( $service ), 'extra_service_qty' => array( '2' ) ) );
		$svc = WBTM_Cart_Helper::get_cart_extra_service_info( $bus );
		$check( 1 === count( $svc ) && 2 === reset( $svc )['qty'], 'A whole extra-service quantity is kept as an integer.' );
	}

	// ---- 4. The report's request, end to end through the Standalone "Book Now" handler. ----
	$engine = ( new ReflectionClass( 'WBTM_Standalone_Payment' ) )->newInstanceWithoutConstructor();
	$book   = static function( array $fields ) use ( $form, $engine ) {
		$form( $fields );
		ob_start();
		try { $engine->create_booking(); } catch ( UnderflowException $e ) { unset( $e ); }
		return json_decode( (string) ob_get_clean(), true );
	};

	$attack = $book( array( 'wbtm_seat_qty' => array( '0.5' ) ) );
	$id     = ! empty( $attack['success'] ) ? (int) $attack['data']['booking_id'] : 0;
	// The "Total due" figure on the checkout card the handler returns.
	$due = '-';
	if ( ! empty( $attack['data']['checkout_html'] ) && preg_match( '~wbtm-ticket-total__value">(.*?)</span>\s*</div>~s', $attack['data']['checkout_html'], $m ) ) {
		$due = html_entity_decode( wp_strip_all_tags( $m[1] ) );
	}
	$check( empty( $attack['success'] ), sprintf(
		'Book Now refuses wbtm_seat_qty[]=0.5 (got success=%s, message=%s; booking #%d, seats %d, stored wbtm_tp %s, checkout "Total due" %s).',
		var_export( ! empty( $attack['success'] ), true ),
		wp_json_encode( is_string( $attack['data'] ?? null ) ? $attack['data'] : '' ),
		$id,
		$id ? count( WBTM_Standalone_Payment::get_booking_summary( $id )['tickets'] ) : 0,
		$id ? get_post_meta( $id, 'wbtm_tp', true ) : '-',
		$due
	) );
	if ( empty( $attack['success'] ) ) {
		$check( 'Please select at least one seat.' === ( $attack['data'] ?? '' ), sprintf( 'The refusal tells the visitor to select a seat (got %s).', wp_json_encode( $attack['data'] ?? null ) ) );
	}

	$control = $book( array( 'wbtm_seat_qty' => array( '2' ) ) );
	$id      = ! empty( $control['success'] ) ? (int) $control['data']['booking_id'] : 0;
	$summary = $id ? WBTM_Standalone_Payment::get_booking_summary( $id ) : array();
	$check( $id && 2 === count( $summary['tickets'] ) && abs( (float) $summary['total'] - 2 * $fare ) < 0.001, sprintf( 'Book Now with qty 2 creates 2 seats charged 2 x %s (got total %s).', $fare, $summary ? $summary['total'] : '-' ) );

	// ---- 5. Records and price always agree, even for a 0-quantity row from a filter or old caller. ----
	$insert = new ReflectionMethod( 'WBTM_Standalone_Payment', 'insert_booking_records' );
	$insert->setAccessible( true );
	$form();
	$ids = $insert->invoke( $engine, $bus, array( array( 'ticket_name' => 'Adult', 'ticket_type' => 'adult', 'seat_name' => 'Adult', 'ticket_price' => $fare, 'ticket_qty' => 0 ) ) );
	$tp  = $ids ? (float) get_post_meta( $ids[0], 'wbtm_tp', true ) : 0;
	$check( 1 === count( $ids ) && abs( $tp - $fare ) < 0.001, sprintf( 'insert_booking_records() prices the one seat it creates for a qty 0 row (got %d seat(s), wbtm_tp %s).', count( $ids ), $tp ) );

	// ---- 6. Checkout never charges a group less than its own seat fares. ----
	if ( $ids ) {
		// A pending booking left behind by the vulnerable version: one seat, stored total 0.
		update_post_meta( $ids[0], 'wbtm_tp', 0 );
		$summary = WBTM_Standalone_Payment::get_booking_summary( $ids[0] );
		$check( abs( (float) $summary['total'] - $fare ) < 0.001, sprintf( 'get_booking_summary() charges a stored total of 0 at the seat fare %s (got %s).', $fare, $summary['total'] ) );
	}

	// ---- 7. WooCommerce helpers count a 0-quantity row as one seat, like the re-pricing step. ----
	$zero_row = array( array( 'ticket_price' => $fare, 'ticket_qty' => 0 ) );
	$check( abs( WBTM_Woocommerce::get_cart_seat_price( $zero_row ) - $fare ) < 0.001, sprintf( 'get_cart_seat_price() prices a qty 0 row at one fare (got %s).', WBTM_Woocommerce::get_cart_seat_price( $zero_row ) ) );
	$check( 1 === WBTM_Woocommerce::get_cart_ticket_qty( $zero_row ), sprintf( 'get_cart_ticket_qty() counts a qty 0 row as one seat (got %s).', var_export( WBTM_Woocommerce::get_cart_ticket_qty( $zero_row ), true ) ) );
	$check( abs( WBTM_Woocommerce::get_cart_seat_price( array( array( 'ticket_price' => $fare, 'ticket_qty' => 3 ) ) ) - 3 * $fare ) < 0.001, 'get_cart_seat_price() still prices qty 3 at 3 fares.' );
} catch ( Throwable $e ) {
	$check( false, 'Unexpected ' . get_class( $e ) . ': ' . $e->getMessage() );
} finally {
	remove_filter( 'wp_doing_ajax', '__return_true' );
	remove_filter( 'wp_die_ajax_handler', $json_exit );
	if ( $bus ) {
		$bookings = get_posts( array( 'post_type' => array( 'wbtm_bus_booking', 'wbtm_service_booking' ), 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids', 'meta_key' => 'wbtm_bus_id', 'meta_value' => $bus ) );
		foreach ( $bookings as $booking ) { wp_delete_post( $booking, true ); }
		$product = (int) get_post_meta( $bus, 'link_wc_product', true );
		if ( $product ) { wp_delete_post( $product, true ); }
		wp_delete_post( $bus, true );
	}
	if ( $user_id && ! is_wp_error( $user_id ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $user_id );
	}
	list( $_POST, $_REQUEST ) = $saved;
	wp_set_current_user( $saved[2] );
}

$failed = 0;
foreach ( $results as $row ) {
	WP_CLI::log( ( $row[0] ? 'PASS  ' : 'FAIL  ' ) . $row[1] );
	$failed += $row[0] ? 0 : 1;
}
$engine_file = class_exists( 'WBTM_Standalone_Payment' ) ? ( new ReflectionClass( 'WBTM_Standalone_Payment' ) )->getFileName() : '-';
WP_CLI::log( 'Standalone engine: ' . str_replace( WP_PLUGIN_DIR . '/', '', $engine_file ) );
if ( $failed ) {
	WP_CLI::error( sprintf( '%d of %d checks failed.', $failed, count( $results ) ) );
}
WP_CLI::success( sprintf( 'All %d checks passed.', count( $results ) ) );
