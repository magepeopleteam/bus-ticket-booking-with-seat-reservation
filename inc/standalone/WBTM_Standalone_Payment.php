<?php
if ( ! defined( 'ABSPATH' ) ) {
	die;
} // Cannot access pages directly.

/**
 * Orchestrates the Standalone/Custom Payment booking flow: creates a
 * wbtm_bus_booking record straight from the "Book Now" submission (bypassing
 * the WooCommerce cart), takes the customer to a PayPal/Stripe/Offline
 * checkout, and reconciles the result when the gateway redirects back.
 *
 * Supports the regular seat-map and without-seat-plan ticket-quantity modes
 * (via WBTM_Cart_Helper::get_cart_ticket_info()) as well as full-bus bookings,
 * whose single "Full Bus" record mirrors the meta the WooCommerce flow writes in
 * WBTM_Woocommerce::add_cart_item_data() so downstream consumers behave identically.
 */
if ( ! class_exists( 'WBTM_Standalone_Payment' ) ) {
	class WBTM_Standalone_Payment {

		const RETURN_FLAG = 'wbtm_payment_return';
		const CANCEL_FLAG = 'wbtm_payment_cancel';
		const PAID_STATUSES = array( 'processing', 'completed', 'on-hold' );
		// Per-group secret issued when a booking group is created, stored on the
		// group head and mirrored to a cookie on the visitor's browser. It binds
		// the unauthenticated checkout-pay call to whoever actually created the
		// booking — see can_checkout_group() / issue_group_token().
		const TOKEN_META = 'wbtm_sa_access_token';
		// Signature carried by the gateway return/cancel URLs minted in
		// ajax_checkout_pay(). handle_payment_return() runs unauthenticated on every
		// front-end request, so a bare numeric booking id must never be enough to
		// drive a status transition on it - see can_handle_return().
		const SIGNATURE_ARG = 'wbtm_sig';
		// Action signed into the result-page URL (see get_result_page_url()). It lets
		// whoever we sent to that page see the booking, without the bare numeric id
		// being enough for anyone else - see can_view_group().
		const VIEW_ACTION = 'wbtm_view';

		public function __construct() {
			add_action( 'wbtm_standalone_add_booking', array( $this, 'create_booking' ) );
			add_action( 'wp_ajax_wbtm_standalone_checkout_pay', array( $this, 'ajax_checkout_pay' ) );
			add_action( 'wp_ajax_nopriv_wbtm_standalone_checkout_pay', array( $this, 'ajax_checkout_pay' ) );
			add_action( 'init', array( $this, 'handle_payment_return' ) );
			add_filter( 'wbtm_pro_enabled_payment_methods', array( $this, 'filter_enabled_payment_methods' ) );
		}

		public function filter_enabled_payment_methods( $methods ) {
			foreach ( WBTM_Payment_Gateway_Manager::instance()->get_available_gateways() as $gateway ) {
				$methods[ $gateway->get_id() ] = $gateway->get_title();
			}
			return $methods;
		}

		/**
		 * wbtm_standalone_add_booking handler — fired by the free plugin's
		 * wbtm_ajax_add_to_cart() when booking_mode() === 'standalone'. Must
		 * end the request itself (wp_send_json_* exits) since the free plugin
		 * has no further fallback beyond an error response.
		 */
		public function create_booking() {
			$post_id = isset( $_POST['wbtm_post_id'] ) ? sanitize_text_field( wp_unslash( $_POST['wbtm_post_id'] ) ) : '';
			if ( ! $post_id || get_post_type( $post_id ) !== WBTM_Functions::get_cpt() ) {
				wp_send_json_error( __( 'Invalid bus selected.', 'bus-ticket-booking-with-seat-reservation' ), 400 );
			}

			// Full-bus booking is Pro-gated. This class only loads with Pro active, but
			// keep the guard so the request fails cleanly if the feature is ever toggled off.
			$is_full_bus = ( ( $_POST['wbtm_booking_mode'] ?? '' ) === 'full_bus' );
			if ( $is_full_bus && ! WBTM_Functions::is_full_bus_feature_enabled() ) {
				wp_send_json_error( __( 'Full bus booking requires the Pro addon.', 'bus-ticket-booking-with-seat-reservation' ), 400 );
			}

			// Authoritative re-check: the frontend already short-circuits to the inline
			// login/register panel when it knows the visitor is logged out, but that
			// client-side flag is only a UX shortcut, not the security boundary.
			if ( WBTM_Functions::login_required() && ! is_user_logged_in() ) {
				wp_send_json_error(
					array(
						'require_login' => true,
						'message'       => __( 'Please log in or create an account to continue booking.', 'bus-ticket-booking-with-seat-reservation' ),
					),
					401
				);
			}

			$bp   = sanitize_text_field( wp_unslash( $_POST['wbtm_bp_place'] ?? '' ) );
			$dp   = sanitize_text_field( wp_unslash( $_POST['wbtm_dp_place'] ?? '' ) );
			$date = sanitize_text_field( wp_unslash( $_POST['wbtm_bp_time'] ?? '' ) );

			$lock_acquired = false;
			try {
				$lock_acquired = WBTM_Cart_Helper::acquire_trip_lock( $post_id, $bp, $dp, $date, 30 );
				if ( ! $lock_acquired ) {
					wp_send_json_error( __( 'The system is busy. Please try again in a moment.', 'bus-ticket-booking-with-seat-reservation' ), 423 );
				}

				// Full-bus context passed to insert_booking_records() so the created
				// record carries the same wbtm_booking_mode/full-bus meta the WooCommerce
				// flow writes (see WBTM_Woocommerce), which every downstream consumer —
				// availability queries, passenger list, checkout/confirmation UIs — reads.
				$full_bus_context = array();

				if ( $is_full_bus ) {
					// Mirror WBTM_Woocommerce::add_cart_item_data()'s full-bus path: one
					// "Full Bus" ticket row priced by get_full_bus_pricing(), validated
					// against whole-bus availability (no seat can already be sold).
					$price_leg        = WBTM_Functions::get_requested_price_leg();
					$full_bus_pricing = WBTM_Functions::get_full_bus_pricing( $post_id, $bp, $dp, $price_leg );
					$full_bus_price   = ! empty( $full_bus_pricing ) ? (float) $full_bus_pricing['final_price'] : 0;
					$total_seat       = (int) WBTM_Global_Function::get_post_info( $post_id, 'wbtm_get_total_seat', 0 );

					$valid = WBTM_Cart_Helper::validate_bus_availability( $post_id, $bp, $dp, $date, 'full_bus', array(), array(), $total_seat );
					if ( is_wp_error( $valid ) ) {
						wp_send_json_error( $valid->get_error_message(), 400 );
					}
					if ( $full_bus_price <= 0 || $total_seat <= 0 ) {
						wp_send_json_error( __( 'This full bus is not available anymore.', 'bus-ticket-booking-with-seat-reservation' ), 400 );
					}

					$ticket_infos = array(
						array(
							'ticket_name'  => esc_html__( 'Full Bus', 'bus-ticket-booking-with-seat-reservation' ),
							'ticket_type'  => 'full_bus',
							'seat_name'    => esc_html__( 'Full Bus', 'bus-ticket-booking-with-seat-reservation' ),
							'ticket_price' => $full_bus_price,
							'ticket_qty'   => 1,
						),
					);
					$full_bus_context = array(
						'base_price' => ! empty( $full_bus_pricing ) ? (float) $full_bus_pricing['base_price'] : $full_bus_price,
						'discount'   => ! empty( $full_bus_pricing ) ? (float) $full_bus_pricing['discount'] : 0,
						'seat_count' => max( 1, $total_seat ),
					);
				} else {
					$cabin_mode_enabled = sanitize_text_field( wp_unslash( $_POST['wbtm_cabin_mode_enabled'] ?? '' ) ) === 'yes';
					$seat_type          = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_seat_type_conf' );

					$cabin_infos = array();
					if ( $cabin_mode_enabled && $seat_type === 'wbtm_seat_plan' ) {
						$cabin_config = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_cabin_config', array() );
						$cabin_infos  = WBTM_Cart_Helper::get_cart_cabin_seat_info( $post_id, $cabin_config );
					}

					if ( ! empty( $cabin_infos ) ) {
						$valid        = WBTM_Cart_Helper::validate_bus_availability( $post_id, $bp, $dp, $date, 'seat', array(), $cabin_infos );
						$ticket_infos = array_map(
							function ( $cabin_seat ) {
								return array(
									'ticket_name'      => $cabin_seat['ticket_name'],
									'ticket_type'      => $cabin_seat['seat_type'],
									'seat_name'        => $cabin_seat['seat_name'],
									'ticket_price'     => $cabin_seat['ticket_price'],
									'ticket_qty'       => 1,
									'cabin_name'       => $cabin_seat['cabin_name'],
									'cabin_index'      => $cabin_seat['cabin_index'],
									'price_multiplier' => $cabin_seat['price_multiplier'],
								);
							},
							$cabin_infos
						);
					} else {
						$ticket_infos = WBTM_Cart_Helper::get_cart_ticket_info( $post_id );
						$valid        = WBTM_Cart_Helper::validate_bus_availability( $post_id, $bp, $dp, $date, 'seat', $ticket_infos );
					}

					if ( is_wp_error( $valid ) ) {
						wp_send_json_error( $valid->get_error_message(), 400 );
					}
					// Seat-hold enforcement (free-plugin Feature 2): seats held by another
					// visitor are rejected here under the trip lock; own holds pass through.
					if ( class_exists( 'WBTM_Seat_Hold' ) && WBTM_Seat_Hold::is_enabled() ) {
						$held_seats = WBTM_Seat_Hold::seats_held_by_others( $post_id, $date, $ticket_infos );
						if ( ! empty( $held_seats ) ) {
							wp_send_json_error(
								sprintf(
									/* translators: %s: comma-separated seat names. */
									__( 'Sorry, seat %s is currently held by another customer. Please choose a different seat.', 'bus-ticket-booking-with-seat-reservation' ),
									implode( ', ', $held_seats )
								),
								400
							);
						}
					}
					if ( empty( $ticket_infos ) ) {
						wp_send_json_error( __( 'Please select at least one seat.', 'bus-ticket-booking-with-seat-reservation' ), 400 );
					}
				}

				/*
				 * Round-trip context. Standalone/Custom Payment mode has no WooCommerce
				 * cart to stage a two-leg trip in, so we mirror the WC flow manually:
				 *  - Outbound leg of a round trip  -> stage the booking, return the
				 *    selected-bus card + its group id, and let the frontend reveal the
				 *    Return tab (no checkout yet).
				 *  - Return leg                    -> link into the staged outbound group
				 *    so both legs check out as one order.
				 *  - Single trip                   -> check out immediately (original flow).
				 */
				$journey_type    = ( ( $_POST['wbtm_journey_type'] ?? '' ) === 'return' ) ? 'return' : 'departure';
				$is_round_trip   = ( ( $_POST['wbtm_round_trip'] ?? '' ) === '1' );
				$return_group_id = isset( $_POST['wbtm_return_group_id'] ) ? absint( wp_unslash( $_POST['wbtm_return_group_id'] ) ) : 0;

				// Validate the staged outbound group the return leg claims to belong to:
				// it must be a real pending booking group this caller provably created.
				// The id comes from the request, so without the ownership proof anyone -
				// logged out included - could graft a return leg onto a stranger's group,
				// or replace and delete the one already there (see below).
				if ( $journey_type === 'return' && $return_group_id > 0 ) {
					// Staged outbound gone, invalid or not the caller's: degrade to a
					// standalone booking for the return leg on its own rather than failing.
					$return_group_id = self::get_owned_pending_group( $return_group_id );
				}

				// Re-staging the outbound leg (customer used "Change Departure"): discard the
				// previously-staged, still-unpaid outbound group so it stops holding seats.
				if ( $journey_type === 'departure' ) {
					$prev_group_id = isset( $_POST['wbtm_prev_outbound_group_id'] ) ? absint( wp_unslash( $_POST['wbtm_prev_outbound_group_id'] ) ) : 0;
					// Same proof as the return leg: this permanently deletes every booking in
					// the group, so a group the caller cannot prove is theirs is left alone.
					$prev_group_id = $prev_group_id > 0 ? self::get_owned_pending_group( $prev_group_id ) : 0;
					if ( $prev_group_id > 0 ) {
						foreach ( self::get_group_post_ids( $prev_group_id ) as $stale_id ) {
							wp_delete_post( $stale_id, true );
						}
					}
				}

				$link_group_id = ( $journey_type === 'return' && $return_group_id > 0 ) ? $return_group_id : 0;

				// Re-picking a return bus must replace the previous return leg, not stack a
				// second one onto the group (which would double-book seats and the total).
				if ( $link_group_id > 0 ) {
					foreach ( self::get_group_post_ids( $link_group_id ) as $existing_id ) {
						if ( (string) get_post_meta( $existing_id, 'wbtm_journey_type', true ) === 'return' ) {
							wp_delete_post( $existing_id, true );
						}
					}
				}

				$booking_ids = $this->insert_booking_records( $post_id, $ticket_infos, $link_group_id, $full_bus_context );
				if ( empty( $booking_ids ) ) {
					wp_send_json_error( __( 'Unable to create the booking. Please try again.', 'bus-ticket-booking-with-seat-reservation' ), 500 );
				}

				// The booking records now block the seats, so the caller's temporary
				// holds on them can go (free-plugin Feature 2).
				if ( class_exists( 'WBTM_Seat_Hold' ) ) {
					WBTM_Seat_Hold::release_booked_seats( $post_id, $date, $ticket_infos );
				}

				do_action( 'wbtm_order_status_change', 'pending', $post_id, $booking_ids[0] );
				if ( class_exists( 'WBTM_Standalone_Mail' ) ) {
					WBTM_Standalone_Mail::maybe_send_status_emails( $booking_ids[0], 'pending' );
				}

				// --- Outbound leg of a round trip: stage it and reveal the Return tab. ---
				if ( $journey_type === 'departure' && $is_round_trip && class_exists( 'WBTM_Layout' ) ) {
					$group_id     = $booking_ids[0];
					$checkout_url = add_query_arg( 'booking_id', $group_id, self::get_checkout_page_url() );

					$selected_seat_label = sanitize_text_field( wp_unslash( $_POST['wbtm_selected_seat'] ?? '' ) );
					if ( $selected_seat_label === '' ) {
						$seat_names = array();
						foreach ( $ticket_infos as $ticket_info ) {
							if ( ! empty( $ticket_info['seat_name'] ) ) {
								$seat_names[] = $ticket_info['seat_name'];
							}
						}
						$selected_seat_label = implode( ', ', $seat_names );
					}

					$selected_bus = WBTM_Layout::selected_bus_display(
						array(
							'post_id'                 => $post_id,
							'j_date'                  => sanitize_text_field( wp_unslash( $_POST['j_date'] ?? '' ) ),
							'r_date'                  => sanitize_text_field( wp_unslash( $_POST['r_date'] ?? '' ) ),
							'wbtm_selected_seat'      => $selected_seat_label,
							'wbtm_bp_place'           => sanitize_text_field( wp_unslash( $_POST['wbtm_bp_place'] ?? '' ) ),
							'wbtm_dp_place'           => sanitize_text_field( wp_unslash( $_POST['wbtm_dp_place'] ?? '' ) ),
							'wbtm_bp_time'            => sanitize_text_field( wp_unslash( $_POST['wbtm_bp_time'] ?? '' ) ),
							'wbtm_dp_time'            => sanitize_text_field( wp_unslash( $_POST['wbtm_dp_time'] ?? '' ) ),
							'wbtm_booking_mode'       => 'standalone',
							'price_val'               => sanitize_text_field( wp_unslash( $_POST['price_val'] ?? 0 ) ),
							'standalone_checkout_url' => $checkout_url,
						)
					);

					wp_send_json_success(
						array(
							'message'           => __( 'Outbound bus selected. Now choose your return bus.', 'bus-ticket-booking-with-seat-reservation' ),
							'selected_bus'      => $selected_bus,
							'outbound_group_id' => $group_id,
						)
					);
				}

				// --- Return leg or single trip: proceed to checkout. A linked return leg
				//     keys the checkout on the outbound group so both legs are billed together. ---
				$checkout_booking_id = ( $journey_type === 'return' && $return_group_id > 0 ) ? $return_group_id : $booking_ids[0];
				$checkout_url   = add_query_arg( 'booking_id', $checkout_booking_id, self::get_checkout_page_url() );
				$checkout_html  = apply_filters( 'wbtm_get_standalone_checkout_html', '', $checkout_booking_id );
				$response_data  = array(
					'booking_id'     => $checkout_booking_id,
					'redirect_url'   => $checkout_url,
					'checkout_modal' => true,
				);
				if ( $checkout_html ) {
					$response_data['checkout_html'] = $checkout_html;
				}
				wp_send_json_success( $response_data );
			} finally {
				if ( $lock_acquired ) {
					WBTM_Cart_Helper::release_trip_lock( $post_id, $bp, $dp, $date );
				}
			}
		}

		/**
		 * @param int $group_order_id When > 0, every created record is linked into this
		 *                            existing order group instead of starting a new one —
		 *                            used for the return leg of a round trip so both legs
		 *                            share one wbtm_order_id and check out together.
		 * @param array $full_bus When non-empty, the created record(s) are tagged as a
		 *                        full-bus booking (wbtm_booking_mode = full_bus) with the
		 *                        base_price/discount/seat_count meta the WooCommerce flow
		 *                        also writes, so availability tracking counts the whole bus
		 *                        and the passenger/checkout UIs render the full-bus summary.
		 * @return int[] Created wbtm_bus_booking post ids. For a new group the first id
		 *                doubles as the group's wbtm_order_id (there is no real WC order to key on).
		 */
		private function insert_booking_records( $post_id, array $ticket_infos, $group_order_id = 0, array $full_bus = array() ) {
			$group_order_id = absint( $group_order_id );
			$extra_services = WBTM_Cart_Helper::get_cart_extra_service_info( $post_id );

			$total = 0.0;
			$passenger_count = 0;
			foreach ( $ticket_infos as $ticket_info ) {
				// The same quantity the record loop below creates seats for, so the
				// total can never price fewer seats than are handed out.
				$qty = max( 1, (int) ( $ticket_info['ticket_qty'] ?? 1 ) );
				$total += (float) ( $ticket_info['ticket_price'] ?? 0 ) * $qty;
				$passenger_count += $qty;
			}
			$passenger_count = max( 1, $passenger_count );
			foreach ( $extra_services as $service ) {
				// per_booking: price × qty (charged once); per_passenger: × passengers.
				$total += WBTM_Functions::ex_service_line_total( $service, $passenger_count );
			}

			$price_leg     = ( ( $_POST['wbtm_price_leg'] ?? '' ) === 'return' ) ? 'return' : 'outbound';
			$journey_type  = ( ( $_POST['wbtm_journey_type'] ?? '' ) === 'return' ) ? 'return' : 'departure';
			$common        = array(
				'wbtm_bus_id'          => $post_id,
				'wbtm_user_id'         => get_current_user_id(),
				'wbtm_item_id'         => 0,
				'wbtm_tp'              => $total,
				'wbtm_boarding_point'  => sanitize_text_field( wp_unslash( $_POST['wbtm_bp_place'] ?? '' ) ),
				'wbtm_boarding_time'   => sanitize_text_field( wp_unslash( $_POST['wbtm_bp_time'] ?? '' ) ),
				'wbtm_dropping_point'  => sanitize_text_field( wp_unslash( $_POST['wbtm_dp_place'] ?? '' ) ),
				'wbtm_dropping_time'   => sanitize_text_field( wp_unslash( $_POST['wbtm_dp_time'] ?? '' ) ),
				'wbtm_bus_start_point' => sanitize_text_field( wp_unslash( $_POST['wbtm_start_point'] ?? '' ) ),
				'wbtm_start_time'      => sanitize_text_field( wp_unslash( $_POST['wbtm_start_time'] ?? '' ) ),
				'wbtm_booking_date'    => current_time( 'mysql' ),
				'wbtm_pickup_point'    => sanitize_text_field( wp_unslash( $_POST['wbtm_pickup_point'] ?? '' ) ),
				'wbtm_drop_off_point'  => sanitize_text_field( wp_unslash( $_POST['wbtm_drop_off_point'] ?? '' ) ),
				'wbtm_ticket_status'   => 1,
				'wbtm_order_status'    => 'pending',
				'wbtm_billing_type'    => '',
				'wbtm_extra_services'  => $extra_services,
				'wbtm_user_name'       => '',
				'wbtm_user_email'      => '',
				'wbtm_user_phone'      => '',
				'wbtm_user_address'    => '',
				'wbtm_price_leg'       => $price_leg,
				'wbtm_journey_type'    => $journey_type,
			);

			$booking_ids = array();
			foreach ( $ticket_infos as $ticket_info ) {
				$qty = max( 1, (int) ( $ticket_info['ticket_qty'] ?? 1 ) );
				for ( $i = 0; $i < $qty; $i++ ) {
					$data              = $common;
					$data['wbtm_ticket']    = $ticket_info['ticket_name'] ?? '';
					$data['wbtm_seat']      = $ticket_info['seat_name'] ?? ( $ticket_info['ticket_name'] ?? '' );
					$data['wbtm_bus_fare']  = (float) ( $ticket_info['ticket_price'] ?? 0 );

					if ( isset( $ticket_info['cabin_name'], $ticket_info['cabin_index'] ) ) {
						// Preserve the deck (lower/upper) so a double-decker cabin's
						// upper seat is stored/tracked distinctly from the lower deck.
						$cabin_is_upper = ! empty( $ticket_info['is_upper'] );
						$data['wbtm_cabin_info'] = array(
							'cabin_name'       => $ticket_info['cabin_name'],
							'cabin_index'      => $ticket_info['cabin_index'],
							'deck'             => $cabin_is_upper ? 'upper' : 'lower',
							'is_upper'         => $cabin_is_upper,
							'price_multiplier' => $ticket_info['price_multiplier'] ?? 1.0,
						);
						$data['wbtm_seat'] = ! empty( $ticket_info['seat_identifier'] )
							? $ticket_info['seat_identifier']
							: WBTM_Functions::cabin_seat_identifier( $ticket_info['cabin_index'], $data['wbtm_seat'], $cabin_is_upper );
					}

					if ( ! empty( $full_bus ) ) {
						$data['wbtm_booking_mode']        = 'full_bus';
						$data['wbtm_full_bus_base_price'] = $full_bus['base_price'];
						$data['wbtm_full_bus_discount']   = $full_bus['discount'];
						$data['wbtm_full_bus_seat_count'] = $full_bus['seat_count'];
					}

					if ( $group_order_id > 0 ) {
						// Link this leg into an existing order group (round-trip return leg).
						$data['wbtm_order_id'] = $group_order_id;
					} elseif ( ! empty( $booking_ids ) ) {
						$data['wbtm_order_id'] = $booking_ids[0];
					}

					$booking_id = WBTM_Cart_Helper::add_cpt_data( 'wbtm_bus_booking', '', $data );
					if ( ! $booking_id || is_wp_error( $booking_id ) ) {
						continue;
					}
					if ( $group_order_id <= 0 && empty( $booking_ids ) ) {
						// The group's own first post id doubles as its wbtm_order_id.
						update_post_meta( $booking_id, 'wbtm_order_id', $booking_id );
						// Bind subsequent checkout to this browser/session (see
						// can_checkout_group()). Only the group head carries the token.
						$this->issue_group_token( $booking_id );
					}
					$booking_ids[] = $booking_id;
				}
			}

			if ( ! empty( $booking_ids ) && ! empty( $extra_services ) ) {
				WBTM_Cart_Helper::add_cpt_data(
					'wbtm_service_booking',
					'',
					array(
						'wbtm_bus_id'         => $post_id,
						'wbtm_item_id'        => 0,
						'wbtm_boarding_time'  => $common['wbtm_boarding_time'],
						'wbtm_start_time'     => $common['wbtm_start_time'],
						'wbtm_order_id'       => $group_order_id > 0 ? $group_order_id : $booking_ids[0],
						'wbtm_order_status'   => 'pending',
						'wbtm_user_id'        => get_current_user_id(),
						'wbtm_extra_services' => $extra_services,
					)
				);
			}

			return $booking_ids;
		}

		/**
		 * AJAX: customer picked a gateway + entered billing info on the checkout
		 * page and clicked Pay. Persists billing info onto the booking group and
		 * asks the chosen gateway for a redirect URL.
		 */
		public function ajax_checkout_pay() {
			check_ajax_referer( 'wbtm_standalone_checkout', 'nonce' );

			$booking_id = isset( $_POST['booking_id'] ) ? absint( $_POST['booking_id'] ) : 0;
			$gateway_id = isset( $_POST['gateway'] ) ? sanitize_key( wp_unslash( $_POST['gateway'] ) ) : '';

			if ( ! $booking_id || get_post_type( $booking_id ) !== 'wbtm_bus_booking' ) {
				wp_send_json_error( __( 'Booking not found.', 'bus-ticket-booking-with-seat-reservation' ), 404 );
			}

			// SECURITY: this endpoint is unauthenticated (wp_ajax_nopriv) and its
			// nonce is a shared guest nonce localized on every public checkout page,
			// so the nonce alone proves nothing about WHICH booking the caller owns.
			// Without this gate any visitor could POST an arbitrary booking_id and
			// overwrite its billing name/email — and because the guest customer
			// portal authenticates on order-id + email, rewriting a paid booking's
			// email hands the attacker that victim's ticket. Bind the call to the
			// booking's creator and refuse to touch an already-paid booking.
			if ( ! self::can_checkout_group( $booking_id ) ) {
				wp_send_json_error( __( 'This booking cannot be paid from here.', 'bus-ticket-booking-with-seat-reservation' ), 403 );
			}

			$gateway = WBTM_Payment_Gateway_Manager::instance()->get_gateway( $gateway_id );
			if ( ! $gateway || ! $gateway->is_enabled() ) {
				wp_send_json_error( __( 'The selected payment method is not available.', 'bus-ticket-booking-with-seat-reservation' ), 400 );
			}

			$billing_name  = isset( $_POST['billing_name'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_name'] ) ) : '';
			$billing_email = isset( $_POST['billing_email'] ) ? sanitize_email( wp_unslash( $_POST['billing_email'] ) ) : '';
			$billing_phone = isset( $_POST['billing_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_phone'] ) ) : '';

			if ( ! $billing_name || ! $billing_email || ! is_email( $billing_email ) ) {
				wp_send_json_error( __( 'Please provide your name and a valid email address.', 'bus-ticket-booking-with-seat-reservation' ), 400 );
			}

			foreach ( self::get_group_post_ids( $booking_id ) as $id ) {
				update_post_meta( $id, 'wbtm_user_name', $billing_name );
				update_post_meta( $id, 'wbtm_user_email', $billing_email );
				update_post_meta( $id, 'wbtm_user_phone', $billing_phone );
				update_post_meta( $id, 'wbtm_billing_type', $gateway_id );
			}
			update_post_meta( $booking_id, 'wbtm_awaiting_gateway', 1 );

			// The gateway hands the customer back to these two URLs, and that return is
			// the only thing that settles or cancels the booking. Sign them with the
			// group's own secret so the reconciliation handler can tell a genuine return
			// from a hand-crafted request carrying somebody else's booking id.
			$this->ensure_group_token( $booking_id );
			$checkout_url = self::get_checkout_page_url();
			$return_url   = add_query_arg(
				array(
					'booking_id'     => $booking_id,
					'gateway'        => $gateway_id,
					self::RETURN_FLAG => 1,
					self::SIGNATURE_ARG => self::return_signature( $booking_id, self::RETURN_FLAG ),
				),
				$checkout_url
			);
			$cancel_url = add_query_arg(
				array(
					'booking_id'     => $booking_id,
					'gateway'        => $gateway_id,
					self::CANCEL_FLAG => 1,
					self::SIGNATURE_ARG => self::return_signature( $booking_id, self::CANCEL_FLAG ),
				),
				$checkout_url
			);

			// Charge the whole group total (outbound + return for a round trip), not just
			// the head record's single-leg wbtm_tp, minus any coupon the customer
			// applied on the checkout card.
			$pay_summary = self::get_booking_summary( $booking_id );
			$pay_amount  = $pay_summary ? (float) $pay_summary['total'] : (float) get_post_meta( $booking_id, 'wbtm_tp', true );
			if ( class_exists( 'WBTM_Standalone_Coupon' ) ) {
				$pay_amount = WBTM_Standalone_Coupon::payable_total( $booking_id, $pay_amount );
			}
			$booking_data = array(
				'booking_id'     => $booking_id,
				'amount'         => $pay_amount,
				'currency'       => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD',
				'description'    => sprintf( /* translators: %d: booking id */ __( 'Bus Booking #%d', 'bus-ticket-booking-with-seat-reservation' ), $booking_id ),
				'return_url'     => $return_url,
				'cancel_url'     => $cancel_url,
				'customer_email' => $billing_email,
			);

			$url = $gateway->get_payment_url( $booking_data );
			if ( is_wp_error( $url ) ) {
				wp_send_json_error( $url->get_error_message(), 400 );
			}

			// Offline completes immediately — skip the checkout-return hop and send
			// the customer straight to an inline modal confirmation.
			if ( 'offline' === $gateway_id ) {
				if ( ! $gateway->verify_payment( $booking_id ) ) {
					$this->mark_group_status( $booking_id, 'failed' );
					$confirmation_html = class_exists( 'WBTM_Standalone_Confirmation' )
						? WBTM_Standalone_Confirmation::get_confirmation_card_html( $booking_id, 'failed' )
						: '';
					wp_send_json_success(
						array(
							'confirmation_html'   => $confirmation_html,
							'confirmation_result' => 'failed',
							'confirmation_url'    => self::get_result_page_url( $booking_id, 'failed' ),
						)
					);
				}
				$this->mark_group_status( $booking_id, 'on-hold' );
				$confirmation_html = class_exists( 'WBTM_Standalone_Confirmation' )
					? WBTM_Standalone_Confirmation::get_confirmation_card_html( $booking_id, 'success' )
					: '';
				wp_send_json_success(
					array(
						'confirmation_html'   => $confirmation_html,
						'confirmation_result' => 'success',
						'confirmation_url'    => self::get_result_page_url( $booking_id, 'success' ),
					)
				);
			}

			wp_send_json_success( array( 'redirect_url' => $url ) );
		}


		/**
		 * Runs on every front-end request; only acts when the checkout page's
		 * return/cancel query args are present (set by us in ajax_checkout_pay()).
		 */
		public function handle_payment_return() {
			if ( is_admin() || ! isset( $_GET['booking_id'] ) ) {
				return;
			}
			$is_cancel = isset( $_GET[ self::CANCEL_FLAG ] );
			$is_return = isset( $_GET[ self::RETURN_FLAG ] );
			if ( ! $is_return && ! $is_cancel ) {
				return;
			}

			$booking_id = absint( $_GET['booking_id'] );
			if ( ! $booking_id || get_post_type( $booking_id ) !== 'wbtm_bus_booking' ) {
				return;
			}

			/*
			 * SECURITY (IDOR): this handler is unauthenticated and runs on `init` for
			 * every front-end request, so "the post id exists and is a booking" is not a
			 * permission to move it. Without the two gates below, any visitor could
			 * cancel a stranger's booking - or, with a gateway whose verify_payment() is
			 * unconditional, mark one paid - just by guessing a numeric id.
			 *
			 *  1. Proof that the caller is the party we sent to the gateway: the HMAC
			 *     appended to the return/cancel URL, or - for a group already in flight
			 *     when this version was installed, whose URL carries no signature - the
			 *     creator's login or token cookie.
			 *  2. The booking must still be awaiting a gateway result, so a return URL
			 *     only ever settles the attempt it was minted for and a replay of it is
			 *     inert.
			 */
			if ( ! self::can_handle_return( $booking_id, $is_cancel ? self::CANCEL_FLAG : self::RETURN_FLAG ) ) {
				return;
			}

			$current_status = get_post_meta( $booking_id, 'wbtm_order_status', true );
			if ( in_array( $current_status, self::PAID_STATUSES, true ) ) {
				// Idempotent: gateway may hit the return URL more than once. A settled
				// booking is never re-opened here either - not even by a late cancel
				// redirect arriving after the payment already went through.
				$this->redirect_to_result( $booking_id, 'success' );
			}

			// The marker is written onto whichever id checkout was driven with, so accept
			// it on either that record or the group head rather than assuming one of them.
			$awaiting = get_post_meta( $booking_id, 'wbtm_awaiting_gateway', true )
				|| get_post_meta( self::get_group_head_id( $booking_id ), 'wbtm_awaiting_gateway', true );
			if ( ! $awaiting ) {
				return;
			}

			if ( $is_cancel ) {
				$this->mark_group_status( $booking_id, 'cancelled' );
				$this->redirect_to_result( $booking_id, 'cancelled' );
			}

			// Which gateway this booking was actually handed to is our own record, not
			// the visitor's to choose: honouring a swapped ?gateway= would let a real
			// PayPal/Stripe attempt be verified as an always-true offline one.
			$gateway_id = (string) get_post_meta( $booking_id, 'wbtm_billing_type', true );
			if ( '' === $gateway_id && isset( $_GET['gateway'] ) ) {
				$gateway_id = sanitize_key( wp_unslash( $_GET['gateway'] ) );
			}
			$gateway = WBTM_Payment_Gateway_Manager::instance()->get_gateway( $gateway_id );

			if ( ! $gateway || ! $gateway->verify_payment( $booking_id ) ) {
				$this->mark_group_status( $booking_id, 'failed' );
				$this->redirect_to_result( $booking_id, 'failed' );
			}

			$paid_status = ( 'offline' === $gateway_id ) ? 'on-hold' : 'processing';
			$this->mark_group_status( $booking_id, $paid_status );
			$this->redirect_to_result( $booking_id, 'success' );
		}

		/* ------------------------------------------------------------------ *
		 *  Ownership binding for the unauthenticated checkout-pay endpoint
		 * ------------------------------------------------------------------ */

		/** Cookie name that carries the access token for one booking group. */
		private static function token_cookie_name( $group_id ) {
			return 'wbtm_sa_token_' . (int) $group_id;
		}

		/**
		 * Mint a per-group access token, store it on the group head and mirror it
		 * to an http-only cookie so the same browser can later prove it owns the
		 * booking at checkout. Called once, when a new group head is created.
		 */
		private function issue_group_token( $group_id ) {
			$token = wp_generate_password( 32, false );
			update_post_meta( $group_id, self::TOKEN_META, $token );

			if ( ! headers_sent() ) {
				$name = self::token_cookie_name( $group_id );
				setcookie(
					$name,
					$token,
					array(
						'expires'  => time() + DAY_IN_SECONDS,
						'path'     => defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/',
						'domain'   => defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '',
						'secure'   => is_ssl(),
						'httponly' => true,
						'samesite' => 'Lax',
					)
				);
				// Make it readable within this same request (e.g. an immediate
				// single-trip checkout) before the browser echoes it back.
				$_COOKIE[ $name ] = $token;
			}
		}

		/**
		 * The head record of a booking group - the one post that carries the group
		 * secret, the awaiting-gateway marker and the canonical status. Every member
		 * of a group resolves to the same head, so all access decisions are taken
		 * there rather than on whichever member id happened to arrive in the request.
		 */
		private static function get_group_head_id( $booking_id ) {
			$head = (int) get_post_meta( $booking_id, 'wbtm_order_id', true );
			return $head > 0 ? $head : (int) $booking_id;
		}

		/**
		 * Guarantee the group head holds a secret before anything is signed with it.
		 * A group created before tokens existed gets one (and its cookie) on its way
		 * to the gateway, so it keeps working through the rest of checkout.
		 */
		private function ensure_group_token( $booking_id ) {
			$head = self::get_group_head_id( $booking_id );
			if ( '' === (string) get_post_meta( $head, self::TOKEN_META, true ) ) {
				$this->issue_group_token( $head );
			}
		}

		/**
		 * HMAC binding one booking group to one return action, derived from that
		 * group's own secret. It cannot be computed for a booking the caller does not
		 * hold the secret for, and a cancel URL can never be replayed as a success
		 * one because the action is part of the signed message.
		 *
		 * @param  int    $booking_id Any post id in the booking group.
		 * @param  string $action     self::RETURN_FLAG or self::CANCEL_FLAG.
		 * @return string Empty string when the group has no secret to sign with.
		 */
		private static function return_signature( $booking_id, $action ) {
			$head  = self::get_group_head_id( $booking_id );
			$token = (string) get_post_meta( $head, self::TOKEN_META, true );
			if ( '' === $token ) {
				return '';
			}
			return hash_hmac( 'sha256', $action . '|' . $head, $token . wp_salt( 'auth' ) );
		}

		/**
		 * Whether the current request may drive the gateway-return handler for this
		 * booking: it carries the signature minted for exactly this booking and this
		 * action, or it demonstrably comes from the booking's creator (the fallback
		 * that keeps a booking already at the gateway during the upgrade working).
		 */
		private static function can_handle_return( $booking_id, $action ) {
			$expected  = self::return_signature( $booking_id, $action );
			$presented = isset( $_GET[ self::SIGNATURE_ARG ] )
				? sanitize_text_field( wp_unslash( $_GET[ self::SIGNATURE_ARG ] ) )
				: '';
			if ( '' !== $expected && '' !== $presented && hash_equals( $expected, $presented ) ) {
				return true;
			}
			return self::group_ownership_proven( $booking_id );
		}

		/**
		 * Is the visitor demonstrably the creator of this booking group? Nothing is
		 * taken on trust, and being logged out never counts as ownership:
		 *
		 *  - A group booked by a member account belongs to that account alone, so the
		 *    caller must be logged in as exactly that user.
		 *  - A guest group (wbtm_user_id 0) must be claimed with the token cookie
		 *    issued to the browser that created it. A group with no secret on record
		 *    can prove nothing and returns false.
		 */
		private static function group_ownership_proven( $booking_id ) {
			$head  = self::get_group_head_id( $booking_id );
			$owner = (int) get_post_meta( $head, 'wbtm_user_id', true );
			if ( $owner > 0 ) {
				return is_user_logged_in() && $owner === get_current_user_id();
			}

			$token = (string) get_post_meta( $head, self::TOKEN_META, true );
			if ( '' === $token ) {
				return false;
			}
			$cookie_name = self::token_cookie_name( $head );
			$presented   = isset( $_COOKIE[ $cookie_name ] )
				? sanitize_text_field( wp_unslash( $_COOKIE[ $cookie_name ] ) )
				: '';
			return '' !== $presented && hash_equals( $token, $presented );
		}

		/**
		 * Whether the current request is allowed to drive checkout for a booking
		 * group. Two independent conditions must both hold:
		 *
		 *  1. The group must NOT already be paid/confirmed — you can never mutate
		 *     the billing of a settled booking (this is what blocks the ticket-
		 *     takeover vector against other people's completed bookings).
		 *  2. The caller must be the booking's creator — a logged-in user matching
		 *     wbtm_user_id, or a guest presenting the token cookie issued when the
		 *     booking was created (see group_ownership_proven()).
		 *
		 * A guest group with no token on record (created before tokens existed) can
		 * no longer be claimed by anyone: letting it through on the status guard
		 * alone let any visitor rewrite a stranger's unpaid booking.
		 */
		public static function can_checkout_group( $booking_id ) {
			// Decide on the group head: status, owner and secret all live there, and a
			// member id reaches the whole group through get_group_post_ids() anyway, so
			// checking the id exactly as supplied would let a member id that carries no
			// secret of its own fall through to the legacy allowance below.
			$head = self::get_group_head_id( $booking_id );

			foreach ( array_unique( array( (int) $booking_id, $head ) ) as $id ) {
				$status = (string) get_post_meta( $id, 'wbtm_order_status', true );
				if ( in_array( $status, self::PAID_STATUSES, true ) ) {
					return false;
				}
			}

			return self::group_ownership_proven( $head );
		}

		/**
		 * Resolve a caller-supplied booking id to the head of a still-pending booking
		 * group the caller provably owns, or 0. Used wherever a request names a group
		 * to link a leg into or to delete, so a guessed id is never enough.
		 *
		 * Only a real standalone group head qualifies: a WooCommerce-flow booking
		 * (whose wbtm_order_id is a WC order, not a booking post) never does.
		 *
		 * @param  int $booking_id Any post id in the group, as supplied by the request.
		 * @return int The group head id, or 0.
		 */
		private static function get_owned_pending_group( $booking_id ) {
			$booking_id = absint( $booking_id );
			if ( ! $booking_id || get_post_type( $booking_id ) !== 'wbtm_bus_booking' ) {
				return 0;
			}
			$head = self::get_group_head_id( $booking_id );
			if ( get_post_type( $head ) !== 'wbtm_bus_booking'
				|| (string) get_post_meta( $head, 'wbtm_order_status', true ) !== 'pending'
				|| ! self::group_ownership_proven( $head ) ) {
				return 0;
			}
			return $head;
		}

		/**
		 * Whether the current request may see a booking group on the public checkout
		 * or confirmation page. Those pages show the itinerary, the passengers'
		 * answers and, once paid, a ticket download link, so the numeric id alone is
		 * not enough: the caller must own the group, or arrive on the result URL we
		 * signed for it (which keeps a gateway return opened in another browser, such
		 * as a payment app's, working).
		 */
		public static function can_view_group( $booking_id ) {
			$booking_id = absint( $booking_id );
			if ( ! $booking_id || get_post_type( $booking_id ) !== 'wbtm_bus_booking' ) {
				return false;
			}
			$expected  = self::return_signature( $booking_id, self::VIEW_ACTION );
			$presented = isset( $_GET[ self::SIGNATURE_ARG ] )
				? sanitize_text_field( wp_unslash( $_GET[ self::SIGNATURE_ARG ] ) )
				: '';
			if ( '' !== $expected && '' !== $presented && hash_equals( $expected, $presented ) ) {
				return true;
			}
			return self::group_ownership_proven( $booking_id );
		}

		private static function get_group_post_ids( $booking_id ) {
			$order_id = get_post_meta( $booking_id, 'wbtm_order_id', true ) ?: $booking_id;
			$query    = new WP_Query(
				array(
					'post_type'      => 'wbtm_bus_booking',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'meta_key'       => 'wbtm_order_id',
					'meta_value'     => $order_id,
				)
			);
			return $query->posts ?: array( $booking_id );
		}

		/**
		 * The full itemized picture of a booking group — every seat/ticket row
		 * plus any purchased extra services — shared by the checkout page, the
		 * confirmation page, and the notification emails so all three always
		 * show the same breakdown instead of each re-deriving it independently.
		 *
		 * @return array|null Null if $booking_id isn't a real booking post.
		 */
		public static function get_booking_summary( $booking_id ) {
			if ( get_post_type( $booking_id ) !== 'wbtm_bus_booking' ) {
				return null;
			}

			$tickets        = array();
			$extra_services = array();
			$bus_id         = 0;
			// wbtm_tp is the whole-leg total duplicated onto every seat record of that
			// leg, so for a round-trip group we sum ONE value per journey leg (departure +
			// return) instead of per record — otherwise a multi-seat leg would multiply it.
			$leg_totals     = array();
			// Sum of each leg's own seat fares — the floor that leg's total is held to below.
			$leg_fares      = array();
			// Per-leg breakdown (outbound + return) so the checkout / confirmation UIs can
			// show each journey's own route, date, bus and seats instead of one flat list.
			$legs           = array();
			$leg_labels     = array(
				'departure' => __( 'Outbound', 'bus-ticket-booking-with-seat-reservation' ),
				'return'    => __( 'Return', 'bus-ticket-booking-with-seat-reservation' ),
			);

			foreach ( self::get_group_post_ids( $booking_id ) as $id ) {
				if ( ! $bus_id ) {
					$bus_id = (int) get_post_meta( $id, 'wbtm_bus_id', true );
				}
				$ticket = array(
					'name'  => get_post_meta( $id, 'wbtm_ticket', true ) ?: __( 'Ticket', 'bus-ticket-booking-with-seat-reservation' ),
					// Deck-aware label (e.g. "Coach A - Upper Deck - U3") for double-decker cabins.
					'seat'  => WBTM_Functions::format_cabin_seat_label( get_post_meta( $id, 'wbtm_seat', true ), get_post_meta( $id, 'wbtm_cabin_info', true ) ),
					'price' => (float) get_post_meta( $id, 'wbtm_bus_fare', true ),
				);
				$tickets[] = $ticket;

				$row_services = (array) get_post_meta( $id, 'wbtm_extra_services', true );
				if ( empty( $extra_services ) ) {
					// Duplicated identically onto every seat post at insert time — read once.
					$extra_services = $row_services;
				}

				$leg_key = get_post_meta( $id, 'wbtm_journey_type', true ) ?: 'departure';
				if ( ! isset( $leg_totals[ $leg_key ] ) ) {
					$leg_totals[ $leg_key ] = (float) get_post_meta( $id, 'wbtm_tp', true );
				}
				$leg_fares[ $leg_key ] = ( $leg_fares[ $leg_key ] ?? 0.0 ) + $ticket['price'];

				if ( ! isset( $legs[ $leg_key ] ) ) {
					$leg_bus_id  = (int) get_post_meta( $id, 'wbtm_bus_id', true );
					$leg_bp_time = get_post_meta( $id, 'wbtm_boarding_time', true );
					$legs[ $leg_key ] = array(
						'journey_type'   => $leg_key,
						'label'          => $leg_labels[ $leg_key ] ?? ucfirst( $leg_key ),
						'bus_id'         => $leg_bus_id,
						'bus_name'       => get_the_title( $leg_bus_id ),
						'boarding_point' => get_post_meta( $id, 'wbtm_boarding_point', true ),
						'dropping_point' => get_post_meta( $id, 'wbtm_dropping_point', true ),
						'boarding_time'  => $leg_bp_time,
						'journey_date'   => $leg_bp_time ? date_i18n( 'D, j M Y \a\t H:i', strtotime( $leg_bp_time ) ) : '',
						'tickets'        => array(),
						'extra_services' => array_values( array_filter( $row_services ) ),
						'subtotal'       => (float) get_post_meta( $id, 'wbtm_tp', true ),
					);
				}
				$legs[ $leg_key ]['tickets'][] = $ticket;
			}

			// A leg is never charged less than the fares of the seats it holds. wbtm_tp is
			// written once at booking time as those fares plus extra services, so a stored
			// total below them was priced on a different quantity than the seats created
			// (the fractional wbtm_seat_qty[] booking of <= 6.0.4). This total is what the
			// gateway is asked for and what every checkout / confirmation screen shows.
			foreach ( $leg_fares as $leg_key => $fares ) {
				if ( $fares - $leg_totals[ $leg_key ] > 0.000001 ) {
					$leg_totals[ $leg_key ]       = $fares;
					$legs[ $leg_key ]['subtotal'] = $fares;
				}
			}

			// Present outbound before return regardless of query order.
			uksort(
				$legs,
				static function ( $a, $b ) {
					$order = array( 'departure' => 0, 'return' => 1 );
					return ( $order[ $a ] ?? 9 ) <=> ( $order[ $b ] ?? 9 );
				}
			);

			$bp_time = get_post_meta( $booking_id, 'wbtm_boarding_time', true );

			return array(
				'booking_id'     => (int) $booking_id,
				'bus_id'         => $bus_id,
				'bus_name'       => get_the_title( $bus_id ),
				'boarding_point' => get_post_meta( $booking_id, 'wbtm_boarding_point', true ),
				'dropping_point' => get_post_meta( $booking_id, 'wbtm_dropping_point', true ),
				'journey_date'   => $bp_time ? date_i18n( 'D, j M Y \a\t H:i', strtotime( $bp_time ) ) : '',
				'tickets'        => $tickets,
				'extra_services' => array_values( array_filter( $extra_services ) ),
				'total'          => array_sum( $leg_totals ),
				'legs'           => array_values( $legs ),
				'is_round_trip'  => count( $legs ) > 1,
				'status'         => get_post_meta( $booking_id, 'wbtm_order_status', true ),
				'customer_name'  => get_post_meta( $booking_id, 'wbtm_user_name', true ),
				'customer_email' => get_post_meta( $booking_id, 'wbtm_user_email', true ),
				'customer_phone' => get_post_meta( $booking_id, 'wbtm_user_phone', true ),
			);
		}

		private function mark_group_status( $booking_id, $status ) {
			$bus_id = 0;
			foreach ( self::get_group_post_ids( $booking_id ) as $id ) {
				update_post_meta( $id, 'wbtm_order_status', WBTM_Cart_Helper::synced_booking_status( $id, $status ) );
				delete_post_meta( $id, 'wbtm_awaiting_gateway' );
				if ( ! $bus_id ) {
					$bus_id = (int) get_post_meta( $id, 'wbtm_bus_id', true );
				}
			}
			$order_id = get_post_meta( $booking_id, 'wbtm_order_id', true ) ?: $booking_id;
			do_action( 'wbtm_order_status_change', $status, $bus_id, $order_id );

			// Applied standalone coupon: count usage only once a payment actually
			// settles (processing/on-hold); on failure/cancellation drop it without
			// recording so the customer can reuse the code on a retry.
			if ( class_exists( 'WBTM_Standalone_Coupon' ) && class_exists( 'WBTM_Coupon_Module' ) ) {
				$coupon = WBTM_Standalone_Coupon::get_group_coupon( $booking_id );
				if ( $coupon && in_array( $status, array( 'processing', 'on-hold' ), true ) ) {
					if ( empty( $coupon['recorded'] ) ) {
						$coupon_post_id = WBTM_Coupon_Module::find_by_code( $coupon['code'] );
						if ( $coupon_post_id ) {
							$user_id  = (int) get_post_meta( $booking_id, 'wbtm_user_id', true );
							$identity = $user_id ? 'u:' . $user_id : 'e:' . strtolower( trim( (string) get_post_meta( $booking_id, 'wbtm_user_email', true ) ) );
							WBTM_Coupon_Module::increment_usage( $coupon_post_id, $identity, $coupon['discount'] );
							$coupon['recorded'] = 1;
							update_post_meta( $booking_id, WBTM_Standalone_Coupon::COUPON_META, $coupon );
						}
					}
				} elseif ( $coupon && in_array( $status, array( 'failed', 'cancelled' ), true ) ) {
					delete_post_meta( $booking_id, WBTM_Standalone_Coupon::COUPON_META );
				}
			}

			if ( class_exists( 'WBTM_Standalone_Mail' ) ) {
				WBTM_Standalone_Mail::maybe_send_status_emails( $booking_id, $status );
			}
		}

		/**
		 * The "pay for your booking" page — where get_payment_url() sends the
		 * customer, and where the gateway redirects back to (handle_payment_return()
		 * intercepts that on init and redirects onward before this page ever renders,
		 * so which page return_url/cancel_url name doesn't otherwise matter).
		 */
		public static function get_checkout_page_url() {
			$checkout_page_id = (int) get_option( 'wbtm_checkout_page_id' );
			if ( $checkout_page_id && get_post_status( $checkout_page_id ) ) {
				return get_permalink( $checkout_page_id );
			}
			return home_url( '/' );
		}

		/**
		 * The "Booking Confirmation Page" set in Payments settings — where the
		 * customer actually lands after payment, success or not. Auto-created and
		 * pre-selected on Pro activation (see wbtm-pro.php); this fallback only
		 * matters if that page was later deleted or the setting was cleared.
		 */
		public static function get_confirmation_page_url() {
			$confirmation_page_id = (int) ( get_option( 'wbtm_payment_settings', array() )['wbtm_confirmation_page_id'] ?? 0 );
			if ( $confirmation_page_id && get_post_status( $confirmation_page_id ) ) {
				return get_permalink( $confirmation_page_id );
			}
			return home_url( '/' );
		}

		public static function get_result_page_url( $booking_id, $result ) {
			$args = array(
				'booking_id'          => $booking_id,
				'wbtm_booking_result' => $result,
			);
			// Lets the page show this booking to whoever we send there - see can_view_group().
			$signature = self::return_signature( $booking_id, self::VIEW_ACTION );
			if ( '' !== $signature ) {
				$args[ self::SIGNATURE_ARG ] = $signature;
			}
			return add_query_arg( $args, self::get_checkout_page_url() );
		}

		private function redirect_to_result( $booking_id, $result ) {
			wp_safe_redirect( self::get_result_page_url( $booking_id, $result ) );
			exit;
		}
	}
	new WBTM_Standalone_Payment();
}
