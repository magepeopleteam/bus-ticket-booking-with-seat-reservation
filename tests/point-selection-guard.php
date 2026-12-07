<?php
/**
 * Pickup point, drop-off point and starting point are taken from the bus, never from the visitor.
 *
 * Regression for the Patchstack report "Bus Ticket Booking with Seat Reservation <= 6.0.1
 * Cross Site Scripting": the guest add-to-cart flow stored wbtm_pickup_point,
 * wbtm_drop_off_point and wbtm_start_point after sanitize_text_field() only, and that keeps
 * markup written as "< b>". WooCommerce prints order item meta through wp_kses_post(), which
 * turns "< b>" into a real <b> tag on the admin order screen.
 *
 * The markers used here are harmless formatting tags; the test only checks that markup
 * never reaches the cart or the order item.
 *
 * Run: wp eval-file wp-content/plugins/bus-ticket-booking-with-seat-reservation/tests/point-selection-guard.php
 * Self-cleaning: the fixture bus and its hidden product are deleted, request globals restored.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }

$checks = 0;
$saved  = array( $_POST, $_REQUEST, get_current_user_id() );
$ids    = array();
$orders = array();
$assert = static function( $ok, $message ) use ( &$checks ) { if ( ! $ok ) { throw new RuntimeException( $message ); } ++$checks; };
// What a site visitor sees once WooCommerce renders an order item meta value.
$rendered_has_tag = static function( $value ) { return (bool) preg_match( '/<\s*[a-z]/i', wp_kses_post( (string) $value ) ); };

try {
	// ---- Fixture: the plugin's own first demo bus (Paris -> Frankfurt -> Hamburg -> Berlin). ----
	$def = ( new WBTM_Dummy_Import() )->dummy_cpt()['custom_post']['wbtm_bus'][0];
	unset( $def['post_data']['feature_image'] );
	$bus = wp_insert_post( array( 'post_type' => WBTM_Functions::get_cpt(), 'post_status' => 'publish', 'post_title' => 'Point guard fixture' ), true );
	if ( is_wp_error( $bus ) ) { throw new RuntimeException( 'Fixture insert failed.' ); }
	$ids[] = $bus;
	foreach ( $def['post_data'] as $key => $value ) { update_post_meta( $bus, $key, $value ); }
	update_post_meta( $bus, 'show_pickup_point', 'yes' );
	update_post_meta( $bus, 'wbtm_pickup_point', array(
		array( 'bp_point' => 'Paris', 'pickup_info' => array(
			array( 'pickup_point' => 'Gare de Lyon', 'time' => '07:30', 'fee' => 5 ),
			array( 'pickup_point' => 'Gare du Nord', 'time' => '07:45' ),
			array( 'pickup_point' => "St Mary's Church", 'time' => '07:50' ),
		) ),
		array( 'bp_point' => 'Frankfurt', 'pickup_info' => array(
			array( 'pickup_point' => 'Hauptbahnhof', 'time' => '09:15' ),
		) ),
	) );
	update_post_meta( $bus, 'show_drop_off_point', 'yes' );
	update_post_meta( $bus, 'wbtm_drop_off_point', array(
		array( 'dp_point' => 'Berlin', 'drop_off_info' => array(
			array( 'drop_off_point' => 'Alexanderplatz', 'time' => '22:45' ),
			// Text a bus editor can save (the settings screen keeps "< b>" through sanitize_text_field()).
			array( 'drop_off_point' => 'Café & Bar < b>Ost< /b>', 'time' => '23:00' ),
		) ),
	) );

	// First day the Frankfurt -> Berlin leg can be booked (Frankfurt is not the origin).
	$day = '';
	$trip = array();
	foreach ( WBTM_Functions::get_post_date( $bus ) as $d ) {
		$trip = WBTM_Functions::get_bus_all_info( $bus, gmdate( 'Y-m-d', strtotime( $d ) ), 'Frankfurt', 'Berlin' );
		if ( ! empty( $trip ) ) { $day = gmdate( 'Y-m-d', strtotime( $d ) ); break; }
	}
	$assert( $day !== '' && 'Paris' === $trip['start_point'], 'Fixture bus has a bookable Frankfurt -> Berlin day whose run starts in Paris.' );
	$paris_trip = WBTM_Functions::get_bus_all_info( $bus, $day, 'Paris', 'Berlin' );
	$assert( ! empty( $paris_trip ), 'Paris -> Berlin is bookable on the same day.' );

	// Option values exactly as templates/layout/pickup_point.php and drop_off_point.php emit them.
	$form_value = static function( $name, $time ) use ( $day ) {
		return $name . ' ' . WBTM_Global_Function::date_format( gmdate( 'Y-m-d H:i', strtotime( $day . ' ' . $time ) ), 'time' );
	};
	$lyon   = $form_value( 'Gare de Lyon', '07:30' );
	$hbf    = $form_value( 'Hauptbahnhof', '09:15' );
	$alex   = $form_value( 'Alexanderplatz', '22:45' );
	$cafe   = $form_value( 'Café & Bar < b>Ost< /b>', '23:00' );
	$mary   = $form_value( "St Mary's Church", '07:50' );

	// One guest add-to-cart through the real WooCommerce cart filter.
	$wc  = ( new ReflectionClass( 'WBTM_Woocommerce' ) )->newInstanceWithoutConstructor();
	$add = static function( array $fields, $bp = 'Paris', $dp = 'Berlin' ) use ( $wc, $bus, $paris_trip, $trip ) {
		$t = 'Paris' === $bp ? $paris_trip : $trip;
		$_POST = array_merge( array(
			'wbtm_form_nonce' => wp_create_nonce( 'wbtm_form_nonce' ),
			'wbtm_post_id'    => (string) $bus,
			'wbtm_bp_place'   => $bp,
			'wbtm_dp_place'   => $dp,
			'wbtm_bp_time'    => $t['bp_time'],
			'wbtm_dp_time'    => $t['dp_time'],
			'wbtm_start_point' => $t['start_point'],
			'wbtm_start_time' => $t['start_time'],
			'wbtm_price_leg'  => 'outbound',
		), $fields );
		$_REQUEST = $_POST;
		return $wc->add_cart_item_data( array(), $bus );
	};
	// The order line WooCommerce would create at checkout from that cart item.
	$order_line = static function( array $values ) {
		$item = new WC_Order_Item_Product();
		WBTM_Woocommerce::populate_bus_order_item( $item, $values );
		$meta = array();
		foreach ( $item->get_meta_data() as $m ) { $meta[ $m->key ] = $m->value; }
		return $meta;
	};
	$label_pickup = WBTM_Translations::text_pickup_point();
	$label_drop   = WBTM_Translations::text_drop_off_point();
	$label_start  = WBTM_Translations::text_start_point();

	wp_set_current_user( 0 );

	// ---- 1. Forged markup in the three fields never reaches the cart. ----
	$forged = $add( array(
		'wbtm_pickup_point'   => '< b>PICKUP-PROBE< /b>',
		'wbtm_drop_off_point' => 'Alexanderplatz < b>DROP-PROBE< /b>',
		'wbtm_start_point'    => '< b>START-PROBE< /b>',
		'wbtm_start_time'     => '< b>TIME-PROBE< /b>',
	) );
	$assert( isset( $forged['wbtm_bus_id'] ), 'Forged request still produced a bus cart item (seat flow unchanged).' );
	$assert( '' === $forged['wbtm_pickup_point'], 'Unknown pickup point is dropped, got: ' . $forged['wbtm_pickup_point'] );
	$assert( '' === $forged['wbtm_drop_off_point'], 'Drop-off with extra text after a real point name is dropped (no prefix match), got: ' . $forged['wbtm_drop_off_point'] );
	$assert( 'Paris' === $forged['wbtm_start_point'], 'Starting point comes from the bus route, got: ' . $forged['wbtm_start_point'] );
	$assert( $paris_trip['start_time'] === $forged['wbtm_start_time'], 'Start time comes from the bus route, got: ' . $forged['wbtm_start_time'] );

	// ---- 2. Real selections are kept exactly as the form sent them. ----
	$real = $add( array( 'wbtm_pickup_point' => $lyon, 'wbtm_drop_off_point' => $alex ) );
	$assert( $lyon === $real['wbtm_pickup_point'], 'Configured pickup option is kept: ' . $real['wbtm_pickup_point'] );
	$assert( $alex === $real['wbtm_drop_off_point'], 'Configured drop-off option is kept: ' . $real['wbtm_drop_off_point'] );
	$assert( 'Paris' === $real['wbtm_start_point'], 'Legit Paris booking keeps Paris as start.' );
	$none = $add( array() );
	$assert( '' === $none['wbtm_pickup_point'] && '' === $none['wbtm_drop_off_point'], 'No selection stays empty.' );

	// ---- 3. A pickup configured for another stop is refused. ----
	$other = $add( array( 'wbtm_pickup_point' => $hbf ) );
	$assert( '' === $other['wbtm_pickup_point'], 'Frankfurt pickup refused when boarding in Paris.' );
	$frank = $add( array( 'wbtm_pickup_point' => $hbf ), 'Frankfurt', 'Berlin' );
	$assert( $hbf === $frank['wbtm_pickup_point'], 'Frankfurt pickup accepted when boarding in Frankfurt.' );
	$assert( 'Paris' === $frank['wbtm_start_point'], 'Frankfurt boarding: start point is the run origin Paris.' );
	$assert( $trip['start_time'] === $frank['wbtm_start_time'], 'Frankfurt boarding: start time is the run origin time.' );
	$fake_start = $add( array( 'wbtm_start_point' => 'Hamburg', 'wbtm_start_time' => '2001-01-01 00:00' ), 'Frankfurt', 'Berlin' );
	$assert( 'Paris' === $fake_start['wbtm_start_point'] && $trip['start_time'] === $fake_start['wbtm_start_time'], 'A real but wrong stop/time posted as start is replaced by the route origin.' );

	// ---- 4. Non-scalar input is ignored. ----
	$arr = $add( array( 'wbtm_pickup_point' => array( $lyon ), 'wbtm_drop_off_point' => array( 'x' => $alex ) ) );
	$assert( '' === $arr['wbtm_pickup_point'] && '' === $arr['wbtm_drop_off_point'], 'Array input is dropped.' );

	// ---- 5. The order screen never receives markup. ----
	$meta = $order_line( $forged );
	$assert( ! isset( $meta[ $label_pickup ] ) && ! isset( $meta[ $label_drop ] ), 'Forged cart item adds no Pickup/Drop-Off line.' );
	$assert( ! isset( $meta[ $label_start ] ), 'Forged start point adds no Starting Point line (start == boarding).' );
	$meta = $order_line( $real );
	$assert( $lyon === $meta[ $label_pickup ] && $alex === $meta[ $label_drop ], 'Real choices are shown on the order.' );
	$assert( $lyon === $meta['_wbtm_pickup_point'] && $alex === $meta['_wbtm_drop_off_point'], 'Hidden copies hold the same configured values.' );

	// A cart item saved before the update (forged values already in the session) is re-checked at checkout.
	$stale = array_merge( $real, array(
		'wbtm_pickup_point'   => '< b>STALE-PICKUP< /b>',
		'wbtm_drop_off_point' => '< b>STALE-DROP< /b>',
		'wbtm_start_point'    => '< b>STALE-START< /b>',
		'wbtm_start_time'     => '< b>STALE-TIME< /b>',
	) );
	$meta = $order_line( $stale );
	// Price lines carry WooCommerce's own wc_price() markup; check every line built from trip text.
	$trip_lines = array( WBTM_Translations::text_bp(), WBTM_Translations::text_dp(), $label_start, $label_pickup, $label_drop, '_wbtm_start_point', '_wbtm_start_time', '_wbtm_pickup_point', '_wbtm_drop_off_point' );
	foreach ( $meta as $key => $value ) {
		if ( is_scalar( $value ) ) {
			$assert( false === strpos( (string) $value, 'STALE' ), 'Order meta ' . $key . ' holds no session-supplied text, got: ' . $value );
			if ( in_array( $key, $trip_lines, true ) ) {
				$assert( ! $rendered_has_tag( $value ), 'Order meta ' . $key . ' renders without tags, got: ' . $value );
			}
		}
	}
	$assert( 'Paris' === $meta['_wbtm_start_point'] && $paris_trip['start_time'] === $meta['_wbtm_start_time'], 'Stale start point/time are re-derived from the route.' );
	$assert( '' === $meta['_wbtm_pickup_point'] && '' === $meta['_wbtm_drop_off_point'], 'Stale pickup/drop-off are dropped.' );

	// A forged boarding stop in a stale cart is still printed as text.
	$meta = $order_line( array_merge( $real, array( 'wbtm_bp_place' => '< b>STALE-BP< /b>' ) ) );
	$assert( ! $rendered_has_tag( $meta[ WBTM_Translations::text_bp() ] ), 'Boarding line renders without tags: ' . $meta[ WBTM_Translations::text_bp() ] );

	// Editor-configured text with & and "< b>" is shown as text, never as a tag.
	$cafe_cart = $add( array( 'wbtm_drop_off_point' => $cafe ) );
	$assert( $cafe === $cafe_cart['wbtm_drop_off_point'], 'Configured drop-off with & and "< b>" is accepted.' );
	$meta = $order_line( $cafe_cart );
	$assert( ! $rendered_has_tag( $meta[ $label_drop ] ), 'Visible drop-off meta is encoded: ' . $meta[ $label_drop ] );
	$assert( false !== strpos( wp_kses_post( $meta[ $label_drop ] ), '&lt; b&gt;Ost' ), 'Encoded markup shows as literal text: ' . $meta[ $label_drop ] );
	$assert( $cafe === $meta['_wbtm_drop_off_point'], 'Hidden drop-off keeps the raw configured value for exports/manifests.' );

	// Quotes stay literal: WooCommerce plain-text emails delete unknown entities like &#039;.
	$mary_cart = $add( array( 'wbtm_pickup_point' => $mary ) );
	$assert( $mary === $mary_cart['wbtm_pickup_point'], "Pickup with an apostrophe is accepted: " . $mary_cart['wbtm_pickup_point'] );
	$meta = $order_line( $mary_cart );
	$assert( $mary === $meta[ $label_pickup ], "Visible pickup keeps the literal apostrophe: " . $meta[ $label_pickup ] );

	// ---- 6. Helper contract, including the app API value format. ----
	$app_value = 'Gare de Lyon ' . WBTM_Global_Function::date_format( $day . ' 07:30', 'time' );
	$assert( $app_value === WBTM_Functions::resolve_point_choice( $bus, 'Paris', $app_value, $paris_trip['bp_time'] ), 'App API pickup format is accepted.' );
	$assert( 'Gare du Nord' === WBTM_Functions::resolve_point_choice( $bus, 'paris', 'gare du nord', $paris_trip['bp_time'] ), 'Bare configured name (any case) resolves to the configured spelling.' );
	$assert( '' === WBTM_Functions::resolve_point_choice( $bus, 'Paris', 'Gare de Lyon 07:30 < b>x< /b>', $paris_trip['bp_time'] ), 'Trailing markup after a valid value is refused.' );
	$assert( '' === WBTM_Functions::resolve_point_choice( $bus, 'Paris', 'Alexanderplatz', $paris_trip['bp_time'], true ), 'Drop-off looked up at the dropping stop only.' );
	$assert( '' === WBTM_Functions::resolve_point_choice( 0, 'Paris', $lyon, $paris_trip['bp_time'] ), 'No bus, no point.' );
	$origin = WBTM_Functions::resolve_trip_origin( $bus, 'Frankfurt', 'Berlin', 'not a date', 'outbound', '' );
	$assert( 'Paris' === $origin['start_point'] && '' === $origin['start_time'], 'Unresolvable date still takes the origin from the stored route, never a posted value.' );

	// ---- 7. Pro point fees still follow the real pickup, and a forged one costs nothing. ----
	if ( has_filter( 'wbtm_calculate_point_surcharge' ) ) {
		$assert( abs( 5.0 - (float) $real['wbtm_point_surcharge'] ) < 0.001, 'Pro pickup fee applied to the real pickup: ' . $real['wbtm_point_surcharge'] );
		$assert( 0.0 === (float) $forged['wbtm_point_surcharge'], 'No fee for a forged pickup.' );
		$prefix = $add( array( 'wbtm_pickup_point' => 'Gare de Lyon < b>x< /b>' ) );
		$assert( '' === $prefix['wbtm_pickup_point'] && 0.0 === (float) $prefix['wbtm_point_surcharge'], 'Name-prefix forgery gets neither the point nor its fee.' );
	}

	// ---- 8. An order saved before this fix still prints its stored text as text. ----
	$order = wc_create_order( array( 'customer_id' => 0, 'created_via' => 'wbtm-test' ) );
	$orders[] = $order->get_id();
	$legacy = new WC_Order_Item_Product();
	$legacy->set_name( 'Point guard fixture' );
	$legacy->add_meta_data( '_wbtm_bus_id', $bus );
	$legacy->add_meta_data( $label_pickup, '< b>OLD-PICKUP< /b>' );
	$legacy->add_meta_data( $label_drop, '< b>OLD-DROP< /b>' );
	$legacy->add_meta_data( $label_start, '< b>OLD-START< /b>(December 14, 2026 8:00 am)' );
	$legacy->add_meta_data( '_wbtm_pickup_point', '< b>OLD-PICKUP< /b>' );
	$legacy->add_meta_data( '_wbtm_start_point', '< b>OLD-START< /b>' );
	$legacy->add_meta_data( WBTM_Translations::text_order_total(), wc_price( 20 ) );
	$order->add_item( $legacy );
	$order->save();
	$shown = array();
	foreach ( wc_get_order( $order->get_id() )->get_items() as $saved_item ) {
		foreach ( $saved_item->get_all_formatted_meta_data( '' ) as $row ) { $shown[ $row->key ] = $row->display_value; }
	}
	foreach ( array( $label_pickup, $label_drop, $label_start, '_wbtm_pickup_point', '_wbtm_start_point' ) as $key ) {
		$assert( isset( $shown[ $key ] ) && false !== strpos( $shown[ $key ], 'OLD-' ) && ! preg_match( '/<\s*b\b/i', $shown[ $key ] ), 'Stored ' . $key . ' is printed as text: ' . ( $shown[ $key ] ?? '(missing)' ) );
	}
	$assert( false !== strpos( $shown[ WBTM_Translations::text_order_total() ], 'woocommerce-Price-amount' ), 'Price lines keep their wc_price() markup.' );
	// Non-bus items are left to WooCommerce.
	$other = new WC_Order_Item_Product();
	$other->set_name( 'Other product' );
	$other->add_meta_data( $label_pickup, '< b>NOT-A-BUS< /b>' );
	$order->add_item( $other );
	$order->save();
	foreach ( wc_get_order( $order->get_id() )->get_items() as $saved_item ) {
		if ( ! $saved_item->get_meta( '_wbtm_bus_id' ) ) {
			foreach ( $saved_item->get_all_formatted_meta_data( '' ) as $row ) {
				$assert( false !== strpos( $row->display_value, '<b>NOT-A-BUS</b>' ), 'Non-bus item meta keeps WooCommerce output: ' . $row->display_value );
			}
		}
	}

	WP_CLI::success( "point-selection-guard: {$checks} checks passed." );
} catch ( Throwable $e ) {
	WP_CLI::error( "point-selection-guard: FAILED after {$checks} checks: " . $e->getMessage(), false );
	$failed = true;
} finally {
	foreach ( $orders as $order_id ) {
		$o = wc_get_order( $order_id );
		if ( $o ) { $o->delete( true ); }
	}
	foreach ( $ids as $id ) {
		$product = (int) get_post_meta( $id, 'link_wc_product', true );
		if ( $product ) { wp_delete_post( $product, true ); }
		wp_delete_post( $id, true );
	}
	list( $_POST, $_REQUEST, $user ) = $saved;
	wp_set_current_user( $user );
}
if ( ! empty( $failed ) ) { exit( 1 ); }
