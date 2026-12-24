<?php

if ( ! defined( 'ABSPATH' ) ) { die; }

	/*
* @Author 		MagePeople Team
* Copyright: 	mage-people.com
*/
	if ( ! defined( 'ABSPATH' ) ) {
		die;
	} // Cannot access pages directly.
	if ( ! class_exists( 'WBTM_Functions' ) ) {
		class WBTM_Functions {
			/**
			 * Single source of truth for "is WooCommerce active right now?" — used to
			 * gate every WC-only sub-loader (cart/checkout hooks, hidden-product mirror,
			 * coupon-cart bridge) so the rest of the plugin (CPT, admin, search, seat
			 * plan) keeps working when WooCommerce is inactive.
			 */
			public static function is_wc_active() {
				return class_exists( 'WBTM_Global_Function' ) && WBTM_Global_Function::check_woocommerce() === 1;
			}
			public static function is_pro_active() {
				if ( class_exists( 'WBTM_Dependencies_Pro' ) || class_exists( 'Wbtm_Woocommerce_bus_Pro' ) ) {
					return true;
				}
				if ( ! function_exists( 'is_plugin_active' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
					include_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				return function_exists( 'is_plugin_active' )
					&& is_plugin_active( 'addon-bus--ticket-booking-with-seat-pro/wbtm-pro.php' )
					&& file_exists( WP_PLUGIN_DIR . '/addon-bus--ticket-booking-with-seat-pro/wbtm-pro.php' );
			}
			//*********** Booking mode (WooCommerce vs. standalone Custom Payment) ***********//

			/** Option + key the explicit Booking Mode choice is stored under. */
			const MODE_OPTION = 'wbtm_payment_settings';
			const MODE_KEY    = 'wbtm_booking_mode';

			/**
			 * Which booking engines are installed and can be configured. The standalone
			 * engine is part of the free plugin because Offline Payment is free; gateway
			 * enablement is checked separately by has_enabled_custom_payment(). PayPal
			 * and Stripe remain Pro-only.
			 *
			 * @return string 'both' | 'woocommerce_only' | 'custom_only' | 'none'
			 */
			public static function mode_availability(): string {
				$woo    = self::is_wc_active();
				$custom = true;
				if ( $woo && $custom ) {
					return 'both';
				}
				if ( $woo ) {
					return 'woocommerce_only';
				}
				if ( $custom ) {
					return 'custom_only';
				}
				return 'none';
			}

			/** True only when a real choice exists and the admin hasn't made it yet. */
			public static function needs_mode_selection(): bool {
				return 'both' === self::mode_availability() && '' === self::stored_booking_mode();
			}

			/**
			 * The admin's explicit stored choice ('woocommerce'|'standalone'), or '' if
			 * never made. Unlike the rental plugin's equivalent, there is no legacy
			 * option shape to migrate from here — this is a brand new option in the bus
			 * plugin — so this simply reads the stored value.
			 */
			public static function stored_booking_mode(): string {
				$opts = get_option( self::MODE_OPTION, array() );
				$opts = is_array( $opts ) ? $opts : array();
				if ( ! empty( $opts[ self::MODE_KEY ] ) && in_array( $opts[ self::MODE_KEY ], array( 'woocommerce', 'standalone' ), true ) ) {
					return $opts[ self::MODE_KEY ];
				}
				return '';
			}

			/**
			 * Persist an explicit mode choice and keep a legacy-style "Enable WooCommerce
			 * Payment" mirror in sync, so any future code reading that flag agrees with
			 * booking_mode(). Only meaningful when mode_availability() === 'both'.
			 */
			public static function set_booking_mode( $mode ) {
				if ( ! in_array( $mode, array( 'woocommerce', 'standalone' ), true ) ) {
					return false;
				}
				$opts                           = get_option( self::MODE_OPTION, array() );
				$opts                           = is_array( $opts ) ? $opts : array();
				$opts[ self::MODE_KEY ]         = $mode;
				$opts['wbtm_enable_wc_payment'] = ( 'woocommerce' === $mode ) ? 'on' : 'off';
				return update_option( self::MODE_OPTION, $opts );
			}

			/**
			 * Active booking mode: 'woocommerce' | 'standalone'.
			 *
			 * Auto-resolves when only one system can run, so the two payment systems can
			 * never both think they own the same booking. When WooCommerce is activated
			 * after a free Offline/Custom Payment setup, older settings may not contain
			 * an explicit mode because Standalone was previously the only available
			 * engine. In that one ambiguous state, preserve the configured Custom flow;
			 * otherwise WooCommerce remains the default.
			 */
			public static function booking_mode(): string {
				switch ( self::mode_availability() ) {
					case 'woocommerce_only':
						return 'woocommerce';
					case 'custom_only':
					case 'none':
						return 'standalone';
					case 'both':
					default:
						$stored_mode = self::stored_booking_mode();
						if ( '' !== $stored_mode ) {
							return $stored_mode;
						}
						return self::has_enabled_custom_payment() ? 'standalone' : 'woocommerce';
				}
			}

			/**
			 * Retained for parity with the rental plugin's naming: whether the
			 * WooCommerce cart/checkout should own bookings. Derived from the resolved
			 * booking mode.
			 */
			public static function wc_payment_enabled(): bool {
				return self::is_wc_active() && 'woocommerce' === self::booking_mode();
			}

			/**
			 * Whether the WooCommerce cart/checkout/order flow should be used for bookings.
			 *
			 * True only when WooCommerce is active AND the resolved mode is WooCommerce.
			 * Otherwise bookings would use a future native (standalone) flow.
			 */
			public static function use_wc(): bool {
				return self::is_wc_active() && 'woocommerce' === self::booking_mode();
			}

			/**
			 * Whether a customer must be logged in to place / view a booking, scoped to
			 * the standalone (custom payment) flow — in WooCommerce mode, WooCommerce's
			 * own account / guest-checkout settings apply instead.
			 */
			public static function login_required(): bool {
				if ( self::use_wc() ) {
					return false;
				}
				$opts = get_option( self::MODE_OPTION, array() );
				$opts = is_array( $opts ) ? $opts : array();
				$val  = isset( $opts['wbtm_require_login'] ) ? $opts['wbtm_require_login'] : 'on';
				return $val !== 'off';
			}

			/**
			 * Whether at least one custom payment method is enabled.
			 *
			 * Offline Payment is provided by the free plugin. When Pro is active it
			 * exposes its enabled PayPal, Stripe, and Offline gateways through the
			 * `wbtm_pro_enabled_payment_methods` filter.
			 */
			public static function has_enabled_custom_payment(): bool {
				// Offline is a FREE standalone gateway — it alone makes custom payment usable.
				if ( self::offline_payment_enabled() ) {
					return true;
				}
				if ( ! self::is_pro_active() ) {
					return false;
				}
				$methods = apply_filters( 'wbtm_pro_enabled_payment_methods', array() );
				return ! empty( $methods );
			}

			/**
			 * Whether the FREE Offline custom-payment method is enabled. Offline is the
			 * one standalone gateway that works without Pro (PayPal & Stripe remain Pro).
			 * Reads the same wbtm_payment_settings option the Payments screen writes.
			 */
			public static function offline_payment_enabled(): bool {
				$opts = get_option( self::MODE_OPTION, array() );
				return is_array( $opts ) && isset( $opts['wbtm_offline_enable'] ) && 'on' === $opts['wbtm_offline_enable'];
			}

			/**
			 * Whether the free plugin can actually complete a booking in this request.
			 *
			 * A working checkout path must exist for the *current* mode, not merely a
			 * plugin being active:
			 *  - WooCommerce mode: WooCommerce owns checkout, so it is always available.
			 *  - Standalone mode: free Offline Payment or a Pro PayPal/Stripe gateway
			 *    must be enabled.
			 */
			public static function is_booking_available(): bool {
				if ( self::use_wc() ) {
					return true;
				}
				return self::has_enabled_custom_payment();
			}

			public static function template_path( $file_name ): string {
				$template_path = get_stylesheet_directory() . '/templates/';
				$default_dir   = WBTM_PLUGIN_DIR . '/templates/';
				$dir           = is_dir( $template_path ) ? $template_path : $default_dir;
				$file_path     = $dir . $file_name;
				return locate_template( array( 'templates/' . $file_name ) ) ? $file_path : $default_dir . $file_name;
			}
			// Fixed by Shahnur — Pro-only full bus feature gate 2026-05-07 01:55 PM
			public static function is_full_bus_feature_enabled() {
				return self::is_pro_active();
			}
			/**
			 * Whether Pro per-stop / per-route-pair On/Off control is active.
			 */
			public static function is_route_stop_control_enabled() {
				return (bool) apply_filters( 'wbtm_enable_route_stop_control', false );
			}
			/**
			 * Whether a single route-stop row (wbtm_route_info / wbtm_return_route_info) is enabled.
			 * Missing 'enabled' defaults to true for full backward compatibility.
			 *
			 * @param array<string, mixed>|mixed $route_info
			 */
			public static function is_route_stop_enabled( $route_info ) {
				if ( ! self::is_route_stop_control_enabled() || ! is_array( $route_info ) ) {
					return true;
				}
				if ( array_key_exists( 'enabled', $route_info ) ) {
					$val = $route_info['enabled'];
					// WBTM_Global_Function::get_post_info() passes stored values through sanitize_text_field(),
					// which turns boolean false into '' and true into '1'. Treat '' when the key is explicitly present as disabled.
					if ( $val === false || $val === '' || $val === 'no' || $val === '0' || $val === 0 || $val === 'false' || $val === null ) {
						return false;
					}
				}
				return true;
			}
			/**
			 * Whether an origin -> destination pair on a given leg is active (neither stop disabled,
			 * nor the specific price-matrix row turned off).
			 *
			 * @param int    $post_id
			 * @param string $bp
			 * @param string $dp
			 * @param string $price_leg 'outbound' | 'return'
			 */
			public static function is_route_pair_enabled( $post_id, $bp, $dp, $price_leg = 'outbound' ) {
				if ( ! self::is_route_stop_control_enabled() ) {
					return true;
				}
				$price_leg = $price_leg === 'return' ? 'return' : 'outbound';
				return (bool) apply_filters( 'wbtm_is_route_pair_enabled', true, (int) $post_id, (string) $bp, (string) $dp, $price_leg );
			}
			/**
			 * Filter destination stop names by route-pair enabled state for one leg.
			 *
			 * @param int                  $post_id
			 * @param string               $start_route
			 * @param array<int, string>   $dests
			 * @param string               $price_leg
			 * @return array<int, string>
			 */
			private static function filter_enabled_route_dests( $post_id, $start_route, $dests, $price_leg = 'outbound' ) {
				if ( ! self::is_route_stop_control_enabled() || ! $post_id || ! $start_route || empty( $dests ) ) {
					return $dests;
				}
				$filtered = [];
				foreach ( $dests as $dp ) {
					if ( self::is_route_pair_enabled( $post_id, $start_route, $dp, $price_leg ) ) {
						$filtered[] = $dp;
					}
				}
				return $filtered;
			}
			//==========================//
			public static function get_bus_route( $post_id = 0, $start_route = '' ) {
				$all_routes = [];
				if ( $post_id > 0 ) {
					$all_routes = self::single_bus_route( $post_id, $start_route );
				} else {
					if ( $start_route ) {
						$bus_ids = WBTM_Query::get_bus_id( $start_route );
						if ( sizeof( $bus_ids ) > 0 ) {
							foreach ( $bus_ids as $bus_id ) {
								$routes     = self::single_bus_route( $bus_id, $start_route );
								$all_routes = array_merge( $all_routes, $routes );
							}
						}
					} else {
						$bus_ids = apply_filters( 'wbtm_route_list_bus_ids', WBTM_Global_Function::get_all_post_id( WBTM_Functions::get_cpt() ) );
						if ( sizeof( $bus_ids ) > 0 ) {
							foreach ( $bus_ids as $bus_id ) {
								$routes     = WBTM_Global_Function::get_post_info( $bus_id, 'wbtm_bus_bp_stops', [] );
								$all_routes = array_merge( $all_routes, $routes );
							}
						}
					}
				}
				return array_unique( $all_routes );
			}
			public static function single_bus_route( $post_id, $start_route = '' ) {
				$forward = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_route_info', [] );
				if ( ! $start_route ) {
					return self::single_bus_route_from_infos( $forward, '' );
				}
				$forward_dests = self::filter_enabled_route_dests(
					$post_id,
					$start_route,
					self::single_bus_route_from_infos( $forward, $start_route ),
					'outbound'
				);
				$r             = $forward_dests;

				if ( self::is_same_bus_return_enabled( $post_id ) ) {
					// Destinations reachable on the return leg from this same boarding point.
					$return_dests = [];
					foreach ( self::get_same_bus_return_route_candidates( $post_id, $forward ) as $infos ) {
						$candidate = self::filter_enabled_route_dests(
							$post_id,
							$start_route,
							self::single_bus_route_from_infos( $infos, $start_route ),
							'return'
						);
						if ( sizeof( $candidate ) > 0 ) {
							$return_dests = $candidate;
							break;
						}
					}

					/**
					 * Bidirectional stop search (Pro feature).
					 *
					 * When TRUE, a passenger boarding at an intermediate stop can pick a
					 * destination in EITHER direction, so the forward and return
					 * destination lists are merged (e.g. from Nelspruit you can reach both
					 * O.R. Tambo outbound and Marloth Park on the return leg).
					 *
					 * When FALSE (default / free), behaviour is unchanged: the return leg
					 * is only used as a fallback for terminal stops that have no forward
					 * destination (e.g. the final stop of the outbound route).
					 *
					 * @param bool   $enabled     Default false.
					 * @param int    $post_id     Bus post ID.
					 * @param string $start_route Selected boarding point.
					 */
					$bidirectional = (bool) apply_filters( 'wbtm_enable_bidirectional_route_search', false, $post_id, $start_route );

					if ( $bidirectional ) {
						// Offer every stop reachable later on EITHER physical leg (by position) so
						// intermediate->intermediate trips work even when stops are boarding-only.
						$merged = [];
						foreach ( self::get_same_bus_physical_legs( $post_id, $forward ) as $leg_idx => $leg ) {
							$leg_name  = $leg_idx === 0 ? 'outbound' : 'return';
							$leg_dests = self::filter_enabled_route_dests(
								$post_id,
								$start_route,
								self::dests_after_by_position( $leg, $start_route ),
								$leg_name
							);
							$merged = self::merge_unique_routes( $merged, $leg_dests );
						}
						$r = $merged;
					} elseif ( sizeof( $forward_dests ) === 0 ) {
						$r = $return_dests;
					}
				}
				return $r;
			}

			/**
			 * Merge two route-place lists, preserving order and removing
			 * case-insensitive duplicates.
			 *
			 * @param array<int, string> $a
			 * @param array<int, string> $b
			 * @return array<int, string>
			 */
			private static function merge_unique_routes( $a, $b ) {
				$out  = [];
				$seen = [];
				foreach ( array_merge( (array) $a, (array) $b ) as $place ) {
					$key = strtolower( (string) $place );
					if ( $place !== '' && $place !== null && ! isset( $seen[ $key ] ) ) {
						$seen[ $key ] = true;
						$out[]        = $place;
					}
				}
				return $out;
			}

			/**
			 * @param array<int, array<string, mixed>> $full_route_infos
			 * @return array<int, string>
			 */
			private static function single_bus_route_from_infos( $full_route_infos, $start_route = '' ) {
				$all_routes = [];
				$count_next = 0;
				if ( sizeof( $full_route_infos ) > 0 ) {
					foreach ( $full_route_infos as $info ) {
						if ( ! self::is_route_stop_enabled( $info ) ) {
							continue;
						}
						if ( $start_route ) {
							if ( $count_next > 0 && ( $info['type'] == 'dp' || $info['type'] == 'both' ) ) {
								$all_routes[] = $info['place'];
							}
							if ( ( $info['type'] == 'bp' || $info['type'] == 'both' ) && strtolower( (string) $info['place'] ) === strtolower( (string) $start_route ) ) {
								$count_next = 1;
							}
						} else {
							if ( $info['type'] == 'bp' || $info['type'] == 'both' ) {
								$all_routes[] = $info['place'];
							}
						}
					}
				}
				return $all_routes;
			}

			public static function is_same_bus_return_enabled( $post_id ) {
				return WBTM_Global_Function::get_post_info( $post_id, 'wbtm_same_bus_return_enabled', 'no' ) === 'yes';
			}

			/**
			 * Reverse outbound stops for return direction; swap bp/dp types.
			 *
			 * @param array<int, array<string, mixed>> $route_infos
			 * @return array<int, array<string, mixed>>
			 */
			public static function reverse_wbtm_route_infos( $route_infos ) {
				if ( ! is_array( $route_infos ) || count( $route_infos ) < 2 ) {
					return is_array( $route_infos ) ? $route_infos : [];
				}
				$rev = array_reverse( $route_infos );
				foreach ( $rev as $k => $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}
					$t = isset( $row['type'] ) ? $row['type'] : '';
					if ( $t === 'bp' ) {
						$rev[ $k ]['type'] = 'dp';
					} elseif ( $t === 'dp' ) {
						$rev[ $k ]['type'] = 'bp';
					}
				}
				return $rev;
			}

			/**
			 * Ordered return-route definitions to try when same-bus return is on (custom timetable may be entered forward or reverse).
			 *
			 * @param array<int, array<string, mixed>> $forward_route_infos
			 * @return array<int, array<int, array<string, mixed>>>
			 */
			private static function get_same_bus_return_route_candidates( $post_id, $forward_route_infos ) {
				$custom = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_return_route_info', [] );
				$rev_forward = self::reverse_wbtm_route_infos( $forward_route_infos );
				$out         = [];
				if ( is_array( $custom ) && count( $custom ) > 1 ) {
					$out[] = $custom;
					$out[] = self::reverse_wbtm_route_infos( $custom );
				}
				$out[] = $rev_forward;
				return $out;
			}

			/**
			 * Whether this place can be used as a boarding point on the route row list.
			 *
			 * @param array<int, array<string, mixed>> $route_infos
			 */
			private static function wbtm_route_infos_has_boarding_place( $route_infos, $place ) {
				if ( ! is_array( $route_infos ) || $place === '' || $place === null ) {
					return false;
				}
				foreach ( $route_infos as $row ) {
					if ( ! is_array( $row ) || ! isset( $row['place'] ) || ! self::is_route_stop_enabled( $row ) ) {
						continue;
					}
					$t = isset( $row['type'] ) ? $row['type'] : '';
					if ( ( $t === 'bp' || $t === 'both' ) && strtolower( (string) $row['place'] ) === strtolower( (string) $place ) ) {
						return true;
					}
				}
				return false;
			}

			/**
			 * Whether start can board before end can drop along the ordered route (bp/both then later dp/both).
			 *
			 * @param array<int, array<string, mixed>> $route_infos
			 */
			private static function wbtm_route_infos_support_od_leg( $route_infos, $start_route, $end_route ) {
				if ( ! is_array( $route_infos ) || $start_route === '' || $end_route === '' ) {
					return false;
				}
				$started = false;
				foreach ( $route_infos as $row ) {
					if ( ! is_array( $row ) || ! isset( $row['place'] ) || ! self::is_route_stop_enabled( $row ) ) {
						continue;
					}
					$t = isset( $row['type'] ) ? $row['type'] : '';
					if ( ! $started && ( $t === 'bp' || $t === 'both' ) && strtolower( (string) $row['place'] ) === strtolower( (string) $start_route ) ) {
						$started = true;
						continue;
					}
					if ( $started && ( $t === 'dp' || $t === 'both' ) && strtolower( (string) $row['place'] ) === strtolower( (string) $end_route ) ) {
						return true;
					}
				}
				return false;
			}

			/**
		 * @param array<int, string> $dir
		 */
			public static function route_place_index( $dir, $place ) {
				if ( ! is_array( $dir ) || $place === '' || $place === null ) {
					return null;
				}
				foreach ( $dir as $i => $p ) {
					if ( strtolower( (string) $p ) === strtolower( (string) $place ) ) {
						return (int) $i;
					}
				}
				return null;
			}

			public static function resolve_price_leg_for_od_pair( $post_id, $start_route, $end_route, $fallback_leg = 'outbound' ) {
				$fallback_leg = $fallback_leg === 'return' ? 'return' : 'outbound';
				if ( ! $post_id || ! $start_route || ! $end_route ) {
					return $fallback_leg;
				}
				$resolved = self::resolve_od_leg( $post_id, $start_route, $end_route );
				return $resolved['leg'] !== null ? $resolved['leg'] : $fallback_leg;
			}

			/**
			 * Route rows used for date/time math (forward vs return leg).
			 *
			 * @param array<int, array<string, mixed>>|null $forward_route_infos
			 * @return array<int, array<string, mixed>>
			 */
			public static function resolve_route_infos_for_od_pair( $post_id, $start_route, $end_route, $forward_route_infos = null ) {
				$resolved = self::resolve_od_leg( $post_id, $start_route, $end_route, $forward_route_infos );
				return $resolved['route_infos'];
			}

			/**
			 * Decide which leg (outbound vs return) and which route-row set serves an
			 * origin/destination pair, choosing the leg that connects the two stops with
			 * the SHORTEST forward (non day-wrapping) travel time.
			 *
			 * This is more robust than ordering stops via the stored `wbtm_route_direction`
			 * list: on a bidirectional "same bus return" trip a pair such as Berlin -> Hamburg
			 * exists on BOTH legs (outbound 07:00->08:00 and the reversed return 14:00->13:00+1d).
			 * We always want the natural same-day leg, regardless of how the direction array
			 * happens to be ordered.
			 *
			 * @param array<int, array<string, mixed>>|null $forward_route_infos
			 * @return array{leg: string|null, route_infos: array<int, array<string, mixed>>}
			 */
			private static function resolve_od_leg( $post_id, $start_route, $end_route, $forward_route_infos = null ) {
				if ( $forward_route_infos === null ) {
					$forward_route_infos = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_route_info', [] );
				}
				if ( ! is_array( $forward_route_infos ) ) {
					$forward_route_infos = [];
				}
				$result = [ 'leg' => null, 'route_infos' => $forward_route_infos ];
				if ( count( $forward_route_infos ) < 2 || ! $start_route || ! $end_route ) {
					return $result;
				}

				$same_bus_return = $post_id && self::is_same_bus_return_enabled( $post_id );

				// Physical legs the bus actually runs (index 0 = outbound, 1 = return).
				$candidates = $same_bus_return
					? self::get_same_bus_physical_legs( $post_id, $forward_route_infos )
					: [ $forward_route_infos ];

				$ref_date = current_time( 'Y-m-d' );
				$best_dur = null;
				foreach ( $candidates as $index => $candidate_rows ) {
					$candidate_leg = $index === 0 ? 'outbound' : 'return';
					if ( ! self::is_route_pair_enabled( $post_id, $start_route, $end_route, $candidate_leg ) ) {
						continue;
					}
					// Same-bus-return (bidirectional) buses connect any stop to a later stop on a
					// leg regardless of bp/dp type; normal buses honour the configured types.
					$supported = $same_bus_return
						? self::route_infos_support_od_by_position( $candidate_rows, $start_route, $end_route )
						: self::wbtm_route_infos_support_od_leg( $candidate_rows, $start_route, $end_route );
					if ( ! $supported ) {
						continue;
					}
					$times = self::od_leg_times_from_infos( $post_id, $candidate_rows, $start_route, $end_route, $ref_date );
					if ( empty( $times ) ) {
						continue;
					}
					$duration = strtotime( $times['dp_time'] ) - strtotime( $times['bp_time'] );
					// Strict "<" so the outbound leg (checked first) wins ties.
					if ( $best_dur === null || $duration < $best_dur ) {
						$best_dur               = $duration;
						$result['leg']         = $candidate_leg;
						$result['route_infos'] = $candidate_rows;
					}
				}
				return $result;
			}

			/**
			 * The two physical legs a same-bus-return bus runs: [outbound, return].
			 * The return leg is the custom return timetable when set, else the reversed outbound.
			 *
			 * @param array<int, array<string, mixed>> $forward_route_infos
			 * @return array<int, array<int, array<string, mixed>>>
			 */
			private static function get_same_bus_physical_legs( $post_id, $forward_route_infos ) {
				$legs   = [ $forward_route_infos ];
				$custom = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_return_route_info', [] );
				if ( is_array( $custom ) && count( $custom ) > 1 ) {
					$legs[] = $custom;
				} else {
					$legs[] = self::reverse_wbtm_route_infos( $forward_route_infos );
				}
				return $legs;
			}

			/**
			 * Stops reachable after $start_route on a leg, by position (ignoring bp/dp type).
			 *
			 * @param array<int, array<string, mixed>> $route_infos
			 * @return array<int, string>
			 */
			private static function dests_after_by_position( $route_infos, $start_route ) {
				$out     = [];
				$started = false;
				if ( is_array( $route_infos ) ) {
					foreach ( $route_infos as $row ) {
						if ( ! is_array( $row ) || ! isset( $row['place'] ) || $row['place'] === '' || ! self::is_route_stop_enabled( $row ) ) {
							continue;
						}
						if ( $started ) {
							$out[] = $row['place'];
						} elseif ( strtolower( (string) $row['place'] ) === strtolower( (string) $start_route ) ) {
							$started = true;
						}
					}
				}
				return $out;
			}

			/**
			 * Whether $end_route appears after $start_route on a leg, by position (type-agnostic).
			 *
			 * @param array<int, array<string, mixed>> $route_infos
			 */
			private static function route_infos_support_od_by_position( $route_infos, $start_route, $end_route ) {
				if ( ! is_array( $route_infos ) || $start_route === '' || $end_route === '' ) {
					return false;
				}
				$started = false;
				foreach ( $route_infos as $row ) {
					if ( ! is_array( $row ) || ! isset( $row['place'] ) || ! self::is_route_stop_enabled( $row ) ) {
						continue;
					}
					$place = strtolower( (string) $row['place'] );
					if ( ! $started && $place === strtolower( (string) $start_route ) ) {
						$started = true;
						continue;
					}
					if ( $started && $place === strtolower( (string) $end_route ) ) {
						return true;
					}
				}
				return false;
			}

			/**
			 * Boarding/dropping datetimes for an OD pair within a specific set of route rows on a
			 * given date, honouring day-wrapping. Same-bus-return buses match stops by position
			 * (type-agnostic) so a boarding-only intermediate stop still yields times when used as
			 * a drop point in the opposite direction.
			 *
			 * @param array<int, array<string, mixed>> $route_infos
			 * @return array<string, string>
			 */
			private static function od_leg_times_from_infos( $post_id, $route_infos, $start_route, $end_route, $date ) {
				if ( ! is_array( $route_infos ) || count( $route_infos ) < 2 || ! $start_route || ! $end_route || ! $date ) {
					return [];
				}
				$ignore_types = $post_id && self::is_same_bus_return_enabled( $post_id );
				$expanded = self::get_route_all_date_info( $post_id, [ gmdate( 'Y-m-d', strtotime( $date ) ) ], $route_infos );
				foreach ( $expanded as $rows ) {
					$bp_time = '';
					foreach ( $rows as $info ) {
						if ( ! self::is_route_stop_enabled( $info ) ) {
							continue;
						}
						$is_bp = $ignore_types || $info['type'] === 'bp' || $info['type'] === 'both';
						$is_dp = $ignore_types || $info['type'] === 'dp' || $info['type'] === 'both';
						if ( ! $bp_time && $is_bp && strtolower( (string) $info['place'] ) === strtolower( (string) $start_route ) ) {
							$bp_time = $info['time'];
							continue;
						}
						if ( $bp_time && $is_dp && strtolower( (string) $info['place'] ) === strtolower( (string) $end_route ) ) {
							return [ 'bp_time' => $bp_time, 'dp_time' => $info['time'] ];
						}
					}
				}
				return [];
			}

			/**
			 * Public: boarding/dropping datetimes for an OD pair on a date, using the
			 * automatically resolved leg (outbound vs return).
			 *
			 * @return array<string, string>
			 */
			public static function get_od_leg_datetimes( $post_id, $start_route, $end_route, $date ) {
				if ( ! $post_id || ! $start_route || ! $end_route || ! $date ) {
					return [];
				}
				$route_infos = self::resolve_route_infos_for_od_pair( $post_id, $start_route, $end_route );
				return self::od_leg_times_from_infos( $post_id, $route_infos, $start_route, $end_route, $date );
			}

			/**
			 * Earliest operational date on/after $r_date whose return bus departs at or after
			 * $floor_ts (the outbound arrival). Lets a same-day round trip whose mirror leg only
			 * runs earlier in the day roll forward to the next available day.
			 *
			 * @param int $floor_ts Unix timestamp the return boarding must be >=.
			 * @return string Y-m-d
			 */
			public static function resolve_return_date_after( $post_id, $return_start, $return_end, $r_date, $floor_ts ) {
				$base = $r_date ? gmdate( 'Y-m-d', strtotime( $r_date ) ) : '';
				if ( ! $post_id || ! $return_start || ! $return_end || ! $base || ! $floor_ts ) {
					return $base;
				}
				$dates = self::get_route_date( $post_id, $return_start );
				$dates = array_unique( is_array( $dates ) ? $dates : [] );
				usort( $dates, 'WBTM_Global_Function::sort_date' );
				foreach ( $dates as $date ) {
					$date = gmdate( 'Y-m-d', strtotime( $date ) );
					if ( strtotime( $date ) < strtotime( $base ) ) {
						continue;
					}
					$times = self::get_od_leg_datetimes( $post_id, $return_start, $return_end, $date );
					if ( ! empty( $times ) && strtotime( $times['bp_time'] ) >= $floor_ts ) {
						return $date;
					}
				}
				return $base;
			}

			/**
			 * Boarding dates from a given route definition (forward or return).
			 *
			 * @param array<int, array<string, mixed>> $route_infos_raw
			 * @return array<int, string>
			 */
			private static function collect_boarding_dates_for_route_infos( $post_id, $date_infos, $route_infos_raw, $start_route ) {
				$out = [];
				if ( ! is_array( $route_infos_raw ) || count( $route_infos_raw ) === 0 || ! $start_route ) {
					return $out;
				}
				$expanded = self::get_route_all_date_info( $post_id, $date_infos, $route_infos_raw );
				foreach ( $expanded as $route_info ) {
					if ( sizeof( $route_info ) > 0 ) {
						foreach ( $route_info as $info ) {
							if ( ! self::is_route_stop_enabled( $info ) ) {
								continue;
							}
							if ( ( $info['type'] === 'bp' || $info['type'] === 'both' ) && strtolower( (string) $start_route ) === strtolower( (string) $info['place'] ) ) {
								$out[] = gmdate( 'Y-m-d', strtotime( $info['time'] ) );
							}
						}
					}
				}
				return $out;
			}

			public static function default_ticket_types() {
				return [
					[
						'id'    => 'adult',
						'label' => WBTM_Translations::text_adult(),
					],
					[
						'id'    => 'child',
						'label' => WBTM_Translations::text_child(),
					],
					[
						'id'    => 'infant',
						'label' => WBTM_Translations::text_infant(),
					],
				];
			}

			public static function legacy_ticket_type_aliases() {
				return [
					'adult'  => 'adult',
					'0'      => 'adult',
					0        => 'adult',
					'child'  => 'child',
					'1'      => 'child',
					1        => 'child',
					'infant' => 'infant',
					'2'      => 'infant',
					2        => 'infant',
				];
			}

			public static function generate_ticket_type_id( $raw_id = '', $label = '', $used_ids = [], $index = 0 ) {
				$ticket_type_id = sanitize_key( $raw_id );
				if ( ! $ticket_type_id && $label ) {
					$ticket_type_id = str_replace( '-', '_', sanitize_title( $label ) );
				}
				if ( ! $ticket_type_id ) {
					$ticket_type_id = 'ticket_type_' . ( absint( $index ) + 1 );
				}
				$base_ticket_type_id = $ticket_type_id;
				$suffix              = 2;
				while ( in_array( $ticket_type_id, $used_ids, true ) ) {
					$ticket_type_id = $base_ticket_type_id . '_' . $suffix;
					$suffix ++;
				}
				return $ticket_type_id;
			}

			public static function get_ticket_types( $post_id = 0 ) {
				$stored_ticket_types = $post_id > 0 ? WBTM_Global_Function::get_post_info( $post_id, 'wbtm_ticket_types', [] ) : [];
				$source_ticket_types = is_array( $stored_ticket_types ) && sizeof( $stored_ticket_types ) > 0 ? $stored_ticket_types : self::default_ticket_types();
				$ticket_types        = [];
				$used_ids            = [];

				foreach ( $source_ticket_types as $index => $ticket_type ) {
					if ( ! is_array( $ticket_type ) ) {
						$ticket_type = [
							'label' => $ticket_type,
						];
					}
					$label = array_key_exists( 'label', $ticket_type ) ? sanitize_text_field( $ticket_type['label'] ) : '';
					if ( ! $label && array_key_exists( 'name', $ticket_type ) ) {
						$label = sanitize_text_field( $ticket_type['name'] );
					}
					if ( ! $label && array_key_exists( 'id', $ticket_type ) ) {
						$label = self::get_ticket_name( $ticket_type['id'] );
					}
					if ( ! $label ) {
						continue;
					}
					$requested_id = array_key_exists( 'id', $ticket_type ) ? $ticket_type['id'] : '';
					if ( ! $requested_id && array_key_exists( 'slug', $ticket_type ) ) {
						$requested_id = $ticket_type['slug'];
					}
					$ticket_type_id = self::generate_ticket_type_id( $requested_id, $label, $used_ids, $index );
					$ticket_types[] = [
						'id'    => $ticket_type_id,
						'label' => $label,
					];
					$used_ids[] = $ticket_type_id;
				}

				return sizeof( $ticket_types ) > 0 ? $ticket_types : self::default_ticket_types();
			}

			public static function get_ticket_type_map( $post_id = 0 ) {
				$ticket_type_map = [];
				foreach ( self::get_ticket_types( $post_id ) as $ticket_type ) {
					$ticket_type_map[ $ticket_type['id'] ] = $ticket_type['label'];
				}
				return $ticket_type_map;
			}

			public static function get_ticket_price_by_type( $price_info, $ticket_type_id ) {
				$ticket_type_id = (string) $ticket_type_id;
				$dynamic_prices = array_key_exists( 'wbtm_ticket_prices', $price_info ) && is_array( $price_info['wbtm_ticket_prices'] ) ? $price_info['wbtm_ticket_prices'] : [];
				if ( array_key_exists( $ticket_type_id, $dynamic_prices ) && $dynamic_prices[ $ticket_type_id ] !== '' ) {
					return (float) $dynamic_prices[ $ticket_type_id ];
				}

				$legacy_aliases = self::legacy_ticket_type_aliases();
				$legacy_ticket  = array_key_exists( $ticket_type_id, $legacy_aliases ) ? $legacy_aliases[ $ticket_type_id ] : $ticket_type_id;
				if ( $legacy_ticket === 'adult' && array_key_exists( 'wbtm_bus_price', $price_info ) && $price_info['wbtm_bus_price'] !== '' ) {
					return (float) $price_info['wbtm_bus_price'];
				}
				if ( $legacy_ticket === 'child' && array_key_exists( 'wbtm_bus_child_price', $price_info ) && $price_info['wbtm_bus_child_price'] !== '' ) {
					return (float) $price_info['wbtm_bus_child_price'];
				}
				if ( $legacy_ticket === 'infant' && array_key_exists( 'wbtm_bus_infant_price', $price_info ) && $price_info['wbtm_bus_infant_price'] !== '' ) {
					return (float) $price_info['wbtm_bus_infant_price'];
				}
				return '';
			}

			/**
			 * Passenger types for the per-seat pricing modal: any type with at least one route fare in
			 * wbtm_bus_prices, or a non-empty saved per-seat override (so existing overrides stay editable).
			 *
			 * @param int $post_id Bus post ID.
			 * @return array<int, array{id: string, label: string}>
			 */
			public static function get_ticket_types_for_seat_price_modal( $post_id ) {
				$post_id = absint( $post_id );
				if ( ! $post_id || ! self::is_pro_active() ) {
					return [];
				}
				$all_types = self::get_ticket_types( $post_id );
				if ( empty( $all_types ) ) {
					return [];
				}
				$has_route = [];
				$price_infos = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_bus_prices', [] );
				if ( is_array( $price_infos ) && sizeof( $price_infos ) > 0 ) {
					foreach ( $all_types as $tt ) {
						$tid = (string) $tt['id'];
						foreach ( $price_infos as $row ) {
							$p = self::get_ticket_price_by_type( $row, $tid );
							if ( $p !== '' ) {
								$has_route[ $tid ] = true;
								break;
							}
						}
					}
				}
				$has_override = [];
				$overrides    = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_seat_price_overrides', [] );
				if ( is_array( $overrides ) && sizeof( $overrides ) > 0 ) {
					foreach ( $overrides as $row ) {
						if ( ! is_array( $row ) ) {
							continue;
						}
						foreach ( $row as $tid => $val ) {
							if ( $val !== '' && $val !== null ) {
								$has_override[ (string) $tid ] = true;
							}
						}
					}
				}
				$out = [];
				foreach ( $all_types as $tt ) {
					$tid = (string) $tt['id'];
					if ( ! empty( $has_route[ $tid ] ) || ! empty( $has_override[ $tid ] ) ) {
						$out[] = $tt;
					}
				}
				return $out;
			}

			public static function get_legacy_price_fields( $ticket_prices = [] ) {
				return [
					'wbtm_bus_price'        => array_key_exists( 'adult', $ticket_prices ) ? $ticket_prices['adult'] : '',
					'wbtm_bus_child_price'  => array_key_exists( 'child', $ticket_prices ) ? $ticket_prices['child'] : '',
					'wbtm_bus_infant_price' => array_key_exists( 'infant', $ticket_prices ) ? $ticket_prices['infant'] : '',
				];
			}

			/**
			 * Outbound vs return fares: rows with wbtm_price_leg === 'return' are used when $price_leg is 'return'.
			 * Missing wbtm_price_leg on stored rows counts as outbound. If no return row matches, falls back to outbound.
			 *
			 * @param bool $try_reverse_return When leg is return, try swapped boarding/dropping on return-priced rows once (avoids recursion).
			 */
			public static function get_ticket_info( $post_id, $start_route, $end_route, $price_leg = 'outbound', $try_reverse_return = true ) {
				$price_leg    = self::resolve_price_leg_for_od_pair( $post_id, $start_route, $end_route, $price_leg );
				if ( $post_id && $start_route && $end_route && ! self::is_route_pair_enabled( $post_id, $start_route, $end_route, $price_leg ) ) {
					return [];
				}
				$ticket_infos = [];
				if ( $post_id && $start_route && $end_route ) {
					$price_infos  = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_bus_prices', [] );
					$ticket_types = self::get_ticket_types( $post_id );

					if ( sizeof( $price_infos ) > 0 ) {
						foreach ( $price_infos as $price_info ) {
							$row_leg = ( isset( $price_info['wbtm_price_leg'] ) && $price_info['wbtm_price_leg'] === 'return' ) ? 'return' : 'outbound';
							if ( $row_leg !== $price_leg ) {
								continue;
							}
							if ( strtolower( (string) $price_info['wbtm_bus_bp_price_stop'] ) === strtolower( (string) $start_route ) && strtolower( (string) $price_info['wbtm_bus_dp_price_stop'] ) === strtolower( (string) $end_route ) ) {
								foreach ( $ticket_types as $ticket_type ) {
									$ticket_price = self::get_ticket_price_by_type( $price_info, $ticket_type['id'] );
									if ( $ticket_price !== '' ) {
										$ticket_infos[] = [
											'name'  => $ticket_type['label'],
											'price' => WBTM_Global_Function::get_wc_raw_price( $post_id, $ticket_price ),
											'type'  => $ticket_type['id'],
										];
									}
								}
							}
						}
					}
				}
				if ( sizeof( $ticket_infos ) === 0 && $try_reverse_return
					&& ( $price_leg === 'return' || self::is_same_bus_return_enabled( $post_id ) ) ) {
					// On a same-bus-return bus a city-pair is the same physical segment in both
					// directions, so when this direction has no fare row configured, fall back to
					// the mirror pair's fare (resolve_price_leg picks the right leg for it).
					$reverse = self::get_ticket_info( $post_id, $end_route, $start_route, $price_leg, false );
					if ( sizeof( $reverse ) > 0 ) {
						return $reverse;
					}
					if ( $price_leg !== 'outbound' ) {
						return self::get_ticket_info( $post_id, $start_route, $end_route, 'outbound', false );
					}
				}
				return $ticket_infos;
			}

			public static function get_full_bus_pricing( $post_id, $start_route, $end_route, $price_leg = 'outbound', $try_reverse_return = true ) {
				if ( ! self::is_full_bus_feature_enabled() ) {
					return [];
				}
				$price_leg = self::resolve_price_leg_for_od_pair( $post_id, $start_route, $end_route, $price_leg );
				if ( $post_id && $start_route && $end_route && ! self::is_route_pair_enabled( $post_id, $start_route, $end_route, $price_leg ) ) {
					return [];
				}
				if ( $post_id && $start_route && $end_route ) {
					$price_infos = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_bus_prices', [] );
					if ( sizeof( $price_infos ) > 0 ) {
						foreach ( $price_infos as $price_info ) {
							$row_leg = ( isset( $price_info['wbtm_price_leg'] ) && $price_info['wbtm_price_leg'] === 'return' ) ? 'return' : 'outbound';
							if ( $row_leg !== $price_leg ) {
								continue;
							}
							if (
								strtolower( (string) $price_info['wbtm_bus_bp_price_stop'] ) === strtolower( (string) $start_route ) &&
								strtolower( (string) $price_info['wbtm_bus_dp_price_stop'] ) === strtolower( (string) $end_route ) &&
								isset( $price_info['wbtm_full_bus_price'] ) &&
								$price_info['wbtm_full_bus_price'] !== ''
							) {
								$base_price = WBTM_Global_Function::get_wc_raw_price( $post_id, (float) $price_info['wbtm_full_bus_price'] );
								$discount = self::calculate_full_bus_discount( $post_id, $base_price, isset( $price_info['wbtm_full_bus_discount'] ) ? $price_info['wbtm_full_bus_discount'] : '' );
								$discount = min( (float) $base_price, max( 0, (float) $discount ) );
								return [
									'base_price' => (float) $base_price,
									'discount'   => $discount,
									'final_price' => max( 0, (float) $base_price - $discount ),
								];
							}
						}
					}
				}
				if ( $price_leg === 'return' && $try_reverse_return ) {
					$reverse_return_price = self::get_full_bus_pricing( $post_id, $end_route, $start_route, 'return', false );
					if ( sizeof( $reverse_return_price ) > 0 ) {
						return $reverse_return_price;
					}
					return self::get_full_bus_pricing( $post_id, $start_route, $end_route, 'outbound', false );
				}
				return [];
			}

			public static function get_full_bus_price( $post_id, $start_route, $end_route, $price_leg = 'outbound', $try_reverse_return = true ) {
				$pricing = self::get_full_bus_pricing( $post_id, $start_route, $end_route, $price_leg, $try_reverse_return );
				return sizeof( $pricing ) > 0 ? $pricing['final_price'] : '';
			}

			public static function calculate_full_bus_discount( $post_id, $base_price, $discount_value ) {
				$discount_value = trim( (string) $discount_value );
				if ( $discount_value === '' ) {
					return 0;
				}
				if ( substr( $discount_value, -1 ) === '%' ) {
					$percent = max( 0, (float) str_replace( '%', '', $discount_value ) );
					$percent = min( 100, $percent );
					return ( (float) $base_price * $percent ) / 100;
				}
				return WBTM_Global_Function::get_wc_raw_price( $post_id, max( 0, (float) $discount_value ) );
			}

			public static function full_bus_booking_button( $post_id, $all_info, $date, $price_leg = 'outbound', $btn_show = '' ) {
				if ( ! self::is_full_bus_feature_enabled() ) {
					return '';
				}
				if ( ! is_array( $all_info ) || empty( $all_info['bp'] ) || empty( $all_info['dp'] ) || empty( $all_info['available_seat'] ) || empty( $all_info['total_seat'] ) ) {
					return '';
				}
				if ( (int) $all_info['available_seat'] < (int) $all_info['total_seat'] ) {
					return '';
				}
				$full_bus_pricing = self::get_full_bus_pricing( $post_id, $all_info['bp'], $all_info['dp'], $price_leg );
				$full_bus_price = sizeof( $full_bus_pricing ) > 0 ? $full_bus_pricing['final_price'] : '';
				if ( $full_bus_price === '' || (float) $full_bus_price <= 0 ) {
					return '';
				}
				ob_start();
				?>
				<div class="wbtm-full-bus-booking <?php echo esc_attr( $btn_show ); ?>">
					<button
						type="button"
						class="_themeButton_xs wbtm_full_bus_book_now"
						data-bus-id="<?php echo esc_attr( $post_id ); ?>"
						data-start-point="<?php echo esc_attr( $all_info['start_point'] ); ?>"
						data-start-time="<?php echo esc_attr( $all_info['start_time'] ); ?>"
						data-bp-place="<?php echo esc_attr( $all_info['bp'] ); ?>"
						data-bp-time="<?php echo esc_attr( $all_info['bp_time'] ); ?>"
						data-dp-place="<?php echo esc_attr( $all_info['dp'] ); ?>"
						data-dp-time="<?php echo esc_attr( $all_info['dp_time'] ); ?>"
						data-date="<?php echo esc_attr( $date ); ?>"
						data-price-leg="<?php echo esc_attr( $price_leg ); ?>"
						data-price="<?php echo esc_attr( $full_bus_price ); ?>"
						data-available-seat="<?php echo esc_attr( $all_info['available_seat'] ); ?>"
						data-form-nonce="<?php echo esc_attr( wp_create_nonce( 'wbtm_form_nonce' ) ); ?>"
						data-loading-text="<?php echo esc_attr__( 'Booking full bus...', 'bus-ticket-booking-with-seat-reservation' ); ?>"
					>
						<?php esc_html_e( 'Book Full Bus', 'bus-ticket-booking-with-seat-reservation' ); ?>
					</button>
					<div class="wbtm-full-bus-tooltip">
						<button type="button" class="wbtm-full-bus-tooltip-toggle" aria-expanded="false" aria-label="<?php esc_attr_e( 'Full bus price details', 'bus-ticket-booking-with-seat-reservation' ); ?>">
							<span aria-hidden="true">?</span>
						</button>
						<div class="wbtm-full-bus-tooltip-panel" role="status">
							<span><?php esc_html_e( 'Full Bus', 'bus-ticket-booking-with-seat-reservation' ); ?></span>
							<?php if ( ! empty( $full_bus_pricing['discount'] ) ) { ?>
								<del><?php echo wp_kses_post( WBTM_Global_Function::format_price( $full_bus_pricing['base_price'] ) ); ?></del>
								<small><?php echo esc_html( sprintf( __( 'Discount %s', 'bus-ticket-booking-with-seat-reservation' ), wp_strip_all_tags( WBTM_Global_Function::format_price( $full_bus_pricing['discount'] ) ) ) ); ?></small>
							<?php } ?>
							<strong><?php echo wp_kses_post( WBTM_Global_Function::format_price( $full_bus_price ) ); ?></strong>
						</div>
					</div>
				</div>
				<?php
				return ob_get_clean();
			}

			/**
			 * From booking AJAX / add-to-cart POST.
			 */
			public static function get_requested_price_leg() {
				if ( empty( $_POST['wbtm_price_leg'] ) ) {
					return 'outbound';
				}
				$leg = sanitize_text_field( wp_unslash( $_POST['wbtm_price_leg'] ) );
				return $leg === 'return' ? 'return' : 'outbound';
			}
			public static function get_ticket_name( $type = 0, $post_id = 0 ) {
				$ticket_type_map = self::get_ticket_type_map( $post_id );
				if ( array_key_exists( $type, $ticket_type_map ) ) {
					return $ticket_type_map[ $type ];
				}

				$legacy_aliases = self::legacy_ticket_type_aliases();
				$legacy_ticket  = array_key_exists( $type, $legacy_aliases ) ? $legacy_aliases[ $type ] : '';
				if ( $legacy_ticket && array_key_exists( $legacy_ticket, $ticket_type_map ) ) {
					return $ticket_type_map[ $legacy_ticket ];
				}

				if ( is_string( $type ) && $type !== '' ) {
					return ucwords( str_replace( [ '_', '-' ], ' ', $type ) );
				}
				return '';
			}
			public static function get_route_all_date_info( $post_id, $all_dates = [], $route_infos_override = null ) {
				$all_dates   = sizeof( $all_dates ) > 0 ? $all_dates : self::get_post_date( $post_id );
				$all_infos   = [];
				$route_infos = $route_infos_override !== null
					? $route_infos_override
					: WBTM_Global_Function::get_post_info( $post_id, 'wbtm_route_info', [] );

				if ( sizeof( $all_dates ) > 0 ) {
					foreach ( $all_dates as $date ) {
						if ( $date ) {
							$prev_date      = $date;
							$prev_full_date = $date;
							$count          = 0;
							$start_day      = gmdate( 'Y-m-d', strtotime( $date ) );
							foreach ( $route_infos as $info ) {
								$current_date = gmdate( 'Y-m-d H:i', strtotime( $prev_date . ' ' . $info['time'] ) );
								// "Next Day Dropping" means "after midnight of the departure day", so apply
								// it only while the route is still on that day. $prev_date already carries
								// every earlier day shift; adding another day for each flagged stop pushed
								// the 2nd post-midnight stop to day +2 (04:00 -> 05:05 showed as 25h 5m).
								// It is a dropping-stop option: the editor hides the checkbox on boarding
								// stops, so a flag left on one is stale (5.4.x saved every ticked box onto
								// stop #2) and would silently push the rest of the route a day later.
								if ( isset( $info['next_day'] ) && $info['next_day'] == '1' && ( $info['type'] ?? '' ) !== 'bp' && gmdate( 'Y-m-d', strtotime( $current_date ) ) === $start_day ) {
									$current_date = gmdate( 'Y-m-d H:i', strtotime( $current_date . ' +1 day' ) );
								}
								if ($count > 0) {
									if ( strtotime( $prev_full_date ) > strtotime( $current_date ) ) {
										$current_date = gmdate( 'Y-m-d H:i', strtotime( $current_date . ' +1 day' ) );
									}
								}
								$info['time']    = $current_date;
								$info['next_day'] = isset($info['next_day']) ? $info['next_day'] : '0';
								$all_infos[ $date ][] = $info;
								$prev_full_date       = $current_date;
								$prev_date            = gmdate( 'Y-m-d', strtotime( $current_date ) );
								$count ++;
							}
						}
					}
				}
				return $all_infos;
		}

			public static function get_bus_all_info( $post_id, $date, $start_route, $end_route, $price_leg = 'outbound' ) {
				if ( $post_id > 0 && $date && $start_route && $end_route ) {
					$resolved_leg_slug = self::resolve_price_leg_for_od_pair( $post_id, $start_route, $end_route, $price_leg );
					if ( ! self::is_route_pair_enabled( $post_id, $start_route, $end_route, $resolved_leg_slug ) ) {
						return [];
					}
					$all_dates        = WBTM_Functions::get_post_date( $post_id );
					$resolved_leg     = self::resolve_route_infos_for_od_pair( $post_id, $start_route, $end_route );
					// Same-bus-return buses connect stops by position, so a boarding-only intermediate
					// stop can still serve as a drop point on the opposite-direction leg.
					$ignore_types     = self::is_same_bus_return_enabled( $post_id );
					$route_date_infos = WBTM_Functions::get_route_all_date_info( $post_id, $all_dates, $resolved_leg );
					if ( sizeof( $route_date_infos ) > 0 ) {
						foreach ( $route_date_infos as $route_info ) {
							$bp_date = '';
							if ( sizeof( $route_info ) > 0 ) {
								foreach ( $route_info as $info ) {
									if ( ! self::is_route_stop_enabled( $info ) ) {
										continue;
									}
									if ( strtolower( (string) $start_route ) === strtolower( (string) $info['place'] ) && ( $ignore_types || $info['type'] == 'bp' || $info['type'] == 'both' ) && strtotime( $date ) == strtotime( gmdate( 'Y-m-d', strtotime( $info['time'] ) ) ) ) {
										$bp_date = $info['time'];
									}
									if ( $bp_date && strtolower( (string) $end_route ) === strtolower( (string) $info['place'] ) && ( $ignore_types || $info['type'] == 'dp' || $info['type'] == 'both' ) ) {
										// Ticket-sale deadline = operational buffer AND the optional
										// admin "Ticket Sale Cut-off" (whichever closes sales first),
										// evaluated in the WordPress timezone.
										if ( self::is_ticket_sale_open( $bp_date, $post_id ) ) {
											$seat_type  = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_seat_type_conf' );
											if ( $seat_type == 'wbtm_seat_plan' && class_exists( 'WBTM_Seat_Configuration' ) ) {
												$total_seat = WBTM_Seat_Configuration::count_actual_seats( $post_id );
											} else {
												$total_seat = (int) WBTM_Global_Function::get_post_info( $post_id, 'wbtm_get_total_seat', 0 );
											}
											if ( $seat_type == 'wbtm_seat_plan' ) {
												$sold_seat = max(
													sizeof( array_unique( WBTM_Query::query_seat_booked( $post_id, $start_route, $end_route, $route_info[0]['time'] ) ) ),
													WBTM_Query::query_total_booked( $post_id, $start_route, $end_route, $route_info[0]['time'] )
												);
											} else {
												$sold_seat = WBTM_Query::query_total_booked( $post_id, $start_route, $end_route, $route_info[0]['time'] );
											}
											$available_seat = $total_seat - $sold_seat;
											return [
												'start_point'    => $route_info[0]['place'],
												'start_time'     => $route_info[0]['time'],
												'bp'             => $start_route,
												'bp_time'        => $bp_date,
												'dp'             => $end_route,
												'dp_time'        => $info['time'],
												'next_day'       => ( gmdate( 'Y-m-d', strtotime( $info['time'] ) ) > gmdate( 'Y-m-d', strtotime( $bp_date ) ) ) ? '1' : '0',
												'price'          => WBTM_Functions::get_seat_price( $post_id, $start_route, $end_route, 0, false, $price_leg, '', null, $bp_date ),
												'total_seat'     => $total_seat,
												'sold_seat'      => $sold_seat,
												'available_seat' => max( 0, $available_seat ),
												'regi_status'    => WBTM_Global_Function::get_post_info( $post_id, 'wbtm_registration', 0 )
											];
										}
									}
								}
							}
						}
					}
				}
				return [];
			}
			/**
			 * Get dates where the bus is fully booked (no available seats).
			 *
			 * @param int    $post_id     Bus post ID (0 for general search).
			 * @param string $start_route Starting route/boarding point.
			 * @param string $end_route   Ending route/dropping point.
			 * @return array Array of sold-out dates in Y-m-d format.
			 */
			public static function get_soldout_dates( $post_id = 0, $start_route = '', $end_route = '' ) {
				$soldout_dates = [];
				$all_dates     = self::get_all_dates( $post_id, $start_route, $end_route );

				if ( empty( $all_dates ) || ! $start_route || ! $end_route ) {
					return $soldout_dates;
				}

				// For specific bus (single bus page)
				if ( $post_id > 0 ) {
					// Batch every date's booking counts into one query up-front; the per-date
					// availability checks below then resolve from cache instead of hitting the DB.
					WBTM_Query::prime_booked_map( $post_id, $start_route, $end_route );
					foreach ( $all_dates as $date ) {
						$all_info = self::get_bus_all_info( $post_id, $date, $start_route, $end_route );
						if ( ! empty( $all_info ) && isset( $all_info['available_seat'] ) && (int) $all_info['available_seat'] <= 0 ) {
							$soldout_dates[] = $date;
						}
					}
				} else {
					// For general search (multiple buses) — a date is sold out only if ALL buses on that date are sold out
					$bus_ids = WBTM_Query::get_bus_id( $start_route, $end_route );
					if ( sizeof( $bus_ids ) > 0 ) {
						// Batch each bus's booking counts once before the date loop, so the
						// dates × buses availability checks resolve from cache (no per-cell query).
						foreach ( $bus_ids as $bus_id ) {
							WBTM_Query::prime_booked_map( $bus_id, $start_route, $end_route );
						}
						foreach ( $all_dates as $date ) {
							$all_buses_soldout = true;
							foreach ( $bus_ids as $bus_id ) {
								$bus_dates = self::get_route_date( $bus_id, $start_route );
								if ( ! in_array( $date, $bus_dates ) ) {
									continue;
								}
								$all_info = self::get_bus_all_info( $bus_id, $date, $start_route, $end_route );
								if ( empty( $all_info ) || ! isset( $all_info['available_seat'] ) || (int) $all_info['available_seat'] > 0 ) {
									$all_buses_soldout = false;
									break;
								}
							}
							if ( $all_buses_soldout ) {
								$soldout_dates[] = $date;
							}
						}
					}
				}

				return array_unique( $soldout_dates );
			}
			/**
			 * Fast sold-out date scan for the async calendar "chunk".
			 *
			 * Same result as get_soldout_dates() but built from ONE booking query per bus
			 * (future dates only) instead of two queries per date. No caching — fresh on
			 * every call — so it is safe to drive a live calendar from it.
			 */
			public static function get_soldout_dates_fast( $post_id = 0, $start_route = '', $end_route = '' ) {
				$soldout_dates = [];
				$all_dates     = self::get_all_dates( $post_id, $start_route, $end_route );
				if ( empty( $all_dates ) || ! $start_route || ! $end_route ) {
					return $soldout_dates;
				}
				$min_date = current_time( 'Y-m-d' );

				if ( $post_id > 0 ) {
					$avail = self::bus_availability_map( $post_id, $start_route, $end_route, $min_date );
					foreach ( $all_dates as $date ) {
						if ( isset( $avail[ $date ] ) && (int) $avail[ $date ] <= 0 ) {
							$soldout_dates[] = $date;
						}
					}
				} else {
					$bus_ids = WBTM_Query::get_bus_id( $start_route, $end_route );
					if ( sizeof( $bus_ids ) > 0 ) {
						$bus_avail = [];
						foreach ( $bus_ids as $bus_id ) {
							$bus_avail[ $bus_id ] = self::bus_availability_map( $bus_id, $start_route, $end_route, $min_date );
						}
						foreach ( $all_dates as $date ) {
							$all_buses_soldout = true;
							foreach ( $bus_ids as $bus_id ) {
								if ( ! in_array( $date, self::get_route_date( $bus_id, $start_route ) ) ) {
									continue;
								}
								// No booking entry for the date => seats free; otherwise check availability.
								if ( ! isset( $bus_avail[ $bus_id ][ $date ] ) || (int) $bus_avail[ $bus_id ][ $date ] > 0 ) {
									$all_buses_soldout = false;
									break;
								}
							}
							if ( $all_buses_soldout ) {
								$soldout_dates[] = $date;
							}
						}
					}
				}
				return array_unique( $soldout_dates );
			}
			/**
			 * Build a [ date => available_seat ] map for a single bus/route from a single
			 * booking query. Mirrors get_bus_all_info()'s seat-count rules exactly
			 * (seat-plan: max(distinct booked seats, total booked units); else total units).
			 * Only dates that have bookings appear in the map.
			 *
			 * Public: WBTM_Layout::next_date_suggestion() reads it for the "N left" date strip.
			 */
			public static function bus_availability_map( $post_id, $start, $end, $min_date ) {
				$map = [];
				$seat_type = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_seat_type_conf' );
				if ( $seat_type == 'wbtm_seat_plan' && class_exists( 'WBTM_Seat_Configuration' ) ) {
					$total_seat = WBTM_Seat_Configuration::count_actual_seats( $post_id );
				} else {
					$total_seat = (int) WBTM_Global_Function::get_post_info( $post_id, 'wbtm_get_total_seat', 0 );
				}
				$rows = WBTM_Query::query_booking_rows_for_route( $post_id, $start, $end, $min_date );
				if ( empty( $rows ) ) {
					return $map;
				}
				$units   = [];
				$seats   = [];
				$counted = []; // booking_id => true, so a booking counts once even if meta rows duplicate
				foreach ( $rows as $row ) {
					if ( empty( $row->start_time ) ) {
						continue;
					}
					$date = gmdate( 'Y-m-d', strtotime( $row->start_time ) );
					if ( empty( $counted[ $row->booking_id ] ) ) {
						$counted[ $row->booking_id ] = true;
						$full = (int) $row->full_count;
						$units[ $date ] = ( isset( $units[ $date ] ) ? $units[ $date ] : 0 ) + ( ( $row->booking_mode === 'full_bus' && $full > 0 ) ? $full : 1 );
					}
					$seat_name = $row->seat;
					if ( class_exists( 'WBTM_Seat_Configuration' ) ) {
						$seat_name = WBTM_Seat_Configuration::normalize_saved_seat_value( $seat_name );
					}
					if ( $seat_name && ! ( class_exists( 'WBTM_Seat_Configuration' ) && WBTM_Seat_Configuration::is_non_seat_item( $seat_name ) ) ) {
						if ( ! isset( $seats[ $date ] ) ) {
							$seats[ $date ] = [];
						}
						$seats[ $date ][ $seat_name ] = true;
					}
				}
				$is_seat_plan = ( $seat_type == 'wbtm_seat_plan' );
				foreach ( $units as $date => $u ) {
					$sold = $is_seat_plan ? max( ( isset( $seats[ $date ] ) ? count( $seats[ $date ] ) : 0 ), $u ) : $u;
					$map[ $date ] = $total_seat - $sold;
				}
				return $map;
			}
			//==========================//
			public static function get_all_dates( $post_id = 0, $start_route = '' ,$end_route='') {
				$all_dates = [];
				if ( $post_id > 0 ) {
					if ( $start_route && $end_route && ! self::is_route_pair_enabled( $post_id, $start_route, $end_route, self::resolve_price_leg_for_od_pair( $post_id, $start_route, $end_route ) ) ) {
						return [];
					}
					$all_dates = self::get_route_date( $post_id, $start_route );
				} else {
					if ( $start_route ) {
						$bus_ids = WBTM_Query::get_bus_id( $start_route ,$end_route);
						if ( sizeof( $bus_ids ) > 0 ) {
							foreach ( $bus_ids as $bus_id ) {
								if ( $end_route && ! self::is_route_pair_enabled( $bus_id, $start_route, $end_route, self::resolve_price_leg_for_od_pair( $bus_id, $start_route, $end_route ) ) ) {
									continue;
								}
								$dates     = self::get_route_date( $bus_id, $start_route );
								$all_dates = array_merge( $all_dates, $dates );
							}
						}
					}
				}
				$all_dates = array_unique( $all_dates );
				usort( $all_dates, "WBTM_Global_Function::sort_date" );
				return $all_dates;
			}
			public static function get_route_date( $post_id, $start_route = '' ) {
				$all_dates = [];
				if ( $post_id > 0 ) {
					$date_infos   = self::get_post_date( $post_id );
					$forward_ri   = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_route_info', [] );
					$all_dates    = array_merge(
						$all_dates,
						self::collect_boarding_dates_for_route_infos( $post_id, $date_infos, $forward_ri, $start_route )
					);
					if ( self::is_same_bus_return_enabled( $post_id ) && $start_route ) {
						foreach ( self::get_same_bus_return_route_candidates( $post_id, $forward_ri ) as $return_ri ) {
							if ( self::wbtm_route_infos_has_boarding_place( $return_ri, $start_route ) ) {
								$all_dates = array_merge(
									$all_dates,
									self::collect_boarding_dates_for_route_infos( $post_id, $date_infos, $return_ri, $start_route )
								);
							}
						}
					}
					if ( ! $start_route && sizeof( $all_dates ) === 0 ) {
						$route_infos = WBTM_Functions::get_route_all_date_info( $post_id, $date_infos );
						if ( sizeof( $route_infos ) > 0 ) {
							foreach ( $route_infos as $route_info ) {
								if ( sizeof( $route_info ) > 0 ) {
									foreach ( $route_info as $info ) {
										if ( ! self::is_route_stop_enabled( $info ) ) {
											continue;
										}
										if ( $info['type'] == 'bp' || $info['type'] == 'both' ) {
											$all_dates[] = gmdate( 'Y-m-d', strtotime( $info['time'] ) );
										}
									}
								}
							}
						}
					}
				}
				return array_unique( $all_dates );
			}
			/**
			 * Collect a bus's off dates and off weekdays.
			 *
			 * off dates come from the date ranges (wbtm_offday_range) plus the
			 * individual off dates (wbtm_off_dates, either Y-m-d or a recurring MM-DD).
			 * off days are weekday names (wbtm_off_days, e.g. "saturday,sunday").
			 *
			 * @return array{0: string[], 1: string[]} [ off_dates (Y-m-d), off_day_array ]
			 */
			public static function get_off_dates_and_days( $post_id, $year, $now ) {
				$off_dates = [];
				// Off-day date ranges.
				$off_day_ranges = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_offday_range', array() );
				if ( sizeof( $off_day_ranges ) ) {
					foreach ( $off_day_ranges as $off_day_range ) {
						if ( isset( $off_day_range['from_date'] ) && isset( $off_day_range['to_date'] ) ) {
							$from_date = gmdate( 'Y-m-d', strtotime( $off_day_range['from_date'] ) );
							$to_date   = gmdate( 'Y-m-d', strtotime( $off_day_range['to_date'] ) );
							$off_date_lists = WBTM_Global_Function::date_separate_period( $from_date, $to_date );
							foreach ( $off_date_lists as $off_date_list ) {
								$off_dates[] = $off_date_list->format( 'Y-m-d' );
							}
						}
					}
				}
				// Individual off dates (Y-m-d, or recurring MM-DD rolled to the next occurrence).
				$particular_off_dates = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_off_dates', array() );
				if ( sizeof( $particular_off_dates ) > 0 ) {
					foreach ( $particular_off_dates as $particular_off_date ) {
						if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $particular_off_date ) ) {
							$processed_date = $particular_off_date;
						} else {
							$processed_date = gmdate( 'Y-m-d', strtotime( $year . '-' . $particular_off_date ) );
							if ( strtotime( $processed_date ) < strtotime( $now ) ) {
								$processed_date = gmdate( 'Y-m-d', strtotime( ($year + 1) . '-' . $particular_off_date ) );
							}
						}
						$off_dates[] = $processed_date;
					}
				}
				$off_dates     = array_unique( $off_dates );
				$off_days      = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_off_days' );
				$off_day_array = $off_days ? array_map( 'strtolower', array_map( 'trim', explode( ',', $off_days ) ) ) : [];
				return [ $off_dates, $off_day_array ];
			}
			public static function get_post_date( $post_id ) {
				$all_dates = [];
				if ( $post_id > 0 ) {
					$show_on_dates = WBTM_Global_Function::get_post_info( $post_id, 'show_operational_on_day', 'no' );
					$now           = current_time( 'Y-m-d' );
					$year          = current_time( 'Y' );
			
					// Off dates and off ranges apply in BOTH modes, so a bus never runs on a
					// date the operator explicitly marked off. Previously the "operate on
					// specific dates" mode ignored these, so off dates leaked into search
					// and the calendar.
					list( $off_dates, $off_day_array ) = self::get_off_dates_and_days( $post_id, $year, $now );

					if ( $show_on_dates == 'yes' ) {
						$on_dates = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_particular_dates', array() );
						if ( ! empty( $on_dates ) ) {
							foreach ( $on_dates as $on_date ) {
								if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $on_date ) ) {
									$date_item = $on_date;
								} else {
									$date_item = gmdate( 'Y-m-d', strtotime( $year . '-' . $on_date ) );
								}
								if ( strtotime( $date_item ) < strtotime( $now ) ) {
									$date_item = gmdate( 'Y-m-d', strtotime( ($year + 1) . '-' . $on_date ) );
								}
								if ( strtotime( $date_item ) >= strtotime( $now ) ) {
									// Only an explicit off DATE may veto a hand-picked date. The weekday
									// off-day list ($off_day_array) is deliberately NOT applied here:
									// naming an exact date is a more specific instruction than a
									// recurring weekday rule, and the two are contradictory by nature.
									//
									// Holiday buses are the real-world case — they are configured with
									// every normal weekday marked off so they stay out of the regular
									// timetable, and then given the public holidays as specific dates.
									// Applying the weekday rule here silently dropped every holiday
									// that did not happen to fall on the bus's one open weekday.
									if ( ! in_array( $date_item, $off_dates ) ) {
										$all_dates[] = $date_item;
									}
								}
							}
						}
					} else {
						// Regular operational window (start -> end, repeating every N days).
						$sale_end_date = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_repeated_end_date' ) ?: WBTM_Global_Function::get_settings( 'wbtm_general_settings', 'ticket_sale_close_date' );
						$sale_end_date = $sale_end_date ? gmdate( 'Y-m-d', strtotime( $sale_end_date ) ) : '';
						$active_days   = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_active_days' ) ?: WBTM_Global_Function::get_settings( 'wbtm_general_settings', 'ticket_sale_max_date', 30 );
						// How far ahead the calendar opens, in days. Both the per-bus "Advanced day
						// for booking" and the global "Maximum advanced day Sale" it falls back to are
						// free-text/number fields an operator can legitimately leave blank -- the
						// global field's own help text even says to. get_settings() deliberately
						// returns a saved empty string as-is, so a blank global made $active_days ''
						// and 'Y-m-d + day' is not a date strtotime() understands: it returned false,
						// $end_date collapsed to 1970-01-01, and the window below produced nothing --
						// every repeated-date bus on the site lost every date and every datepicker
						// rendered empty with no way for the operator to see why. Fall back to the
						// field's own registered default instead of building an invalid date.
						$active_days   = is_numeric( $active_days ) ? max( 0, (int) $active_days ) : 30;
						$start_date    = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_repeated_start_date', $now );
						$repeat        = max( 1, (int) WBTM_Global_Function::get_post_info( $post_id, 'wbtm_repeated_after', 1 ) );
						// The start date is the recurrence ANCHOR - date_separate_period() steps
						// 'every N days' from it - so it also fixes which weekday the series lands on.
						// Snapping a past start date to today therefore re-phased the whole series onto
						// today's weekday: a bus set to run every Wednesday began generating Thursdays,
						// the off-day filter rejected every one of them, and the datepicker went blank
						// until the operator manually pushed the start date forward again. Rolling
						// forward in whole repeat-cycles keeps the original phase and does automatically
						// what that manual edit was doing by hand.
						//
						// Both timestamps are pinned to UTC midnight so the day arithmetic below stays
						// exact: the surrounding code renders with gmdate(), and parsing a bare Y-m-d in
						// a non-UTC default timezone would land the result a day early.
						$start_timestamp = $start_date ? strtotime( $start_date . ' UTC' ) : false;
						$now_timestamp   = strtotime( $now . ' UTC' );
						if ( ! $start_timestamp ) {
							$start_date = $now;
						} elseif ( $now_timestamp > $start_timestamp ) {
							$elapsed_days = (int) floor( ( $now_timestamp - $start_timestamp ) / DAY_IN_SECONDS );
							$cycles       = (int) ceil( $elapsed_days / $repeat );
							$start_date   = gmdate( 'Y-m-d', $start_timestamp + ( $cycles * $repeat * DAY_IN_SECONDS ) );
						}
						$end_date = gmdate( 'Y-m-d', strtotime( $start_date . ' +' . $active_days . ' day' ) );
						if ( $sale_end_date && strtotime( $sale_end_date ) < strtotime( $end_date ) ) {
							$end_date = $sale_end_date;
						}
						// Inclusive on both ends: date_separate_period() already adds a day to
						// $end_date internally, so a one-day window is a real window, not an empty
						// one. With a strict '<' the whole series was discarded whenever the window
						// closed on its own start day -- an advance window of 0, a bus whose repeated
						// end date equals its start date, or a "Ticket sale off after date" of today
						// -- so a bus that should still have been selling for that one day showed an
						// empty calendar instead. A sale end date that has genuinely passed is still
						// earlier than the start and still yields nothing, as it should.
						if ( strtotime( $start_date ) <= strtotime( $end_date ) ) {
							$dates = WBTM_Global_Function::date_separate_period( $start_date, $end_date, $repeat );
							foreach ( $dates as $date ) {
								$date = $date->format( 'Y-m-d' );
								if ( strtotime( $date ) >= strtotime( $now ) ) {
									$day = strtolower( gmdate( 'l', strtotime( $date ) ) );
									if ( ! in_array( $date, $off_dates ) && ! in_array( $day, $off_day_array ) ) {
										$all_dates[] = $date;
									}
								}
							}
						}
					}
				}
				return array_unique( $all_dates );
			}

			public static function slice_buffer_time( $date ) {
				$buffer_time = WBTM_Global_Function::get_settings( 'wbtm_general_settings', 'bus_buffer_time', 0 ) * 60;
				if ( $buffer_time > 0 ) {
					$date = gmdate( 'Y-m-d H:i', strtotime( $date ) - $buffer_time );
				}
				return $date;
			}
			/**
			 * The WordPress site timezone, honouring the Settings -> General timezone
			 * (either a named zone or a raw UTC offset). Every ticket-sale calculation
			 * is done in this zone so departure times, cut-offs and "now" all line up
			 * with what the operator sees in the dashboard.
			 *
			 * @return DateTimeZone
			 */
			public static function wbtm_timezone() {
				if ( function_exists( 'wp_timezone' ) ) {
					return wp_timezone();
				}
				$tz = get_option( 'timezone_string' );
				if ( $tz ) {
					try {
						return new DateTimeZone( $tz );
					} catch ( \Exception $e ) {
						// fall through to the offset
					}
				}
				$offset  = (float) get_option( 'gmt_offset', 0 );
				$hours   = (int) $offset;
				$minutes = (int) round( abs( $offset - $hours ) * 60 );
				return new DateTimeZone( sprintf( '%+03d:%02d', $hours, $minutes ) );
			}
			/**
			 * "Now" as a timezone-aware moment in the WordPress timezone.
			 *
			 * @return DateTimeImmutable
			 */
			private static function wbtm_now() {
				if ( function_exists( 'current_datetime' ) ) {
					return current_datetime();
				}
				try {
					return new DateTimeImmutable( 'now', self::wbtm_timezone() );
				} catch ( \Exception $e ) {
					return new DateTimeImmutable();
				}
			}
			/**
			 * Read a stored departure/boarding time (a wall-clock string as the
			 * operator entered it) as a timezone-aware moment in the WordPress
			 * timezone — so "10:00" means 10:00 in the site's zone, not in UTC.
			 *
			 * @param string $value Departure datetime (Y-m-d H:i or any parseable form).
			 * @return DateTimeImmutable|null Null when unparseable.
			 */
			private static function wbtm_local_datetime( $value ) {
				$value = trim( (string) $value );
				if ( '' === $value ) {
					return null;
				}
				$tz = self::wbtm_timezone();
				try {
					// A bare wall-clock string (no explicit zone) is interpreted in $tz.
					return new DateTimeImmutable( $value, $tz );
				} catch ( \Exception $e ) {
					// Defensive fallback for any exotic format DateTime rejects.
					$ts = strtotime( $value );
					if ( ! $ts ) {
						return null;
					}
					try {
						return new DateTimeImmutable( gmdate( 'Y-m-d H:i:s', $ts ), $tz );
					} catch ( \Exception $e2 ) {
						return null;
					}
				}
			}
			/**
			 * Latest moment a ticket for a given departure may be sold, as a
			 * timezone-aware moment. Combines the operational buffer (Buffer Time,
			 * in minutes) with the optional, admin-configurable "Ticket Sale Cut-off"
			 * (General Settings -> Booking behavior) — either a fixed number of hours
			 * before departure, or a specific clock time on a day before departure
			 * ("10 PM the night before"). Whichever closes sales first wins. Everything
			 * is computed in the WordPress timezone.
			 *
			 * @param string $bp_date Departure/boarding datetime.
			 * @return DateTimeImmutable|null Null when the departure is unparseable.
			 */
			private static function ticket_sale_deadline_dt( $bp_date, $post_id = 0 ) {
				$departure = self::wbtm_local_datetime( $bp_date );
				if ( ! $departure ) {
					return null;
				}
				// Operational buffer: Buffer Time is stored in minutes.
				$buffer_min = max( 0, (int) apply_filters( 'wbtm_ticket_sale_buffer_minutes', (int) WBTM_Global_Function::get_settings( 'wbtm_general_settings', 'bus_buffer_time', 0 ), (int) $post_id ) );
				$deadline   = $buffer_min > 0 ? $departure->modify( "-{$buffer_min} minutes" ) : $departure;

				$cutoff = self::ticket_sale_cutoff_dt( $departure, (int) $post_id );
				if ( $cutoff instanceof DateTimeInterface && $cutoff < $deadline ) {
					$deadline = $cutoff;
				}
				return $deadline;
			}
			/**
			 * Latest moment a ticket for a given departure may be sold, as a
			 * 'Y-m-d H:i' wall-clock string in the WordPress timezone.
			 *
			 * @param string $bp_date Departure/boarding datetime.
			 * @param int    $post_id Optional bus ID for per-bus cut-off overrides.
			 * @return string Deadline, or '' when the departure is unparseable.
			 */
			public static function ticket_sale_deadline( $bp_date, $post_id = 0 ) {
				$dt = self::ticket_sale_deadline_dt( $bp_date, (int) $post_id );
				return $dt ? $dt->format( 'Y-m-d H:i' ) : '';
			}
			/**
			 * Whether ticket sales for a given departure are still open right now,
			 * compared in the WordPress timezone.
			 *
			 * @param string $bp_date Departure/boarding datetime.
			 * @param int    $post_id Optional bus ID for per-bus cut-off overrides.
			 * @return bool True when sales are open (or the deadline can't be determined).
			 */
			public static function is_ticket_sale_open( $bp_date, $post_id = 0 ) {
				$deadline = self::ticket_sale_deadline_dt( $bp_date, (int) $post_id );
				if ( ! $deadline ) {
					return true;
				}
				return self::wbtm_now() < $deadline;
			}
			/**
			 * Resolve the configured ticket-sale cut-off for a specific departure to a
			 * timezone-aware moment, or null when the cut-off is disabled/misconfigured.
			 *
			 * @param DateTimeImmutable $departure Departure moment (WP timezone).
			 * @param int               $post_id   Optional bus ID for per-bus cut-off overrides.
			 * @return DateTimeImmutable|null
			 */
			private static function ticket_sale_cutoff_dt( DateTimeImmutable $departure, $post_id = 0 ) {
				$override = apply_filters( 'wbtm_ticket_sale_cutoff_override', null, $departure, (int) $post_id );
				if ( $override === false ) {
					return null;
				}
				if ( $override instanceof DateTimeInterface ) {
					return DateTimeImmutable::createFromInterface( $override );
				}
				if ( 'enable' !== WBTM_Global_Function::get_settings( 'wbtm_general_settings', 'ticket_sale_cutoff_enable', 'disable' ) ) {
					return null;
				}
				$type = WBTM_Global_Function::get_settings( 'wbtm_general_settings', 'ticket_sale_cutoff_type', 'hours' );
				if ( 'clock' === $type ) {
					$days  = max( 0, (int) WBTM_Global_Function::get_settings( 'wbtm_general_settings', 'ticket_sale_cutoff_days_before', 1 ) );
					$clock = trim( (string) WBTM_Global_Function::get_settings( 'wbtm_general_settings', 'ticket_sale_cutoff_clock', '22:00' ) );
					if ( ! preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)$/', $clock, $m ) ) {
						return null;
					}
					// The clock time on the calendar day $days before departure, in the
					// site timezone (so "22:00, 1 day before" is 22:00 local).
					return $departure->modify( "-{$days} day" )->setTime( (int) $m[1], (int) $m[2], 0 );
				}
				// Fixed hours before departure.
				$hours = (float) WBTM_Global_Function::get_settings( 'wbtm_general_settings', 'ticket_sale_cutoff_hours', 12 );
				if ( $hours <= 0 ) {
					return null;
				}
				$seconds = (int) round( $hours * 3600 );
				return $departure->modify( "-{$seconds} seconds" );
			}
			//==========================//
			/**
			 * Storage key for per-seat ticket price overrides (post meta wbtm_seat_price_overrides).
			 * Lower deck: l|{seatLabel}, upper: u|{seatLabel}, cabin lower: c|{index}|{seatLabel},
			 * cabin upper: c|{index}|u|{seatLabel}.
			 *
			 * The cabin LOWER form is deliberately left unchanged so overrides saved before
			 * double-decker cabins existed keep applying; only the upper deck gains a new key.
			 * Without this, "A1" on a cabin's upper deck and "A1" on its lower deck collapsed
			 * onto one entry and shared a single price.
			 *
			 * @param string       $seat_name     Seat label (e.g. A1).
			 * @param bool         $is_upper_deck Upper deck of the bus (cabin_index null) or of the cabin.
			 * @param int|null     $cabin_index   Null for the plain seat plan; cabin index for cabin coaches.
			 */
			public static function seat_price_override_storage_key( $seat_name, $is_upper_deck, $cabin_index ) {
				$seat_name = trim( (string) $seat_name );
				if ( $seat_name === '' ) {
					return '';
				}
				if ( null !== $cabin_index && $cabin_index !== '' ) {
					// A deck-suffixed index ("0_dd") can reach us from the seat grid's data
					// attribute. Detect it here, because the (int) cast below would otherwise
					// silently drop the "_dd" and quietly key the upper deck onto the lower one.
					if ( is_string( $cabin_index ) && substr( $cabin_index, -3 ) === '_dd' ) {
						$is_upper_deck = true;
					}
					return $is_upper_deck
						? 'c|' . (int) $cabin_index . '|u|' . $seat_name
						: 'c|' . (int) $cabin_index . '|' . $seat_name;
				}
				return ( $is_upper_deck ? 'u' : 'l' ) . '|' . $seat_name;
			}

			/**
			 * Canonical booking identifier for a cabin seat. Lower deck stays
			 * "cabin_{index}_{seat}" (unchanged, backward compatible); the upper
			 * deck of a double-decker cabin uses "cabin_{index}_dd_{seat}" so a
			 * seat labelled the same on both decks never collides for
			 * availability, holds, cart, or stored order meta.
			 *
			 * @param int|string $cabin_index Cabin position.
			 * @param string     $seat_name   Seat label (e.g. A1).
			 * @param bool       $is_upper    True for the cabin's upper deck.
			 * @return string
			 */
			public static function cabin_seat_identifier( $cabin_index, $seat_name, $is_upper = false ) {
				return 'cabin_' . $cabin_index . ( $is_upper ? '_dd_' : '_' ) . $seat_name;
			}

			/**
			 * Parse a stored cabin seat value into its parts. Handles both decks:
			 *   "cabin_0_A1"     -> [ cabin_index=0, is_upper=false, seat=A1 ]
			 *   "cabin_0_dd_A1"  -> [ cabin_index=0, is_upper=true,  seat=A1 ]
			 * Returns null for a non-cabin seat (plain label like "A1").
			 *
			 * @param string $stored_seat
			 * @return array|null
			 */
			public static function parse_cabin_seat( $stored_seat ) {
				// The optional "dd_" group marks the upper deck of a double-decker cabin.
				if ( preg_match( '/^cabin_(\d+)_(dd_)?(.+)$/', (string) $stored_seat, $m ) ) {
					return array(
						'cabin_index' => (int) $m[1],
						'is_upper'    => $m[2] !== '',
						'seat'        => $m[3],
					);
				}
				return null;
			}

			/**
			 * Human-friendly display label for a stored seat value, deck-aware.
			 * Non-cabin seats are returned unchanged. Cabin seats become
			 * "Coach A - Upper Deck - A1" (upper) or "Coach A - A1" (lower).
			 *
			 * @param string $stored_seat Stored wbtm_seat value.
			 * @param array  $cabin_info  Optional wbtm_cabin_info (cabin_name/is_upper).
			 * @param string $sep         Separator between parts.
			 * @return string
			 */
			public static function format_cabin_seat_label( $stored_seat, $cabin_info = array(), $sep = ' - ' ) {
				$parts = self::parse_cabin_seat( $stored_seat );
				if ( ! $parts ) {
					return (string) $stored_seat;
				}
				// Prefer the stored deck flag when present (survives even if the
				// identifier format ever changes); fall back to the parsed "dd_".
				$is_upper = $parts['is_upper'];
				if ( is_array( $cabin_info ) && array_key_exists( 'is_upper', $cabin_info ) ) {
					$is_upper = ! empty( $cabin_info['is_upper'] );
				}
				$cabin_name = ( is_array( $cabin_info ) && ! empty( $cabin_info['cabin_name'] ) )
					? $cabin_info['cabin_name']
					: sprintf( __( 'Cabin %d', 'bus-ticket-booking-with-seat-reservation' ), $parts['cabin_index'] + 1 );
				$bits = array( $cabin_name );
				if ( $is_upper ) {
					$bits[] = __( 'Upper Deck', 'bus-ticket-booking-with-seat-reservation' );
				}
				$bits[] = $parts['seat'];
				return implode( $sep, $bits );
			}

			/**
			 * Just the seat label with a deck suffix but no cabin name — for
			 * surfaces that already print the cabin name separately.
			 * "A1" (lower) or "A1 (Upper Deck)" (upper). Non-cabin seats unchanged.
			 *
			 * @param string $stored_seat
			 * @param array  $cabin_info
			 * @return string
			 */
			/**
			 * Split a stored seat value into its display parts, for UIs that render the
			 * deck as its own element (small text / badge) instead of baking "(Upper Deck)"
			 * into the string. Non-cabin seats come back unchanged with is_upper = false.
			 *
			 * @param string $stored_seat Stored wbtm_seat value.
			 * @param array  $cabin_info  Optional wbtm_cabin_info (cabin_name/is_upper).
			 * @return array{seat:string,is_upper:bool,cabin_name:string}
			 */
			public static function cabin_seat_display_parts( $stored_seat, $cabin_info = array() ) {
				$parts    = self::parse_cabin_seat( $stored_seat );
				$is_upper = $parts ? $parts['is_upper'] : false;
				// Prefer the stored deck flag when present — it survives even if the
				// identifier format ever changes.
				if ( is_array( $cabin_info ) && array_key_exists( 'is_upper', $cabin_info ) ) {
					$is_upper = ! empty( $cabin_info['is_upper'] );
				}
				return array(
					'seat'       => $parts ? $parts['seat'] : (string) $stored_seat,
					'is_upper'   => (bool) $is_upper,
					'cabin_name' => ( is_array( $cabin_info ) && ! empty( $cabin_info['cabin_name'] ) ) ? (string) $cabin_info['cabin_name'] : '',
				);
			}

			public static function cabin_seat_short_label( $stored_seat, $cabin_info = array() ) {
				$parts = self::parse_cabin_seat( $stored_seat );
				if ( ! $parts ) {
					return (string) $stored_seat;
				}
				$is_upper = $parts['is_upper'];
				if ( is_array( $cabin_info ) && array_key_exists( 'is_upper', $cabin_info ) ) {
					$is_upper = ! empty( $cabin_info['is_upper'] );
				}
				return $is_upper
					? $parts['seat'] . ' (' . __( 'Upper Deck', 'bus-ticket-booking-with-seat-reservation' ) . ')'
					: $parts['seat'];
			}

			/**
			 * @param string $storage_key From seat_price_override_storage_key().
			 * @param string $ticket_type_id Ticket type id (slug) as used in wbtm_ticket_types.
			 * @return float|null Override amount in store raw price units, or null to use route fare.
			 */
			public static function get_seat_price_override_raw( $post_id, $storage_key, $ticket_type_id ) {
				if ( ! $post_id || $storage_key === '' || ! self::is_pro_active() ) {
					return null;
				}
				if ( class_exists( 'WBTM_Seat_Configuration' ) && ! WBTM_Seat_Configuration::is_seat_price_override_enabled( $post_id ) ) {
					return null;
				}
				$map = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_seat_price_overrides', [] );
				if ( ! is_array( $map ) || ! isset( $map[ $storage_key ] ) || ! is_array( $map[ $storage_key ] ) ) {
					return null;
				}
				$row  = $map[ $storage_key ];
				$tkey = (string) $ticket_type_id;
				if ( ! isset( $row[ $tkey ] ) || $row[ $tkey ] === '' || $row[ $tkey ] === null ) {
					return null;
				}
				return max( 0, (float) $row[ $tkey ] );
			}

			public static function get_seat_price( $post_id, $start_route, $end_route, $seat_type = 0, $dd = false, $price_leg = 'outbound', $seat_name = '', $cabin_index = null, $journey_date = '' ) {
				if ( $post_id && $start_route && $end_route ) {
					$ticket_infos = self::get_ticket_info( $post_id, $start_route, $end_route, $price_leg );
					if ( sizeof( $ticket_infos ) > 0 ) {
						$requested_seat_type = (string) $seat_type;
						if ( $requested_seat_type === '' || $requested_seat_type === '0' ) {
							$requested_seat_type = (string) $ticket_infos[0]['type'];
						}
						foreach ( $ticket_infos as $ticket_info ) {
							if ( (string) $ticket_info['type'] === $requested_seat_type ) {
								$price          = $ticket_info['price'];
								$key            = self::seat_price_override_storage_key( $seat_name, (bool) $dd, $cabin_index );
								$override_price = self::get_seat_price_override_raw( $post_id, $key, $requested_seat_type );
								if ( null !== $override_price ) {
									$price = $override_price;
								}
								$seat_plan_type = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_seat_type_conf' );
								if ( $seat_plan_type == 'wbtm_seat_plan' && $dd ) {
									$seat_dd_increase = (int) WBTM_Global_Function::get_post_info( $post_id, 'wbtm_seat_dd_price_parcent', 0 );
									$price            = $price + ( $price * $seat_dd_increase / 100 );
								}
								// Seasonal/date-based pricing (Pro): applied AFTER the per-seat
								// override and double-decker % uplift above. $journey_date defaults
								// to '' so any caller without date context degrades gracefully
								// (no seasonal adjustment).
								$price = apply_filters( 'wbtm_ticket_price', $price, $post_id, $journey_date, $requested_seat_type );
								return $price;
							}
						}
					}
				}
				return false;
			}
			/**
			 * Bookable seat labels of one seat-plan deck, keyed by label in the form
			 * the booking form posts them back (trimmed, sanitize_text_field()).
			 *
			 * Mirrors the cells templates/layout/seat_plan.php renders as selectable
			 * seats: rotation keys, empty cells and toolbar items (door, driver,
			 * aisle, ...) are not seats, and a deck the template does not render
			 * (upper deck switched off, cabin disabled or without rows/columns)
			 * has no seats at all.
			 *
			 * @param int      $post_id     Bus post ID.
			 * @param bool     $is_upper    Upper deck.
			 * @param int|null $cabin_index Cabin index, or null for the single (non-cabin) plan.
			 * @return array<string,true>
			 */
			public static function get_plan_seat_names( $post_id, $is_upper = false, $cabin_index = null ) {
				if ( $cabin_index === null ) {
					if ( $is_upper && WBTM_Global_Function::get_post_info( $post_id, 'show_upper_desk' ) !== 'yes' ) {
						return [];
					}
					$meta_key = $is_upper ? 'wbtm_bus_seats_info_dd' : 'wbtm_bus_seats_info';
				} else {
					$cabin_config = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_cabin_config', [] );
					$cabin        = is_array( $cabin_config ) && isset( $cabin_config[ $cabin_index ] ) && is_array( $cabin_config[ $cabin_index ] ) ? $cabin_config[ $cabin_index ] : null;
					if ( ! $cabin || ( $cabin['enabled'] ?? 'yes' ) !== 'yes' || intval( $cabin['rows'] ?? 0 ) <= 0 || intval( $cabin['cols'] ?? 0 ) <= 0 ) {
						return [];
					}
					if ( $is_upper && ( ( $cabin['upper_enabled'] ?? 'no' ) !== 'yes' || intval( $cabin['upper_cols'] ?? 0 ) <= 0 ) ) {
						return [];
					}
					$meta_key = ( $is_upper ? 'wbtm_cabin_seats_info_dd_' : 'wbtm_cabin_seats_info_' ) . $cabin_index;
				}
				$non_seat_keywords = class_exists( 'WBTM_Seat_Configuration' )
					? WBTM_Seat_Configuration::get_non_seat_keywords()
					: [ 'door', 'toilet', 'wc', 'driver', 'window', 'food_stall', 'luggage', 'stairs', 'aisle', 'emergency_exit' ];
				$rows  = WBTM_Global_Function::get_post_info( $post_id, $meta_key, [] );
				$seats = [];
				if ( is_array( $rows ) ) {
					foreach ( $rows as $row ) {
						if ( ! is_array( $row ) ) {
							continue;
						}
						foreach ( $row as $seat_key => $seat_value ) {
							if ( strpos( (string) $seat_key, '_rotation' ) !== false || ! is_scalar( $seat_value ) ) {
								continue;
							}
							$label = trim( (string) $seat_value );
							if ( empty( $label ) || in_array( strtolower( $label ), $non_seat_keywords, true ) ) {
								continue;
							}
							$seats[ sanitize_text_field( $label ) ] = true;
						}
					}
				}
				return $seats;
			}
			/**
			 * Whether an origin -> destination segment has a fare configured.
			 *
			 * get_seat_price() returns boolean false when no price row exists for the
			 * OD pair (a configured free route returns numeric 0, not false), so this
			 * cleanly distinguishes "not priced / not bookable" from "priced at 0".
			 * Reuses get_seat_price(), so it honors the same return-leg / same-bus-return
			 * fallbacks used everywhere else.
			 *
			 * @return bool True if bookable (a fare exists), false if unpriced.
			 */
			public static function route_price_configured( $post_id, $start_route, $end_route, $price_leg = 'outbound' ) {
				return self::get_seat_price( $post_id, $start_route, $end_route, 0, false, $price_leg ) !== false;
			}
			public static function get_ex_service_price( $post_id, $service_name ) {
				$show_extra_service = WBTM_Global_Function::get_post_info( $post_id, 'show_extra_service', 'no' );
				if ( $show_extra_service == 'yes' ) {
					$ex_services = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_extra_services', [] );
					if ( sizeof( $ex_services ) > 0 ) {
						foreach ( $ex_services as $ex_service ) {
							if ( $ex_service['option_name'] == $service_name ) {
								$price = max( 0, $ex_service['option_price'] );
								$price = WBTM_Global_Function::wc_price( $post_id, $price );
								return WBTM_Global_Function::price_convert_raw( $price );
							}
						}
					}
				}
				return false;
			}
			/**
			 * Charging mode configured for an extra service on a bus.
			 *
			 * @return string 'per_passenger' or 'per_booking' (default). Services
			 *                saved before this option existed return 'per_booking',
			 *                preserving the legacy once-per-booking behaviour.
			 */
			public static function get_ex_service_charge_type( $post_id, $service_name ) {
				$ex_services = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_extra_services', [] );
				if ( is_array( $ex_services ) && sizeof( $ex_services ) > 0 ) {
					foreach ( $ex_services as $ex_service ) {
						if ( isset( $ex_service['option_name'] ) && $ex_service['option_name'] == $service_name ) {
							$type = $ex_service['option_charge_type'] ?? 'per_booking';
							return ( $type === 'per_passenger' ) ? 'per_passenger' : 'per_booking';
						}
					}
				}
				return 'per_booking';
			}
			/**
			 * Effective price of one selected extra-service line, given the number
			 * of passengers (seats) in the booking. This is the single source of
			 * truth for extra-service pricing so cart, checkout, standalone payment,
			 * order/e-voucher display, exports and reports all agree.
			 *
			 * per_booking  : price × qty            (charged once for the booking)
			 * per_passenger: price × qty × seats    (charged for every passenger)
			 *
			 * @param array $service   Selected service: ['price','qty','charge_type'].
			 * @param int   $seat_count Number of passengers/seats in the booking.
			 * @return float
			 */
			public static function ex_service_line_total( $service, $seat_count = 1 ) {
				$price = isset( $service['price'] ) ? floatval( $service['price'] ) : 0;
				$qty   = isset( $service['qty'] ) ? max( 0, intval( $service['qty'] ) ) : 0;
				$type  = $service['charge_type'] ?? 'per_booking';
				$seats = max( 1, intval( $seat_count ) );
				$multiplier = ( $type === 'per_passenger' ) ? $seats : 1;
				return max( 0, $price * $qty * $multiplier );
			}
			/**
			 * The identity of the "booked and charged together" group a booking record
			 * belongs to.
			 *
			 * A booking post is ONE seat. A per-booking extra service is copied onto
			 * every seat of the line it was bought with, so seats belong to the same
			 * charge only when one document can honestly describe all of them: same
			 * order, same order line item, same bus, same departure. The order id alone
			 * is not enough — a round trip is one order but two journeys — and the line
			 * item alone is not enough either, because standalone (non-WooCommerce)
			 * bookings all store wbtm_item_id as 0.
			 *
			 * Kept byte-for-byte in step with WBTM_Pro_Pdf::booking_group_key() so the
			 * Booking List and the E-Voucher PDF can never disagree about who shares a
			 * charge.
			 *
			 * @param  int $booking_id
			 * @return string
			 */
			private static function booking_charge_group_key( $booking_id ) {
				$order_id = WBTM_Global_Function::get_post_info( $booking_id, 'wbtm_order_id' );
				if ( ! $order_id ) {
					return 'lone_' . absint( $booking_id );
				}
				return 'o' . $order_id
					. '|i' . (int) WBTM_Global_Function::get_post_info( $booking_id, 'wbtm_item_id' )
					. '|b' . (int) WBTM_Global_Function::get_post_info( $booking_id, 'wbtm_bus_id' )
					. '|t' . (string) WBTM_Global_Function::get_post_info( $booking_id, 'wbtm_boarding_time' );
			}
			/**
			 * Every booking record ONE per-booking charge covers — the seats of this
			 * booking's order that share its line item, bus and departure.
			 *
			 * Result is cached per group key for the request: a Booking List page or a
			 * CSV chunk touches the same few orders over and over.
			 *
			 * @param  int $booking_id
			 * @return int[] Ascending booking ids, always including $booking_id.
			 */
			public static function extra_service_charge_group( $booking_id ) {
				$booking_id = absint( $booking_id );
				if ( $booking_id <= 0 ) {
					return array();
				}
				static $cache = array();
				$key = self::booking_charge_group_key( $booking_id );
				if ( isset( $cache[ $key ] ) ) {
					return $cache[ $key ];
				}
				$order_id = WBTM_Global_Function::get_post_info( $booking_id, 'wbtm_order_id' );
				if ( ! $order_id ) {
					$cache[ $key ] = array( $booking_id );
					return $cache[ $key ];
				}

				/*
				 * One prepared query for the whole order, read straight from postmeta.
				 * WP_Query + update_meta_cache() would answer the same question, but it
				 * would also park every sibling's meta in the object cache — and the
				 * Booking List's CSV/PDF exports deliberately hold only one batch of meta
				 * at a time so a site-wide export cannot exhaust the memory limit.
				 */
				global $wpdb;
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT pm.post_id, pm.meta_key, pm.meta_value
						   FROM {$wpdb->postmeta} pm
						   INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
						  WHERE p.post_type = 'wbtm_bus_booking'
						    AND p.post_status NOT IN ( 'trash', 'auto-draft' )
						    AND pm.meta_key IN ( 'wbtm_item_id', 'wbtm_bus_id', 'wbtm_boarding_time' )
						    AND pm.post_id IN (
						        SELECT post_id FROM {$wpdb->postmeta}
						         WHERE meta_key = 'wbtm_order_id' AND meta_value = %s
						    )
						  ORDER BY pm.meta_id ASC",
						(string) $order_id
					),
					ARRAY_A
				);

				$siblings = array();
				foreach ( (array) $rows as $row ) {
					$sibling_id = (int) $row['post_id'];
					// First value wins, exactly like get_post_meta( …, true ).
					if ( ! isset( $siblings[ $sibling_id ][ $row['meta_key'] ] ) ) {
						$siblings[ $sibling_id ][ $row['meta_key'] ] = $row['meta_value'];
					}
				}

				// The one query answered the whole order, so cache EVERY group it holds,
				// not just the one asked for. A round trip's other leg, or the next seat
				// of this one, then costs nothing — which is what keeps a full Booking
				// List export at one query per order rather than one per seat.
				$groups = array();
				foreach ( $siblings as $sibling_id => $meta ) {
					// Sanitized the same way get_post_info() sanitizes, so a sibling key
					// and this booking's own key are built from identical values.
					$sibling_time = (string) ( $meta['wbtm_boarding_time'] ?? '' );
					$sibling_time = $sibling_time !== '' ? WBTM_Global_Function::data_sanitize( $sibling_time ) : '';
					$sibling_key  = 'o' . $order_id
						. '|i' . (int) ( $meta['wbtm_item_id'] ?? 0 )
						. '|b' . (int) ( $meta['wbtm_bus_id'] ?? 0 )
						. '|t' . $sibling_time;
					$groups[ $sibling_key ][] = $sibling_id;
				}
				if ( ! isset( $groups[ $key ] ) || ! in_array( $booking_id, $groups[ $key ], true ) ) {
					$groups[ $key ][] = $booking_id;
				}
				foreach ( $groups as $group_key => $group ) {
					$group = array_values( array_unique( $group ) );
					sort( $group, SORT_NUMERIC );
					$cache[ $group_key ] = $group;
				}
				return $cache[ $key ];
			}
			/**
			 * The slice of ONE per-booking extra-service charge that belongs to ONE
			 * booking record, so the seats of a group still sum to exactly what
			 * WooCommerce charged. Any currency-rounding remainder goes to the first
			 * record of the group.
			 *
			 * @param  int        $booking_id
			 * @param  float      $amount The whole charge (price × qty).
			 * @param  int[]|null $group  The charge group; looked up when omitted.
			 * @return float
			 */
			public static function extra_service_booking_share( $booking_id, $amount, $group = null ) {
				$amount = (float) $amount;
				$group  = is_array( $group )
					? array_values( array_filter( array_map( 'absint', $group ) ) )
					: self::extra_service_charge_group( $booking_id );
				sort( $group, SORT_NUMERIC );
				$count = max( 1, count( $group ) );
				if ( $count === 1 ) {
					return $amount;
				}
				$decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
				$unit     = round( $amount / $count, $decimals );
				$position = array_search( absint( $booking_id ), $group, true );
				return $position === 0
					? max( 0, $amount - ( $unit * ( $count - 1 ) ) )
					: $unit;
			}
			/**
			 * Every extra-service line of one booking record, already allocated to that
			 * record: per-passenger services in full, per-booking services as this
			 * seat's share of the one charge.
			 *
			 * @param  int $booking_id
			 * @return array<int,array{name:string,qty:int,price:float,charge_type:string,line_total:float,amount:float,is_share:bool}>
			 */
			public static function booking_extra_service_lines( $booking_id ) {
				$services = WBTM_Global_Function::get_post_info( $booking_id, 'wbtm_extra_services', array() );
				if ( ! is_array( $services ) || ! $services ) {
					return array();
				}
				$group = null;
				$lines = array();
				foreach ( $services as $service ) {
					if ( ! is_array( $service ) ) {
						continue;
					}
					$charge_type = ( ( $service['charge_type'] ?? 'per_booking' ) === 'per_passenger' )
						? 'per_passenger'
						: 'per_booking';
					$line_total = self::ex_service_line_total( $service, 1 );
					$amount     = $line_total;
					$is_share   = false;
					if ( $charge_type === 'per_booking' ) {
						if ( $group === null ) {
							$group = self::extra_service_charge_group( $booking_id );
						}
						if ( count( $group ) > 1 ) {
							$amount   = self::extra_service_booking_share( $booking_id, $line_total, $group );
							$is_share = true;
						}
					}
					$lines[] = array(
						'name'        => isset( $service['name'] ) ? (string) $service['name'] : '',
						'qty'         => isset( $service['qty'] ) ? max( 0, (int) $service['qty'] ) : 0,
						'price'       => isset( $service['price'] ) ? (float) $service['price'] : 0.0,
						'charge_type' => $charge_type,
						'line_total'  => $line_total,
						'amount'      => $amount,
						'is_share'    => $is_share,
					);
				}
				return $lines;
			}
			/**
			 * Extra-service money attributable to ONE booking record. This is the figure
			 * the E-Voucher PDF prints, so the Booking List, its exports and its totals
			 * must use it too — summing full per-booking charges on every seat of a
			 * multi-seat order inflates the total by (seats − 1) × the charge.
			 *
			 * @param  int $booking_id
			 * @return float
			 */
			public static function booking_extra_services_total( $booking_id ) {
				$total = 0.0;
				foreach ( self::booking_extra_service_lines( $booking_id ) as $line ) {
					$total += $line['amount'];
				}
				return $total;
			}
			/**
			 * Order statuses whose bookings count as money taken in the admin revenue
			 * totals (Bus > Analytics and the Booking List cards).
			 *
			 * Deliberately not the set_book_status setting: that decides when a seat
			 * stops being sellable, and may include unpaid statuses such as on-hold
			 * (offline payment) or pending. partially-paid is the deposit status.
			 *
			 * @return string[] Status slugs without the "wc-" prefix.
			 */
			public static function revenue_order_statuses() {
				$default  = array( 'processing', 'completed', 'partially-paid' );
				$statuses = apply_filters( 'wbtm_revenue_order_statuses', $default );
				$statuses = array_map(
					function ( $status ) {
						return preg_replace( '/^wc-/', '', sanitize_key( (string) $status ) );
					},
					(array) $statuses
				);
				$statuses = array_values( array_unique( array_filter( $statuses ) ) );
				return $statuses ? $statuses : $default;
			}
			//==========================//
			public static function check_seat_in_cart( $bus_id, $bp, $dp, $bp_date, $seat_name ) {
				if ( ! self::is_wc_active() ) {
					// No WooCommerce: no cart exists, so nothing can be "in cart" yet.
					return false;
				}
				$cart_items = WC()->cart->get_cart();
				if ( sizeof( $cart_items ) > 0 ) {
					foreach ( $cart_items as $cart_item ) {
						$cart_bus_id = array_key_exists( 'wbtm_bus_id', $cart_item ) ? $cart_item['wbtm_bus_id'] : '';
						$cart_bp     = array_key_exists( 'wbtm_bp_place', $cart_item ) ? $cart_item['wbtm_bp_place'] : '';
						$cart_dp     = array_key_exists( 'wbtm_dp_place', $cart_item ) ? $cart_item['wbtm_dp_place'] : '';
						$cart_date   = array_key_exists( 'wbtm_bp_time', $cart_item ) ? $cart_item['wbtm_bp_time'] : '';
						$cart_date   = $cart_date ? gmdate( 'Y-m-d', strtotime( $cart_date ) ) : '';
						$bp_date     = $bp_date ? gmdate( 'Y-m-d', strtotime( $bp_date ) ) : '';
						if ( $cart_bus_id == $bus_id && $cart_bp == $bp && $cart_dp == $dp && strtotime( $cart_date ) == strtotime( $bp_date ) ) {
							$cart_seat_infos = array_key_exists( 'wbtm_seats', $cart_item ) ? $cart_item['wbtm_seats'] : '';
							$cabin_seat_infos = array_key_exists( 'wbtm_cabin_seats', $cart_item ) ? $cart_item['wbtm_cabin_seats'] : '';

							// Check regular seats
							if ( is_array( $cart_seat_infos ) && sizeof( $cart_seat_infos ) > 0 ) {
								foreach ( $cart_seat_infos as $seat_info ) {
									if ( array_key_exists( 'seat_name', $seat_info ) && $seat_info['seat_name'] == $seat_name ) {
										return true;
									}
								}
							}

							// Check cabin seats
							if ( is_array( $cabin_seat_infos ) && sizeof( $cabin_seat_infos ) > 0 ) {
								// Enhanced by Shahnur Alam - 2025-10-08
								// Fix cabin seat cart check - use cabin-specific identifiers
								foreach ( $cabin_seat_infos as $seat_info ) {
									$cart_seat_name = array_key_exists( 'seat_name', $seat_info ) ? $seat_info['seat_name'] : '';
									$cabin_index = array_key_exists( 'cabin_index', $seat_info ) ? $seat_info['cabin_index'] : '';

									// Deck-scoped identifier (lower vs upper deck of a
									// double-decker cabin), with legacy fallback.
									$cabin_seat_identifier = ! empty( $seat_info['seat_identifier'] )
										? $seat_info['seat_identifier']
										: 'cabin_' . $cabin_index . '_' . $cart_seat_name;

									if ( $cabin_seat_identifier == $seat_name ) {
										return true;
									}
								}
							}
						}
					}
				}
				return false;
			}
			//==========================//
			public static function get_order_status_text( $key ) {
				$status = array(
					'1' => 'processing',
					'2' => 'completed',
					'3' => 'pending',
					'4' => 'on-hold',
					'5' => 'canceled',
				);
				return array_key_exists( $key, $status ) ? $status[ $key ] : $key;
			}
			public static function week_day_num_to_text( $key ) {
				$day = array(
					'0' => 'sunday',
					'1' => 'monday',
					'2' => 'tuesday',
					'3' => 'wednesday',
					'4' => 'thursday',
					'5' => 'friday',
					'6' => 'saturday',
				);
				return array_key_exists( $key, $day ) ? $day[ $key ] : $key;
			}
			//==========================//
			public static function wbtm_get_user_role( $user_ID ) {
				global $wp_roles;
				$user_role_list = '';
				$user_data      = get_userdata( $user_ID );
				$user_role_slug = $user_data->roles;
				if ( is_array( $user_role_slug ) && sizeof( $user_role_slug ) > 0 ) {
					$user_role_nr = 0;
					foreach ( $user_role_slug as $user_role ) {
						$user_role_nr ++;
						if ( $user_role_nr > 1 ) {
							$user_role_list .= ", ";
						}
						$user_role_list .= translate_user_role( $wp_roles->roles[ $user_role ]['name'] );
					}
				}
				return $user_role_list;
			}
			//==========================//
			public static function get_cpt(): string {
				return 'wbtm_bus';
			}
			public static function get_name() {
				$name = WBTM_Global_Function::get_settings( 'wbtm_general_settings', 'label', '' );
				// Older settings saved the English default, which otherwise bypasses gettext.
				if ( '' === $name || 'Bus' === $name ) {
					return esc_html__( 'Bus', 'bus-ticket-booking-with-seat-reservation' );
				}
				return $name;
			}
			public static function get_slug() {
				return WBTM_Global_Function::get_settings( 'wbtm_general_settings', 'bus', 'bus' );
			}
			public static function get_icon() {
				$icon = WBTM_Global_Function::get_settings( 'wbtm_general_settings', 'icon', 'fas fa-bus' );
				// Default bus icon as an SVG data URI. WP admin menus cannot render a
				// FontAwesome class directly, so FA values fall back to this too.
				$fallback = 'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M5 2c-1.7 0-3 1.3-3 3v7c0 1.1.9 2 2 2v2h2v-2h8v2h2v-2c1.1 0 2-.9 2-2V5c0-1.7-1.3-3-3-3H5zm0 2h10c.6 0 1 .4 1 1v4H4V5c0-.6.4-1 1-1zm0 7a1.5 1.5 0 110 3 1.5 1.5 0 010-3zm10 0a1.5 1.5 0 110 3 1.5 1.5 0 010-3zM5 6h2v2H5V6zm4 0h6v2H9V6z"/></svg>' );
				if ( $icon ) {
					// Uploaded image (icon_image stores the attachment ID) → resolve to URL.
					// If the attachment was deleted, use the default icon.
					if ( is_numeric( $icon ) ) {
						$url = wp_get_attachment_url( (int) $icon );
						return $url ? $url : $fallback;
					}
					// Dashicons class → WP menus render it natively.
					if ( strpos( $icon, 'dashicons' ) === 0 ) {
						return $icon;
					}
					// FontAwesome class → not renderable by WP menus, use the bus SVG.
					if ( preg_match( '/^(fa[srlbdt]?)\s+fa-/', $icon ) ) {
						return $fallback;
					}
					// Otherwise it's already a data URI or image URL → use as-is.
					return $icon;
				}
				return $fallback;
			}

			public static function output_dynamic_menu_icon_css() {
				$icon = WBTM_Global_Function::get_settings( 'wbtm_general_settings', 'icon', '' );
				// Target all possible WP admin menu item IDs for this CPT
				$item_ids = [
					'#adminmenu #menu-posts-wbtm_bus .wp-menu-image',
					'#adminmenu #toplevel_page_wbtm_bus .wp-menu-image',
					'#adminmenu li.menu-top.wp-has-submenu.wp-menu-open .wp-menu-image',
				];
				$img_sel    = implode( ', ', array_map( function($s){ return $s . ' img'; }, $item_ids ) );
				$before_sel = implode( ', ', $item_ids );

				// ── FontAwesome class → render via :before + FA font ──
				if ( $icon && preg_match( '/^(fa[srlbdt]?)\s+fa-(.+)$/', $icon, $m ) ) {
					$style   = $m[1];
					$unicode = self::fa_unicode( $m[2] );
					if ( $unicode ) {
						$weight = ( $style === 'fas' || $style === 'fa' ) ? 900 : 400;
						echo '<style>'
							. esc_html( $img_sel ) . ' { display: none !important; }'
							. esc_html( $before_sel ) . ':before {'
							. 'content: "\\' . esc_attr( $unicode ) . '" !important;'
							. 'font-family: "Font Awesome 6 Free" !important;'
							. 'font-weight: ' . esc_attr( (string) $weight ) . ' !important;'
							. 'font-size: 20px !important;'
							. 'padding-top: 4px !important;'
							. '}'
							. '</style>' . "\n";
					}
					return;
				}

				// ── Dashicons class ──
				if ( $icon && strpos( $icon, 'dashicons' ) === 0 ) {
					echo '<style>' . esc_html( $img_sel ) . ' { display: none !important; }'
						. esc_html( $before_sel ) . '.dashicons-before:before {'
						. 'content: "\\' . esc_attr( self::dashicon_unicode( $icon ) ) . '" !important;'
						. 'font-family: dashicons !important; }'
						. '</style>' . "\n";
					return;
				}

				// ── Image URL / attachment ID / data URI ──
				if ( $icon && ( filter_var( $icon, FILTER_VALIDATE_URL ) || strpos( $icon, 'data:image' ) === 0 || is_numeric( $icon ) ) ) {
					if ( is_numeric( $icon ) ) {
						$url = wp_get_attachment_url( (int) $icon );
						if ( ! $url ) return;
						$icon = $url;
					}
					echo '<style>'
						. esc_html( $before_sel ) . '.dashicons-before:before { content: none !important; }'
						. esc_html( $img_sel ) . ' { width: 20px !important; height: 20px !important; padding: 7px 0 0 !important; display: inline-block !important; }'
						. '</style>' . "\n";
					echo '<script>jQuery(function($){'
						. 'var s=' . wp_json_encode( $img_sel ) . ';'
						. '$(s).attr("src",' . wp_json_encode( $icon ) . ').show();'
						. '});</script>' . "\n";
					return;
				}
			}

			private static function fa_unicode( $name ) {
				// Frequently used Font Awesome icons — Unicode private-use area codes
				$map = [
					'bus' => 'f207', 'bus-simple' => 'f55e', 'bus-alt' => 'f55e',
					'train' => 'f238', 'train-subway' => 'f239', 'train-tram' => 'f8b4',
					'car' => 'f1b9', 'car-side' => 'f5e4', 'car-alt' => 'f5de',
					'taxi' => 'f1ba', 'truck' => 'f0d1', 'truck-moving' => 'f4df',
					'ship' => 'f21a', 'plane' => 'f072', 'plane-departure' => 'f5af',
					'bicycle' => 'f206', 'motorcycle' => 'f21c', 'walking' => 'f554',
					'shuttle-van' => 'f5b6', 'shuttle-space' => 'f197',
					'ticket' => 'f145', 'ticket-alt' => 'f3ff', 'tickets' => 'e658',
					'location-dot' => 'f3c5', 'map-marker-alt' => 'f3c5', 'map-marker' => 'f041',
					'map-pin' => 'f276', 'map' => 'f279', 'location-arrow' => 'f124',
					'route' => 'f4d7', 'road' => 'f018', 'signs-post' => 'f277',
					'calendar' => 'f133', 'calendar-alt' => 'f073', 'calendar-days' => 'f073',
					'calendar-check' => 'f274', 'calendar-plus' => 'f271', 'calendar-week' => 'f784',
					'clock' => 'f017', 'clock-four' => 'f017', 'hourglass' => 'f254',
					'user' => 'f007', 'users' => 'f0c0', 'user-check' => 'f4fc',
					'user-plus' => 'f234', 'user-tie' => 'f508', 'address-card' => 'f2bb',
					'id-card' => 'f2c2', 'id-badge' => 'f2c1', 'passport' => 'f5ab',
					'credit-card' => 'f09d', 'credit-card-alt' => 'f283', 'money-bill' => 'f0d6',
					'money-check' => 'f53c', 'dollar-sign' => 'f155', 'wallet' => 'f555',
					'shopping-cart' => 'f07a', 'cart-shopping' => 'f07a', 'basket-shopping' => 'f291',
					'store' => 'f54e', 'shop' => 'f54f', 'bag-shopping' => 'f290',
					'gear' => 'f013', 'cog' => 'f013', 'gears' => 'f085', 'cogs' => 'f085',
					'wrench' => 'f0ad', 'tools' => 'f7d9', 'screwdriver-wrench' => 'f7d9',
					'sliders' => 'f1de', 'sliders-h' => 'f1de', 'toggle-on' => 'f205',
					'check' => 'f00c', 'check-circle' => 'f058', 'check-square' => 'f14a',
					'xmark' => 'f00d', 'times' => 'f00d', 'circle-xmark' => 'f057',
					'exclamation' => 'f12a', 'exclamation-circle' => 'f06a', 'exclamation-triangle' => 'f071',
					'triangle-exclamation' => 'f071', 'circle-exclamation' => 'f06a',
					'info' => 'f129', 'info-circle' => 'f05a', 'circle-info' => 'f05a',
					'question' => 'f128', 'question-circle' => 'f059', 'circle-question' => 'f059',
					'plus' => '2b', 'plus-circle' => 'f055', 'minus' => 'f068', 'minus-circle' => 'f056',
					'star' => 'f005', 'star-half' => 'f089', 'star-half-stroke' => 'f5c0',
					'heart' => 'f004', 'thumbs-up' => 'f164', 'thumbs-down' => 'f165',
					'home' => 'f015', 'house' => 'f015', 'building' => 'f1ad',
					'globe' => 'f0ac', 'earth-americas' => 'f0ac', 'earth' => 'f57d',
					'phone' => 'f095', 'phone-flip' => 'f879', 'envelope' => 'f0e0',
					'at' => '40', 'hashtag' => '23', 'signal' => 'f012',
					'wifi' => 'f1eb', 'bluetooth' => 'f293', 'bluetooth-b' => 'f294',
					'battery-full' => 'f240', 'battery-three-quarters' => 'f241',
					'battery-half' => 'f242', 'battery-quarter' => 'f243', 'battery-empty' => 'f244',
					'plug' => 'f1e6', 'charging-station' => 'f5e7', 'gas-pump' => 'f52f',
					'leaf' => 'f06c', 'tree' => 'f1bb', 'seedling' => 'f4d8',
					'sun' => 'f185', 'moon' => 'f186', 'cloud' => 'f0c2', 'cloud-sun' => 'f6c4',
					'snowflake' => 'f2dc', 'umbrella' => 'f0e9', 'bolt' => 'f0e7',
					'fire' => 'f06d', 'shield' => 'f132', 'shield-halved' => 'f3ed',
					'lock' => 'f023', 'unlock' => 'f09c', 'key' => 'f084',
					'eye' => 'f06e', 'eye-slash' => 'f070', 'fingerprint' => 'f577',
					'magnifying-glass' => 'f002', 'search' => 'f002', 'filter' => 'f0b0',
					'bars' => 'f0c9', 'list' => 'f03a', 'table' => 'f0ce', 'grip' => 'f58d',
					'print' => 'f02f', 'download' => 'f019', 'upload' => 'f093',
					'cloud-arrow-up' => 'f0ee', 'cloud-arrow-down' => 'f0ed',
					'link' => 'f0c1', 'paperclip' => 'f0c6', 'copy' => 'f0c5',
					'paste' => 'f0ea', 'clipboard' => 'f328', 'scissors' => 'f0c4',
					'trash' => 'f1f8', 'trash-can' => 'f2ed', 'trash-alt' => 'f2ed',
					'pen' => 'f304', 'pen-to-square' => 'f044', 'edit' => 'f044',
					'pencil' => 'f303', 'pencil-alt' => 'f303', 'eraser' => 'f12d',
					'file' => 'f15b', 'file-lines' => 'f15c', 'file-alt' => 'f15c',
					'file-pdf' => 'f1c1', 'file-word' => 'f1c2', 'file-excel' => 'f1c3',
					'file-image' => 'f1c5', 'file-video' => 'f1c8', 'file-audio' => 'f1c7',
					'file-csv' => 'f6dd', 'file-code' => 'f1c9', 'file-zipper' => 'f1c6',
					'folder' => 'f07b', 'folder-open' => 'f07c', 'folder-plus' => 'f65e',
					'image' => 'f03e', 'images' => 'f302', 'camera' => 'f030',
					'video' => 'f03d', 'film' => 'f008', 'music' => 'f001',
					'headphones' => 'f025', 'volume-high' => 'f028', 'volume-xmark' => 'f6a9',
					'microphone' => 'f130', 'microphone-slash' => 'f131',
					'desktop' => 'f108', 'laptop' => 'f109', 'tablet' => 'f3fa',
					'mobile' => 'f3cd', 'mobile-screen' => 'f3cf', 'display' => 'e163',
					'server' => 'f233', 'database' => 'f1c0', 'hard-drive' => 'f0a0',
					'circle' => 'f111', 'square' => 'f0c8', 'ban' => 'f05e',
					'play' => 'f04b', 'pause' => 'f04c', 'stop' => 'f04d',
					'backward' => 'f04a', 'forward' => 'f04e', 'backward-step' => 'f048',
					'forward-step' => 'f051', 'rotate' => 'f2f1', 'rotate-right' => 'f2f9',
					'arrows-rotate' => 'f021', 'sync' => 'f021', 'refresh' => 'f021',
					'arrow-right' => 'f061', 'arrow-left' => 'f060', 'arrow-up' => 'f062', 'arrow-down' => 'f063',
					'chevron-right' => 'f054', 'chevron-left' => 'f053', 'chevron-up' => 'f077', 'chevron-down' => 'f078',
					'angle-right' => 'f105', 'angle-left' => 'f104', 'angle-up' => 'f106', 'angle-down' => 'f107',
					'caret-right' => 'f0da', 'caret-left' => 'f0d9', 'caret-up' => 'f0d8', 'caret-down' => 'f0d7',
					'arrow-up-right-from-square' => 'f08e', 'external-link-alt' => 'f08e',
					'spinner' => 'f110', 'circle-notch' => 'f1ce', 'compass' => 'f14e',
					'bell' => 'f0f3', 'bell-slash' => 'f1f6', 'comment' => 'f075',
					'comments' => 'f086', 'message' => 'f27a', 'envelope-open' => 'f2b6',
					'rocket' => 'f135', 'paper-plane' => 'f1d8', 'tag' => 'f02b', 'tags' => 'f02c',
					'bookmark' => 'f02e', 'book' => 'f02d', 'book-open' => 'f518',
					'newspaper' => 'f1ea', 'scroll' => 'f70e', 'sticky-note' => 'f249',
					'cube' => 'f1b2', 'cubes' => 'f1b3', 'box' => 'f466', 'boxes' => 'f468',
					'inbox' => 'f01c', 'outbox' => 'e6bf', 'archive' => 'f187',
					'palette' => 'f53f', 'paint-brush' => 'f1fc', 'droplet' => 'f043',
					'bug' => 'f188', 'code' => 'f121', 'terminal' => 'f120',
					'quote-right' => 'f10e', 'quote-left' => 'f10d', 'language' => 'f1ab',
					'barcode' => 'f02a', 'qrcode' => 'f029', 'rss' => 'f09e',
					'glasses' => 'f530', 'graduation-cap' => 'f19d', 'school' => 'f549',
					'briefcase' => 'f0b1', 'suitcase' => 'f0f2', 'suitcase-rolling' => 'f5c1',
					'gift' => 'f06b', 'award' => 'f559', 'trophy' => 'f091',
					'hand' => 'f256', 'handshake' => 'f2b5', 'hand-holding-heart' => 'f4be',
					'person' => 'f183', 'people-group' => 'e533', 'people-arrows' => 'e068',
					'wheelchair' => 'f193', 'wheelchair-move' => 'e2ce', 'accessible-icon' => 'f368',
					'child' => 'f1ae', 'baby' => 'f77c', 'dog' => 'f6d3', 'cat' => 'f6be',
					'crow' => 'f520', 'fish' => 'f578', 'paw' => 'f1b0',
					'smoking' => 'f48d', 'ban-smoking' => 'f54d', 'wine-glass' => 'f4e3',
					'mug-saucer' => 'f0f4', 'coffee' => 'f0f4', 'beer-mug-empty' => 'f0fc',
					'utensils' => 'f2e7', 'pizza-slice' => 'f818', 'hamburger' => 'f805',
					'apple-whole' => 'f5d1', 'lemon' => 'f094', 'carrot' => 'f787',
				];
				return isset( $map[ $name ] ) ? $map[ $name ] : '';
			}

			private static function dashicon_unicode( $class ) {
				$map = [
					'dashicons-menu' => 'f333', 'dashicons-admin-site' => 'f319', 'dashicons-dashboard' => 'f226',
					'dashicons-admin-post' => 'f109', 'dashicons-admin-media' => 'f104', 'dashicons-admin-links' => 'f103',
					'dashicons-admin-page' => 'f105', 'dashicons-admin-comments' => 'f101', 'dashicons-admin-appearance' => 'f100',
					'dashicons-admin-plugins' => 'f106', 'dashicons-admin-users' => 'f110', 'dashicons-admin-tools' => 'f107',
					'dashicons-admin-settings' => 'f108', 'dashicons-admin-network' => 'f112', 'dashicons-admin-home' => 'f102',
					'dashicons-admin-generic' => 'f111', 'dashicons-admin-collapse' => 'f148', 'dashicons-filter' => 'f536',
					'dashicons-admin-customizer' => 'f540', 'dashicons-admin-multisite' => 'f541',
					'dashicons-welcome-write-blog' => 'f119', 'dashicons-welcome-add-page' => 'f133', 'dashicons-welcome-view-site' => 'f115',
					'dashicons-welcome-widgets-menus' => 'f116', 'dashicons-welcome-comments' => 'f117', 'dashicons-welcome-learn-more' => 'f118',
					'dashicons-format-aside' => 'f123', 'dashicons-format-image' => 'f128', 'dashicons-format-gallery' => 'f161',
					'dashicons-format-video' => 'f126', 'dashicons-format-status' => 'f130', 'dashicons-format-quote' => 'f122',
					'dashicons-format-chat' => 'f125', 'dashicons-format-audio' => 'f127', 'dashicons-camera' => 'f306',
					'dashicons-images-alt' => 'f232', 'dashicons-images-alt2' => 'f233', 'dashicons-video-alt' => 'f234',
					'dashicons-video-alt2' => 'f235', 'dashicons-video-alt3' => 'f236', 'dashicons-media-archive' => 'f501',
					'dashicons-media-audio' => 'f500', 'dashicons-media-code' => 'f499', 'dashicons-media-default' => 'f498',
					'dashicons-media-document' => 'f497', 'dashicons-media-interactive' => 'f496', 'dashicons-media-spreadsheet' => 'f495',
					'dashicons-media-text' => 'f491', 'dashicons-media-video' => 'f490', 'dashicons-playlist-audio' => 'f492',
					'dashicons-playlist-video' => 'f493', 'dashicons-controls-play' => 'f522', 'dashicons-controls-pause' => 'f523',
					'dashicons-controls-forward' => 'f519', 'dashicons-controls-skipforward' => 'f517', 'dashicons-controls-back' => 'f518',
					'dashicons-controls-skipback' => 'f516', 'dashicons-controls-repeat' => 'f515', 'dashicons-controls-volumeon' => 'f521',
					'dashicons-controls-volumeoff' => 'f520', 'dashicons-image-crop' => 'f165', 'dashicons-image-rotate' => 'f531',
					'dashicons-image-rotate-left' => 'f166', 'dashicons-image-rotate-right' => 'f167', 'dashicons-image-flip-vertical' => 'f168',
					'dashicons-image-flip-horizontal' => 'f169', 'dashicons-image-filter' => 'f533', 'dashicons-undo' => 'f171',
					'dashicons-redo' => 'f172', 'dashicons-editor-bold' => 'f200', 'dashicons-editor-italic' => 'f201',
					'dashicons-editor-ul' => 'f203', 'dashicons-editor-ol' => 'f204', 'dashicons-editor-quote' => 'f205',
					'dashicons-editor-alignleft' => 'f206', 'dashicons-editor-aligncenter' => 'f207', 'dashicons-editor-alignright' => 'f208',
					'dashicons-editor-insertmore' => 'f209', 'dashicons-editor-spellcheck' => 'f210', 'dashicons-editor-expand' => 'f211',
					'dashicons-editor-contract' => 'f506', 'dashicons-editor-kitchensink' => 'f212', 'dashicons-editor-underline' => 'f213',
					'dashicons-editor-justify' => 'f214', 'dashicons-editor-textcolor' => 'f215', 'dashicons-editor-paste-word' => 'f216',
					'dashicons-editor-paste-text' => 'f217', 'dashicons-editor-removeformatting' => 'f218', 'dashicons-editor-video' => 'f219',
					'dashicons-editor-customchar' => 'f220', 'dashicons-editor-outdent' => 'f221', 'dashicons-editor-indent' => 'f222',
					'dashicons-editor-help' => 'f223', 'dashicons-editor-strikethrough' => 'f224', 'dashicons-editor-unlink' => 'f225',
					'dashicons-editor-rtl' => 'f320', 'dashicons-editor-break' => 'f474', 'dashicons-editor-code' => 'f475',
					'dashicons-editor-paragraph' => 'f476', 'dashicons-editor-table' => 'f535',
					'dashicons-align-left' => 'f135', 'dashicons-align-right' => 'f136', 'dashicons-align-center' => 'f134',
					'dashicons-align-none' => 'f138', 'dashicons-lock' => 'f160', 'dashicons-unlock' => 'f528',
					'dashicons-calendar' => 'f145', 'dashicons-calendar-alt' => 'f508', 'dashicons-visibility' => 'f177',
					'dashicons-hidden' => 'f530', 'dashicons-post-status' => 'f173', 'dashicons-edit' => 'f464',
					'dashicons-trash' => 'f182', 'dashicons-sticky' => 'f537', 'dashicons-external' => 'f504',
					'dashicons-arrow-up' => 'f142', 'dashicons-arrow-down' => 'f140', 'dashicons-arrow-right' => 'f139',
					'dashicons-arrow-left' => 'f141', 'dashicons-arrow-up-alt' => 'f342', 'dashicons-arrow-down-alt' => 'f346',
					'dashicons-arrow-right-alt' => 'f344', 'dashicons-arrow-left-alt' => 'f340', 'dashicons-arrow-up-alt2' => 'f343',
					'dashicons-arrow-down-alt2' => 'f347', 'dashicons-arrow-right-alt2' => 'f345', 'dashicons-arrow-left-alt2' => 'f341',
					'dashicons-sort' => 'f156', 'dashicons-leftright' => 'f229', 'dashicons-randomize' => 'f503',
					'dashicons-list-view' => 'f163', 'dashicons-exerpt-view' => 'f164', 'dashicons-grid-view' => 'f509',
					'dashicons-move' => 'f545', 'dashicons-share' => 'f237', 'dashicons-share-alt' => 'f240',
					'dashicons-share-alt2' => 'f242', 'dashicons-twitter' => 'f301', 'dashicons-rss' => 'f303',
					'dashicons-email' => 'f465', 'dashicons-email-alt' => 'f466', 'dashicons-facebook' => 'f304',
					'dashicons-facebook-alt' => 'f305', 'dashicons-googleplus' => 'f462', 'dashicons-networking' => 'f325',
					'dashicons-hammer' => 'f308', 'dashicons-art' => 'f309', 'dashicons-migrate' => 'f310',
					'dashicons-performance' => 'f311', 'dashicons-universal-access' => 'f483', 'dashicons-universal-access-alt' => 'f507',
					'dashicons-tickets' => 'f486', 'dashicons-nametag' => 'f484', 'dashicons-clipboard' => 'f481',
					'dashicons-heart' => 'f487', 'dashicons-megaphone' => 'f488', 'dashicons-schedule' => 'f489',
					'dashicons-wordpress' => 'f120', 'dashicons-wordpress-alt' => 'f324', 'dashicons-pressthis' => 'f157',
					'dashicons-update' => 'f463', 'dashicons-screenoptions' => 'f180', 'dashicons-info' => 'f348',
					'dashicons-cart' => 'f174', 'dashicons-feedback' => 'f175', 'dashicons-cloud' => 'f176',
					'dashicons-translation' => 'f326', 'dashicons-tag' => 'f323', 'dashicons-category' => 'f318',
					'dashicons-archive' => 'f480', 'dashicons-tagcloud' => 'f479', 'dashicons-text' => 'f478',
					'dashicons-yes' => 'f147', 'dashicons-no' => 'f158', 'dashicons-no-alt' => 'f335',
					'dashicons-plus' => 'f132', 'dashicons-plus-alt' => 'f502', 'dashicons-minus' => 'f460',
					'dashicons-dismiss' => 'f153', 'dashicons-marker' => 'f159', 'dashicons-star-filled' => 'f155',
					'dashicons-star-half' => 'f459', 'dashicons-star-empty' => 'f154', 'dashicons-flag' => 'f227',
					'dashicons-warning' => 'f534', 'dashicons-location' => 'f230', 'dashicons-location-alt' => 'f231',
					'dashicons-vault' => 'f178', 'dashicons-shield' => 'f332', 'dashicons-shield-alt' => 'f334',
					'dashicons-sos' => 'f468', 'dashicons-search' => 'f179', 'dashicons-slides' => 'f181',
					'dashicons-analytics' => 'f183', 'dashicons-chart-pie' => 'f184', 'dashicons-chart-bar' => 'f185',
					'dashicons-chart-line' => 'f238', 'dashicons-chart-area' => 'f239', 'dashicons-groups' => 'f307',
					'dashicons-businessman' => 'f338', 'dashicons-id' => 'f336', 'dashicons-id-alt' => 'f337',
					'dashicons-products' => 'f312', 'dashicons-awards' => 'f313', 'dashicons-forms' => 'f314',
					'dashicons-testimonial' => 'f473', 'dashicons-portfolio' => 'f322', 'dashicons-book' => 'f330',
					'dashicons-book-alt' => 'f331', 'dashicons-download' => 'f316', 'dashicons-upload' => 'f317',
					'dashicons-backup' => 'f321', 'dashicons-clock' => 'f469', 'dashicons-lightbulb' => 'f339',
					'dashicons-microphone' => 'f482', 'dashicons-desktop' => 'f472', 'dashicons-laptop' => 'f547',
					'dashicons-tablet' => 'f471', 'dashicons-smartphone' => 'f470', 'dashicons-phone' => 'f525',
					'dashicons-index-card' => 'f510', 'dashicons-carrot' => 'f511', 'dashicons-building' => 'f512',
					'dashicons-store' => 'f513', 'dashicons-album' => 'f514', 'dashicons-palmtree' => 'f527',
					'dashicons-tickets-alt' => 'f524', 'dashicons-money' => 'f526', 'dashicons-smiley' => 'f328',
					'dashicons-thumbs-up' => 'f529', 'dashicons-thumbs-down' => 'f542', 'dashicons-layout' => 'f538',
					'dashicons-paperclip' => 'f546', 'dashicons-rest-api' => 'f124', 'dashicons-code-standards' => 'f13a',
				];
				return isset( $map[ $class ] ) ? $map[ $class ] : 'f333';
			}

            public static function wbtm_left_filter_disppaly( $bus_types, $bus_titles, $start_routes, $filter_by_box, $left_filter_show ): void {
                // Frontend Display settings (Global Settings → Frontend Display).
                // Default 'show' keeps existing behavior; only an explicit 'hide' turns a filter off.
                $fd_type     = WBTM_Global_Function::get_settings( 'wbtm_frontend_display_settings', 'show_filter_bus_type', 'show' ) !== 'hide';
                $fd_operator = WBTM_Global_Function::get_settings( 'wbtm_frontend_display_settings', 'show_filter_bus_operator', 'show' ) !== 'hide';
                $fd_boarding = WBTM_Global_Function::get_settings( 'wbtm_frontend_display_settings', 'show_filter_boarding_point', 'show' ) !== 'hide';
                ?>
                <?php
                // Collapsible "Filters" bar: assets/frontend/wtbm_search.css already ships
                // the full styling for `.wbtm-mobile-filter-toggle` (desktop collapse-to-rail
                // AND mobile results-first collapse) and assets/frontend/wbtm.js already
                // wires its click handler -- but no template ever rendered the button
                // itself, so both CSS rules that hide the panel by default (mobile, and
                // desktop once collapsed) had no way to ever be reversed.
                ?>
                <button type="button" class="wbtm-mobile-filter-toggle" aria-expanded="true" aria-label="<?php esc_attr_e('Toggle filters', 'bus-ticket-booking-with-seat-reservation'); ?>">
                    <span class="wbtm-mobile-filter-toggle-label">
                        <i class="fas fa-filter" aria-hidden="true"></i>
                        <?php echo esc_html(WBTM_Translations::text_filter()); ?>
                    </span>
                    <span class="wbtm-mobile-filter-caret"><i class="fas fa-chevron-left" aria-hidden="true"></i></span>
                </button>
                <?php
                // .wbtm-filter-slide clips this panel as the holder collapses,
                // while the panel keeps a fixed width (wtbm_search.css) so it
                // never reflows/squishes mid-animation. Kept separate from the
                // button above so the button -- positioned on the holder --
                // never gets clipped along with it.
                ?>
                <div class="wbtm-filter-slide">
                <div id="wbtm_bus_filter-options">
                    <div class="wbtm_left_filter_title_holder">
                        <div class="wbtm_bus_filter_title">
                            <span class="wbtm_bus_filter_title_text"><?php echo esc_html(WBTM_Translations::text_filter()); ?></span>
                        </div>
                        <div class="wbtm_bus_filter_reset">
                            <span class="wbtm_bus_filter_reset_text wbtm_reset_<?php echo esc_attr( $filter_by_box ) ?>"><?php echo esc_html(WBTM_Translations::text_reset()); ?></span>
                        </div>
                    </div>
                    <div class="wbtm_left_filter_element_holder">
                        <?php if( $fd_type && $left_filter_show['left_filter_type'] === 'on' && !empty( $bus_types ) ) {?>
                        <div class="wbtm_bus_filter_items">
                                <span class="wbtm_bus_toggle-header"><?php echo esc_html(WBTM_Translations::text_bus_type()); ?> <span class="wbtm_bus_toggle-icon"></span></span>
                                <?php
                                // Get global list of bus types from taxonomy
                                $bus_cat_terms = get_terms(array(
                                    'taxonomy' => 'wbtm_bus_cat',
                                    'hide_empty' => false,
                                ));
                                
                                $unique_bus_types = array();
                                if (!is_wp_error($bus_cat_terms) && !empty($bus_cat_terms)) {
                                    foreach ($bus_cat_terms as $term) {
                                        $unique_bus_types[] = $term->name;
                                    }
                                }
                                
                                // If no terms found, fall back to the passed array
                                if (empty($unique_bus_types)) {
                                    $unique_bus_types = array_unique($bus_types);
                                }
                                
                                foreach ( $unique_bus_types as $bus_type) {
                                    if( !empty( $bus_type ) ){
                                    ?>
                                    <div class="wbtm_bus_left_filter_checkbox_holder">
                                        <input type="checkbox" class="<?php echo esc_attr( $filter_by_box );?>" data-filter="wbtm_bus_type" value="<?php echo esc_attr( $bus_type );?>">
                                        <span><?php echo esc_attr( $bus_type );?></span>
                                    </div>
                                <?php } }?>
                            </div>
                        <?php }
						
						
                        if( $fd_operator && $left_filter_show['left_filter_operator'] === 'on' && !empty( $bus_titles ) ) { ?>
                        <div class="wbtm_bus_filter_items">
                            <span class="wbtm_bus_toggle-header"><?php echo esc_html(WBTM_Translations::text_bus_operator()); ?> <span class="wbtm_bus_toggle-icon"></span></span>
                            <?php
                            $search_bus_titles = array_unique( $bus_titles );
                            foreach ( $search_bus_titles as $bus_title ) {
                                if( !empty( $bus_title ) ){
                                ?>
                                <div class="wbtm_bus_left_filter_checkbox_holder">
                                    <input type="checkbox" class="<?php echo esc_attr( $filter_by_box );?>" data-filter="wbtm_bus_name" value="<?php echo esc_attr( $bus_title ); ?>">
                                    <span><?php echo esc_attr( $bus_title );?></span>
                                </div>
                            <?php } }?>
                        </div>
                        <?php }
						
                        if( $fd_boarding && $left_filter_show['left_filter_boarding'] === 'on' && is_array( $start_routes ) && count( $start_routes ) >0 ){
                        ?>
                        <div class="wbtm_bus_filter_items">
                            <span class="wbtm_bus_toggle-header"><?php echo esc_html(WBTM_Translations::text_boarding_point()); ?> <span class="wbtm_bus_toggle-icon"></span></span>
                            <?php  foreach ( $start_routes as $route ){?>
                                <div class="wbtm_bus_left_filter_checkbox_holder">
                                    <input type="checkbox" class="<?php echo esc_attr( $filter_by_box );?>" data-filter="wbtm_bus_start_route" value="<?php echo esc_attr($route); ?>">
                                    <span><?php echo esc_attr($route); ?></span>
                                </div>
                            <?php }?>
                        </div>
                        <?php }?>
                    </div>
                </div>
                </div><!-- /.wbtm-filter-slide -->
                <?php
            }
            
            /**
             * Whether the current user may see this bus through the public search/booking endpoints.
             *
             * Only wbtm_bus posts qualify: published ones for everybody, any other status only
             * for users who can edit the bus. Password-protected buses stay searchable and
             * bookable; their description is withheld where it is printed.
             *
             * @param int $post_id Post ID, possibly supplied by the request.
             * @return bool
             */
            public static function can_view_bus($post_id) {
                $post = absint($post_id) > 0 ? get_post(absint($post_id)) : null;
                if (!$post instanceof WP_Post || self::get_cpt() !== $post->post_type) {
                    return false;
                }
                return 'publish' === $post->post_status || current_user_can('edit_post', $post->ID);
            }

            /**
             * Whether the current user may create Bus Type terms.
             *
             * @return bool
             */
            public static function can_create_bus_type() {
                $taxonomy = get_taxonomy('wbtm_bus_cat');
                return $taxonomy && current_user_can($taxonomy->cap->manage_terms) && current_user_can($taxonomy->cap->edit_terms);
            }

            /**
             * Bus type name for display. Read-only: safe for public requests.
             *
             * @param int $post_id The bus post ID
             * @return string First Bus Type term name, or the saved wbtm_bus_category value.
             */
            public static function get_bus_type($post_id) {
                if (get_post_type($post_id) !== self::get_cpt()) {
                    return '';
                }
                $terms = get_the_terms($post_id, 'wbtm_bus_cat');
                if (is_array($terms) && !empty($terms)) {
                    return WBTM_Global_Function::data_sanitize($terms[0]->name);
                }
                return WBTM_Global_Function::get_post_info($post_id, 'wbtm_bus_category', '');
            }

            /**
             * Synchronize bus type between taxonomy and post meta
             * 
             * This function ensures that the bus type stored in post meta (wbtm_bus_category)
             * is consistent with the taxonomy terms (wbtm_bus_cat).
             *
             * It writes (and may create a term), so it only does so for a bus and a user who may
             * manage Bus Types; everybody else just gets the current value.
             * 
             * @param int $post_id The bus post ID
             * @return string The synchronized bus type
             */
            public static function synchronize_bus_type($post_id) {
                if (get_post_type($post_id) !== self::get_cpt() || !self::can_create_bus_type()) {
                    return self::get_bus_type($post_id);
                }
                // Get the current bus type from post meta
                $meta_bus_type = WBTM_Global_Function::get_post_info($post_id, 'wbtm_bus_category', '');
                
                // Get the taxonomies for this bus
                $terms = get_the_terms($post_id, 'wbtm_bus_cat');
                
                if (is_array($terms) && !empty($terms)) {
                    // Get the first term name
                    $term_name = WBTM_Global_Function::data_sanitize($terms[0]->name);
                    
                    // If the post meta doesn't match the taxonomy term, update it
                    if ($meta_bus_type !== $term_name) {
                        update_post_meta($post_id, 'wbtm_bus_category', $term_name);
                        
                        // Also update the term_order to ensure this term is always first
                        if (count($terms) > 1) {
                            // Store all term IDs to maintain all associations
                            $term_ids = array_map(function($term) {
                                return $term->term_id;
                            }, $terms);
                            
                            // First remove all terms
                            wp_set_object_terms($post_id, array(), 'wbtm_bus_cat');
                            
                            // Then add them back with the first term first
                            wp_set_object_terms($post_id, $term_ids, 'wbtm_bus_cat', false);
                        }
                        
                        return $term_name;
                    }
                    
                    return $meta_bus_type;
                } elseif (!empty($meta_bus_type)) {
                    // If we have a meta bus type but no taxonomy terms, create the term
                    $term = term_exists($meta_bus_type, 'wbtm_bus_cat');
                    if (!$term) {
                        $term = wp_insert_term($meta_bus_type, 'wbtm_bus_cat');
                    }
                    
                    if (!is_wp_error($term)) {
                        // Get the term ID
                        $term_id = is_array($term) ? $term['term_id'] : $term;
                        
                        // Set the term for the post
                        wp_set_object_terms($post_id, intval($term_id), 'wbtm_bus_cat', false);
                    }
                    
                    return $meta_bus_type;
                }
                
                return '';
            }

			public static function logo_thumbnail_display($bus_id){
				$bus_logo = get_post_meta( $bus_id, 'wbtm_bus_logo', true );
				$thumbnail = get_the_post_thumbnail_url( $bus_id );
				$bus_logo = !empty($bus_logo)?wp_get_attachment_url( $bus_logo):$thumbnail;
				$default_logo = WBTM_PLUGIN_URL . '/assets/images/bus-logo.svg';
				?>
				<img src="<?php echo esc_url($bus_logo); ?>" onerror="this.onerror=null; this.src='<?php echo esc_url($default_logo); ?>';">
				<?php
			}
			public static function single_bus_details_tabs( $bus_id) {
				$tabs = [
					'wbtm_bus_details'           => WBTM_Translations::text_bus_details(),
					'wbtm_bus_boarding_dropping' => __( 'Boarding/Dropping Points', 'bus-ticket-booking-with-seat-reservation' ),
					'wbtm_bus_feature'           => WBTM_Translations::text_bus_features(),
					'wbtm_bus_term_condition'    => __( 'Term & Conditions', 'bus-ticket-booking-with-seat-reservation' ),
					'wbtm_bus_image'             => WBTM_Translations::text_bus_photo(),
				];
				return apply_filters( 'wbtm_single_bus_details_tabs', $tabs, $bus_id );
			}
			public static function single_bus_details_tabs_filtered( $bus_id ) {

				$tabs = WBTM_Functions::single_bus_details_tabs( $bus_id );
				$boarding_routes  = WBTM_Functions::get_bus_route( $bus_id );
				$feature_ids = get_post_meta( $bus_id, 'wbbm_bus_features_term_id', true );
				$term_condition = get_post_meta( $bus_id, 'wbtm_term_condition_list', true );
				$gallery_images       = get_post_meta( $bus_id, 'wbtm_gallery_images', true );
				$gallery_enabled      = get_post_meta( $bus_id, 'wbtm_gallery_enabled', true ) !== 'no';

				if ( empty( $boarding_routes ) ) {
					unset( $tabs['wbtm_bus_boarding_dropping'] );
				}
				if ( empty( $feature_ids ) ) {
					unset( $tabs['wbtm_bus_feature'] );
				}
				if ( empty( $term_condition ) ) {
					unset( $tabs['wbtm_bus_term_condition'] );
				}
				if ( empty( $gallery_images ) || ! $gallery_enabled ) {
					unset( $tabs['wbtm_bus_image'] );
				}
				return $tabs;
			}


            public static function single_bus_details_popup_tabs( $bus_id, $popup_tabs ) {
                ob_start();
                $popup_tab_icons = array(
                    'wbtm_bus_details'          => 'fa-circle-info',
                    'wbtm_bus_boarding_dropping' => 'fa-location-dot',
                    'wbtm_bus_image'            => 'fa-images',
                    'wbtm_bus_term_condition'   => 'fa-file-contract',
                    'wbtm_bus_feature'          => 'fa-star',
                );
			?>
                <div class="wbtm_bus_popup_links">
					<?php foreach ( $popup_tabs as $key => $tab ):?>
						<span class="wbtm_bus_popup_link" id="<?php echo esc_attr( $key );?>"  data-post-id="<?php echo esc_attr( $bus_id ); ?>"><?php if ( isset( $popup_tab_icons[ $key ] ) ) { ?><i class="fas <?php echo esc_attr( $popup_tab_icons[ $key ] ); ?>" aria-hidden="true"></i> <?php } ?><?php echo esc_html( $tab );?></span>
					<?php endforeach ?>
                </div>
            <?php
                return ob_get_clean();
            }

            public static function getSelectedFeatures( $all_features, $selected_ids ) {

                $selected_features = [];
                if( is_array( $all_features ) && !empty( $all_features ) && is_array( $selected_ids ) && !empty( $selected_ids ) ){
                    $selected_features = array_filter($all_features, function($feature) use ($selected_ids) {
                        return in_array($feature['term_id'], $selected_ids);
                    });
                }

                // Reindex array
                return array_values($selected_features);
            }

			/**
			 * Return pickup point directions (gate, landmark, map_url) for a bus/boarding/pickup point.
			 */
			public static function get_pickup_point_details($bus_id, $boarding_point, $pickup_point) {
				$details = array('gate' => '', 'landmark' => '', 'map_url' => '');
				if (!$bus_id || !$pickup_point) {
					return $details;
				}
				$all_pickups = WBTM_Global_Function::get_post_info($bus_id, 'wbtm_pickup_point', []);
				if (!is_array($all_pickups)) {
					return $details;
				}
				foreach ($all_pickups as $group) {
					if (!is_array($group)) {
						continue;
					}
					if ($boarding_point && !empty($group['bp_point']) && strtolower((string) $group['bp_point']) !== strtolower((string) $boarding_point)) {
						continue;
					}
					foreach ((array) ($group['pickup_info'] ?? []) as $row) {
						if (is_array($row) && strtolower((string) ($row['pickup_point'] ?? '')) === strtolower((string) $pickup_point)) {
							$details['gate']     = (string) ($row['gate'] ?? '');
							$details['landmark'] = (string) ($row['landmark'] ?? '');
							$details['map_url']  = (string) ($row['map_url'] ?? '');
							return $details;
						}
					}
				}
				return $details;
			}

			/**
			 * Map a submitted pickup / drop-off choice onto a point configured for this bus.
			 *
			 * Only points configured for the given boarding (pickup) or dropping (drop-off) stop
			 * are accepted. The value returned is rebuilt from the bus settings, never copied from
			 * the request: the "<point> <time>" option the booking form sends, the same value as
			 * the app API offers it, or the bare point name. Anything else resolves to ''.
			 *
			 * @param int    $post_id   Bus ID.
			 * @param string $place     Boarding stop (pickup) or dropping stop (drop-off).
			 * @param mixed  $submitted Value from the request or cart.
			 * @param string $date      Boarding date or date-time of the journey; only the day is used.
			 * @param bool   $drop_off  True to resolve a drop-off point.
			 * @return string Configured value, or '' when the submission is not offered for this stop.
			 */
			public static function resolve_point_choice( $post_id, $place, $submitted, $date = '', $drop_off = false ) {
				if ( ! is_scalar( $submitted ) ) {
					return '';
				}
				$submitted = sanitize_text_field( (string) $submitted );
				if ( '' === $submitted ) {
					return '';
				}
				$choices = self::point_choices( (int) $post_id, $place, $date, (bool) $drop_off );
				$key     = strtolower( $submitted );
				return isset( $choices[ $key ] ) ? $choices[ $key ] : '';
			}

			/**
			 * Every value that may be submitted for one stop's pickup (or drop-off) points.
			 *
			 * @return array<string, string> Lower-cased submittable value => configured value to store.
			 */
			private static function point_choices( $post_id, $place, $date, $drop_off ) {
				$choices = array();
				$place   = strtolower( trim( (string) $place ) );
				if ( $post_id <= 0 || '' === $place ) {
					return $choices;
				}
				$groups = WBTM_Global_Function::get_post_info( $post_id, $drop_off ? 'wbtm_drop_off_point' : 'wbtm_pickup_point', array() );
				if ( ! is_array( $groups ) ) {
					return $choices;
				}
				$stop_key = $drop_off ? 'dp_point' : 'bp_point';
				$rows_key = $drop_off ? 'drop_off_info' : 'pickup_info';
				$name_key = $drop_off ? 'drop_off_point' : 'pickup_point';
				$ts       = $date ? strtotime( (string) $date ) : false;
				$day      = $ts ? gmdate( 'Y-m-d', $ts ) : '';
				foreach ( $groups as $group ) {
					if ( ! is_array( $group ) || strtolower( trim( (string) ( $group[ $stop_key ] ?? '' ) ) ) !== $place ) {
						continue;
					}
					foreach ( (array) ( $group[ $rows_key ] ?? array() ) as $row ) {
						$name = is_array( $row ) ? sanitize_text_field( (string) ( $row[ $name_key ] ?? '' ) ) : '';
						if ( '' === $name ) {
							continue;
						}
						$values = array( $name );
						if ( '' !== $day ) {
							$time = (string) ( $row['time'] ?? '' );
							// Option value of templates/layout/pickup_point.php and drop_off_point.php.
							$values[] = $name . ' ' . WBTM_Global_Function::date_format( gmdate( 'Y-m-d H:i', strtotime( $day . ' ' . $time ) ), 'time' );
							// Value listed by WBTM_App_Inventory::points().
							if ( '' !== $time ) {
								$values[] = $name . ' ' . WBTM_Global_Function::date_format( $day . ' ' . $time, 'time' );
							}
						}
						foreach ( $values as $value ) {
							$value = sanitize_text_field( $value );
							$key   = strtolower( $value );
							if ( '' !== $value && ! isset( $choices[ $key ] ) ) {
								$choices[ $key ] = $value;
							}
						}
					}
				}
				return $choices;
			}

			/**
			 * Starting point (first stop of the run) and its departure time for a booked leg,
			 * taken from the bus's stored route, never from the request.
			 *
			 * @param int    $post_id   Bus ID.
			 * @param string $bp        Boarding stop.
			 * @param string $dp        Dropping stop.
			 * @param string $bp_time   Boarding date-time.
			 * @param string $price_leg 'outbound' or 'return'.
			 * @return array{start_point: string, start_time: string}
			 */
			public static function resolve_trip_origin( $post_id, $bp, $dp, $bp_time, $price_leg = 'outbound' ) {
				$post_id   = (int) $post_id;
				$bp        = (string) $bp;
				$dp        = (string) $dp;
				$ts        = $bp_time ? strtotime( (string) $bp_time ) : false;
				$price_leg = 'return' === $price_leg ? 'return' : 'outbound';
				$origin    = array( 'start_point' => $bp, 'start_time' => $ts ? gmdate( 'Y-m-d H:i', $ts ) : '' );
				if ( $post_id <= 0 || '' === $bp || '' === $dp ) {
					return $origin;
				}
				// The same lookup the booking form uses for its hidden start fields.
				$info = $ts ? self::get_bus_all_info( $post_id, gmdate( 'Y-m-d', $ts ), $bp, $dp, $price_leg ) : array();
				if ( ! empty( $info['start_point'] ) ) {
					return array( 'start_point' => (string) $info['start_point'], 'start_time' => (string) $info['start_time'] );
				}
				// Sales closed, or a counter order: the stored route still names the origin. Its time
				// is the run whose boarding stop leaves at $bp_time (the run may start the day before).
				$route = self::resolve_route_infos_for_od_pair( $post_id, $bp, $dp );
				if ( ! is_array( $route ) || empty( $route ) ) {
					return $origin;
				}
				$first = reset( $route );
				if ( is_array( $first ) && ! empty( $first['place'] ) ) {
					$origin['start_point'] = (string) $first['place'];
				}
				if ( $ts ) {
					foreach ( array( gmdate( 'Y-m-d', $ts ), gmdate( 'Y-m-d', $ts - DAY_IN_SECONDS ) ) as $run_day ) {
						foreach ( self::get_route_all_date_info( $post_id, array( $run_day ), $route ) as $run ) {
							foreach ( (array) $run as $stop ) {
								if ( strtolower( (string) ( $stop['place'] ?? '' ) ) === strtolower( $bp ) && strtotime( (string) ( $stop['time'] ?? '' ) ) === $ts ) {
									return array( 'start_point' => (string) $run[0]['place'], 'start_time' => (string) $run[0]['time'] );
								}
							}
						}
					}
				}
				return $origin;
			}

			/**
			 * Text for a visible WooCommerce order item meta line.
			 *
			 * WooCommerce prints these values through wp_kses_post(), which rebuilds markup such
			 * as "< b>" into a real tag, so &, < and > are stored as entities. Quotes stay literal:
			 * WooCommerce's plain-text emails delete entities like &#039; ("St Mary's" would read
			 * "St Marys"), while &amp;, &lt; and &gt; are decoded there.
			 *
			 * @param mixed $text Value to show.
			 * @return string
			 */
			public static function order_meta_text( $text ) {
				return htmlspecialchars( is_scalar( $text ) ? (string) $text : '', ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8', false );
			}

		}
	}
