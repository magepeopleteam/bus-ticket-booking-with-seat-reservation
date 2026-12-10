<?php
/**
 * The "Show next Date In Search Result" strip renders on a single bus page without a fatal error.
 *
 * Regression for 6.0.2 / 6.0.3: WBTM_Layout::next_date_suggestion() called
 * WBTM_Functions::bus_availability_map(), which was declared private. The method_exists() guard
 * in front of the call returns true for private methods, so every search on a single bus page
 * (AJAX get_wbtm_bus_list with a post_id) died with "Call to private method ... from scope
 * WBTM_Layout" once the setting was on, and customers saw no buses.
 *
 * Run: wp eval-file wp-content/plugins/bus-ticket-booking-with-seat-reservation/tests/next-date-availability.php
 * Self-cleaning: the fixture bus, its hidden product and the fixture booking are deleted, the
 * general settings option is restored.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }

$checks   = 0;
$ids      = array();
$settings = get_option( 'wbtm_general_settings', null );
$assert   = static function( $ok, $message ) use ( &$checks ) { if ( ! $ok ) { throw new RuntimeException( $message ); } ++$checks; };
$failed   = false;

try {
	// ---- The contract the layout relies on. ----
	$method = new ReflectionMethod( 'WBTM_Functions', 'bus_availability_map' );
	$assert( $method->isPublic() && $method->isStatic(), 'WBTM_Functions::bus_availability_map() is public static.' );

	// ---- Fixture: the plugin's own first demo bus (Paris -> Frankfurt -> Hamburg -> Berlin). ----
	$def = ( new WBTM_Dummy_Import() )->dummy_cpt()['custom_post']['wbtm_bus'][0];
	unset( $def['post_data']['feature_image'] );
	$bus = wp_insert_post( array( 'post_type' => WBTM_Functions::get_cpt(), 'post_status' => 'publish', 'post_title' => 'Next date strip fixture' ), true );
	if ( is_wp_error( $bus ) ) { throw new RuntimeException( 'Fixture insert failed.' ); }
	$ids[] = $bus;
	foreach ( $def['post_data'] as $key => $value ) { update_post_meta( $bus, $key, $value ); }

	$day = '';
	foreach ( WBTM_Functions::get_post_date( $bus ) as $d ) {
		if ( ! empty( WBTM_Functions::get_bus_all_info( $bus, gmdate( 'Y-m-d', strtotime( $d ) ), 'Paris', 'Berlin' ) ) ) {
			$day = gmdate( 'Y-m-d', strtotime( $d ) );
			break;
		}
	}
	$assert( '' !== $day, 'Fixture bus has a bookable Paris -> Berlin day.' );
	$total = (int) WBTM_Functions::get_bus_all_info( $bus, $day, 'Paris', 'Berlin' )['total_seat'];
	$assert( $total > 1, 'Fixture bus has seats.' );

	// One paid seat on that day, stored the way the checkout stores a booking.
	$statuses = (array) WBTM_Global_Function::get_settings( 'wbtm_general_settings', 'set_book_status', array( 'processing', 'completed' ) );
	$booking  = wp_insert_post( array( 'post_type' => 'wbtm_bus_booking', 'post_status' => 'publish', 'post_title' => 'Next date strip booking' ), true );
	if ( is_wp_error( $booking ) ) { throw new RuntimeException( 'Booking insert failed.' ); }
	$ids[] = $booking;
	foreach ( array(
		'wbtm_bus_id'         => $bus,
		'wbtm_order_status'   => reset( $statuses ),
		'wbtm_boarding_point' => 'Paris',
		'wbtm_dropping_point' => 'Berlin',
		'wbtm_start_time'     => $day . ' 08:00',
		'wbtm_seat'           => 'A1',
	) as $key => $value ) {
		update_post_meta( $booking, $key, $value );
	}

	// ---- Direct call from outside the class (what WBTM_Layout does). ----
	$map = WBTM_Functions::bus_availability_map( $bus, 'Paris', 'Berlin', current_time( 'Y-m-d' ) );
	$assert( isset( $map[ $day ] ) && $total - 1 === (int) $map[ $day ], 'Availability map counts the booked seat on its day.' );

	// ---- The date strip itself, outbound and return leg. ----
	$render = static function( $return ) use ( $bus, $day ) {
		ob_start();
		try {
			WBTM_Layout::next_date_suggestion( $bus, 'Paris', 'Berlin', $day, '', $return );
		} catch ( Throwable $e ) {
			ob_end_clean();
			throw new RuntimeException( 'Date strip threw: ' . $e->getMessage() );
		}
		return ob_get_clean();
	};
	$html = $render( false );
	$assert( false !== strpos( $html, 'wbtm_next_date' ), 'Outbound date strip renders its date buttons.' );
	$assert( false !== strpos( $html, 'data-date="' . $day . '"' ), 'Outbound date strip includes the searched day.' );
	$assert( false !== strpos( $html, esc_html( sprintf( '%d left', $total - 1 ) ) ), 'Outbound date strip shows the seats left on the booked day.' );
	$render( true ); // Return leg goes through the same call; it must not throw either.
	++$checks;

	// ---- Full search result, setting on (the AJAX get_wbtm_bus_list path). ----
	$opt = is_array( $settings ) ? $settings : array();
	$opt['next_date_showing_search'] = 'yes';
	update_option( 'wbtm_general_settings', $opt );
	ob_start();
	try {
		WBTM_Layout::wbtm_bus_list( $bus, 'Paris', 'Berlin', $day, '' );
	} catch ( Throwable $e ) {
		ob_end_clean();
		throw new RuntimeException( 'Search result threw: ' . $e->getMessage() );
	}
	$list = ob_get_clean();
	$assert( false !== strpos( $list, 'wbtm-date-suggetion' ) && false !== strpos( $list, 'get_wbtm_bus_details' ), 'Search result renders the date strip and the bus card.' );

	WP_CLI::success( "next-date-availability: {$checks} checks passed." );
} catch ( Throwable $e ) {
	$failed = true;
	WP_CLI::warning( 'next-date-availability FAILED after ' . $checks . ' checks: ' . $e->getMessage() );
} finally {
	foreach ( array_reverse( $ids ) as $id ) {
		$product = (int) get_post_meta( $id, 'link_wc_product', true );
		if ( $product ) { wp_delete_post( $product, true ); }
		wp_delete_post( $id, true );
	}
	if ( null === $settings ) {
		delete_option( 'wbtm_general_settings' );
	} else {
		update_option( 'wbtm_general_settings', $settings );
	}
}
if ( $failed ) { exit( 1 ); }
