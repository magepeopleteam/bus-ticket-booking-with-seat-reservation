<?php
	/*
	* @Author 		MagePeople Team
	* Copyright: 	mage-people.com
	*/
	if (!defined('ABSPATH')) {
		die;
	} // Cannot access pages directly.
	if (!class_exists('WBTM_Woocommerce')) {
		class WBTM_Woocommerce {
			/**
			 * Bus lines WCML would drop, one snapshot per nested calculate_totals() call.
			 *
			 * @var array[]
			 */
			private $wcml_held_bus_items = array();
			public function __construct() {
				// wbtm_ajax_add_to_cart is registered by the always-loaded WBTM_Booking_Controller
				// instead (inc/WBTM_Booking_Controller.php) — it must run regardless of WooCommerce
				// state (it's the entry point for both the WC-cart flow and the Standalone flow),
				// so it can no longer live only inside this WC-gated class.
				add_filter('woocommerce_add_cart_item_data', array($this, 'add_cart_item_data'), 90, 3);
				add_filter( 'wcml_add_to_cart_sold_individually', array( $this, 'wcml_check_bus_sold_individually' ), 10, 2 );
				add_action('woocommerce_before_calculate_totals', array($this, 'before_calculate_totals'));
				add_filter('woocommerce_cart_item_thumbnail', array($this, 'cart_item_thumbnail'), 90, 3);
				add_filter('woocommerce_get_item_data', array($this, 'get_item_data'), 20, 2);
				/**********************************************/
				add_action('woocommerce_after_checkout_validation', array($this, 'after_checkout_validation'));
				add_action('woocommerce_checkout_create_order_line_item', array($this, 'checkout_create_order_line_item'), 10, 4);
				add_action('woocommerce_store_api_checkout_order_processed', array($this, 'api_checkout_order_processed'), 90);
				add_action('woocommerce_checkout_order_processed', array($this, 'checkout_order_processed'), 90);
				//add_action('woocommerce_before_thankyou', array($this, 'checkout_order_processed'),90);
				/**********************************************/
				add_action('woocommerce_thankyou', array($this, 'update_order_status'), 10, 1);
				add_action('woocommerce_order_status_changed', array($this, 'order_status_changed'), 10, 4);
				add_action('woocommerce_order_refunded', array($this, 'on_order_refunded'), 10, 2);
				add_action('woocommerce_trash_order', array($this, 'on_order_trashed'), 10, 1);
				add_action('wp_trash_post', array($this, 'on_order_trashed'), 10, 1);
				// make_processing_completed: also fire when order actually enters processing (async gateways)
				add_action('woocommerce_order_status_processing', array($this, 'update_order_status'), 20);
				add_action('woocommerce_payment_complete', array($this, 'update_order_status'), 20);
				// Added hooks for robust auto-completion of successful payments
				add_action('woocommerce_payment_complete', array($this, 'auto_complete_paid_order'));
				add_action('woocommerce_order_status_processing', array($this, 'auto_complete_paid_order'));
				add_action('woocommerce_before_calculate_totals', array($this, 'prevent_duplicate_bookings'), 5);
				// Bracket WCML's cart language switch (priority 100) so it cannot drop bus tickets.
				add_action( 'woocommerce_before_calculate_totals', array( $this, 'wcml_hold_untranslated_bus_items' ), 99 );
				add_action( 'woocommerce_before_calculate_totals', array( $this, 'wcml_restore_untranslated_bus_items' ), 101 );
				// Add redirect logic after adding to cart
				add_filter('woocommerce_add_to_cart_redirect', array($this, 'maybe_redirect_to_checkout'), 10, 1);
				add_action('wp_footer', array($this, 'add_checkout_redirect_script'));
				add_action('woocommerce_add_to_cart', array($this, 'maybe_set_redirect_flag'), 10, 6);
				add_filter('woocommerce_cart_item_permalink', array($this, 'cmv_fix_bus_cart_item_link'), 10, 3);
				add_filter('woocommerce_cart_item_price', array($this, 'cmv_fix_cart_dropdown_price'), 10, 3);
				add_filter('woocommerce_cart_item_subtotal', array($this, 'cmv_fix_cart_item_subtotal'), 10, 3);
				// Prevent add to cart notices when redirect is enabled
				add_filter('wc_add_to_cart_message_html', array($this, 'maybe_remove_add_to_cart_message'), 10, 3);
				add_filter('woocommerce_order_item_display_meta_value', array($this, 'display_trip_meta_as_text'), 10, 3);
			}
			/**
			 * Print the trip text of a bus order line (stops, times, pickup / drop-off) as plain text.
			 *
			 * WooCommerce passes order item meta through wp_kses_post(), which rebuilds markup
			 * written as "< tag" into a real tag. Orders saved before these fields were checked
			 * against the bus may still hold such text, so it is escaped where it is printed.
			 * Price lines keep their wc_price() markup.
			 *
			 * @param string        $display_value Value after wp_kses_post().
			 * @param object        $meta          Meta entry (key, value).
			 * @param WC_Order_Item $item          Order item.
			 * @return string
			 */
			public function display_trip_meta_as_text($display_value, $meta, $item = null) {
				if (!is_object($meta) || !isset($meta->key, $meta->value) || !is_object($item) || !is_callable(array($item, 'get_meta')) || !$item->get_meta('_wbtm_bus_id')) {
					return $display_value;
				}
				static $keys = null;
				if (null === $keys) {
					$keys = array(
						WBTM_Translations::text_bp(), WBTM_Translations::text_dp(), WBTM_Translations::text_start_point(),
						WBTM_Translations::text_pickup_point(), WBTM_Translations::text_drop_off_point(),
						'_wbtm_bp', '_wbtm_dp', '_wbtm_bp_time', '_wbtm_dp_time', '_wbtm_start_point', '_wbtm_start_time', '_wbtm_pickup_point', '_wbtm_drop_off_point',
					);
				}
				return in_array((string) $meta->key, $keys, true) ? WBTM_Functions::order_meta_text($meta->value) : $display_value;
			}
			/**
			 * Let WooCommerce compare complete booking lines instead of only product IDs.
			 *
			 * WCML otherwise rejects a return journey for the same hidden bus product.
			 * WooCommerce's native cart-key check still blocks identical booking lines.
			 *
			 * @param bool  $check          Whether WCML should check translated products.
			 * @param array $cart_item_data Booking metadata for the new cart line.
			 * @return bool
			 */
			public function wcml_check_bus_sold_individually( $check, $cart_item_data ) {
				$bus_id = isset( $cart_item_data['wbtm_bus_id'] ) ? absint( $cart_item_data['wbtm_bus_id'] ) : 0;
				if ( $bus_id && get_post_type( $bus_id ) === WBTM_Functions::get_cpt() ) {
					return false;
				}
				return $check;
			}
			/**
			 * Remember bus lines whose hidden product has no translation in the current language.
			 *
			 * WCML rebuilds the cart for the visitor's language on woocommerce_before_calculate_totals
			 * (priority 100) and keeps a line only when its product exists in that language, unless
			 * products are set to "display as translated". Each bus is sold through one hidden mirror
			 * product that is never translated, so on a secondary-language page every ticket was
			 * silently removed from the cart and the booking could not be paid.
			 *
			 * @param WC_Cart $cart Cart being totalled.
			 * @return void
			 */
			public function wcml_hold_untranslated_bus_items( $cart ) {
				$contents = is_object( $cart ) && is_array( $cart->cart_contents ) ? $cart->cart_contents : array();
				$held     = array();
				if ( $contents && has_filter( 'wpml_object_id' ) ) {
					$language = apply_filters( 'wpml_current_language', null );
					foreach ( $contents as $key => $item ) {
						$bus_id     = isset( $item['wbtm_bus_id'] ) ? absint( $item['wbtm_bus_id'] ) : 0;
						$product_id = isset( $item['product_id'] ) ? absint( $item['product_id'] ) : 0;
						if ( ! $bus_id || ! $product_id || get_post_type( $bus_id ) !== WBTM_Functions::get_cpt() ) {
							continue;
						}
						if ( null === apply_filters( 'wpml_object_id', $product_id, 'product', false, $language ) ) {
							$held[ $key ] = $item;
						}
					}
				}
				// Always push, even when empty, so nested calculate_totals() calls stay paired.
				$this->wcml_held_bus_items[] = array(
					'keys'  => array_keys( $contents ),
					'items' => $held,
				);
			}
			/**
			 * Put back the bus lines WCML removed, in their original cart order.
			 *
			 * WooCommerce saves the cart to the session after the totals are calculated, so the
			 * restored lines persist and checkout sees them.
			 *
			 * @param WC_Cart $cart Cart being totalled.
			 * @return void
			 */
			public function wcml_restore_untranslated_bus_items( $cart ) {
				$snapshot = array_pop( $this->wcml_held_bus_items );
				if ( empty( $snapshot['items'] ) || ! is_object( $cart ) || ! is_array( $cart->cart_contents ) ) {
					return;
				}
				$missing = array_diff_key( $snapshot['items'], $cart->cart_contents );
				if ( ! $missing ) {
					return;
				}
				$restored = array();
				foreach ( $snapshot['keys'] as $key ) {
					if ( isset( $cart->cart_contents[ $key ] ) ) {
						$restored[ $key ] = $cart->cart_contents[ $key ];
					} elseif ( isset( $missing[ $key ] ) ) {
						$restored[ $key ] = $missing[ $key ];
					}
				}
				// Lines WCML re-keyed to a translated product keep their new position at the end.
				$cart->cart_contents = $restored + $cart->cart_contents;
			}
			//Price of product in mini cart
			public function cmv_fix_cart_dropdown_price($price, $cart_item, $cart_item_key) {
				// Check if this is a bus booking item
				$post_id = array_key_exists('wbtm_bus_id', $cart_item) ? $cart_item['wbtm_bus_id'] : 0;
				if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
					// Use the stored total price from cart item data
					$line_total = isset($cart_item['wbtm_tp']) ? floatval($cart_item['wbtm_tp']) : 0;
					// Fallback to line_total if wbtm_tp is not available
					if ($line_total <= 0 && isset($cart_item['line_total'])) {
						$line_total = floatval($cart_item['line_total']);
					}
					// Ensure we have a valid price
					$line_total = max(0, $line_total);
					return wc_price($line_total);
				}
				// For non-bus items, return the original price
				return $price;
			}
			// Fix cart item subtotal to prevent 0.01 from showing
			public function cmv_fix_cart_item_subtotal($subtotal, $cart_item, $cart_item_key) {
				// Check if this is a bus booking item
				$post_id = array_key_exists('wbtm_bus_id', $cart_item) ? $cart_item['wbtm_bus_id'] : 0;
				if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
					// Use the stored total price from cart item data
					$line_total = isset($cart_item['wbtm_tp']) ? floatval($cart_item['wbtm_tp']) : 0;
					// Fallback to line_total if wbtm_tp is not available
					if ($line_total <= 0 && isset($cart_item['line_total'])) {
						$line_total = floatval($cart_item['line_total']);
					}
					// Ensure we have a valid price
					$line_total = max(0, $line_total);
					return wc_price($line_total);
				}
				// For non-bus items, return the original subtotal
				return $subtotal;
			}
			//Link product in the mini cart
			public function cmv_fix_bus_cart_item_link($permalink, $cart_item, $cart_item_key) {
				// Controlla se è un bus (e se ha l'ID del post bus)
				if (isset($cart_item['wbtm_bus_id']) && get_post_type($cart_item['wbtm_bus_id']) === 'wbtm_bus') {
					$permalink = get_permalink($cart_item['wbtm_bus_id']);
				}
				return $permalink;
			}
			public function prevent_duplicate_bookings($cart_object) {
				foreach ($cart_object->cart_contents as $key => $cart_item) {
					$post_id = array_key_exists('wbtm_bus_id', $cart_item) ? $cart_item['wbtm_bus_id'] : 0;
					if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
						$start_route = array_key_exists('wbtm_bp_place', $cart_item) ? $cart_item['wbtm_bp_place'] : '';
						$end_route = array_key_exists('wbtm_dp_place', $cart_item) ? $cart_item['wbtm_dp_place'] : '';
						$date = array_key_exists('wbtm_bp_time', $cart_item) ? $cart_item['wbtm_bp_time'] : '';
						$seat_type = WBTM_Global_Function::get_post_info($post_id, 'wbtm_seat_type_conf');
						if ($seat_type == 'wbtm_seat_plan') {
							// Handle cabin-specific seat validation
							$cabin_seats = array_key_exists('wbtm_cabin_seats', $cart_item) ? $cart_item['wbtm_cabin_seats'] : [];
							$legacy_seats = array_key_exists('wbtm_seats', $cart_item) ? $cart_item['wbtm_seats'] : [];
							if (!empty($cabin_seats)) {
								// Enhanced by Shahnur Alam - 2025-10-08
								// Fix cabin seat availability validation - use cabin-specific identifiers
								foreach ($cabin_seats as $seat_info) {
									$seat_name = array_key_exists('seat_name', $seat_info) ? $seat_info['seat_name'] : '';
									$cabin_index = array_key_exists('cabin_index', $seat_info) ? $seat_info['cabin_index'] : '';
									// Create cabin-specific seat identifier to prevent cross-cabin
									// (and cross-deck, for double-decker cabins) conflicts.
									$cabin_seat_identifier = !empty($seat_info['seat_identifier'])
										? $seat_info['seat_identifier']
										: 'cabin_' . $cabin_index . '_' . $seat_name;
									if ($seat_name && WBTM_Query::query_total_booked($post_id, $start_route, $end_route, $date, '', $cabin_seat_identifier) > 0) {
										WC()->cart->remove_cart_item($key);
//									wc_add_notice(sprintf(__("Seat %s in %s has already been booked by another user. Please choose another seat.", 'bus-ticket-booking-with-seat-reservation'), $seat_name, $seat_info['cabin_name']), 'error');
										wc_add_notice(
											sprintf(
												esc_html__( 'Seat %1$s in %2$s has already been booked by another user. Please choose another seat.', 'bus-ticket-booking-with-seat-reservation' ),
												esc_html( $seat_name ),
												esc_html( $seat_info['cabin_name'] )
											),
											'error'
										);
									}
								}
							} elseif (!empty($legacy_seats)) {
								/**
								 * Added by Shahnur — 2026-07-05.
								 * Whether this cart item books quantity tickets WITHOUT seat
								 * labels (e.g. an addon booking flow with no customer-facing
								 * seat plan). Such items have nothing to collide on, and an
								 * empty seat name would make query_total_booked() run
								 * unfiltered - counting every booking on the route/date and
								 * falsely removing the item as "seat already booked".
								 *
								 * Default is FALSE, so standard seat-plan and cabin bookings
								 * keep the full per-seat duplicate restriction unchanged.
								 *
								 * @param bool  $is_seatless Default false.
								 * @param array $cart_item   The WooCommerce cart item.
								 * @param int   $post_id     Bus post ID.
								 */
								$is_seatless_item = apply_filters( 'wbtm_cart_item_is_seatless', false, $cart_item, $post_id );
								if ( ! $is_seatless_item ) {
									// Legacy seat validation
									foreach ($legacy_seats as $seat_info) {
										$seat_name = array_key_exists('seat_name', $seat_info) ? $seat_info['seat_name'] : '';
										if (WBTM_Query::query_total_booked($post_id, $start_route, $end_route, $date, '', $seat_name) > 0) {
											WC()->cart->remove_cart_item($key);
											wc_add_notice(
												sprintf(
													esc_html__( 'Seat %s has already been booked by another user. Please choose another seat.', 'bus-ticket-booking-with-seat-reservation' ),
													esc_html( $seat_name )
												),
												'error'
											);
										}
									}
								}
							}
						}
					}
				}
			}
			/**
			 * Booking-record helpers below (locks, availability check, cart-style POST
			 * parsing, add_cpt_data further down) were relocated to WBTM_Cart_Helper,
			 * which has no real WooCommerce dependency and is always loaded (unlike
			 * this file), so the Pro plugin's Standalone/Custom Payment flow can use
			 * the same logic without requiring WooCommerce active. These stay as thin
			 * delegates so every existing WooCommerce-flow caller keeps working.
			 */
			public static function get_trip_lock_key( $post_id, $bp, $dp, $date ) {
				return WBTM_Cart_Helper::get_trip_lock_key( $post_id, $bp, $dp, $date );
			}
			public static function acquire_trip_lock( $post_id, $bp, $dp, $date, $timeout = 30 ) {
				return WBTM_Cart_Helper::acquire_trip_lock( $post_id, $bp, $dp, $date, $timeout );
			}
			public static function release_trip_lock( $post_id, $bp, $dp, $date ) {
				WBTM_Cart_Helper::release_trip_lock( $post_id, $bp, $dp, $date );
			}
			public static function validate_bus_availability( $post_id, $bp, $dp, $date, $booking_mode = 'seat', $ticket_infos = [], $cabin_seats = [], $full_bus_seat_count = 0 ) {
				return WBTM_Cart_Helper::validate_bus_availability( $post_id, $bp, $dp, $date, $booking_mode, $ticket_infos, $cabin_seats, $full_bus_seat_count );
			}
			/**
			 * Detect and disable duplicate seat bookings.
			 *
			 * Iterates over all wbtm_bus_booking posts in priority order
			 * (completed -> processing -> pending -> other active) and marks any
			 * later record that conflicts on bus + journey date + seat as a duplicate.
			 * Duplicate records get order_status 'failed' and meta wbtm_is_duplicate = 1,
			 * so they no longer count toward availability.
			 *
			 * @param bool $dry_run If true, only counts without updating.
			 * @param int  $limit   Max records to process (0 = unlimited).
			 * @return array { processed:int, marked:int, groups:int }
			 */
			public static function disable_duplicate_seat_bookings( $dry_run = false, $limit = 0 ) {
				$processed = 0;
				$marked    = 0;
				$groups    = 0;
				$seen      = array();
				$excluded  = array( 'failed', 'cancelled', 'canceled', 'refunded' );
				$status_priority = array( 'completed', 'processing', 'pending', 'partially-paid', 'on-hold' );

				foreach ( $status_priority as $status ) {
					$page      = 1;
					$per_page  = 100;
					do {
						$args = array(
							'post_type'      => 'wbtm_bus_booking',
							'posts_per_page' => $per_page,
							'paged'          => $page,
							'post_status'    => 'publish',
							'fields'         => 'ids',
							'orderby'        => 'ID',
							'order'          => 'ASC',
							'meta_query'     => array(
								array(
									'key'     => 'wbtm_order_status',
									'value'   => $status,
									'compare' => '=',
								),
							),
						);
						$query = new WP_Query( $args );
						$ids   = $query->posts;

						foreach ( $ids as $id ) {
							$processed++;
							if ( $limit > 0 && $processed > $limit ) {
								wp_reset_postdata();
								return compact( 'processed', 'marked', 'groups' );
							}

							$bus_id       = (int) get_post_meta( $id, 'wbtm_bus_id', true );
							$start_time   = (string) get_post_meta( $id, 'wbtm_start_time', true );
							$seat         = (string) get_post_meta( $id, 'wbtm_seat', true );
							$booking_mode = (string) get_post_meta( $id, 'wbtm_booking_mode', true );
							$order_status = (string) get_post_meta( $id, 'wbtm_order_status', true );

							if ( ! $bus_id || ! $start_time || ! $seat ) {
								continue;
							}

							// Only seat-plan and full-bus bookings have fixed seats. Without-seat-plan
							// uses ticket-type names as the seat value, so grouping by seat would
							// falsely mark multiple Adult tickets as duplicates.
							$seat_type = WBTM_Global_Function::get_post_info( $bus_id, 'wbtm_seat_type_conf' );
							if ( $seat_type !== 'wbtm_seat_plan' && $booking_mode !== 'full_bus' ) {
								continue;
							}

							$date = gmdate( 'Y-m-d', strtotime( $start_time ) );
							$key  = md5( $booking_mode . '|' . $bus_id . '|' . $date . '|' . strtolower( $seat ) );

							if ( ! isset( $seen[ $key ] ) ) {
								$seen[ $key ] = $id;
								continue;
							}

							$groups++;
							if ( ! $dry_run ) {
								update_post_meta( $id, 'wbtm_order_status', 'failed' );
								update_post_meta( $id, 'wbtm_is_duplicate', 1 );
								update_post_meta(
									$id,
									'wbtm_duplicate_note',
									esc_html__(
										'Disabled as duplicate: this seat was already reserved by an earlier booking.',
										'bus-ticket-booking-with-seat-reservation'
									)
								);
							}
							$marked++;
						}

						$page++;
						wp_reset_postdata();
					} while ( ! empty( $ids ) );
				}

				return compact( 'processed', 'marked', 'groups' );
			}

						public function add_cart_item_data($cart_item_data, $product_id) {

				if (isset($_POST['wbtm_form_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['wbtm_form_nonce'])), 'wbtm_form_nonce')) {
					$linked_id = WBTM_Global_Function::get_post_info($product_id, 'link_wbtm_bus', $product_id);
					$post_id = is_string(get_post_status($linked_id)) ? $linked_id : $product_id;
					if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
						$bp = isset($_POST['wbtm_bp_place']) ? sanitize_text_field(wp_unslash($_POST['wbtm_bp_place'])) : '';
						$dp = isset($_POST['wbtm_dp_place']) ? sanitize_text_field(wp_unslash($_POST['wbtm_dp_place'])) : '';
						$bp_time = isset($_POST['wbtm_bp_time']) ? sanitize_text_field(wp_unslash($_POST['wbtm_bp_time'])) : '';
						$booking_mode = isset($_POST['wbtm_booking_mode']) ? sanitize_key(wp_unslash($_POST['wbtm_booking_mode'])) : '';
						if ($booking_mode === 'full_bus' && !WBTM_Functions::is_full_bus_feature_enabled()) {
							// Fixed by Shahnur — block full bus checkout when Pro addon is unavailable 2026-05-07 01:55 PM
							$booking_mode = 'seat';
						}
						$cabin_mode_enabled = isset($_POST['wbtm_cabin_mode_enabled']) ? sanitize_text_field(wp_unslash($_POST['wbtm_cabin_mode_enabled'])) : 'no';
						$ticket_infos = self::get_cart_ticket_info($post_id);
						$cabin_config = WBTM_Global_Function::get_post_info($post_id, 'wbtm_cabin_config', []);
						// Check if cabin seats are actually selected
						$has_cabin_seats_selected = false;
						if ($cabin_mode_enabled === 'yes' && !empty($cabin_config)) {
							// Check if any cabin has seats selected
							foreach ($cabin_config as $cabin_index => $cabin) {
								if (($cabin['enabled'] ?? 'yes') === 'yes' && ($cabin['rows'] ?? 0) > 0 && ($cabin['cols'] ?? 0) > 0) {
									// Detect a selection on either deck of a double-decker cabin.
									$lower_sel = isset($_POST['wbtm_selected_seat_cabin_' . $cabin_index]) ? sanitize_text_field(wp_unslash($_POST['wbtm_selected_seat_cabin_' . $cabin_index])) : '';
									$upper_sel = isset($_POST['wbtm_selected_seat_cabin_dd_' . $cabin_index]) ? sanitize_text_field(wp_unslash($_POST['wbtm_selected_seat_cabin_dd_' . $cabin_index])) : '';
									if (!empty($lower_sel) || !empty($upper_sel)) {
										$has_cabin_seats_selected = true;
										break;
									}
								}
							}
						}
						// Handle both legacy and cabin-based seat selection
						$seat_price = 0;
						if ($has_cabin_seats_selected) {
                            $ticket_infos = self::get_cart_cabin_seat_info($post_id, $cabin_config);
							$seat_price = self::get_cart_cabin_seat_price($post_id, $ticket_infos, $cabin_config);
						} else {
							$seat_price = self::get_cart_seat_price($ticket_infos);
						}
						// Ensure seat_price is a valid number
						$seat_price = floatval($seat_price);
						if ($seat_price < 0) {
							$seat_price = 0;
						}
						if ($booking_mode === 'full_bus') {
							// Fixed by Shahnur — full bus checkout pricing and discount 2026-05-07 12:01 PM
							$total_seat = (int) WBTM_Global_Function::get_post_info($post_id, 'wbtm_get_total_seat', 0);
							$full_bus_pricing = WBTM_Functions::get_full_bus_pricing($post_id, $bp, $dp, WBTM_Functions::get_requested_price_leg());
							$full_bus_price = sizeof($full_bus_pricing) > 0 ? (float) $full_bus_pricing['final_price'] : 0;
							$ticket_infos = [[
								'ticket_name' => esc_html__('Full Bus', 'bus-ticket-booking-with-seat-reservation'),
								'ticket_type' => 'full_bus',
								'seat_name' => esc_html__('Full Bus', 'bus-ticket-booking-with-seat-reservation'),
								'ticket_price' => $full_bus_price,
								'ticket_qty' => 1,
								'date' => $bp_time,
							]];
							$seat_price = $full_bus_price;
						}
						$ex_service_infos = self::get_cart_extra_service_info($post_id);
						// Passenger/seat count drives per_passenger extra-service
						// pricing. Mirrors the wbtm_seats_qty stored below;
						// before_calculate_totals() re-derives it authoritatively at
						// checkout, so this is only the initial cart figure.
						if ($booking_mode === 'full_bus') {
							$ex_seat_count = self::get_cart_ticket_qty($ticket_infos);
						} elseif ($has_cabin_seats_selected) {
							$ex_seat_count = self::get_cart_cabin_ticket_qty(self::get_cart_cabin_seat_info($post_id, $cabin_config));
						} else {
							$ex_seat_count = self::get_cart_ticket_qty($ticket_infos);
						}
						$ex_seat_count = max(1, intval($ex_seat_count));
						$ex_service_price = self::get_cart_ex_service_price($ex_service_infos, $ex_seat_count);
						// Ensure ex_service_price is a valid number
						$ex_service_price = floatval($ex_service_price);
						if ($ex_service_price < 0) {
							$ex_service_price = 0;
						}
						// Only a pickup / drop-off point configured for this bus at the booked stops is
						// kept (the configured value is stored); anything else the visitor posts is dropped.
						$pickup_point = WBTM_Functions::resolve_point_choice($post_id, $bp, isset($_POST['wbtm_pickup_point']) ? wp_unslash($_POST['wbtm_pickup_point']) : '', $bp_time); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated against the bus's configured points.
						$drop_off_point = WBTM_Functions::resolve_point_choice($post_id, $dp, isset($_POST['wbtm_drop_off_point']) ? wp_unslash($_POST['wbtm_drop_off_point']) : '', $bp_time, true); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated against the bus's configured points.
						$point_surcharge = max(
							0.0,
							(float) apply_filters(
								'wbtm_calculate_point_surcharge',
								0.0,
								$post_id,
								[
									'wbtm_bp_place'       => $bp,
									'wbtm_dp_place'       => $dp,
									'wbtm_pickup_point'   => $pickup_point,
									'wbtm_drop_off_point' => $drop_off_point,
									'wbtm_booking_mode'   => $booking_mode === 'full_bus' ? 'full_bus' : 'seat',
								],
								$ex_seat_count
							)
						);
						$total_price = $seat_price + $ex_service_price + $point_surcharge;
						// Ensure total_price is valid
						$total_price = max(0, floatval($total_price));
						$cart_item_data['wbtm_bus_id'] = $post_id;
						// Starting point/time come from the bus's stored route, not the posted form
						// fields: they label the order and key the seat inventory of the run.
						$trip_origin = WBTM_Functions::resolve_trip_origin($post_id, $bp, $dp, $bp_time, WBTM_Functions::get_requested_price_leg());
						$cart_item_data['wbtm_start_point'] = $trip_origin['start_point'];
						$cart_item_data['wbtm_start_time'] = $trip_origin['start_time'];
						$cart_item_data['wbtm_bp_place'] = $bp;
						$cart_item_data['wbtm_bp_time'] = $bp_time;
						$cart_item_data['wbtm_dp_place'] = $dp;
						$cart_item_data['wbtm_dp_time'] = isset($_POST['wbtm_dp_time']) ? sanitize_text_field(wp_unslash($_POST['wbtm_dp_time'])) : '';
						$cart_item_data['wbtm_price_leg'] = WBTM_Functions::get_requested_price_leg();
						// Journey role (departure vs return) is which tab the customer booked from.
						// It is independent of the fare leg, which can be inverted on bidirectional
						// same-bus-return routes (e.g. a "departure" trip that uses the return fares).
						$journey_type_raw = isset( $_POST['wbtm_journey_type'] ) ? sanitize_text_field( wp_unslash( $_POST['wbtm_journey_type'] ) ) : '';
						$cart_item_data['wbtm_journey_type'] = $journey_type_raw === 'return' ? 'return' : 'departure';
						$cart_item_data['wbtm_booking_mode'] = $booking_mode === 'full_bus' ? 'full_bus' : 'seat';
						$cart_item_data['wbtm_pickup_point'] = $pickup_point;
						$cart_item_data['wbtm_drop_off_point'] = $drop_off_point;
						$cart_item_data['wbtm_point_surcharge'] = $point_surcharge;
						// Handle cabin-specific seat data
						if ($booking_mode === 'full_bus') {
							$cart_item_data['wbtm_seats'] = $ticket_infos;
							$cart_item_data['wbtm_seats_qty'] = self::get_cart_ticket_qty($ticket_infos);
						} elseif ($has_cabin_seats_selected) {
							$cabin_seats = self::get_cart_cabin_seat_info($post_id, $cabin_config);
							$cart_item_data['wbtm_cabin_seats'] = $cabin_seats;
							$cart_item_data['wbtm_cabin_config'] = $cabin_config;
							$cart_item_data['wbtm_seats_qty'] = self::get_cart_cabin_ticket_qty($cabin_seats);
						} else {
							// Legacy seat handling
							$cart_item_data['wbtm_seats'] = $ticket_infos;
							$cart_item_data['wbtm_seats_qty'] = self::get_cart_ticket_qty($ticket_infos);
						}
						$cart_item_data['wbtm_base_price'] = $seat_price;
						$cart_item_data['wbtm_extra_services'] = $ex_service_infos;
						$cart_item_data['wbtm_base_ex_price'] = $ex_service_price;
						$cart_item_data['wbtm_passenger_info'] = apply_filters('wbtm_add_user_info_data', array(), $post_id, $ticket_infos);
						$cart_item_data['wbtm_tp'] = $total_price;
						if ($booking_mode === 'full_bus' && isset($full_bus_pricing) && is_array($full_bus_pricing)) {
							$cart_item_data['wbtm_full_bus_base_price'] = $full_bus_pricing['base_price'];
							$cart_item_data['wbtm_full_bus_discount'] = $full_bus_pricing['discount'];
							$cart_item_data['wbtm_full_bus_seat_count'] = max(1, (int) WBTM_Global_Function::get_post_info($post_id, 'wbtm_get_total_seat', 0));
						}
						$cart_item_data['line_total'] = $total_price;
						$cart_item_data['line_subtotal'] = $total_price;
						$cart_item_data = apply_filters('wbtm_add_cart_item', $cart_item_data, $post_id);
					}
				}
				//echo '<pre>'; print_r($cart_item_data); echo '</pre>'; die();
				return $cart_item_data;
			}

            public static function get_cart_cabin_seat_price($post_id, $ticket_infos, $cabin_config) {
				$total_price = 0;
				if (isset($_POST['wbtm_form_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['wbtm_form_nonce'])), 'wbtm_form_nonce')) {
					$bp = isset($_POST['wbtm_bp_place']) ? sanitize_text_field(wp_unslash($_POST['wbtm_bp_place'])) : '';
					$dp = isset($_POST['wbtm_dp_place']) ? sanitize_text_field(wp_unslash($_POST['wbtm_dp_place'])) : '';
					$journey_date = isset($_POST['wbtm_bp_time']) ? sanitize_text_field(wp_unslash($_POST['wbtm_bp_time'])) : '';
					$price_leg = WBTM_Functions::get_requested_price_leg();
					foreach ($cabin_config as $cabin_index => $cabin) {
						if (($cabin['enabled'] ?? 'yes') !== 'yes')
							continue;
						$price_multiplier = $cabin['price_multiplier'] ?? 1.0;
						$upper_multiplier = isset($cabin['upper_price_multiplier']) ? (float) $cabin['upper_price_multiplier'] : 1.0;
						// Sum both decks of a double-decker cabin (lower + upper), each priced
						// by its own multiplier.
						$deck_keys = [
							'wbtm_selected_seat_cabin_' . $cabin_index    => [ 'type' => 'wbtm_selected_seat_type_cabin_' . $cabin_index, 'mult' => $price_multiplier, 'is_upper' => false ],
							'wbtm_selected_seat_cabin_dd_' . $cabin_index => [ 'type' => 'wbtm_selected_seat_type_cabin_dd_' . $cabin_index, 'mult' => $upper_multiplier, 'is_upper' => true ],
						];
						foreach ($deck_keys as $key_name => $deck_meta) {
							$selected_seats = isset($_POST[$key_name]) ? sanitize_text_field(wp_unslash($_POST[$key_name])) : '';
							if (!$selected_seats) {
								continue;
							}
							$key_name_ = $deck_meta['type'];
							$deck_multiplier = $deck_meta['mult'];
							$seat_names = explode(',', $selected_seats);
							$seat_types = isset($_POST[$key_name_]) ? sanitize_text_field(wp_unslash($_POST[$key_name_])) : '';
							$seat_types = $seat_types ? explode(',', $seat_types) : [];
							foreach ($seat_names as $seat_index => $seat_name) {
								$seat_type = isset($seat_types[$seat_index]) ? $seat_types[$seat_index] : 0;
								$base = WBTM_Functions::get_seat_price($post_id, $bp, $dp, $seat_type, $deck_meta['is_upper'], $price_leg, $seat_name, $cabin_index, $journey_date);
								if ($base === false) {
									// Unknown ticket type: get_cart_cabin_seat_info() refuses the
									// selection, so this seat is never in the cart item — don't price it.
									continue;
								}
								if ($base < 0) {
									$base = 0;
								}
								$total_price += floatval($base) * floatval($deck_multiplier);
							}
						}
					}
				}
				return $total_price;
			}
			public static function get_cart_cabin_seat_info($post_id, $cabin_config) {
				return WBTM_Cart_Helper::get_cart_cabin_seat_info( $post_id, $cabin_config );
			}
			public static function get_cart_cabin_ticket_qty($cabin_seats) {
				return count($cabin_seats);
			}
			public function before_calculate_totals($cart_object) {
				foreach ($cart_object->cart_contents as $key => $value) {
					$post_id = array_key_exists('wbtm_bus_id', $value) ? $value['wbtm_bus_id'] : 0;
					if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
						if (isset($value['wbtm_booking_mode']) && $value['wbtm_booking_mode'] === 'full_bus' && !WBTM_Functions::is_full_bus_feature_enabled()) {
							// Fixed by Shahnur — remove full bus cart item when Pro addon is unavailable 2026-05-07 01:55 PM
							$cart_object->remove_cart_item($key);
							continue;
						}
						// Security: always re-derive the canonical price from the DB
						$bp        = array_key_exists('wbtm_bp_place', $value) ? $value['wbtm_bp_place'] : '';
						$dp        = array_key_exists('wbtm_dp_place', $value) ? $value['wbtm_dp_place'] : '';
						$journey_date = array_key_exists('wbtm_bp_time', $value) ? $value['wbtm_bp_time'] : '';
						$price_leg = array_key_exists('wbtm_price_leg', $value) && $value['wbtm_price_leg'] === 'return' ? 'return' : 'outbound';
						$seat_price = 0;
						if (isset($value['wbtm_booking_mode']) && $value['wbtm_booking_mode'] === 'full_bus') {
							$full_bus_pricing = WBTM_Functions::get_full_bus_pricing($post_id, $bp, $dp, $price_leg);
							$seat_price = sizeof($full_bus_pricing) > 0 ? (float) $full_bus_pricing['final_price'] : 0;
							$full_bus_qty = max(1, (int) WBTM_Global_Function::get_post_info($post_id, 'wbtm_get_total_seat', 0));
							if (isset($cart_object->cart_contents[$key]['wbtm_seats'][0])) {
								$cart_object->cart_contents[$key]['wbtm_seats'][0]['seat_name'] = esc_html__('Full Bus', 'bus-ticket-booking-with-seat-reservation');
								$cart_object->cart_contents[$key]['wbtm_seats'][0]['ticket_price'] = $seat_price;
								$cart_object->cart_contents[$key]['wbtm_seats'][0]['ticket_qty'] = 1;
							}
							if (sizeof($full_bus_pricing) > 0) {
								$cart_object->cart_contents[$key]['wbtm_full_bus_base_price'] = $full_bus_pricing['base_price'];
								$cart_object->cart_contents[$key]['wbtm_full_bus_discount'] = $full_bus_pricing['discount'];
								$cart_object->cart_contents[$key]['wbtm_full_bus_seat_count'] = $full_bus_qty;
							}
						}
						$has_cabin_seats = isset($value['wbtm_cabin_seats']) && is_array($value['wbtm_cabin_seats']) && !empty($value['wbtm_cabin_seats']);
						// Set when a seat's ticket type has no fare on this route (forged
						// type id, or the type was removed after the seat was added), or the
						// seat is not on the bus's seat plan (phantom seat, or plan edited since).
						$has_invalid_seat = false;
						if (isset($value['wbtm_booking_mode']) && $value['wbtm_booking_mode'] === 'full_bus') {
							// Full-bus price is already re-derived from the route price row above.
						} elseif ($has_cabin_seats) {
							$plan_seats = [];
							$cabin_config  = isset($value['wbtm_cabin_config']) && is_array($value['wbtm_cabin_config']) ? $value['wbtm_cabin_config'] : [];
							foreach ($value['wbtm_cabin_seats'] as $idx => $cabin_seat) {
								$seat_type = isset($cabin_seat['seat_type']) ? $cabin_seat['seat_type'] : 0;
								$cabin_index = isset($cabin_seat['cabin_index']) ? $cabin_seat['cabin_index'] : 0;
								$seat_label = isset($cabin_seat['seat_name']) ? $cabin_seat['seat_name'] : '';
								$cabin_is_upper = !empty($cabin_seat['is_upper']) || (isset($cabin_seat['deck']) && $cabin_seat['deck'] === 'upper');
								$price_multiplier = $cabin_is_upper
									? (isset($cabin_config[$cabin_index]['upper_price_multiplier']) ? floatval($cabin_config[$cabin_index]['upper_price_multiplier']) : 1.0)
									: (isset($cabin_config[$cabin_index]['price_multiplier']) ? floatval($cabin_config[$cabin_index]['price_multiplier']) : 1.0);
								$plan_key = $cabin_index . ($cabin_is_upper ? '_dd' : '');
								if (!isset($plan_seats[$plan_key])) {
									$plan_seats[$plan_key] = WBTM_Functions::get_plan_seat_names($post_id, $cabin_is_upper, $cabin_index);
								}
								if (!isset($plan_seats[$plan_key][$seat_label])) {
									$has_invalid_seat = true;
									break;
								}
								$unit = WBTM_Functions::get_seat_price($post_id, $bp, $dp, $seat_type, $cabin_is_upper, $price_leg, $seat_label, $cabin_index, $journey_date);
								if ($unit === false) {
									$has_invalid_seat = true;
									break;
								}
								if ($unit < 0) {
									$unit = 0;
								}
								$canonical_price = floatval($unit) * floatval($price_multiplier);
								$seat_price += $canonical_price;
								$cart_object->cart_contents[$key]['wbtm_cabin_seats'][$idx]['ticket_price'] = $canonical_price;
							}
						} else {
							$legacy_seats = isset($value['wbtm_seats']) && is_array($value['wbtm_seats']) ? $value['wbtm_seats'] : [];
							if (!empty($legacy_seats)) {
								// Seat-plan buses: every named seat must exist on its deck's plan (same
								// condition as WBTM_Cart_Helper::get_cart_ticket_info()'s seat-plan branch;
								// quantity-based rows carry no seat label and are not checked).
								$check_plan = WBTM_Global_Function::get_post_info($post_id, 'wbtm_seat_type_conf') === 'wbtm_seat_plan'
									&& !empty(WBTM_Global_Function::get_post_info($post_id, 'wbtm_bus_seats_info', []))
									&& WBTM_Global_Function::get_post_info($post_id, 'wbtm_seat_rows', 0) > 0
									&& WBTM_Global_Function::get_post_info($post_id, 'wbtm_seat_cols', 0) > 0;
								$plan_seats = $check_plan ? [ WBTM_Functions::get_plan_seat_names($post_id), WBTM_Functions::get_plan_seat_names($post_id, true) ] : [];
								foreach ($legacy_seats as $idx => $seat_info) {
									$seat_type = isset($seat_info['ticket_type']) ? $seat_info['ticket_type'] : 0;
									$seat_label = isset($seat_info['seat_name']) ? $seat_info['seat_name'] : '';
									$is_dd = !empty($seat_info['dd']);
									$qty = isset($seat_info['ticket_qty']) ? max(1, intval($seat_info['ticket_qty'])) : 1;
									if ($check_plan && $seat_label !== '' && !isset($plan_seats[$is_dd ? 1 : 0][$seat_label])) {
										$has_invalid_seat = true;
										break;
									}
									$canonical_unit = WBTM_Functions::get_seat_price($post_id, $bp, $dp, $seat_type, $is_dd, $price_leg, $seat_label, null, $journey_date);
									if ($canonical_unit === false) {
										$has_invalid_seat = true;
										break;
									}
									if ($canonical_unit < 0) {
										$canonical_unit = 0;
									}
									$canonical_unit = floatval($canonical_unit);
									$seat_price += $canonical_unit * $qty;
									$cart_object->cart_contents[$key]['wbtm_seats'][$idx]['ticket_price'] = $canonical_unit;
								}
							}
						}
						if ($has_invalid_seat) {
							// Fail closed: drop the line instead of selling the seat at 0 or
							// selling a seat that does not exist.
							$cart_object->remove_cart_item($key);
							$unpriced_notice = esc_html__('A ticket in your cart is no longer available for this trip and was removed. Please select your seats again.', 'bus-ticket-booking-with-seat-reservation');
							if (function_exists('wc_add_notice') && !wc_has_notice($unpriced_notice, 'error')) {
								wc_add_notice($unpriced_notice, 'error');
							}
							continue;
						}
						// Passenger/seat count for per_passenger extra-service pricing.
						// Prefer the cached qty; recount defensively if it is missing.
						$ex_seat_count = isset($value['wbtm_seats_qty']) ? intval($value['wbtm_seats_qty']) : 0;
						if ($ex_seat_count < 1) {
							if ($has_cabin_seats) {
								$ex_seat_count = is_array($value['wbtm_cabin_seats']) ? count($value['wbtm_cabin_seats']) : 1;
							} else {
								$legacy_seats_for_count = isset($value['wbtm_seats']) && is_array($value['wbtm_seats']) ? $value['wbtm_seats'] : [];
								$ex_seat_count = 0;
								foreach ($legacy_seats_for_count as $s) {
									$ex_seat_count += isset($s['ticket_qty']) ? max(1, intval($s['ticket_qty'])) : 1;
								}
							}
						}
						$ex_seat_count = max(1, intval($ex_seat_count));
						// Re-derive extra-service prices from DB
						$ex_service_price = 0;
						$ex_services = isset($value['wbtm_extra_services']) && is_array($value['wbtm_extra_services']) ? $value['wbtm_extra_services'] : [];
						foreach ($ex_services as $idx => $svc) {
							$svc_name = isset($svc['name']) ? $svc['name'] : '';
							$svc_qty  = isset($svc['qty']) ? max(1, intval($svc['qty'])) : 1;
							$canonical_svc_price = WBTM_Functions::get_ex_service_price($post_id, $svc_name);
							if ($canonical_svc_price !== false) {
								// Re-derive the charging mode from the DB (authoritative)
								// so a change in bus settings is reflected at checkout;
								// multiply by the passenger count when per_passenger.
								$svc_charge_type = WBTM_Functions::get_ex_service_charge_type($post_id, $svc_name);
								$svc_multiplier  = ($svc_charge_type === 'per_passenger') ? $ex_seat_count : 1;
								$ex_service_price += floatval($canonical_svc_price) * $svc_qty * $svc_multiplier;
								$cart_object->cart_contents[$key]['wbtm_extra_services'][$idx]['price'] = floatval($canonical_svc_price);
								// Keep the stored charge_type in sync with the DB so the
								// order line item and e-voucher display match the charge.
								$cart_object->cart_contents[$key]['wbtm_extra_services'][$idx]['charge_type'] = $svc_charge_type;
							} else {
								// Service removed from DB — zero out rather than trust stale session data.
								$cart_object->cart_contents[$key]['wbtm_extra_services'][$idx]['price'] = 0;
							}
						}
						$point_surcharge = max(
							0.0,
							(float) apply_filters( 'wbtm_calculate_point_surcharge', 0.0, $post_id, $value, $ex_seat_count )
						);
						$total_price = max(0, floatval($seat_price) + floatval($ex_service_price) + $point_surcharge);
						// Update all cached price fields
						$cart_object->cart_contents[$key]['wbtm_point_surcharge'] = $point_surcharge;
						$cart_object->cart_contents[$key]['wbtm_tp']           = $total_price;
						$cart_object->cart_contents[$key]['wbtm_base_price']   = $seat_price;
						$cart_object->cart_contents[$key]['wbtm_base_ex_price'] = $ex_service_price;
						$cart_object->cart_contents[$key]['line_total']         = $total_price;
						$cart_object->cart_contents[$key]['line_subtotal']      = $total_price;
						// Always set the price on the product object (WooCommerce uses this for display)
						$value['data']->set_price($total_price);
						$value['data']->set_regular_price($total_price);
						$value['data']->set_sale_price($total_price);
						$value['data']->set_sold_individually('yes');
					}
				}
			}
			public function update_order_status($order_id) {
				$force_processing_completed = WBTM_Global_Function::get_settings('wbtm_general_settings', 'make_processing_completed', 'off');
				if ($force_processing_completed == 'on') {
					if (!$order_id) {
						return;
					}
					$order = wc_get_order($order_id);
					if (!$order) {
						return;
					}
					
					// Security: Do not auto-complete offline payments where cash is not yet received
					$offline_gateways = array( 'cod', 'bacs', 'cheque' );
					if ( in_array( $order->get_payment_method(), $offline_gateways ) ) {
						return;
					}
					
					if ('processing' == $order->get_status()) {
						$order->update_status('completed');
					}
				}
			}
			
			public function auto_complete_paid_order($order_id) {
				if (!$order_id) {
					return;
				}
				$auto_complete_setting = WBTM_Global_Function::get_settings('wbtm_general_settings', 'auto_complete_paid_orders', 'off');
				if ($auto_complete_setting == 'on') {
					$order = wc_get_order($order_id);
					if (!$order || $order->has_status('completed')) {
						return;
					}
					
					// Security: Do not auto-complete offline payments where cash is not yet received
					$offline_gateways = array( 'cod', 'bacs', 'cheque' );
					if ( in_array( $order->get_payment_method(), $offline_gateways ) ) {
						return;
					}
					
					$has_bus_ticket = false;
					foreach ($order->get_items() as $item_id => $item) {
						$post_id = wc_get_order_item_meta($item_id, '_wbtm_bus_id');
						if ($post_id && get_post_type($post_id) == WBTM_Functions::get_cpt()) {
							$has_bus_ticket = true;
							break;
						}
					}
					
					if ($has_bus_ticket) {
						$order->update_status('completed');
					}
				}
			}
			
			public function cart_item_thumbnail($thumbnail, $cart_item) {
				$post_id = array_key_exists('wbtm_bus_id', $cart_item) ? $cart_item['wbtm_bus_id'] : 0;
				if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
					$thumbnail = '<div class="bg_image_area" data-href="' . get_the_permalink($post_id) . '"><div data-bg-image="' . WBTM_Global_Function::get_image_url($post_id) . '"></div></div>';
				}
				return $thumbnail;
			}
			public function get_item_data($item_data, $cart_item) {
				$post_id = array_key_exists('wbtm_bus_id', $cart_item) ? $cart_item['wbtm_bus_id'] : 0;
				if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
					ob_start();
					$this->show_cart_item($cart_item, $post_id);
					do_action('wbtm_show_cart_item', $cart_item, $post_id);
					$item_data[] = array('key' => esc_html__('Booking Details ', 'bus-ticket-booking-with-seat-reservation'), 'value' => ob_get_clean());
				}
				return $item_data;
			}
			/*********************/
			public function after_checkout_validation() {
				$cart_items = WC()->cart->get_cart();
				if (sizeof($cart_items) > 0) {
					foreach ($cart_items as $cart_item) {
						$post_id = array_key_exists('wbtm_bus_id', $cart_item) ? $cart_item['wbtm_bus_id'] : 0;
						$start_route = array_key_exists('wbtm_bp_place', $cart_item) ? $cart_item['wbtm_bp_place'] : '';
						$end_route = array_key_exists('wbtm_dp_place', $cart_item) ? $cart_item['wbtm_dp_place'] : '';
						$date = array_key_exists('wbtm_bp_time', $cart_item) ? $cart_item['wbtm_bp_time'] : '';
						$seats_qty = array_key_exists('wbtm_seats_qty', $cart_item) ? $cart_item['wbtm_seats_qty'] : '';
						if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
							if ($date && !WBTM_Functions::is_ticket_sale_open($date, $post_id)) {
								wc_add_notice(esc_html__('Ticket sales for this trip are closed.', 'bus-ticket-booking-with-seat-reservation'), 'error');
								continue;
							}
							$seat_type = WBTM_Global_Function::get_post_info($post_id, 'wbtm_seat_type_conf');
							if (isset($cart_item['wbtm_booking_mode']) && $cart_item['wbtm_booking_mode'] === 'full_bus') {
								$total_seat = class_exists('WBTM_Seat_Configuration') ? WBTM_Seat_Configuration::count_actual_seats($post_id) : (int) WBTM_Global_Function::get_post_info($post_id, 'wbtm_get_total_seat', 0);
								$sold_seat = WBTM_Query::query_total_booked($post_id, $start_route, $end_route, $date);
							$full_bus_seat_count = isset($cart_item['wbtm_full_bus_seat_count']) ? (int) $cart_item['wbtm_full_bus_seat_count'] : 0;
							if ($sold_seat > 0 || $full_bus_seat_count < $total_seat) {
								wc_add_notice(esc_html__("Sorry, this full bus is no longer available.", 'bus-ticket-booking-with-seat-reservation'), 'error');
							}
							} elseif ($seat_type == 'wbtm_seat_plan') {
								$cart_seat_infos = array_key_exists('wbtm_seats', $cart_item) ? $cart_item['wbtm_seats'] : '';
								$cabin_seat_infos = array_key_exists('wbtm_cabin_seats', $cart_item) ? $cart_item['wbtm_cabin_seats'] : '';
								// Check regular seats
								if (is_array($cart_seat_infos) && sizeof($cart_seat_infos) > 0) {
									foreach ($cart_seat_infos as $seat_info) {
										$seat_name = array_key_exists('seat_name', $seat_info) ? $seat_info['seat_name'] : '';
										if ($seat_name && WBTM_Query::query_total_booked($post_id, $start_route, $end_route, $date, '', $seat_name) > 0) {
											wc_add_notice(esc_html__("Sorry, Your Selected seat Already Booked by another user", 'bus-ticket-booking-with-seat-reservation'), 'error');
										}
									}
								}
								// Check cabin seats
								if (is_array($cabin_seat_infos) && sizeof($cabin_seat_infos) > 0) {
									// Enhanced by Shahnur Alam - 2025-10-08
									// Fix cabin seat availability validation - use cabin-specific identifiers
									foreach ($cabin_seat_infos as $seat_info) {
										$seat_name = array_key_exists('seat_name', $seat_info) ? $seat_info['seat_name'] : '';
										$cabin_index = array_key_exists('cabin_index', $seat_info) ? $seat_info['cabin_index'] : '';
										// Create cabin-specific seat identifier to prevent cross-cabin
										// (and cross-deck, for double-decker cabins) conflicts.
										$cabin_seat_identifier = !empty($seat_info['seat_identifier'])
											? $seat_info['seat_identifier']
											: 'cabin_' . $cabin_index . '_' . $seat_name;
										if ($seat_name && WBTM_Query::query_total_booked($post_id, $start_route, $end_route, $date, '', $cabin_seat_identifier) > 0) {
											wc_add_notice(esc_html__("Sorry, Your Selected seat Already Booked by another user", 'bus-ticket-booking-with-seat-reservation'), 'error');
										}
									}
								}
								do_action('wbtm_something');
							} else {
								$total_seat = class_exists('WBTM_Seat_Configuration') ? WBTM_Seat_Configuration::count_actual_seats($post_id) : (int) WBTM_Global_Function::get_post_info($post_id, 'wbtm_get_total_seat', 0);
								$sold_seat = WBTM_Query::query_total_booked($post_id, $start_route, $end_route, $date);
								$available_seat = max(0, $total_seat - $sold_seat);
								if ($available_seat < $seats_qty) {
									wc_add_notice(esc_html__("Sorry, Your Selected ticket Already Booked by another user", 'bus-ticket-booking-with-seat-reservation'), 'error');
								}
							}
						}
					}
				}
			}
			public function checkout_create_order_line_item($item, $cart_item_key, $values) {
				self::populate_bus_order_item($item, $values);
			}
			/** Populate a manual bus line without dispatching unrelated product-type checkout handlers. */
			public static function populate_bus_order_item($item, $values) {
				$post_id = array_key_exists('wbtm_bus_id', $values) ? $values['wbtm_bus_id'] : 0;
				if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
					// echo '<pre>';print_r($item);echo '</pre>';die();
					$passenger_infos = array_key_exists('wbtm_passenger_info', $values) ? $values['wbtm_passenger_info'] : [];
					//==============//
					$bp_place = array_key_exists('wbtm_bp_place', $values) ? $values['wbtm_bp_place'] : '';
					$bp_time = array_key_exists('wbtm_bp_time', $values) ? $values['wbtm_bp_time'] : '';
					// Visible meta is printed by WooCommerce through wp_kses_post(); store it as text.
					$item->add_meta_data(WBTM_Translations::text_bp(), WBTM_Functions::order_meta_text($bp_place . '(' . WBTM_Global_Function::date_format($bp_time, 'full') . ')'));
					//==============//
					$dp_place = array_key_exists('wbtm_dp_place', $values) ? $values['wbtm_dp_place'] : '';
					$dp_time = array_key_exists('wbtm_dp_time', $values) ? $values['wbtm_dp_time'] : '';
					$item->add_meta_data(WBTM_Translations::text_dp(), WBTM_Functions::order_meta_text($dp_place . '(' . WBTM_Global_Function::date_format($dp_time, 'full') . ')'));
					if (isset($values['wbtm_booking_mode']) && $values['wbtm_booking_mode'] === 'full_bus') {
						$item->add_meta_data(esc_html__('Booking Type', 'bus-ticket-booking-with-seat-reservation'), esc_html__('Full Bus', 'bus-ticket-booking-with-seat-reservation'));
						$full_bus_base_price = array_key_exists('wbtm_full_bus_base_price', $values) ? (float) $values['wbtm_full_bus_base_price'] : 0;
						$full_bus_discount = array_key_exists('wbtm_full_bus_discount', $values) ? (float) $values['wbtm_full_bus_discount'] : 0;
						if ($full_bus_base_price > 0) {
							$item->add_meta_data(esc_html__('Full Bus Price', 'bus-ticket-booking-with-seat-reservation'), wc_price($full_bus_base_price));
						}
						$full_bus_seat_count = array_key_exists('wbtm_full_bus_seat_count', $values) ? (int) $values['wbtm_full_bus_seat_count'] : 0;
						if ($full_bus_seat_count > 0) {
							$item->add_meta_data(esc_html__('Full Bus Seats', 'bus-ticket-booking-with-seat-reservation'), $full_bus_seat_count);
						}
						if ($full_bus_discount > 0) {
							$item->add_meta_data(esc_html__('Full Bus Discount', 'bus-ticket-booking-with-seat-reservation'), wc_price($full_bus_discount));
						}
					}
					//==============//
					// Starting point and pickup / drop-off are re-checked against the bus here too, so a
					// cart saved before this check existed (or any other caller) can't store other text.
					$item_price_leg = array_key_exists('wbtm_price_leg', $values) && $values['wbtm_price_leg'] === 'return' ? 'return' : 'outbound';
					$trip_origin = WBTM_Functions::resolve_trip_origin($post_id, $bp_place, $dp_place, $bp_time, $item_price_leg);
					$start_point = $trip_origin['start_point'];
					$start_time = $trip_origin['start_time'];
					if ($bp_place != $start_point) {
						$item->add_meta_data(WBTM_Translations::text_start_point(), WBTM_Functions::order_meta_text($start_point . '(' . WBTM_Global_Function::date_format($start_time, 'full') . ')'));
					}
					//==============//
					$pickup_point = WBTM_Functions::resolve_point_choice($post_id, $bp_place, array_key_exists('wbtm_pickup_point', $values) ? $values['wbtm_pickup_point'] : '', $bp_time);
					if ($pickup_point) {
						$item->add_meta_data(WBTM_Translations::text_pickup_point(), WBTM_Functions::order_meta_text($pickup_point));
					}
					$drop_off_point = WBTM_Functions::resolve_point_choice($post_id, $dp_place, array_key_exists('wbtm_drop_off_point', $values) ? $values['wbtm_drop_off_point'] : '', $bp_time, true);
					if ($drop_off_point) {
						$item->add_meta_data(WBTM_Translations::text_drop_off_point(), WBTM_Functions::order_meta_text($drop_off_point));
					}
					//==============//
					// Enhanced by Shahnur Alam - 2025-10-08
					// Handle both legacy seats and cabin seats for order creation
					$ticket_infos = [];
					$cabin_seats = array_key_exists('wbtm_cabin_seats', $values) ? $values['wbtm_cabin_seats'] : [];
					$legacy_seats = array_key_exists('wbtm_seats', $values) ? $values['wbtm_seats'] : [];
					// Convert cabin seats to ticket info format if cabin seats exist
					if (!empty($cabin_seats)) {
						foreach ($cabin_seats as $cabin_seat) {
							$ticket_infos[] = [
								'ticket_name' => $cabin_seat['ticket_name'] ?? WBTM_Functions::get_ticket_name($cabin_seat['seat_type'] ?? '', $post_id),
								'seat_name' => $cabin_seat['seat_name'] ?? '',
								'ticket_type' => $cabin_seat['seat_type'] ?? 0,
								'ticket_price' => $cabin_seat['ticket_price'] ?? 0,
								'ticket_qty' => 1, // Each cabin seat is quantity 1
								'cabin_name' => $cabin_seat['cabin_name'] ?? '',
								'cabin_index' => $cabin_seat['cabin_index'] ?? 0,
								'is_upper' => ! empty( $cabin_seat['is_upper'] ),
								'seat_identifier' => $cabin_seat['seat_identifier'] ?? WBTM_Functions::cabin_seat_identifier( $cabin_seat['cabin_index'] ?? 0, $cabin_seat['seat_name'] ?? '', ! empty( $cabin_seat['is_upper'] ) ),
								'price_multiplier' => $cabin_seat['price_multiplier'] ?? 1.0
							];
						}
					} else {
						// Use legacy seats if no cabin seats
						$ticket_infos = $legacy_seats;
					}
					$ticket_qty = array_key_exists('wbtm_seats_qty', $values) ? $values['wbtm_seats_qty'] : 0;
					$base_price = array_key_exists('wbtm_base_price', $values) ? $values['wbtm_base_price'] : 0;
					// Seat type is only worth recording when this bus actually offers
					// both kinds; resolved once per item rather than per seat.
					$has_sleeper_layout = class_exists('WBTM_Seat_Configuration') && WBTM_Seat_Configuration::has_sleeper_seats($post_id);
					if (sizeof($ticket_infos) > 0) {
						foreach ($ticket_infos as $ticket_info) {
							$ticket_info = is_array($ticket_info) ? $ticket_info : [];
							$ticket_name_label = $ticket_info['ticket_name'] ?? WBTM_Functions::get_ticket_name($ticket_info['ticket_type'] ?? '', $post_id);
							$item->add_meta_data(WBTM_Translations::text_ticket_type(), $ticket_name_label);
							if (array_key_exists('seat_name', $ticket_info)) {
								$seat_name = $ticket_info['seat_name'];
								// Resolve the layout from the RAW label, before the deck
								// suffix below turns it into something no lookup matches.
								$seat_layout_type = '';
								if ($has_sleeper_layout && class_exists('WBTM_Seat_Configuration')) {
									$layout_lookup_seat = $seat_name;
									if (array_key_exists('cabin_index', $ticket_info)) {
										$layout_lookup_seat = !empty($ticket_info['seat_identifier'])
											? $ticket_info['seat_identifier']
											: WBTM_Functions::cabin_seat_identifier($ticket_info['cabin_index'], $seat_name, !empty($ticket_info['is_upper']));
									}
									$seat_layout_type = WBTM_Seat_Configuration::get_seat_layout_type($post_id, $layout_lookup_seat);
								}
								if (array_key_exists('dd', $ticket_info) && $ticket_info['dd']) {
									$seat_name = $seat_name . '(' . WBTM_Translations::text_upper_deck() . ')';
								}
								$item->add_meta_data(WBTM_Translations::text_seat_name(), $seat_name);
								// Only annotated on buses that actually mix in sleeper
								// berths — labelling every seat "Seater" everywhere else
								// would be noise on orders that have no such choice.
								if ($seat_layout_type !== '') {
									$item->add_meta_data(WBTM_Translations::text_seat_type(), WBTM_Seat_Configuration::seat_layout_label($seat_layout_type));
								}
							}
							$t_qty   = isset($ticket_info['ticket_qty']) ? $ticket_info['ticket_qty'] : 1;
							$t_price = isset($ticket_info['ticket_price']) ? $ticket_info['ticket_price'] : 0;
							$item->add_meta_data(WBTM_Translations::text_qty(), $t_qty);
							$item->add_meta_data(WBTM_Translations::text_price(), ' ( ' . $t_price . ' x ' . $t_qty . ' ) = ' . wc_price($t_price * $t_qty));
						}
						$item->add_meta_data(WBTM_Translations::text_total_qty(), $ticket_qty);
						$item->add_meta_data(WBTM_Translations::text_ticket_sub_total(), wc_price($base_price));
					}
					//==============//
					$extra_service = array_key_exists('wbtm_extra_services', $values) ? $values['wbtm_extra_services'] : [];
					$ex_base_price = array_key_exists('wbtm_base_ex_price', $values) ? $values['wbtm_base_ex_price'] : 0;
					if (sizeof($extra_service) > 0) {
						$item->add_meta_data(WBTM_Translations::text_ex_service(), '');
						foreach ($extra_service as $service) {
							// per_passenger services are multiplied by the passenger
							// count; show that factor in the breakdown so the line items
							// reconcile with the extra-service subtotal.
							$svc_charge_type = $service['charge_type'] ?? 'per_booking';
							$svc_seats       = ($svc_charge_type === 'per_passenger') ? max(1, intval($ticket_qty)) : 1;
							$svc_qty         = isset($service['qty']) ? max(0, intval($service['qty'])) : 0;
							$svc_line_total  = WBTM_Functions::ex_service_line_total($service, $svc_seats);
							$item->add_meta_data(WBTM_Translations::text_name(), $service['name']);
							$item->add_meta_data(WBTM_Translations::text_total_qty(), $service['qty']);
							if ($svc_charge_type === 'per_passenger') {
								$item->add_meta_data(WBTM_Translations::text_price(), ' ( ' . wc_price($service['price']) . ' x ' . $svc_qty . ' x ' . $svc_seats . ' ) = ' . wc_price($svc_line_total));
							} else {
								$item->add_meta_data(WBTM_Translations::text_price(), ' ( ' . wc_price($service['price']) . ' x ' . $svc_qty . ' ) = ' . wc_price($svc_line_total));
							}
						}
						$item->add_meta_data(WBTM_Translations::text_ex_service_sub_total(), $ex_base_price);
					}
					//==============//
					$total_price = array_key_exists('wbtm_tp', $values) ? $values['wbtm_tp'] : [];
					$item->add_meta_data(WBTM_Translations::text_order_total(), wc_price($total_price));
					//==============//
					$item->add_meta_data('_bus_id', $post_id);
					$item->add_meta_data('_wbtm_bus_id', $post_id);
					$item->add_meta_data('_wbtm_ticket_info', $ticket_infos);
					$item->add_meta_data('_wbtm_bp', $bp_place);
					$item->add_meta_data('_wbtm_bp_time', $bp_time);
					$item->add_meta_data('_wbtm_dp', $dp_place);
					$item->add_meta_data('_wbtm_dp_time', $dp_time);
					$item->add_meta_data('_wbtm_booking_mode', isset($values['wbtm_booking_mode']) && $values['wbtm_booking_mode'] === 'full_bus' ? 'full_bus' : 'seat');
					$item->add_meta_data('_wbtm_full_bus_base_price', array_key_exists('wbtm_full_bus_base_price', $values) ? $values['wbtm_full_bus_base_price'] : 0);
					$item->add_meta_data('_wbtm_full_bus_discount', array_key_exists('wbtm_full_bus_discount', $values) ? $values['wbtm_full_bus_discount'] : 0);
					$item->add_meta_data('_wbtm_full_bus_seat_count', array_key_exists('wbtm_full_bus_seat_count', $values) ? (int) $values['wbtm_full_bus_seat_count'] : 0);
					$price_leg = array_key_exists('wbtm_price_leg', $values) && $values['wbtm_price_leg'] === 'return' ? 'return' : 'outbound';
					$item->add_meta_data('_wbtm_price_leg', $price_leg);
					$journey_type = array_key_exists('wbtm_journey_type', $values) && $values['wbtm_journey_type'] === 'return' ? 'return' : 'departure';
					$item->add_meta_data('_wbtm_journey_type', $journey_type);
					$item->add_meta_data('_wbtm_start_point', $start_point);
					$item->add_meta_data('_wbtm_start_time', $start_time);
					$item->add_meta_data('_extra_services', $extra_service);
					$item->add_meta_data('_wbtm_pickup_point', $pickup_point);
					$item->add_meta_data('_wbtm_drop_off_point', $drop_off_point);
					$item->add_meta_data('_wbtm_base_price', $base_price);
					$item->add_meta_data('_wbtm_qty', $ticket_qty);
					$item->add_meta_data('_wbtm_passenger_info', $passenger_infos);
					$item->add_meta_data('_wbtm_tp', $total_price);
					do_action('wbtm_checkout_create_order_line_item', $item, $values);
				}
			}
			public function checkout_order_processed($order_id) {
				if ($order_id) {
					$order = wc_get_order($order_id);
					$order_status = $order->get_status();
					if ($order_status != 'failed') {
						$order_lock_key = 'wbtm_order_processing_' . $order_id;
						if ( get_transient( $order_lock_key ) ) {
							return;
						}
						set_transient( $order_lock_key, 1, MINUTE_IN_SECONDS );
						try {
							$check_attendee = WBTM_Query::query_check_order($order_id)->post_count;
							if ($check_attendee == 0) {
								$locks = [];
								try {
									foreach ( $order->get_items() as $item_id => $item ) {
										$post_id = wc_get_order_item_meta( $item_id, '_wbtm_bus_id' );
										if ( get_post_type( $post_id ) != WBTM_Functions::get_cpt() ) {
											continue;
										}
										$bp           = wc_get_order_item_meta( $item_id, '_wbtm_bp' );
										$dp           = wc_get_order_item_meta( $item_id, '_wbtm_dp' );
										$date         = wc_get_order_item_meta( $item_id, '_wbtm_bp_time' );
										$booking_mode = wc_get_order_item_meta( $item_id, '_wbtm_booking_mode' );
										$ticket_infos = wc_get_order_item_meta( $item_id, '_wbtm_ticket_info' );
										$full_bus_seat_count = (int) wc_get_order_item_meta( $item_id, '_wbtm_full_bus_seat_count' );
										$lock_key = self::get_trip_lock_key( $post_id, $bp, $dp, $date );
										if ( ! isset( $locks[ $lock_key ] ) ) {
											if ( ! self::acquire_trip_lock( $post_id, $bp, $dp, $date, 30 ) ) {
												$failed_message = esc_html__( 'The system is busy. Please try again in a moment.', 'bus-ticket-booking-with-seat-reservation' );
												wc_add_notice( $failed_message, 'error' );
												$order->update_status( 'failed', $failed_message );
												throw new \Exception( $failed_message );
											}
											$locks[ $lock_key ] = [ $post_id, $bp, $dp, $date ];
										}
										$valid = self::validate_bus_availability( $post_id, $bp, $dp, $date, $booking_mode, $ticket_infos, [], $full_bus_seat_count );
										if ( is_wp_error( $valid ) ) {
											$failed_message = $valid->get_error_message();
											wc_add_notice( $failed_message, 'error' );
											$order->update_status( 'failed', $failed_message );
											throw new \Exception( $failed_message );
										}
									}
									foreach ($order->get_items() as $item_id => $item) {
										self::add_billing_data($item_id, $order_id);
									}
									do_action('wbtm_send_mail', $order_id);
								} finally {
									foreach ( $locks as $lock_args ) {
										self::release_trip_lock( $lock_args[0], $lock_args[1], $lock_args[2], $lock_args[3] );
									}
								}
							}
						} finally {
							delete_transient( $order_lock_key );
						}
					}
				}
			}
			public function api_checkout_order_processed($order) {
				$this->checkout_order_processed($order->get_id());
			}
			/*********************/
			public static function add_billing_data($item_id, $order_id) {
				$post_id = wc_get_order_item_meta($item_id, '_wbtm_bus_id');
				if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
					$order = wc_get_order($order_id);
					//$order_meta = get_post_meta($order_id);
					//echo '<pre>';print_r($order_meta);echo '</pre>';
					//echo '<pre>';print_r($order);echo '</pre>';die();
					$order_status = $order->get_status();
					$payment_method = $order->get_payment_method();
					$user_id = $order->get_user_id();
					$billing_name = $order->get_billing_first_name() . ' ' . $order->get_billing_last_name();
					$billing_email = $order->get_billing_email();
					$billing_phone = $order->get_billing_phone();
					$billing_address = $order->get_billing_address_1() . ' ' . $order->get_billing_address_2();
					$now_full = current_time('Y-m-d H:i');
					/********************************/
					$bp = wc_get_order_item_meta($item_id, '_wbtm_bp');
					$bp = $bp ? WBTM_Global_Function::data_sanitize($bp) : '';
					$bp_time = wc_get_order_item_meta($item_id, '_wbtm_bp_time');
					$bp_time = $bp_time ? WBTM_Global_Function::data_sanitize($bp_time) : '';
					/*******************/
					$dp = wc_get_order_item_meta($item_id, '_wbtm_dp');
					$dp = $dp ? WBTM_Global_Function::data_sanitize($dp) : '';
					$dp_time = wc_get_order_item_meta($item_id, '_wbtm_dp_time');
					$dp_time = $dp_time ? WBTM_Global_Function::data_sanitize($dp_time) : '';
					/*******************/
					$start_point = wc_get_order_item_meta($item_id, '_wbtm_start_point');
					$start_time = wc_get_order_item_meta($item_id, '_wbtm_start_time');
					$start_point = $start_point ? WBTM_Global_Function::data_sanitize($start_point) : '';
					$start_time = $start_time ? WBTM_Global_Function::data_sanitize($start_time) : '';
					/*******************/
					$pickup_point = wc_get_order_item_meta($item_id, '_wbtm_pickup_point');
					$pickup_point = $pickup_point ? WBTM_Global_Function::data_sanitize($pickup_point) : '';
					/*******************/
					$drop_off_point = wc_get_order_item_meta($item_id, '_wbtm_drop_off_point');
					$drop_off_point = $drop_off_point ? WBTM_Global_Function::data_sanitize($drop_off_point) : '';
					/*******************/
					$order_total = wc_get_order_item_meta($item_id, '_wbtm_tp');
					$order_total = $order_total ? WBTM_Global_Function::data_sanitize($order_total) : '';
					/*******************/
					$service_info = wc_get_order_item_meta($item_id, '_extra_services');
					$service_info = $service_info ? WBTM_Global_Function::data_sanitize($service_info) : [];
					/*******************/
					$attendee_info = wc_get_order_item_meta($item_id, '_wbtm_passenger_info');
					$attendee_info = $attendee_info ? WBTM_Global_Function::data_sanitize($attendee_info) : [];
					/*******************/
					$ticket_infos = wc_get_order_item_meta($item_id, '_wbtm_ticket_info');
					$ticket_infos = $ticket_infos ? WBTM_Global_Function::data_sanitize($ticket_infos) : [];
					$order_price_leg = wc_get_order_item_meta($item_id, '_wbtm_price_leg', true);
					$journey_leg     = ( $order_price_leg === 'return' ) ? 'return' : 'outbound';
					$order_journey_type = wc_get_order_item_meta($item_id, '_wbtm_journey_type', true);
					$journey_type_value = ( $order_journey_type === 'return' ) ? 'return' : 'departure';
					// Fixed by Shahnur — 2026-10-28: the berth type below is only recorded for
					// buses that offer sleepers. This flag was set in checkout_create_order_line_item()
					// but never here, so it was undefined (a PHP warning on every bus order) and
					// the berth type never reached the booking record.
					$has_sleeper_layout = class_exists('WBTM_Seat_Configuration') && WBTM_Seat_Configuration::has_sleeper_seats($post_id);
					/*************************/
					if (sizeof($ticket_infos) > 0) {
						$count = 0;
						foreach ($ticket_infos as $ticket_info) {
							$ticket_info = is_array($ticket_info) ? $ticket_info : [];
							$t_name = isset($ticket_info['ticket_name']) ? $ticket_info['ticket_name'] : WBTM_Functions::get_ticket_name(isset($ticket_info['ticket_type']) ? $ticket_info['ticket_type'] : '', $post_id);
							$t_seat = array_key_exists('seat_name', $ticket_info) && $ticket_info['seat_name'] ? $ticket_info['seat_name'] : $t_name;
							// One seat record per seat charged: before_calculate_totals() prices max( 1, qty ).
							$qty = isset($ticket_info['ticket_qty']) ? max(1, (int) $ticket_info['ticket_qty']) : 1;
							for ($key = 0; $key < $qty; $key++) {
								$data['wbtm_order_id'] = $order_id;
								$data['wbtm_bus_id'] = $post_id;
								$data['wbtm_user_id'] = $user_id;
								$data['wbtm_item_id'] = $item_id;
								$data['wbtm_tp'] = $order_total;
								$data['wbtm_boarding_point'] = $bp;
								$data['wbtm_boarding_time'] = $bp_time;
								$data['wbtm_dropping_point'] = $dp;
								$data['wbtm_dropping_time'] = $dp_time;
								$data['wbtm_bus_start_point'] = $start_point;
								$data['wbtm_start_time'] = $start_time;
								$data['wbtm_booking_date'] = $now_full;
								$data['wbtm_pickup_point'] = $pickup_point;
								$data['wbtm_drop_off_point'] = $drop_off_point;
								$data['wbtm_ticket'] = $t_name;
								$data['wbtm_seat'] = $t_seat;
								$is_full_bus_booking = isset($ticket_info['ticket_type']) && $ticket_info['ticket_type'] === 'full_bus';
								// Enhanced by Shahnur Alam - 2025-10-08
								// Save cabin information for cabin/coach bookings to display in passenger list
								// Fix cabin seat storage: use cabin-specific seat identifier for proper availability tracking
								if (array_key_exists('cabin_name', $ticket_info) && array_key_exists('cabin_index', $ticket_info)) {
									// Preserve the deck (lower/upper) so the passenger list,
									// PDF, email and exports can show it for double-decker cabins.
									$cabin_is_upper = !empty($ticket_info['is_upper']);
									$data['wbtm_cabin_info'] = [
										'cabin_name' => $ticket_info['cabin_name'],
										'cabin_index' => $ticket_info['cabin_index'],
										'deck' => $cabin_is_upper ? 'upper' : 'lower',
										'is_upper' => $cabin_is_upper,
										'price_multiplier' => $ticket_info['price_multiplier'] ?? 1.0
									];
									// Store the deck-scoped seat identifier to prevent cross-cabin
									// AND cross-deck conflicts (availability tracking keys on this).
									$data['wbtm_seat'] = !empty($ticket_info['seat_identifier'])
										? $ticket_info['seat_identifier']
										: WBTM_Functions::cabin_seat_identifier($ticket_info['cabin_index'], (isset($ticket_info['seat_name']) ? $ticket_info['seat_name'] : $t_seat), $cabin_is_upper);
								} else {
									// Fixed by Shahnur — full bus booking rows without seat_name warning 2026-05-07 12:55 PM
									// Legacy seat storage for non-cabin bookings
									$data['wbtm_seat'] = $t_seat;
								}
								// Record the berth type on the booking itself so the ticket
								// PDF, passenger list and exports can show it without having
								// to re-derive it from the bus layout — and so it survives a
								// later edit to that layout. Written only for buses that
								// actually offer sleepers, and never for a full-bus booking,
								// which covers every seat rather than one berth.
								unset($data['wbtm_seat_layout']);
								if ($has_sleeper_layout && !$is_full_bus_booking && class_exists('WBTM_Seat_Configuration')) {
									$data['wbtm_seat_layout'] = WBTM_Seat_Configuration::get_seat_layout_type($post_id, $data['wbtm_seat']);
								}
								$data['wbtm_bus_fare'] = isset($ticket_info['ticket_price']) ? $ticket_info['ticket_price'] : 0;
								if ($is_full_bus_booking) {
									$data['wbtm_booking_mode'] = 'full_bus';
									$data['wbtm_full_bus_base_price'] = wc_get_order_item_meta($item_id, '_wbtm_full_bus_base_price', true);
									$data['wbtm_full_bus_discount'] = wc_get_order_item_meta($item_id, '_wbtm_full_bus_discount', true);
									$data['wbtm_full_bus_seat_count'] = wc_get_order_item_meta($item_id, '_wbtm_full_bus_seat_count', true);
								}
								$data['wbtm_ticket_status'] = 1;
								$data['wbtm_order_status'] = $order_status;
								$data['wbtm_attendee_info'] = array_key_exists($count, $attendee_info) ? $attendee_info[$count] : [];
								$data['wbtm_billing_type'] = $payment_method;
								$data['wbtm_extra_services'] = $service_info;
								$data['wbtm_user_name'] = $billing_name;
								$data['wbtm_user_email'] = $billing_email;
								$data['wbtm_user_phone'] = $billing_phone;
								$data['wbtm_user_address'] = $billing_address;
								$data['wbtm_price_leg']    = $journey_leg;
								$data['wbtm_journey_type'] = $journey_type_value;
								$booking_data = apply_filters('wbtm_add_booking_data', $data, $post_id, $count);
								self::add_cpt_data('wbtm_bus_booking', $billing_name, $booking_data);
								$count++;
							}
						}
						// Booking records now block the seats — release the customer's
						// temporary seat holds for them (WBTM_Seat_Hold).
						if (class_exists('WBTM_Seat_Hold')) {
							WBTM_Seat_Hold::release_booked_seats($post_id, $bp_time, $ticket_infos);
						}
						if (class_exists('Wbtm_Woocommerce_bus_Pro')) {
							// Get seat type configuration
							$seat_type = WBTM_Global_Function::get_post_info($post_id, 'wbtm_seat_type_conf');
							$total_seat_count = 0;
							if ($seat_type === 'wbtm_seat_plan') {
								// Get raw seat info from database
								$raw_seat_info = get_post_meta($post_id, 'wbtm_bus_seats_info', true);
								$seat_infos = $seat_infos ?? WBTM_Global_Function::get_post_info($post_id, 'wbtm_bus_seats_info', []);
								if (is_array($seat_infos)) {
									foreach ($seat_infos as $row_index => $seats) {
										if (is_array($seats)) {
											foreach ($seats as $seat_index => $seat) {
												if (!empty($seat)) {
													$total_seat_count++;
												}
											}
										}
									}
								}
							} else if ($seat_type === 'wbtm_without_seat_plan') {
								$total_seat_count = WBTM_Global_Function::get_post_info($post_id, 'wbtm_get_total_seat', 0);
							}
							$minimum_seat_treshold = WBTM_Global_Function::get_settings('wbtm_email_settings', 'minimum_seat_treshold');
							$minimum_seat_treshold_email_content = WBTM_Global_Function::get_settings('wbtm_email_settings', 'seat_treshold_email_content');
							$seat_booked = WBTM_Query::query_seat_booked($post_id, $start_point, $dp, $start_time);
							$seat_left = $total_seat_count - count($seat_booked);
							$seat_left = $seat_left - $count;
							if ($minimum_seat_treshold != -1 && $minimum_seat_treshold >= $seat_left) {
								$minimum_seat_treshold_email_content = str_replace(
									array('{bus_name}', '{journey_date}', '{seats_left}'),
									array($bus_name, $start_time, max(0, (int) $seat_left)),
									(string) $minimum_seat_treshold_email_content
								);
								$notification_receiver_email = WBTM_Global_Function::get_settings('wbtm_email_settings', 'pdf_admin_notification_email');
								if (!$notification_receiver_email || !is_email($notification_receiver_email)) {
									$notification_receiver_email = get_option('admin_email');
								}
								$formatted_date = str_replace([' ', ':'], '', $start_time);
								$bus_unique_string = $formatted_date . $bus_name_short;
								$email_sent = get_option($bus_unique_string);
								if ($email_sent !== 'yes' && is_email($notification_receiver_email)) {
									$treshold_headers = array('Content-Type: text/html; charset=UTF-8');
									$treshold_subject = esc_html__('Bus Minimum Seat Threshold', 'bus-ticket-booking-with-seat-reservation');
									$email_result = wp_mail($notification_receiver_email, $treshold_subject, nl2br($minimum_seat_treshold_email_content), $treshold_headers);
									if ($email_result) {
										$update_result = update_option($bus_unique_string, 'yes');
									}
								}
							}
						}
					}
					/*******************/
					if (sizeof($service_info) > 0) {
						$ex_data['wbtm_bus_id'] = $post_id;
						$ex_data['wbtm_item_id'] = $item_id;
						$ex_data['wbtm_boarding_time'] = $bp_time;
						$ex_data['wbtm_start_time'] = $start_time;
						$ex_data['wbtm_order_id'] = $order_id;
						$ex_data['wbtm_order_status'] = $order_status;
						$ex_data['wbtm_user_id'] = $user_id;
						$ex_data['wbtm_extra_services'] = $service_info;
						self::add_cpt_data('wbtm_service_booking', $billing_name, $ex_data);
					}
				}
			}
			/*********************/
			public function maybe_redirect_to_checkout($url) {
				// Check if the redirect setting is enabled
				$redirect_enabled = WBTM_Global_Function::get_settings('wbtm_general_settings', 'checkout_redirect_after_booking', 'off');
				if ($redirect_enabled === 'on') {
					// Check if the last added item is a bus booking
					$cart_items = WC()->cart->get_cart();
					if (!empty($cart_items)) {
						$last_item = end($cart_items);
						$post_id = array_key_exists('wbtm_bus_id', $last_item) ? $last_item['wbtm_bus_id'] : 0;
						if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
							// Redirect to checkout page
							return wc_get_checkout_url();
						}
					}
				}
				return $url;
			}
			/*********************/
			public function maybe_set_redirect_flag($cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data) {
				// Check if the redirect setting is enabled
				$redirect_enabled = WBTM_Global_Function::get_settings('wbtm_general_settings', 'checkout_redirect_after_booking', 'off');
				if ($redirect_enabled === 'on') {
					// Check if this is a bus booking
					$linked_id = WBTM_Global_Function::get_post_info($product_id, 'link_wbtm_bus', $product_id);
					$post_id = is_string(get_post_status($linked_id)) ? $linked_id : $product_id;
					if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
						// Set a flag to indicate we should redirect
						WC()->session->set('wbtm_redirect_to_checkout', true);
					}
				}
			}
			/*********************/
			public function add_checkout_redirect_script() {
				// Only add script if redirect is enabled and we're on a bus booking page
				$redirect_enabled = WBTM_Global_Function::get_settings('wbtm_general_settings', 'checkout_redirect_after_booking', 'off');
				if ($redirect_enabled === 'on' && (is_singular(WBTM_Functions::get_cpt()) || (WC()->session && WC()->session->get('wbtm_redirect_to_checkout')))) {
					// Clear the flag if it exists
					if (WC()->session && WC()->session->get('wbtm_redirect_to_checkout')) {
						WC()->session->set('wbtm_redirect_to_checkout', false);
					}
					// Add script to redirect to checkout after bus booking
					?>
                    <script type="text/javascript">
                        jQuery(document).ready(function ($) {
                            // Handle bus booking form submission
                            $(document).on('submit', 'form[name="wbtm_bus_booking_form"]', function (e) {
                                var form = $(this);
                                var button = form.find('button[type="submit"]');
                                // Check if this is an add-to-cart submission
                                if (button.attr('name') === 'add-to-cart' && button.attr('value')) {
                                    // Use a flag to track if we should redirect
                                    window.wbtm_should_redirect = true;
                                }
                            });
                            // Listen for WooCommerce add to cart events
                            $(document.body).on('added_to_cart', function (event, fragments, cart_hash, button) {
                                if (window.wbtm_should_redirect) {
                                    // Redirect to checkout immediately (no notice to remove)
                                    window.location.href = '<?php echo esc_url(wc_get_checkout_url()); ?>';
                                }
                            });
                        });
                    </script>
					<?php
				}
			}
			/*********************/
			public function maybe_remove_add_to_cart_message($message, $products, $show_qty) {
				// Check if redirect is enabled
				$redirect_enabled = WBTM_Global_Function::get_settings('wbtm_general_settings', 'checkout_redirect_after_booking', 'off');
				if ($redirect_enabled === 'on') {
					// Check if any of the added products are bus bookings
					foreach ($products as $product_id => $qty) {
						$linked_id = WBTM_Global_Function::get_post_info($product_id, 'link_wbtm_bus', $product_id);
						$post_id = is_string(get_post_status($linked_id)) ? $linked_id : $product_id;
						if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
							// This is a bus booking, don't show the message
							return '';
						}
					}
				}
				return $message;
			}
			/*********************/
			public function order_status_changed($order_id) {
				$order = wc_get_order($order_id);
				if (!$order) {
					return;
				}
				$order_status = $order->get_status();
				// Only act on the statuses this plugin handles. This is an order-level
				// check, so evaluate it once instead of re-checking it per line item.
				if (!$order->has_status(array('processing', 'pending', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed', 'requested'))) {
					return;
				}
				$representative_bus_id = 0;
				// Per-bus attendee / service-booking status sync must run for EVERY bus
				// line item, so this stays inside the loop.
				foreach ($order->get_items() as $item_id => $item_values) {
					$post_id = wc_get_order_item_meta($item_id, '_wbtm_bus_id');
					if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
						$this->wc_order_status_change($order_status, $post_id, $order_id);
						if (!$representative_bus_id) {
							$representative_bus_id = (int) $post_id;
						}
					}
				}
				// Fire the status-change action ONCE per order, not once per line item.
				// Every listener (PDF-ticket email, marketplace commission, booked-seat
				// cache flush) is order-scoped, so dispatching inside the loop above made
				// an order with N bus line items send N identical confirmation emails.
				if ($representative_bus_id) {
					do_action('wbtm_order_status_change', $order_status, $representative_bus_id, $order_id);
				}
			}
			/**
			 * Release seats when an unpaid/active WooCommerce order is trashed directly.
			 *
			 * @param int $order_id Order post ID.
			 */
			public function on_order_trashed($order_id) {
				$order = wc_get_order($order_id);
				if (!$order) {
					return;
				}
				$representative_bus_id = 0;
				foreach ($order->get_items() as $item_id => $item_values) {
					$post_id = wc_get_order_item_meta($item_id, '_wbtm_bus_id');
					if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
						$this->wc_order_status_change('cancelled', $post_id, $order_id);
						if (!$representative_bus_id) {
							$representative_bus_id = (int) $post_id;
						}
					}
				}
				if ($representative_bus_id) {
					do_action('wbtm_order_status_change', 'cancelled', $representative_bus_id, $order_id);
				}
			}
			/**
			 * Release seats when a WooCommerce partial/full refund is created for specific line items.
			 */
			public function on_order_refunded($order_id, $refund_id) {
				$refund = wc_get_order($refund_id);
				if (!$refund) {
					return;
				}
				foreach ($refund->get_items() as $refund_item) {
					$orig_item_id = (int) $refund_item->get_meta('_refunded_item_id');
					if (!$orig_item_id) {
						continue;
					}
					$bookings = get_posts(array(
						'post_type'      => 'wbtm_bus_booking',
						'post_status'    => 'any',
						'posts_per_page' => -1,
						'fields'         => 'ids',
						'meta_query'     => array(
							'relation' => 'AND',
							array('key' => 'wbtm_order_id', 'value' => $order_id, 'compare' => '='),
							array('key' => 'wbtm_item_id', 'value' => $orig_item_id, 'compare' => '='),
						),
					));
					foreach ($bookings as $bid) {
						update_post_meta($bid, 'wbtm_order_status', 'refunded');
						update_post_meta($bid, '_wbtm_removed', 1);
					}
				}
			}
			public function wc_order_status_change($order_status, $post_id, $order_id) {
				$args = array(
					'post_type' => 'wbtm_bus_booking',
					'posts_per_page' => -1,
					'meta_query' => array(
						'relation' => 'AND',
						array(
							array(
								'key' => 'wbtm_bus_id',
								'value' => $post_id,
								'compare' => '='
							),
							array(
								'key' => 'wbtm_order_id',
								'value' => $order_id,
								'compare' => '='
							)
						)
					)
				);
				$loop = new WP_Query($args);
				foreach ($loop->posts as $user) {
					$user_id = $user->ID;
					if (get_post_meta($user_id, '_wbtm_removed', true)) {
						continue;
					}
					update_post_meta($user_id, 'wbtm_order_status', WBTM_Cart_Helper::synced_booking_status($user_id, $order_status));
				}
				$ex_args = array(
					'post_type' => 'wbtm_service_booking',
					'posts_per_page' => -1,
					'meta_query' => array(
						'relation' => 'AND',
						array(
							array(
								'key' => 'wbtm_bus_id',
								'value' => $post_id,
								'compare' => '='
							),
							array(
								'key' => 'wbtm_order_id',
								'value' => $order_id,
								'compare' => '='
							)
						)
					)
				);
				$ex_loop = new WP_Query($ex_args);
				foreach ($ex_loop->posts as $user) {
					$user_id = $user->ID;
					update_post_meta($user_id, 'wbtm_order_status', $order_status);
				}
			}
			/*********************/
			public static function get_cart_seat_price($ticket_infos = []) {
				$total_price = 0;
				if (sizeof($ticket_infos) > 0) {
					foreach ($ticket_infos as $index => $ticket_info) {
						$ticket_price = isset($ticket_info['ticket_price']) ? floatval($ticket_info['ticket_price']) : 0;
						// At least one, like before_calculate_totals() and the order's seat records.
						$ticket_qty = isset($ticket_info['ticket_qty']) ? max(1, intval($ticket_info['ticket_qty'])) : 1;
						// Handle false values from get_seat_price function
						if ($ticket_price === false || $ticket_price < 0) {
							$ticket_price = 0;
						}
						$item_total = $ticket_price * $ticket_qty;
						$total_price = $total_price + $item_total;
					}
				}
				$final_price = max(0, floatval($total_price));
				return $final_price;
			}
			public static function get_cart_ticket_qty($ticket_infos = []) {
				$total_qty = 0;
				if (sizeof($ticket_infos) > 0) {
					foreach ($ticket_infos as $ticket_info) {
						$total_qty = $total_qty + (isset($ticket_info['ticket_qty']) ? max(1, intval($ticket_info['ticket_qty'])) : 1);
					}
				}
				return max(0, $total_qty);
			}
			public static function get_cart_ex_service_price($ex_service_infos = [], $seat_count = 1) {
				$total_price = 0;
				if (sizeof($ex_service_infos) > 0) {
					foreach ($ex_service_infos as $ticket_info) {
						// per_booking: price × qty; per_passenger: price × qty × seats.
						// Services without a charge_type default to per_booking, so the
						// legacy once-per-booking total is unchanged.
						$total_price += WBTM_Functions::ex_service_line_total($ticket_info, $seat_count);
					}
				}
				return max(0, $total_price);
			}
			public static function get_cart_ticket_info($post_id) {
				return WBTM_Cart_Helper::get_cart_ticket_info( $post_id );
			}
			public static function get_cart_extra_service_info($post_id): array {
				return WBTM_Cart_Helper::get_cart_extra_service_info( $post_id );
			}
			/*********************/
			public function show_cart_item($cart_item, $post_id) {
				?>
                <div class="wbtm_style">
					<?php do_action('wbtm_before_cart_item_display', $cart_item, $post_id); ?>
					<?php $this->show_cart_route_details($cart_item); ?>
					<?php $this->show_cart_ticket_information($cart_item); ?>
					<?php $this->show_cart_ex_service($cart_item); ?>
					<?php do_action('wbtm_after_cart_item_display', $cart_item, $post_id); ?>
                </div>
				<?php
			}
			/**
			 * Whether the cart currently holds an explicit return-leg ticket.
			 */
			public static function cart_has_return_leg() {
				if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
					return false;
				}
				foreach ( WC()->cart->get_cart() as $ci ) {
					if ( ( $ci['wbtm_journey_type'] ?? '' ) === 'return' ) {
						return true;
					}
				}
				return false;
			}
			/**
			 * Journey badge (Outbound / Return) for a cart line on a round trip. Returns ''
			 * for a one-way cart so single trips stay uncluttered. Mirrors the ticket/PDF badge.
			 */
			public static function cart_journey_badge_html( $cart_item ) {
				$journey_type = $cart_item['wbtm_journey_type'] ?? '';
				if ( $journey_type === 'return' ) {
					$kind = 'return';
				} elseif ( $journey_type === 'departure' && self::cart_has_return_leg() ) {
					$kind = 'outbound';
				} else {
					return '';
				}
				$map = [
					'return'   => [ esc_html__( 'Return', 'bus-ticket-booking-with-seat-reservation' ), '#2271b1' ],
					'outbound' => [ esc_html__( 'Outbound', 'bus-ticket-booking-with-seat-reservation' ), '#2e7d32' ],
				];
				list( $label, $color ) = $map[ $kind ];
				return '<span class="wbtm-journey-leg-badge wbtm-journey-leg-' . esc_attr( $kind ) . '" style="display:inline-block;margin:0 0 6px 0;background:' . esc_attr( $color ) . ';color:#fff;padding:3px 10px;border-radius:4px;font-size:11px;font-weight:600;letter-spacing:0.04em;text-transform:uppercase;line-height:1.3;">' . $label . '</span>';
			}
			public function show_cart_route_details($cart_item) {
				echo wp_kses_post( self::cart_journey_badge_html( $cart_item ) );
				$bp = array_key_exists('wbtm_bp_place', $cart_item) ? $cart_item['wbtm_bp_place'] : '';
				$bp_time = array_key_exists('wbtm_bp_time', $cart_item) ? $cart_item['wbtm_bp_time'] : '';
				$dp = array_key_exists('wbtm_dp_place', $cart_item) ? $cart_item['wbtm_dp_place'] : '';
				$dp_time = array_key_exists('wbtm_dp_time', $cart_item) ? $cart_item['wbtm_dp_time'] : '';
				$start_point = array_key_exists('wbtm_start_point', $cart_item) ? $cart_item['wbtm_start_point'] : '';
				$start_time = array_key_exists('wbtm_start_time', $cart_item) ? $cart_item['wbtm_start_time'] : '';
				$pickup_point = array_key_exists('wbtm_pickup_point', $cart_item) ? $cart_item['wbtm_pickup_point'] : '';
				$drop_off_point = array_key_exists('wbtm_drop_off_point', $cart_item) ? $cart_item['wbtm_drop_off_point'] : '';
				?>
                <div class="dLayout_xs">
                    <ul class="cart_list">
                        <li>
                            <span class="fas fa-map-marker-alt"></span>
                            <h6 class="_mR_xs"><?php echo esc_attr(WBTM_Translations::text_bp()); ?> :</h6>
                            <span><?php echo esc_html($bp) . ' ' . esc_html($bp_time ? ' (' . WBTM_Global_Function::date_format($bp_time, 'full') . ' )' : ''); ?></span>
                        </li>
                        <li>
                            <span class="fas fa-map-marker-alt"></span>
                            <h6 class="_mR_xs"><?php echo esc_attr(WBTM_Translations::text_dp()); ?> :</h6>
                            <span><?php echo esc_html($dp) . ' ' . esc_html($dp_time ? ' (' . WBTM_Global_Function::date_format($dp_time, 'full') . ' )' : ''); ?></span>
                        </li>
						<?php if ($start_point != $bp) { ?>
                            <li>
                                <span class="fas fa-map-marker-alt"></span>
                                <h6 class="_mR_xs"><?php echo esc_attr(WBTM_Translations::text_start_point()); ?> :</h6>
                                <span><?php echo esc_html($start_point) . ' ' . esc_html($start_time ? ' (' . WBTM_Global_Function::date_format($start_time, 'full') . ' )' : ''); ?></span>
                            </li>
						<?php } ?>
						<?php if ($pickup_point) { ?>
                            <li>
                                <span class="fas fa-map-marker-alt"></span>
                                <h6 class="_mR_xs"><?php echo esc_attr(WBTM_Translations::text_pickup_point()); ?> :</h6>
                                <span><?php echo esc_html($pickup_point); ?></span>
                            </li>
						<?php } ?>
						<?php if ($drop_off_point) { ?>
                            <li>
                                <span class="fas fa-map-marker-alt"></span>
                                <h6 class="_mR_xs"><?php echo esc_attr(WBTM_Translations::text_drop_off_point()); ?> :</h6>
                                <span><?php echo esc_html($drop_off_point); ?></span>
                            </li>
						<?php } ?>
                    </ul>
                </div>
				<?php
			}
			public function show_cart_ticket_information($cart_item) {
				$wbtm_seats = array_key_exists('wbtm_seats', $cart_item) ? $cart_item['wbtm_seats'] : [];
				$cabin_seats = array_key_exists('wbtm_cabin_seats', $cart_item) ? $cart_item['wbtm_cabin_seats'] : [];
				$base_price = array_key_exists('wbtm_base_price', $cart_item) ? $cart_item['wbtm_base_price'] : '';
				if (isset($cart_item['wbtm_booking_mode']) && $cart_item['wbtm_booking_mode'] === 'full_bus') { ?>
                    <h5 class="_mB_xs"><?php esc_html_e('Ticket Information', 'bus-ticket-booking-with-seat-reservation'); ?></h5>
                    <div class="dLayout_xs">
                        <ul class="cart_list">
                            <li>
                                <h6 class="_mR_xs"><?php echo esc_attr(WBTM_Translations::text_ticket_type()); ?> :</h6>
                                <span><?php esc_html_e('Full Bus', 'bus-ticket-booking-with-seat-reservation'); ?></span>
                            </li>
							<li>
								<h6 class="_mR_xs"><?php echo esc_attr(WBTM_Translations::text_qty()); ?> :</h6>
								<span><?php echo esc_html(array_key_exists('wbtm_seats_qty', $cart_item) ? $cart_item['wbtm_seats_qty'] : 1); ?></span>
							</li>
							<?php if (!empty($cart_item['wbtm_full_bus_seat_count'])) { ?>
                                <li>
                                    <h6 class="_mR_xs"><?php esc_html_e('Seats Covered', 'bus-ticket-booking-with-seat-reservation'); ?> :</h6>
                                    <span><?php echo esc_html($cart_item['wbtm_full_bus_seat_count']); ?></span>
                                </li>
							<?php } ?>
                            <li>
                                <h6 class="_mR_xs"><?php echo esc_attr(WBTM_Translations::text_price()); ?> :</h6>
                                <span><?php echo wp_kses_post(wc_price($base_price)); ?></span>
                            </li>
							<?php if (!empty($cart_item['wbtm_full_bus_discount'])) { ?>
                                <li>
                                    <h6 class="_mR_xs"><?php esc_html_e('Discount', 'bus-ticket-booking-with-seat-reservation'); ?> :</h6>
                                    <span><?php echo wp_kses_post(wc_price($cart_item['wbtm_full_bus_discount'])); ?></span>
                                </li>
							<?php } ?>
                        </ul>
                    </div>
					<?php
					return;
				}
				$ticket_count = 0;
				$tic_key = 0;
				// Handle both regular seats and cabin seats
				$seats_to_display = [];
				if (is_array($wbtm_seats) && !empty($wbtm_seats)) {
					$seats_to_display = $wbtm_seats;
				} elseif (is_array($cabin_seats) && !empty($cabin_seats)) {
					$seats_to_display = $cabin_seats;
				}
				$calculated_total = 0;
				if (sizeof($seats_to_display) > 0) { ?>
                    <h5 class="_mB_xs"><?php esc_html_e('Ticket Information', 'bus-ticket-booking-with-seat-reservation'); ?></h5>
                    <div class="dLayout_xs">
                        <ul class="cart_list">
							<?php foreach ($seats_to_display as $key => $wbtm_seat) {
								// Handle different seat data structures
								$is_cabin_seat = isset($wbtm_seat['cabin_name']);
								$ticket_name = $wbtm_seat['ticket_name'] ?? $wbtm_seat['cabin_name'] ?? '';
								$seat_name = $wbtm_seat['seat_name'] ?? '';
								$seat_type = $wbtm_seat['seat_type'] ?? 0;
								$post_id = array_key_exists('wbtm_bus_id', $cart_item) ? $cart_item['wbtm_bus_id'] : 0;
								$ticket_price = $wbtm_seat['ticket_price'] ?? $wbtm_seat['price'] ?? 0;
								$qty = isset($wbtm_seat['ticket_qty']) ? max(1, intval($wbtm_seat['ticket_qty'])) : 1;
								// Cabin seats are always single-quantity entries.
								if ($is_cabin_seat) {
									$qty = 1;
								}
								// Calculate total for all seats
								$calculated_total += $ticket_price * $qty;
								if ($ticket_count > 0) { ?>
                                    <li>
                                        <div class="_divider"></div>
                                    </li>
								<?php } ?>
                                <li>
                                    <h6 class="_mR_xs"><?php echo esc_attr(WBTM_Translations::text_ticket_type()); ?> :</h6>
                                    <span><?php echo esc_html($ticket_name ?: WBTM_Functions::get_ticket_name($seat_type, $post_id)); ?></span>
                                </li>
								<?php if ($seat_name) { ?>
                                    <li>
                                        <h6 class="_mR_xs"><?php echo esc_attr(WBTM_Translations::text_seat_name()); ?> :</h6>
                                        <span><?php echo esc_html($seat_name); ?></span>
                                    </li>
								<?php } ?>
                                <li>
                                    <h6 class="_mR_xs"><?php echo esc_attr(WBTM_Translations::text_qty()); ?> :</h6>
                                    <span><?php echo esc_html($qty); ?></span>
                                </li>
                                <li>
                                    <h6 class="_mR_xs"><?php echo esc_attr(WBTM_Translations::text_price()); ?> :</h6>
                                    <span><?php echo ' ( ' . wp_kses_post(wc_price($ticket_price)) . ' x ' . esc_attr($qty) . ' ) = ' . wp_kses_post(wc_price(($ticket_price * $qty))); ?></span>
                                </li>
								<?php
								if ($qty > 1) {
									for ($i = 0; $i < $qty; $i++) {
										?>
                                        <div class="_divider"></div><?php
										do_action('wbtm_add_after_cart_ticket_info', $cart_item, $tic_key);
										$tic_key++;
									}
								} else {
									// Fixed by Shahnur Alam: Use $tic_key instead of $key to maintain proper passenger indexing
									do_action('wbtm_add_after_cart_ticket_info', $cart_item, $tic_key);
									$tic_key++; // Fixed by Shahnur Alam: Increment $tic_key for consistency
								}
								$ticket_count++;
							} ?>
                        </ul>
                        <div class="_divider"></div>
                        <div class="justifyBetween">
                            <h5><?php echo esc_attr(WBTM_Translations::text_ticket_sub_total()); ?> :</h5>
                            <h5><?php echo wp_kses_post(wc_price($calculated_total)); ?></h5>
                        </div>
                    </div>
				<?php }
			}
			public function show_cart_ex_service($cart_item) {
				$ex_base_price = array_key_exists('wbtm_base_ex_price', $cart_item) ? $cart_item['wbtm_base_ex_price'] : '';
				$extra_service = array_key_exists('wbtm_extra_services', $cart_item) ? $cart_item['wbtm_extra_services'] : [];
				$ex_seat_count = array_key_exists('wbtm_seats_qty', $cart_item) ? max(1, intval($cart_item['wbtm_seats_qty'])) : 1;
				$ex_count = 0;
				if (sizeof($extra_service) > 0) { ?>
                    <h5 class="_mB_xs"><?php echo esc_html(WBTM_Translations::text_ex_service()); ?></h5>
                    <div class="dLayout_xs">
                        <ul class="cart_list">
							<?php foreach ($extra_service as $service) {
								$svc_charge_type = $service['charge_type'] ?? 'per_booking';
								$svc_seats       = ($svc_charge_type === 'per_passenger') ? $ex_seat_count : 1;
								$svc_qty         = isset($service['qty']) ? max(0, intval($service['qty'])) : 0;
								$svc_line_total  = WBTM_Functions::ex_service_line_total($service, $svc_seats);
							?>
								<?php if ($ex_count > 0) { ?>
                                    <li>
                                        <div class="_divider"></div>
                                    </li>
								<?php } ?>
                                <li>
                                    <h6 class="_mR_xs"><?php echo esc_html(WBTM_Translations::text_name()); ?> :</h6>
                                    <span><?php echo esc_html($service['name']); ?></span>
                                </li>
                                <li>
                                    <h6 class="_mR_xs"><?php echo esc_html(WBTM_Translations::text_qty()); ?> :</h6>
                                    <span><?php echo esc_html($service['qty']); ?></span>
                                </li>
                                <li>
                                    <h6 class="_mR_xs"><?php echo esc_html(WBTM_Translations::text_price()); ?> :</h6>
                                    <span><?php
										if ($svc_charge_type === 'per_passenger') {
											echo ' ( ' . wp_kses_post(wc_price($service['price'])) . ' x ' . esc_html($svc_qty) . ' x ' . esc_html($svc_seats) . ' ) = ' . wp_kses_post(wc_price($svc_line_total));
										} else {
											echo ' ( ' . wp_kses_post(wc_price($service['price'])) . ' x ' . esc_html($svc_qty) . ' ) = ' . wp_kses_post(wc_price($svc_line_total));
										}
									?></span>
                                </li>
								<?php $ex_count++; ?>
							<?php } ?>
                        </ul>
                        <div class="_divider"></div>
                        <div class="justifyBetween">
                            <h5><?php echo esc_attr(WBTM_Translations::text_ex_service_sub_total()); ?></h5>
                            <h5><?php echo wp_kses_post(wc_price($ex_base_price)); ?></h5>
                        </div>
                    </div>
				<?php }
			}
			/*********************/
			public static function add_cpt_data($cpt_name, $title, $meta_data = array(), $status = 'publish', $cat = array()) {
				return WBTM_Cart_Helper::add_cpt_data( $cpt_name, $title, $meta_data, $status, $cat );
			}
			/**
			 * Clean up existing booking posts that have customer names in URLs
			 * This should be run once to fix existing privacy issues
			 */
			public static function cleanup_existing_booking_urls() {
				// Get all existing bus booking posts
				$bookings = get_posts(array(
					'post_type' => 'wbtm_bus_booking',
					'numberposts' => -1,
					'post_status' => 'publish'
				));
				foreach ($bookings as $booking) {
					// Check if the post name contains customer name patterns
					$current_slug = $booking->post_name;
					// If the slug looks like a customer name (contains hyphens and letters)
					if (preg_match('/^[a-z]+-[a-z]+/', $current_slug)) {
						// Get order ID from meta
						$order_id = get_post_meta($booking->ID, 'wbtm_order_id', true);
						$timestamp = get_the_date('Y-m-d-H-i-s', $booking->ID);
						// Create new privacy-safe slug
						$new_slug = 'bus-booking-' . $order_id . '-' . $timestamp;
						// Update the post
						wp_update_post(array(
							'ID' => $booking->ID,
							'post_name' => $new_slug,
							'post_title' => 'Bus Booking #' . $order_id . '-' . $timestamp
						));
					}
				}
			}


          /*  function wbtm_ajax_add_to_cart_old(){
                if ( ! isset($_POST['wbtm_form_nonce']) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wbtm_form_nonce'] ) ), 'wbtm_form_nonce') ) {
                    wp_send_json_error('Nonce failed');
                }
                $post_id = isset( $_POST['wbtm_post_id'] ) ? sanitize_text_field( wp_unslash( $_POST['wbtm_post_id'] ) ) : '';
                $product_id = WBTM_Global_Function::get_post_info( $post_id, 'link_wc_product' );


                $cabin_mode_enabled = isset($_POST['wbtm_cabin_mode_enabled']) ? sanitize_text_field( wp_unslash( $_POST['wbtm_cabin_mode_enabled'] ) ) : '';
                $cabin_seats = false;
                $selected_cabin_seats = '';
                if( $cabin_mode_enabled === 'yes' ) {
                    $cabin_seats = isset($_POST['cabinSeats']) ? sanitize_text_field($_POST['cabinSeats']) : '';
                    $cabin_seats = self::wbtm_get_sanitized_cabin_seats($cabin_seats);
                    foreach ($cabin_seats as $key => $value) {
                        $_POST['wbtm_selected_seat_cabin_' . $value['cabin']] = $value['seat'];
                    }

                    $cabin_seat_types = isset($_POST['cabinSeatTypes']) ? sanitize_text_field($_POST['cabinSeatTypes']) : '';
                    $cabin_seat_types = self::wbtm_get_sanitized_cabin_seats($cabin_seat_types);
                    foreach ($cabin_seat_types as $key => $type_value) {
                        $_POST['wbtm_selected_seat_type_cabin_' . $type_value['cabin']] = $type_value['seat'];
                    }

                    foreach ($_POST as $key => $value) {
                        if (strpos($key, 'wbtm_selected_seat_cabin_') === 0) {
                            $cabin_seats = true;
                            $cabin = str_replace('wbtm_selected_seat_', '', $key);
                            $selected_cabin_seats .= $cabin . ' (' . $value . ')' . PHP_EOL;
                        }
                    }
                }


                if( $cabin_seats ){
                    $selected_seats = $selected_cabin_seats;
                }else{
                    $selected_seats = isset( $_POST['wbtm_selected_seat'] ) ? sanitize_text_field( wp_unslash( $_POST['wbtm_selected_seat'] ) ) : '';
                }

                $selected_Data = array(
                    'post_id' => isset( $_POST['wbtm_post_id'] ) ? sanitize_text_field( wp_unslash( $_POST['wbtm_post_id'] ) ) : '',
                    'j_date' => isset( $_POST['j_date'] ) ? sanitize_text_field( wp_unslash( $_POST['j_date'] ) ) : '',
                    'wbtm_selected_seat' => $selected_seats,
                    'wbtm_bp_place' => isset( $_POST['wbtm_bp_place'] ) ? sanitize_text_field( wp_unslash( $_POST['wbtm_bp_place'] ) ) : '',
                    'wbtm_dp_place' => isset( $_POST['wbtm_dp_place'] ) ? sanitize_text_field( wp_unslash( $_POST['wbtm_dp_place'] ) ) : '',
                    'wbtm_bp_time' => isset( $_POST['wbtm_bp_time'] ) ? sanitize_text_field( wp_unslash( $_POST['wbtm_bp_time'] ) ) : '',
                    'wbtm_dp_time' => isset( $_POST['wbtm_dp_time'] ) ? sanitize_text_field( wp_unslash( $_POST['wbtm_dp_time'] ) ) : '',
                    'price_val' => isset( $_POST['price_val'] ) ? sanitize_text_field( wp_unslash( $_POST['price_val'] ) ) : 0,
                );

                if( $product_id ){
                    $quantity   = 1;
                    $added = WC()->cart->add_to_cart($product_id, $quantity);
                    if($added){

                        $selected_bus = WBTM_Layout::selected_bus_display( $selected_Data );
                        wp_send_json_success([
                            'message' => 'Added successfully',
                            'selected_bus' => $selected_bus,
                        ]);
                    }else{
                        wp_send_json_error('Cart error');
                    }
                }else{
                    wp_send_json_error('Cart error');
                }

            }*/

			// wbtm_ajax_add_to_cart() and wbtm_get_sanitized_cabin_seats() moved to the
			// always-loaded WBTM_Booking_Controller (inc/WBTM_Booking_Controller.php) —
			// see that file's docblock for why.

        }
		new WBTM_Woocommerce();
	}
