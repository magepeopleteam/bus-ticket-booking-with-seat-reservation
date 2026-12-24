<?php
/**
 * Bus Type terms: public requests never create them, and only real, visible buses are served.
 *
 * Run: wp eval-file wp-content/plugins/bus-ticket-booking-with-seat-reservation/tests/bus-type-term-guard.php
 * Self-cleaning: every fixture post, term, user and option is removed or restored.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }

$checks = 0;
$failed = array();
$ids    = array();
$users  = array();
$tag    = 'BTG' . wp_generate_password( 6, false );
$sync   = get_option( 'wbtm_bus_type_last_sync', null );
$check  = static function( $ok, $message ) use ( &$checks, &$failed ) { ++$checks; if ( ! $ok ) { $failed[] = $message; } };
$terms  = static function() use ( $tag ) {
	clean_taxonomy_cache( 'wbtm_bus_cat' );
	return array_values( array_filter( get_terms( array( 'taxonomy' => 'wbtm_bus_cat', 'hide_empty' => false, 'fields' => 'id=>name' ) ), static function( $n ) use ( $tag ) { return false !== strpos( $n, $tag ); } ) );
};
$make   = static function( $type, $status, $meta ) use ( &$ids, $tag ) {
	$id = wp_insert_post( array( 'post_type' => $type, 'post_title' => $tag . ' ' . $type . ' ' . $status, 'post_status' => $status, 'post_author' => 1 ), true );
	if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
	$ids[] = $id;
	foreach ( $meta as $k => $v ) { update_post_meta( $id, $k, $v ); }
	return $id;
};
// The handlers end in die(), so each request runs in its own process.
$ajax   = static function( $user, $action, $post ) {
	$code = 'wp_set_current_user(' . (int) $user . ');$_POST=json_decode(base64_decode("' . base64_encode( wp_json_encode( $post ) ) . '"),true);'
		. '$_POST["nonce"]=wp_create_nonce("wtbm_ajax_nonce");$_REQUEST=$_POST;echo "BODY>";do_action("wp_ajax_' . ( $user ? '' : 'nopriv_' ) . $action . '");';
	$run  = WP_CLI::runcommand( 'eval ' . escapeshellarg( $code ), array( 'launch' => true, 'return' => 'all', 'exit_error' => false ) );
	wp_cache_flush();
	$at   = strpos( $run->stdout, 'BODY>' );
	return false === $at ? 'NO-RESPONSE ' . $run->stderr : trim( substr( $run->stdout, $at + 5 ) );
};

try {
	$markup = '&lt;img src=x title=' . $tag . '&gt;';
	// Complete route data (the plugin's own Paris -> Berlin demo bus), so a request reaches
	// every branch behind the post check.
	$meta = ( new WBTM_Dummy_Import() )->dummy_cpt()['custom_post']['wbtm_bus'][0]['post_data'];
	unset( $meta['feature_image'] );
	$meta['wbtm_bus_category'] = $markup;
	$post   = $make( 'post', 'draft', $meta );
	$public = $make( 'post', 'publish', $meta );
	$draft  = $make( 'wbtm_bus', 'draft', $meta );
	$bus    = $make( 'wbtm_bus', 'publish', $meta );
	$contributor = wp_insert_user( array( 'user_login' => strtolower( $tag ), 'user_pass' => wp_generate_password(), 'role' => 'contributor' ) );
	$users[]     = $contributor;
	$admin  = wp_insert_user( array( 'user_login' => strtolower( $tag ) . 'adm', 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	$users[] = $admin;
	// The plugin grants administrators its bus capabilities on their first wp-admin load.
	( new WP_User( $admin ) )->add_cap( 'edit_wbtm_bus' );
	$trip   = array( 'start_route' => 'Paris', 'end_route' => 'Berlin' );
	$date   = '';
	foreach ( WBTM_Functions::get_post_date( $bus ) as $d ) {
		$d = gmdate( 'Y-m-d', strtotime( $d ) );
		if ( WBTM_Functions::get_bus_all_info( $bus, $d, 'Paris', 'Berlin' ) ) { $date = $d; break; }
	}
	if ( '' === $date ) { throw new RuntimeException( 'The fixture bus has no bookable day.' ); }

	$requests = array(
		'get_wbtm_bus_details'    => $trip + array( 'date' => $date ),
		'get_wbtm_bus_list'       => $trip + array( 'j_date' => $date, 'r_date' => '' ),
		'get_wbtm_dropping_point' => array( 'start_route' => 'Paris' ),
		'get_wbtm_journey_date'   => $trip,
		'get_wbtm_return_date'    => $trip + array( 'j_date' => $date ),
	);
	foreach ( array( 'visitor' => 0, 'contributor' => $contributor ) as $who => $user ) {
		foreach ( $requests as $action => $data ) {
			foreach ( array( 'draft post' => $post, 'public post' => $public, 'draft bus' => $draft, 'malformed ID' => $bus . 'x' ) as $what => $target ) {
				$out = $ajax( $user, $action, $data + array( 'post_id' => (string) $target ) );
				$check( '' === $out, "{$action}: {$what} refused for {$who} (got " . strlen( $out ) . ' bytes: ' . substr( $out, 0, 80 ) . ')' );
			}
		}
	}
	$check( array() === $terms(), 'No Bus Type term was created from a post or a draft bus.' );

	// A published bus keeps working for visitors, without writing.
	$out = $ajax( 0, 'get_wbtm_bus_details', $requests['get_wbtm_bus_details'] + array( 'post_id' => (string) $bus ) );
	$check( false !== strpos( $out, 'wbtm_registration_area' ), 'Booking form of a published bus still opens: ' . substr( $out, 0, 120 ) );
	$check( false === stripos( $out, '<img src=x' ), 'Bus type is printed as text in the booking form.' );
	$out = $ajax( 0, 'get_wbtm_bus_list', $requests['get_wbtm_bus_list'] + array( 'post_id' => (string) $bus ) );
	$check( false !== strpos( $out, 'wtbm_bus_counter' ), 'Single-bus search still lists the bus.' );
	foreach ( array( '', '0' ) as $none ) {
		$out = $ajax( 0, 'get_wbtm_bus_list', $requests['get_wbtm_bus_list'] + array( 'post_id' => $none ) );
		$check( false !== strpos( $out, 'wtbm_bus_counter' ), "Global search (post_id '{$none}') still lists the bus." );
	}
	$out = $ajax( 0, 'get_wbtm_dropping_point', $requests['get_wbtm_dropping_point'] + array( 'post_id' => (string) $bus ) );
	$check( false !== strpos( $out, 'Berlin' ), 'Drop-off list still works for a published bus.' );
	$check( array() === $terms(), 'Public searches of a published bus do not create a term.' );
	$out = $ajax( $admin, 'get_wbtm_bus_details', $requests['get_wbtm_bus_details'] + array( 'post_id' => (string) $draft ) );
	$check( false !== strpos( $out, 'wbtm_registration_area' ), 'An administrator can still open a draft bus.' );

	// The writer itself: capability and post type.
	foreach ( array( 'visitor' => 0, 'contributor' => $contributor ) as $who => $user ) {
		wp_set_current_user( $user );
		$check( $markup === WBTM_Functions::synchronize_bus_type( $bus ) && array() === $terms(), "synchronize_bus_type() only reads for a {$who}." );
	}
	update_option( 'wbtm_bus_type_last_sync', 0 );
	( new ReflectionClass( 'WBTM_Admin' ) )->newInstanceWithoutConstructor()->synchronize_all_bus_types();
	$check( array() === $terms() && 0 === (int) get_option( 'wbtm_bus_type_last_sync' ), 'The hourly sync does nothing for a contributor.' );
	wp_set_current_user( $admin );
	WBTM_Functions::synchronize_bus_type( $post );
	$check( array() === $terms(), 'An ordinary post never creates a Bus Type, even for an administrator.' );
	update_post_meta( $bus, 'wbtm_bus_category', $tag . ' Coach' );
	$check( $tag . ' Coach' === WBTM_Functions::synchronize_bus_type( $bus ) && array( $tag . ' Coach' ) === $terms(), 'An administrator still syncs a bus type to a term.' );
	$check( has_term( $tag . ' Coach', 'wbtm_bus_cat', $bus ), 'The synced term is assigned to the bus.' );

	// A renamed term shows at once, although the saved meta is only refreshed by an administrator.
	$term = get_term_by( 'name', $tag . ' Coach', 'wbtm_bus_cat' );
	wp_update_term( $term->term_id, 'wbtm_bus_cat', array( 'name' => $tag . ' Sleeper' ) );
	wp_set_current_user( 0 );
	$check( $tag . ' Sleeper' === WBTM_Functions::synchronize_bus_type( $bus ) && $tag . ' Coach' === get_post_meta( $bus, 'wbtm_bus_category', true ), 'Visitors see the renamed type and nothing is written.' );
} finally {
	wp_set_current_user( 0 );
	foreach ( $ids as $id ) {
		$product = (int) get_post_meta( $id, 'link_wc_product', true );
		if ( $product && 'product' === get_post_type( $product ) ) { wp_delete_post( $product, true ); }
		wp_delete_post( $id, true );
	}
	foreach ( get_terms( array( 'taxonomy' => 'wbtm_bus_cat', 'hide_empty' => false ) ) as $t ) {
		if ( false !== strpos( $t->name, $tag ) ) { wp_delete_term( $t->term_id, 'wbtm_bus_cat' ); }
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $users as $u ) { if ( ! is_wp_error( $u ) ) { wp_delete_user( $u ); } }
	null === $sync ? delete_option( 'wbtm_bus_type_last_sync' ) : update_option( 'wbtm_bus_type_last_sync', $sync );
}
foreach ( $failed as $f ) { WP_CLI::line( 'FAIL ' . $f ); }
if ( $failed ) { WP_CLI::error( count( $failed ) . " of {$checks} checks failed." ); }
WP_CLI::success( "bus-type-term-guard.php: {$checks} checks passed." );
