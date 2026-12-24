<?php
	/*
	* @Author 		MagePeople Team
	* Copyright: 	mage-people.com
	*/
	if (!defined('ABSPATH')) {
		die;
	} // Cannot access pages directly.
	if (!class_exists('WBTM_Settings')) {
		class WBTM_Settings {
			public function __construct() {
				add_action('add_meta_boxes', [$this, 'settings_meta']);
				add_action('save_post', array($this, 'save_settings'), 99, 1);
				add_action('wbtm_settings_tab', array($this, 'settings_tab'), 99);
			}
			//************************//
			public function settings_meta() {
				$label = WBTM_Functions::get_name();
				$cpt = WBTM_Functions::get_cpt();
				add_meta_box('wbtm_meta_box_panel', $label . esc_html__(' Information Settings : ', 'bus-ticket-booking-with-seat-reservation') . get_the_title(get_the_id()), array($this, 'settings'), $cpt, 'normal', 'high');
			}
			//******************************//
			public function settings() {
				$post_id = get_the_id();
				wp_nonce_field('wbtm_type_nonce', 'wbtm_type_nonce');
				$this->settings_tab($post_id);
			}
			public function settings_tab($post_id) {
				?>
                <input type="hidden" name="wbtm_post_id" value="<?php echo esc_attr($post_id); ?>"/>
                <div class="wbtm_style">
                    <div class="wbtm_tabs leftTabs">
                        <ul class="tabLists">
                            <li data-tabs-target="#wbtm_general_info">
                                <span class="mi mi-settings"></span><?php esc_html_e('General Info', 'bus-ticket-booking-with-seat-reservation'); ?>
                            </li>
                            <li data-tabs-target="#wbtm_settings_seat">
                                <span class="mi mi-chair"></span><?php esc_html_e('Seat Configure', 'bus-ticket-booking-with-seat-reservation'); ?>
                            </li>
                            <li data-tabs-target="#wbtm_settings_pricing_routing">
                                <span class="mi mi-coins"></span><?php esc_html_e('Pricing & Route', 'bus-ticket-booking-with-seat-reservation'); ?>
                            </li>
                            <li data-tabs-target="#wbtm_settings_ex_service">
                                <span class="mi mi-apps-add"></span><?php echo esc_html(WBTM_Translations::text_ex_service()); ?>
                            </li>
                            <li data-tabs-target="#wbtm_settings_pickup_point">
                                <span class="mi mi-map-location-track"></span><?php esc_html_e('Pickup/Drop-Off Point', 'bus-ticket-booking-with-seat-reservation'); ?>
                            </li>
							<?php do_action('wbtm_add_add_setting_menu', $post_id); ?>
                            <li data-tabs-target="#wbtm_settings_date">
                                <span class="mi mi-calendar"></span><?php esc_html_e('Date Settings', 'bus-ticket-booking-with-seat-reservation'); ?>
                            </li>
                            <li data-tabs-target="#wbtm_settings_tax">
                                <span class="mi mi-tax"></span><?php esc_html_e('Tax Configure', 'bus-ticket-booking-with-seat-reservation'); ?>
                            </li>
                            <li data-tabs-target="#wbtm_settings_gallery_images">
                                <span class="mi mi-images"></span><?php esc_html_e('Gallery Image', 'bus-ticket-booking-with-seat-reservation'); ?>
                            </li>
                            <li data-tabs-target="#wbtm_settings_term_condition">
                                <span class="mi mi-document-signed"></span><?php esc_html_e('Term And Condition', 'bus-ticket-booking-with-seat-reservation'); ?>
                            </li>
                            <li data-tabs-target="#wbtm_bus_feature_settings">
                                <span class="mi mi-features"></span><?php esc_html_e('Bus Feature', 'bus-ticket-booking-with-seat-reservation'); ?>
                            </li>
                        </ul>
                        <div class="tabsContent tab-content">
							<?php do_action('wbtm_add_settings_tab_content', $post_id); ?>
                        </div>
                    </div>
                </div>
				<?php
			}
			public static function description_array($key) {
				$des = array(
					'wbtm_bus_no' => esc_html__('Please add your unique bus id', 'bus-ticket-booking-with-seat-reservation'),
					'wbtm_bus_category' => esc_html__('Please add your bus category', 'bus-ticket-booking-with-seat-reservation'),
					'wbtm_reservation' => esc_html__('Turn on or off, bus seat registration', 'bus-ticket-booking-with-seat-reservation'),
					'wbtm_reservation_tips' => esc_html__('By default Registration is ON but you can keep it off by switching this option', 'bus-ticket-booking-with-seat-reservation'),
					'wbtm_seat_type_conf' => esc_html__('Please select your bus seat type . Default Without Seat Plan', 'bus-ticket-booking-with-seat-reservation'),
					'wbtm_get_total_seat' => esc_html__('Please Type your bus total seat.', 'bus-ticket-booking-with-seat-reservation'),
					'show_operational_on_day' => esc_html__('Select Particular Date or Repeated Date.', 'bus-ticket-booking-with-seat-reservation'),
					'wbtm_routing_info' => esc_html__('Here you can set bus route for stopage and dropping', 'bus-ticket-booking-with-seat-reservation'),
					'wbtm_pricing_info' => esc_html__('Please configure bus route price. Before price setting must be complete route configuration .', 'bus-ticket-booking-with-seat-reservation'),
					'show_extra_service' => esc_html__('Turn On or Off Extra service.', 'bus-ticket-booking-with-seat-reservation'),
					'show_pickup_point' => esc_html__('Turn On or Off pickup point.', 'bus-ticket-booking-with-seat-reservation'),
					'show_drop_off_point' => esc_html__('Turn On or Off drop-off point.', 'bus-ticket-booking-with-seat-reservation'),
					'tax_class' => esc_html__('To add any new tax class , Please go to WooCommerce ->Settings->Tax Area', 'bus-ticket-booking-with-seat-reservation'),
					//================//
					'mp_slider_images' => esc_html__('Please upload images for gallery', 'bus-ticket-booking-with-seat-reservation'),
					//''          => esc_html__( '', 'bus-ticket-booking-with-seat-reservation' ),
				);
				$des = apply_filters('wbtm_filter_description_array', $des);
				return $des[$key];
			}
			public static function info_text($key) {
				$data = self::description_array($key);
				if ($data) {
					?>
					<?php echo esc_html($data); ?>
					<?php
				}
			}
			public function save_settings($post_id) {
				if ( ! isset( $_POST['wbtm_type_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wbtm_type_nonce'] ) ), 'wbtm_type_nonce' ) ) {
					return;
				}
				if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
					return;
				}
				if ( ! current_user_can( 'edit_post', $post_id ) ) {
					return;
				}
				//General settings
				if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
					$bus_logo = isset($_POST['wbtm_bus_logo']) ? sanitize_text_field(wp_unslash($_POST['wbtm_bus_logo'])) : '';
					$bus_no = isset($_POST['wbtm_bus_no']) ? sanitize_text_field(wp_unslash($_POST['wbtm_bus_no'])) : '';
					$bus_category = isset($_POST['wbtm_bus_category']) ? sanitize_text_field(wp_unslash($_POST['wbtm_bus_category'])) : '';
					$wbtm_registration = isset($_POST['wbtm_registration']) && sanitize_text_field(wp_unslash($_POST['wbtm_registration'])) ? 'yes' : 'no';
					
					update_post_meta($post_id, 'wbtm_bus_logo', $bus_logo);
					update_post_meta($post_id, 'wbtm_bus_no', $bus_no);
					update_post_meta($post_id, 'wbtm_bus_category', $bus_category);
					update_post_meta($post_id, 'wbtm_registration', $wbtm_registration);
					// Check if the term exists, if not create it
					$term = term_exists($bus_category, 'wbtm_bus_cat');
					if (!$term && WBTM_Functions::can_create_bus_type()) {
						$term = wp_insert_term($bus_category, 'wbtm_bus_cat');
					}
					// Set the taxonomy term for this bus
					if ($term && !is_wp_error($term)) {
						$term_id = is_array($term) ? $term['term_id'] : $term;
						wp_set_object_terms($post_id, intval($term_id), 'wbtm_bus_cat', false);
					}
				}
				//date settings
				if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
					//************************************//
					$date_type = isset($_POST['show_operational_on_day']) ? sanitize_text_field(wp_unslash($_POST['show_operational_on_day'])) : 'no';
					update_post_meta($post_id, 'show_operational_on_day', $date_type);
					//**********************//
					$particular_dates = isset($_POST['wbtm_particular_dates']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_particular_dates'])) : [];
					$particular = array();
					if (!empty($particular_dates)) {
						foreach ($particular_dates as $particular_date) {
							if (!empty($particular_date)) {
								if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $particular_date)) {
									$particular[] = $particular_date;
								} else {
									$particular[] = gmdate('Y-m-d', strtotime(gmdate('Y') . '-' . $particular_date));
								}
							}
						}
					}
					update_post_meta($post_id, 'wbtm_particular_dates', array_unique($particular));
					//*************************//
					$repeated_start_date = isset($_POST['wbtm_repeated_start_date']) ? sanitize_text_field(wp_unslash($_POST['wbtm_repeated_start_date'])) : '';
					$repeated_start_date = $repeated_start_date ? gmdate('Y-m-d', strtotime($repeated_start_date)) : '';
					update_post_meta($post_id, 'wbtm_repeated_start_date', $repeated_start_date);
					$repeated_end_date = isset($_POST['wbtm_repeated_end_date']) ? sanitize_text_field(wp_unslash($_POST['wbtm_repeated_end_date'])) : '';
					$repeated_end_date = $repeated_end_date ? gmdate('Y-m-d', strtotime($repeated_end_date)) : '';
					update_post_meta($post_id, 'wbtm_repeated_end_date', $repeated_end_date);
					$repeated_after = isset($_POST['wbtm_repeated_after']) ? sanitize_text_field(wp_unslash($_POST['wbtm_repeated_after'])) : 1;
					$active_days = isset($_POST['wbtm_active_days']) ? sanitize_text_field(wp_unslash($_POST['wbtm_active_days'])) : '';
					update_post_meta($post_id, 'wbtm_repeated_after', $repeated_after);
					update_post_meta($post_id, 'wbtm_active_days', $active_days);
					//**********************//
					$off_days = isset($_POST['wbtm_off_days']) ? sanitize_text_field(wp_unslash($_POST['wbtm_off_days'])) : '';
					update_post_meta($post_id, 'wbtm_off_days', $off_days);
					//**********************//
					$off_dates = isset($_POST['wbtm_off_dates']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_off_dates'])) : [];
					$_off_dates = array();
					if (sizeof($off_dates) > 0) {
						foreach ($off_dates as $off_date) {
							if ($off_date) {
								$_off_dates[] = $off_date;
							}
						}
					}
					update_post_meta($post_id, 'wbtm_off_dates', $_off_dates);
					//**********************//
					// Off-day date ranges (live mechanism; the deprecated
					// 'wbtm_offday_schedule' duplicate that nothing fed/ read was removed).
					$from_dates = isset($_POST['wbtm_from_off_date']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_from_off_date'])) : [];
					$to_dates = isset($_POST['wbtm_to_off_date']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_to_off_date'])) : [];
					$off_date_ranges = [];
					if (sizeof($from_dates) > 0) {
						foreach ($from_dates as $key => $from_date) {
							$to_date = $to_dates[$key] ?? '';
							if ($from_date && $to_date && strtotime($from_date) <= strtotime($to_date)) {
								$off_date_ranges[] = [
									'from_date' => $from_date,
									'to_date' => $to_date,
								];
							}
						}
					}
					update_post_meta($post_id, 'wbtm_offday_range', $off_date_ranges);
				}
				//pricing and  routing
				if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
					$existing_route_infos = WBTM_Global_Function::get_post_info($post_id, 'wbtm_route_info', []);
					$existing_stop_enabled = [];
					if (is_array($existing_route_infos)) {
						foreach ($existing_route_infos as $er) {
							if (is_array($er) && !empty($er['place']) && array_key_exists('enabled', $er)) {
								$existing_stop_enabled[strtolower((string) $er['place'])] = WBTM_Functions::is_route_stop_enabled($er);
							}
						}
					}
					$existing_return_infos = WBTM_Global_Function::get_post_info($post_id, 'wbtm_return_route_info', []);
					$existing_return_enabled = [];
					if (is_array($existing_return_infos)) {
						foreach ($existing_return_infos as $er) {
							if (is_array($er) && !empty($er['place']) && array_key_exists('enabled', $er)) {
								$existing_return_enabled[strtolower((string) $er['place'])] = WBTM_Functions::is_route_stop_enabled($er);
							}
						}
					}
					$existing_price_infos = WBTM_Global_Function::get_post_info($post_id, 'wbtm_bus_prices', []);
					$existing_price_enabled = [];
					if (is_array($existing_price_infos)) {
						foreach ($existing_price_infos as $ep) {
							if (is_array($ep) && !empty($ep['wbtm_bus_bp_price_stop']) && !empty($ep['wbtm_bus_dp_price_stop']) && array_key_exists('wbtm_route_price_enabled', $ep)) {
								$ep_leg = (isset($ep['wbtm_price_leg']) && $ep['wbtm_price_leg'] === 'return') ? 'return' : 'outbound';
								$ep_key = strtolower((string) $ep['wbtm_bus_bp_price_stop']) . '||' . strtolower((string) $ep['wbtm_bus_dp_price_stop']) . '||' . $ep_leg;
								$existing_price_enabled[$ep_key] = $ep['wbtm_route_price_enabled'] === 'no' ? 'no' : 'yes';
							}
						}
					}

					$route_infos = [];
					$bp = [];
					$dp = [];
					$stops = isset($_POST['wbtm_route_place']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_route_place'])) : [];
					$times = isset($_POST['wbtm_route_time']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_route_time'])) : [];
					$types = isset($_POST['wbtm_route_type']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_route_type'])) : [];
					$next_days = isset($_POST['wbtm_route_next_day']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_route_next_day'])) : [];
					$has_stop_enabled_post = isset($_POST['wbtm_route_stop_enabled']) && is_array($_POST['wbtm_route_stop_enabled']);
					$stop_enabled_flags = $has_stop_enabled_post ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_route_stop_enabled'])) : [];
					if (sizeof($stops) > 0) {
						foreach ($stops as $key => $stop) {
							if ($stop && $times[$key] && $types[$key]) {
								$next_day_value = isset($next_days[$key]) ? $next_days[$key] : '0';
								if ($has_stop_enabled_post) {
									$stop_enabled_val = !array_key_exists($key, $stop_enabled_flags) || $stop_enabled_flags[$key] === '1';
								} else {
									$place_key = strtolower((string) $stop);
									$stop_enabled_val = array_key_exists($place_key, $existing_stop_enabled) ? $existing_stop_enabled[$place_key] : true;
								}
								$route_infos[] = [
									'place' => $stop,
									'time' => $times[$key],
									'type' => $types[$key],
									'next_day' => $next_day_value == '1',
									'enabled' => $stop_enabled_val,
								];
							}
						}
					}
					$count = sizeof($route_infos);
					if ($count > 0) {
						$route_infos[0]['type'] = 'bp';
						//$route_infos[0]['interval'] = 0;
						$route_infos[$count - 1]['type'] = 'dp';
						//$route_infos[$count - 1]['interval'] = 0;
						// "Next Day Dropping" only exists for dropping stops; its checkbox is hidden
						// (but still posted) on boarding stops, so drop any stale flag there.
						foreach ($route_infos as $route_key => $route_info) {
							if ($route_info['type'] == 'bp') {
								$route_infos[$route_key]['next_day'] = false;
							}
						}
						foreach ($route_infos as $route_info) {
							if (!WBTM_Functions::is_route_stop_enabled($route_info)) {
								continue;
							}
							if ($route_info['type'] == 'bp') {
								$bp[] = $route_info['place'];
							} elseif ($route_info['type'] == 'dp') {
								$dp[] = $route_info['place'];
							} else {
								$bp[] = $route_info['place'];
								$dp[] = $route_info['place'];
							}
						}
					}
					$route_direction = [];
					if (sizeof($route_infos) > 0) {
						foreach ($route_infos as $route) {
							$route_direction[] = $route['place'];
						}
						$route_direction = array_values(array_unique($route_direction));
					}

					// Truthy check (not a strict 'yes' match): the toggle now uses the
					// shared WBTM_Custom_Layout::switch_button() component, whose
					// checkbox has no explicit value attribute and so submits the
					// browser default "on" when checked — same pattern every other
					// switch_button()-driven field in this file already uses.
					$same_return = (isset($_POST['wbtm_same_bus_return_enabled']) && sanitize_text_field(wp_unslash($_POST['wbtm_same_bus_return_enabled']))) ? 'yes' : 'no';
					update_post_meta($post_id, 'wbtm_same_bus_return_enabled', $same_return);

					$return_route_infos = [];
					$r_stops = isset($_POST['wbtm_return_route_place']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_return_route_place'])) : [];
					$r_times = isset($_POST['wbtm_return_route_time']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_return_route_time'])) : [];
					$r_types = isset($_POST['wbtm_return_route_type']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_return_route_type'])) : [];
					$r_next_days = isset($_POST['wbtm_return_route_next_day']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_return_route_next_day'])) : [];
					$has_r_enabled_post = isset($_POST['wbtm_return_route_stop_enabled']) && is_array($_POST['wbtm_return_route_stop_enabled']);
					$r_enabled_flags = $has_r_enabled_post ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_return_route_stop_enabled'])) : [];
					if (sizeof($r_stops) > 0) {
						foreach ($r_stops as $r_key => $r_stop) {
							$r_time = isset($r_times[ $r_key ]) ? $r_times[ $r_key ] : '';
							$r_type = isset($r_types[ $r_key ]) ? $r_types[ $r_key ] : '';
							if ($r_stop && $r_time && $r_type) {
								$r_nd = is_array($r_next_days) && array_key_exists($r_key, $r_next_days) ? $r_next_days[ $r_key ] : '0';
								if ($has_r_enabled_post) {
									$r_enabled_val = !array_key_exists($r_key, $r_enabled_flags) || $r_enabled_flags[$r_key] === '1';
								} else {
									$r_place_key = strtolower((string) $r_stop);
									$r_enabled_val = array_key_exists($r_place_key, $existing_return_enabled) ? $existing_return_enabled[$r_place_key] : true;
								}
								$return_route_infos[] = [
									'place' => $r_stop,
									'time' => $r_time,
									'type' => $r_type,
									'next_day' => $r_nd === '1' || $r_nd === 1 || $r_nd === true,
									'enabled' => $r_enabled_val,
								];
							}
						}
					}
					$r_count = sizeof($return_route_infos);
					if ($r_count > 0) {
						$return_route_infos[0]['type'] = 'bp';
						$return_route_infos[ $r_count - 1 ]['type'] = 'dp';
						foreach ($return_route_infos as $r_key => $return_route_info) {
							if ($return_route_info['type'] == 'bp') {
								$return_route_infos[ $r_key ]['next_day'] = false;
							}
						}
						update_post_meta($post_id, 'wbtm_return_route_info', $return_route_infos);
					} else {
						delete_post_meta($post_id, 'wbtm_return_route_info');
					}

					if ($same_return === 'yes') {
						if ($r_count > 1) {
							$return_bp_merge = [];
							$return_dp_merge = [];
							foreach ($return_route_infos as $r_info) {
								if (!WBTM_Functions::is_route_stop_enabled($r_info)) {
									continue;
								}
								if ($r_info['type'] == 'bp') {
									$return_bp_merge[] = $r_info['place'];
								} elseif ($r_info['type'] == 'dp') {
									$return_dp_merge[] = $r_info['place'];
								} else {
									$return_bp_merge[] = $r_info['place'];
									$return_dp_merge[] = $r_info['place'];
								}
							}
							$bp = array_values(array_unique(array_merge($bp, $return_bp_merge)));
							$dp = array_values(array_unique(array_merge($dp, $return_dp_merge)));
						} elseif ($count > 1) {
							$return_bp_merge = [];
							$return_dp_merge = [];
							for ($ri = 1; $ri < $count; $ri++) {
								if (WBTM_Functions::is_route_stop_enabled($route_infos[$ri])) {
									$return_bp_merge[] = $route_infos[$ri]['place'];
								}
							}
							for ($ri = 0; $ri < $count - 1; $ri++) {
								if (WBTM_Functions::is_route_stop_enabled($route_infos[$ri])) {
									$return_dp_merge[] = $route_infos[$ri]['place'];
								}
							}
							$bp = array_values(array_unique(array_merge($bp, $return_bp_merge)));
							$dp = array_values(array_unique(array_merge($dp, $return_dp_merge)));
						}
					}

					update_post_meta($post_id, 'wbtm_route_info', $route_infos);
					update_post_meta($post_id, 'wbtm_bus_bp_stops', $bp);
					update_post_meta($post_id, 'wbtm_bus_next_stops', $dp);
					if (sizeof($route_direction) > 0) {
						update_post_meta($post_id, 'wbtm_route_direction', $route_direction);
					}
					/********************************************/
					$price_infos = [];
					$stops_bps = isset($_POST['wbtm_price_bp']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_price_bp'])) : [];
					$stops_dps = isset($_POST['wbtm_price_dp']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_price_dp'])) : [];
					$price_legs = isset($_POST['wbtm_price_leg']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_price_leg'])) : [];
					$has_price_enabled_post = isset($_POST['wbtm_price_row_enabled']) && is_array($_POST['wbtm_price_row_enabled']);
					$price_enabled_flags = $has_price_enabled_post ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_price_row_enabled'])) : [];
					$ticket_type_ids = isset($_POST['wbtm_ticket_type_id']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_ticket_type_id'])) : [];
					$ticket_type_labels = isset($_POST['wbtm_ticket_type_label']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_ticket_type_label'])) : [];
					$ticket_price_rows = isset($_POST['wbtm_ticket_price']) ? wp_unslash($_POST['wbtm_ticket_price']) : [];
					$full_bus_enabled = WBTM_Functions::is_full_bus_feature_enabled();
					$full_bus_price_rows = $full_bus_enabled && isset($_POST['wbtm_full_bus_price']) ? wp_unslash($_POST['wbtm_full_bus_price']) : [];
					$full_bus_discount_rows = $full_bus_enabled && isset($_POST['wbtm_full_bus_discount']) ? wp_unslash($_POST['wbtm_full_bus_discount']) : [];
					$ticket_types = [];
					$used_ticket_type_ids = [];
					foreach ($ticket_type_labels as $ticket_type_index => $ticket_type_label) {
						$ticket_type_label = sanitize_text_field($ticket_type_label);
						if (!$ticket_type_label) {
							continue;
						}
						$requested_ticket_type_id = array_key_exists($ticket_type_index, $ticket_type_ids) ? $ticket_type_ids[$ticket_type_index] : '';
						$ticket_type_id = WBTM_Functions::generate_ticket_type_id($requested_ticket_type_id, $ticket_type_label, $used_ticket_type_ids, $ticket_type_index);
						$ticket_types[] = [
							'id' => $ticket_type_id,
							'label' => $ticket_type_label,
						];
						$used_ticket_type_ids[] = $ticket_type_id;
					}
					$ticket_types = sizeof($ticket_types) > 0 ? $ticket_types : WBTM_Functions::default_ticket_types();
					update_post_meta($post_id, 'wbtm_ticket_types', $ticket_types);
					if (sizeof($stops_bps) > 0) {
						foreach ($stops_bps as $key => $stops_bp) {
							if ($stops_bp && isset($stops_dps[$key]) && $stops_dps[$key]) {
								$ticket_prices = [];
								foreach ($ticket_types as $ticket_type) {
									$ticket_type_id = $ticket_type['id'];
									$ticket_price = '';
									if (
										is_array($ticket_price_rows) &&
										array_key_exists($key, $ticket_price_rows) &&
										is_array($ticket_price_rows[$key]) &&
										array_key_exists($ticket_type_id, $ticket_price_rows[$key])
									) {
										$raw_ticket_price = sanitize_text_field((string) $ticket_price_rows[$key][$ticket_type_id]);
										$ticket_price = $raw_ticket_price === '' ? '' : (float) $raw_ticket_price;
									}
									$ticket_prices[$ticket_type_id] = $ticket_price;
								}
								$legacy_prices = WBTM_Functions::get_legacy_price_fields($ticket_prices);
								$row_leg = (array_key_exists($key, $price_legs) && $price_legs[$key] === 'return') ? 'return' : 'outbound';
								$full_bus_price = '';
								if ($full_bus_enabled && is_array($full_bus_price_rows) && array_key_exists($key, $full_bus_price_rows)) {
									$raw_full_bus_price = sanitize_text_field((string) $full_bus_price_rows[$key]);
									$full_bus_price = $raw_full_bus_price === '' ? '' : (float) $raw_full_bus_price;
								}
								$full_bus_discount = '';
								if ($full_bus_enabled && is_array($full_bus_discount_rows) && array_key_exists($key, $full_bus_discount_rows)) {
									$raw_full_bus_discount = sanitize_text_field((string) $full_bus_discount_rows[$key]);
									if ($raw_full_bus_discount !== '') {
										$is_percent_discount = substr(trim($raw_full_bus_discount), -1) === '%';
										$discount_number = max(0, (float) str_replace('%', '', $raw_full_bus_discount));
										$full_bus_discount = $is_percent_discount ? $discount_number . '%' : $discount_number;
									}
								}
								if ($has_price_enabled_post) {
									$row_enabled_val = !array_key_exists($key, $price_enabled_flags) || $price_enabled_flags[$key] === '1' ? 'yes' : 'no';
								} else {
									$ep_key = strtolower((string) $stops_bp) . '||' . strtolower((string) $stops_dps[$key]) . '||' . $row_leg;
									$row_enabled_val = array_key_exists($ep_key, $existing_price_enabled) ? $existing_price_enabled[$ep_key] : 'yes';
								}
								// Fixed by Shahnur — full bus route pricing and fixed/percent discount 2026-05-07 12:01 PM
								$price_info_row = array_merge([
									'wbtm_bus_bp_price_stop' => $stops_bp,
									'wbtm_bus_dp_price_stop' => $stops_dps[$key],
									'wbtm_ticket_prices' => $ticket_prices,
									'wbtm_price_leg' => $row_leg,
									'wbtm_route_price_enabled' => $row_enabled_val,
								], $legacy_prices);
								if ($full_bus_enabled) {
									// Fixed by Shahnur — Pro-only full bus route pricing and discount save 2026-05-07 01:55 PM
									$price_info_row['wbtm_full_bus_price'] = $full_bus_price;
									$price_info_row['wbtm_full_bus_discount'] = $full_bus_discount;
								}
								$price_infos[] = $price_info_row;
							}
						}
					}
					update_post_meta($post_id, 'wbtm_bus_prices', $price_infos);
				}
				//Seat configuration
				if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
					$pickup_infos = [];
					$count = 0;
					$hidden_ids = isset($_POST['wbtm_pickup_unique_id']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_pickup_unique_id'])) : [];
					$wbtm_pickup_bp = isset($_POST['wbtm_bp_pickup']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_bp_pickup'])) : [];
					$wbtm_pickup = isset($_POST['wbtm_pickup_name']) ? wp_unslash($_POST['wbtm_pickup_name']) : [];
					$wbtm_pickup_time = isset($_POST['wbtm_pickup_time']) ? wp_unslash($_POST['wbtm_pickup_time']) : [];
					$wbtm_pickup_gate = isset($_POST['wbtm_pickup_gate']) ? wp_unslash($_POST['wbtm_pickup_gate']) : [];
					$wbtm_pickup_landmark = isset($_POST['wbtm_pickup_landmark']) ? wp_unslash($_POST['wbtm_pickup_landmark']) : [];
					$wbtm_pickup_map_url = isset($_POST['wbtm_pickup_map_url']) ? wp_unslash($_POST['wbtm_pickup_map_url']) : [];
					if (sizeof($hidden_ids) > 0) {
						foreach ($hidden_ids as $hidden_id) {
							$pickups = array_key_exists($hidden_id, $wbtm_pickup) ? $wbtm_pickup[$hidden_id] : [];
							$pickup_times = array_key_exists($hidden_id, $wbtm_pickup_time) ? $wbtm_pickup_time[$hidden_id] : '';
							$pickup_gates = array_key_exists($hidden_id, $wbtm_pickup_gate) ? (array) $wbtm_pickup_gate[$hidden_id] : [];
							$pickup_landmarks = array_key_exists($hidden_id, $wbtm_pickup_landmark) ? (array) $wbtm_pickup_landmark[$hidden_id] : [];
							$pickup_maps = array_key_exists($hidden_id, $wbtm_pickup_map_url) ? (array) $wbtm_pickup_map_url[$hidden_id] : [];
							if (array_key_exists($hidden_id, $wbtm_pickup_bp) && $wbtm_pickup_bp[$hidden_id] && is_array($pickups) && sizeof($pickups) > 0 && is_array($pickup_times) &&  sizeof($pickup_times) > 0) {
								foreach ($pickups as $key => $pickup) {
									if ($pickup && $pickup_times[$key]) {
										$pickup_infos[$count]['bp_point'] = $wbtm_pickup_bp[$hidden_id];
										$pickup_infos[$count]['pickup_info'][] = apply_filters(
											'wbtm_sanitize_pickup_info_row',
											[
												'pickup_point' => $pickup,
												'time'         => $pickup_times[$key],
												'gate'         => isset($pickup_gates[$key]) ? sanitize_text_field($pickup_gates[$key]) : '',
												'landmark'     => isset($pickup_landmarks[$key]) ? sanitize_text_field($pickup_landmarks[$key]) : '',
												'map_url'      => isset($pickup_maps[$key]) ? esc_url_raw($pickup_maps[$key]) : '',
											],
											$hidden_id,
											$key,
											$post_id
										);
									}
								}
							}
							$count++;
						}
					}
					update_post_meta($post_id, 'wbtm_pickup_point', $pickup_infos);
					$display_pickup = isset($_POST['show_pickup_point']) && sanitize_text_field(wp_unslash($_POST['show_pickup_point'])) ? 'yes' : 'no';
					$wbtm_pickup_point_required = isset($_POST['wbtm_pickup_point_required']) && sanitize_text_field(wp_unslash($_POST['wbtm_pickup_point_required'])) ? 'yes' : 'no';
					update_post_meta($post_id, 'show_pickup_point', $display_pickup);
					update_post_meta($post_id, 'wbtm_pickup_point_required', $wbtm_pickup_point_required);
					//************************//
					$drop_off_infos = [];
					$d_count = 0;
					$d_hidden_ids = isset($_POST['wbtm_drop_off_unique_id']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_drop_off_unique_id'])) : [];
					$wbtm_dp_pickup = isset($_POST['wbtm_dp_pickup']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_dp_pickup'])) : [];
					$wbtm_drop_off_name = isset($_POST['wbtm_drop_off_name']) ? wp_unslash($_POST['wbtm_drop_off_name']) : [];
					$wbtm_drop_off_time = isset($_POST['wbtm_drop_off_time']) ?  wp_unslash($_POST['wbtm_drop_off_time']) : [];
					if (sizeof($d_hidden_ids) > 0 ) {
						foreach ($d_hidden_ids as $d_hidden_id) {
							$drop_offs = array_key_exists($d_hidden_id, $wbtm_drop_off_name) ? $wbtm_drop_off_name[$d_hidden_id] : [];
							$drop_off_times = array_key_exists($d_hidden_id, $wbtm_drop_off_time) ? $wbtm_drop_off_time[$d_hidden_id] : '';
							if (array_key_exists($d_hidden_id, $wbtm_dp_pickup) && $wbtm_dp_pickup[$d_hidden_id] && sizeof($drop_offs) > 0 && sizeof($drop_off_times) > 0) {
								foreach ($drop_offs as $key => $drop_off) {
									if ($drop_off && $drop_off_times[$key]) {
										$drop_off_infos[$d_count]['dp_point'] = $wbtm_dp_pickup[$d_hidden_id];
										$drop_off_infos[$d_count]['drop_off_info'][] = apply_filters(
											'wbtm_sanitize_drop_off_info_row',
											[
												'drop_off_point' => $drop_off,
												'time'           => $drop_off_times[$key],
											],
											$d_hidden_id,
											$key,
											$post_id
										);
									}
								}
							}
							$d_count++;
						}
					}
					update_post_meta($post_id, 'wbtm_drop_off_point', $drop_off_infos);
					$display_dro_off = isset($_POST['show_drop_off_point']) && sanitize_text_field(wp_unslash($_POST['show_drop_off_point'])) ? 'yes' : 'no';
					$wbtm_dropping_point_required = isset($_POST['wbtm_dropping_point_required']) && sanitize_text_field(wp_unslash($_POST['wbtm_dropping_point_required'])) ? 'yes' : 'no';
					update_post_meta($post_id, 'show_drop_off_point', $display_dro_off);
					update_post_meta($post_id, 'wbtm_dropping_point_required', $wbtm_dropping_point_required);
				}
				if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
					$cabin_mode_enabled = isset($_POST['wbtm_cabin_mode_enabled']) && sanitize_text_field(wp_unslash($_POST['wbtm_cabin_mode_enabled'])) ? 'yes' : 'no';
					update_post_meta($post_id, 'wbtm_cabin_mode_enabled', $cabin_mode_enabled);
					$cabin_count = isset($_POST['wbtm_cabin_count']) ? max(1, min(20, absint(wp_unslash($_POST['wbtm_cabin_count'])))) : 1;
					$cabin_names = isset($_POST['wbtm_cabin_name']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_cabin_name'])) : [];
					$cabin_enabled = isset($_POST['wbtm_cabin_enabled']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_cabin_enabled'])) : [];
					$cabin_rows = isset($_POST['wbtm_cabin_rows']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_cabin_rows'])) : [];
					$cabin_cols = isset($_POST['wbtm_cabin_cols']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_cabin_cols'])) : [];
					$cabin_price_multipliers = isset($_POST['wbtm_cabin_price_multiplier']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_cabin_price_multiplier'])) : [];
					// Per-cabin upper deck (double-decker coach). upper_enabled is an
					// indexed checkbox array (like wbtm_cabin_enabled — unchecked
					// boxes never submit); upper rows/cols are parallel arrays that
					// stay index-aligned because every cabin always renders one each.
					$cabin_upper_enabled = isset($_POST['wbtm_cabin_upper_enabled']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_cabin_upper_enabled'])) : [];
					$cabin_rows_dd = isset($_POST['wbtm_cabin_rows_dd']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_cabin_rows_dd'])) : [];
					$cabin_cols_dd = isset($_POST['wbtm_cabin_cols_dd']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_cabin_cols_dd'])) : [];
					$cabin_upper_multipliers = isset($_POST['wbtm_cabin_upper_price_multiplier']) ? array_map('sanitize_text_field', wp_unslash($_POST['wbtm_cabin_upper_price_multiplier'])) : [];
					$cabin_config = [];
					for ($i = 0; $i < $cabin_count; $i++) {
						$cabin_config[] = [
							'name' => $cabin_names[$i] ?? 'Cabin ' . ($i + 1),
							'enabled' => isset($cabin_enabled[$i]) ? 'yes' : 'no',
							'rows' => intval($cabin_rows[$i] ?? 0),
							'cols' => intval($cabin_cols[$i] ?? 0),
							'price_multiplier' => floatval($cabin_price_multipliers[$i] ?? 1.0),
							'upper_enabled' => isset($cabin_upper_enabled[$i]) ? 'yes' : 'no',
							'upper_rows' => intval($cabin_rows_dd[$i] ?? 0),
							'upper_cols' => intval($cabin_cols_dd[$i] ?? 0),
							'upper_price_multiplier' => floatval($cabin_upper_multipliers[$i] ?? 1.0)
						];
					}
					update_post_meta($post_id, 'wbtm_cabin_config', $cabin_config);
					// Save cabin seat plans only when cabin mode is enabled
					if ($cabin_mode_enabled === 'yes') {
						$total_seat = 0;
						$has_enabled_cabin = false;
						foreach ($cabin_config as $cabin_index => $cabin) {
							// Each cabin has its own independent rotation toggle — mirrors
							// the lower/upper deck pattern (wbtm_enable_seat_rotation /
							// wbtm_enable_seat_rotation_dd), never shared across cabins.
							// Saved before the enabled-cabin skip below so a disabled
							// cabin's toggle state is preserved for when it's re-enabled.
							$enable_rotation = isset($_POST['wbtm_enable_seat_rotation_cabin_' . $cabin_index]) && sanitize_text_field(wp_unslash($_POST['wbtm_enable_seat_rotation_cabin_' . $cabin_index])) ? 'yes' : 'no';
							update_post_meta($post_id, 'wbtm_enable_seat_rotation_cabin_' . $cabin_index, $enable_rotation);
							// Upper-deck rotation toggle — saved before the enabled-cabin
							// skip below (same reasoning as the lower deck above) so a
							// disabled cabin keeps its upper-deck rotation state.
							$up_enable_rotation = isset($_POST['wbtm_enable_seat_rotation_cabin_dd_' . $cabin_index]) && sanitize_text_field(wp_unslash($_POST['wbtm_enable_seat_rotation_cabin_dd_' . $cabin_index])) ? 'yes' : 'no';
							update_post_meta($post_id, 'wbtm_enable_seat_rotation_cabin_dd_' . $cabin_index, $up_enable_rotation);
							if (($cabin['enabled'] ?? 'yes') !== 'yes')
								continue;
							$has_enabled_cabin = true;
							$rows = $cabin['rows'] ?? 0;
							$cols = $cabin['cols'] ?? 0;
							$cabin_seat_info = [];
							$cabin_seat_layouts = [];
							if ($rows > 0 && $cols > 0) {
								for ($j = 1; $j <= $cols; $j++) {
									$col_infos = isset($_POST['wbtm_cabin_' . $cabin_index . '_seat' . $j])
										? array_map('sanitize_text_field', wp_unslash((array) $_POST['wbtm_cabin_' . $cabin_index . '_seat' . $j]))
										: null;
									$col_rotation_infos = isset($_POST['wbtm_cabin_' . $cabin_index . '_seat' . $j . '_rotation'])
										? array_map('sanitize_text_field', wp_unslash((array) $_POST['wbtm_cabin_' . $cabin_index . '_seat' . $j . '_rotation']))
										: null;
									$col_layout_infos = isset($_POST['wbtm_cabin_' . $cabin_index . '_seat' . $j . '_layout'])
										? array_map([WBTM_Seat_Configuration::class, 'normalize_seat_layout_type'], wp_unslash((array) $_POST['wbtm_cabin_' . $cabin_index . '_seat' . $j . '_layout']))
										: [];
									if ($col_infos === null) {
										$col_infos = [];
									} elseif (is_array($col_infos)) {
										$col_infos = array_values($col_infos);
									} else {
										$col_infos = [$col_infos];
									}
									if ($col_rotation_infos === null) {
										$col_rotation_infos = [];
									} elseif (is_array($col_rotation_infos)) {
										$col_rotation_infos = array_values($col_rotation_infos);
									} else {
										$col_rotation_infos = [$col_rotation_infos];
									}
									$col_layout_infos = array_values((array) $col_layout_infos);
									for ($i = 0; $i < $rows; $i++) {
										if (isset($col_infos[$i])) {
											$seat_value = WBTM_Seat_Configuration::normalize_saved_seat_value($col_infos[$i]);
											$rotation_value = $col_rotation_infos[$i] ?? '0';
											$cabin_seat_info[$i]['cabin_' . $cabin_index . '_seat' . $j] = $seat_value;
											if ($enable_rotation == 'yes') {
												$cabin_seat_info[$i]['cabin_' . $cabin_index . '_seat' . $j . '_rotation'] = $rotation_value;
											}
											if ($seat_value && !WBTM_Seat_Configuration::is_non_seat_item($seat_value)) {
												$total_seat++;
												if (($col_layout_infos[$i] ?? 'seater') === 'sleeper') {
													$cabin_seat_layouts[$i]['cabin_' . $cabin_index . '_seat' . $j] = 'sleeper';
												}
											}
										}
									}
								}
							}
							update_post_meta($post_id, 'wbtm_cabin_seats_info_' . $cabin_index, $cabin_seat_info);
							update_post_meta($post_id, 'wbtm_cabin_seat_layouts_' . $cabin_index, $cabin_seat_layouts);
							// ---- Upper deck of this cabin (double-decker coach) ----
							// Mirrors the lower-deck grid save above, but reads the
							// "_dd_" seat inputs and stores under wbtm_cabin_seats_info_dd_{index}.
							// Its seats add to the same $total_seat accumulator so the bus's
							// available-seat math counts both decks.
							if (($cabin['upper_enabled'] ?? 'no') === 'yes') {
								$up_rows = $cabin['upper_rows'] ?? 0;
								$up_cols = $cabin['upper_cols'] ?? 0;
								$cabin_up_seat_info = [];
								$cabin_up_seat_layouts = [];
								if ($up_rows > 0 && $up_cols > 0) {
									for ($j = 1; $j <= $up_cols; $j++) {
										$up_col_infos = isset($_POST['wbtm_cabin_' . $cabin_index . '_dd_seat' . $j])
											? array_map('sanitize_text_field', wp_unslash((array) $_POST['wbtm_cabin_' . $cabin_index . '_dd_seat' . $j]))
											: null;
										$up_col_rotation_infos = isset($_POST['wbtm_cabin_' . $cabin_index . '_dd_seat' . $j . '_rotation'])
											? array_map('sanitize_text_field', wp_unslash((array) $_POST['wbtm_cabin_' . $cabin_index . '_dd_seat' . $j . '_rotation']))
											: null;
										$up_col_layout_infos = isset($_POST['wbtm_cabin_' . $cabin_index . '_dd_seat' . $j . '_layout'])
											? array_map([WBTM_Seat_Configuration::class, 'normalize_seat_layout_type'], wp_unslash((array) $_POST['wbtm_cabin_' . $cabin_index . '_dd_seat' . $j . '_layout']))
											: [];
										if ($up_col_infos === null) {
											$up_col_infos = [];
										} elseif (is_array($up_col_infos)) {
											$up_col_infos = array_values($up_col_infos);
										} else {
											$up_col_infos = [$up_col_infos];
										}
										if ($up_col_rotation_infos === null) {
											$up_col_rotation_infos = [];
										} elseif (is_array($up_col_rotation_infos)) {
											$up_col_rotation_infos = array_values($up_col_rotation_infos);
										} else {
											$up_col_rotation_infos = [$up_col_rotation_infos];
										}
										$up_col_layout_infos = array_values((array) $up_col_layout_infos);
										for ($i = 0; $i < $up_rows; $i++) {
											if (isset($up_col_infos[$i])) {
												$seat_value = WBTM_Seat_Configuration::normalize_saved_seat_value($up_col_infos[$i]);
												$rotation_value = $up_col_rotation_infos[$i] ?? '0';
												$cabin_up_seat_info[$i]['cabin_' . $cabin_index . '_dd_seat' . $j] = $seat_value;
												if ($up_enable_rotation == 'yes') {
													$cabin_up_seat_info[$i]['cabin_' . $cabin_index . '_dd_seat' . $j . '_rotation'] = $rotation_value;
												}
												if ($seat_value && !WBTM_Seat_Configuration::is_non_seat_item($seat_value)) {
													$total_seat++;
													if (($up_col_layout_infos[$i] ?? 'seater') === 'sleeper') {
														$cabin_up_seat_layouts[$i]['cabin_' . $cabin_index . '_dd_seat' . $j] = 'sleeper';
													}
												}
											}
										}
									}
								}
								update_post_meta($post_id, 'wbtm_cabin_seats_info_dd_' . $cabin_index, $cabin_up_seat_info);
								update_post_meta($post_id, 'wbtm_cabin_seat_layouts_dd_' . $cabin_index, $cabin_up_seat_layouts);
							}
						}
						if ($has_enabled_cabin) {
							update_post_meta($post_id, 'wbtm_get_total_seat', $total_seat);
						}
					}
					$seat_type = isset($_POST['wbtm_seat_type_conf']) ? sanitize_text_field(wp_unslash($_POST['wbtm_seat_type_conf'])) : '';
					update_post_meta($post_id, 'wbtm_seat_type_conf', $seat_type);
					/***********************/
					$driver_seat_position = isset($_POST['driver_seat_position']) ? sanitize_text_field(wp_unslash($_POST['driver_seat_position'])) : '';
					$rows = isset($_POST['wbtm_seat_rows_hidden']) ? sanitize_text_field(wp_unslash($_POST['wbtm_seat_rows_hidden'])) : 0;
					$columns = isset($_POST['wbtm_seat_cols_hidden']) ? sanitize_text_field(wp_unslash($_POST['wbtm_seat_cols_hidden'])) : 0;
					$wbtm_enable_seat_rotation = isset($_POST['wbtm_enable_seat_rotation']) && sanitize_text_field(wp_unslash($_POST['wbtm_enable_seat_rotation'])) ? 'yes' : 'no';
					$wbtm_enable_seat_rotation_dd = isset($_POST['wbtm_enable_seat_rotation_dd']) && sanitize_text_field(wp_unslash($_POST['wbtm_enable_seat_rotation_dd'])) ? 'yes' : 'no';
					$wbtm_enable_seat_price_override = isset($_POST['wbtm_enable_seat_price_override']) && sanitize_text_field(wp_unslash($_POST['wbtm_enable_seat_price_override'])) ? 'yes' : 'no';
					update_post_meta($post_id, 'driver_seat_position', $driver_seat_position);
					update_post_meta($post_id, 'wbtm_seat_rows', $rows);
					update_post_meta($post_id, 'wbtm_seat_cols', $columns);
					update_post_meta($post_id, 'wbtm_enable_seat_rotation', $wbtm_enable_seat_rotation);
					update_post_meta($post_id, 'wbtm_enable_seat_rotation_dd', $wbtm_enable_seat_rotation_dd);
					update_post_meta($post_id, 'wbtm_enable_seat_price_override', $wbtm_enable_seat_price_override);
					$lower_deck_info = [];
					$lower_deck_layouts = [];
					$total_seat = 0;
					if ($rows > 0 && $columns > 0) {
						for ($j = 1; $j <= $columns; $j++) {
							$col_infos = isset($_POST['wbtm_seat' . $j])
								? array_map('sanitize_text_field', wp_unslash((array) $_POST['wbtm_seat' . $j]))
								: [];
							$col_rotation_infos = isset($_POST['wbtm_seat' . $j . '_rotation'])
								? array_map('sanitize_text_field', wp_unslash((array) $_POST['wbtm_seat' . $j . '_rotation']))
								: [];
							$col_layout_infos = isset($_POST['wbtm_seat' . $j . '_layout'])
								? array_map([WBTM_Seat_Configuration::class, 'normalize_seat_layout_type'], wp_unslash((array) $_POST['wbtm_seat' . $j . '_layout']))
								: [];

							if ($col_infos === null) {
								$col_infos = [];
							} elseif (is_array($col_infos)) {
								$col_infos = array_values($col_infos);
							} else {
								$col_infos = [$col_infos];
							}
							if ($col_rotation_infos === null) {
								$col_rotation_infos = [];
							} elseif (is_array($col_rotation_infos)) {
								$col_rotation_infos = array_values($col_rotation_infos);
							} else {
								$col_rotation_infos = [$col_rotation_infos];
							}
							$col_layout_infos = array_values((array) $col_layout_infos);
							for ($i = 0; $i < $rows; $i++) {
								$seat_value = WBTM_Seat_Configuration::normalize_saved_seat_value($col_infos[$i] ?? '');
								$rotation_value = $col_rotation_infos[$i] ?? '0';
								$lower_deck_info[$i]['seat' . $j] = $seat_value;
								if ($wbtm_enable_seat_rotation == 'yes') {
									$lower_deck_info[$i]['seat' . $j . '_rotation'] = $rotation_value;
								}
								if ($seat_value && !WBTM_Seat_Configuration::is_non_seat_item($seat_value)) {
									$total_seat++;
									if (($col_layout_infos[$i] ?? 'seater') === 'sleeper') {
										$lower_deck_layouts[$i]['seat' . $j] = 'sleeper';
									}
								}
							}
						}
					}
					update_post_meta($post_id, 'wbtm_bus_seats_info', $lower_deck_info);
					update_post_meta($post_id, 'wbtm_bus_seat_layouts', $lower_deck_layouts);
					/***********************/
					$wbtm_show_upper_desk = isset($_POST['wbtm_show_upper_desk']) && sanitize_text_field(wp_unslash($_POST['wbtm_show_upper_desk'])) ? 'yes' : 'no';
					$rows_dd = isset($_POST['wbtm_seat_rows_dd_hidden']) ? sanitize_text_field(wp_unslash($_POST['wbtm_seat_rows_dd_hidden'])) : 0;
					$cols_dd = isset($_POST['wbtm_seat_cols_dd_hidden']) ? sanitize_text_field(wp_unslash($_POST['wbtm_seat_cols_dd_hidden'])) : 0;
					$wbtm_seat_dd_price_parcent = isset($_POST['wbtm_seat_dd_price_parcent']) ? max(0, absint(wp_unslash($_POST['wbtm_seat_dd_price_parcent']))) : 0;
					update_post_meta($post_id, 'show_upper_desk', $wbtm_show_upper_desk);
					update_post_meta($post_id, 'wbtm_seat_rows_dd', $rows_dd);
					update_post_meta($post_id, 'wbtm_seat_cols_dd', $cols_dd);
					update_post_meta($post_id, 'wbtm_seat_dd_price_parcent', $wbtm_seat_dd_price_parcent);
					$upper_deck_info = [];
					$upper_deck_layouts = [];
					if ($rows_dd > 0 && $cols_dd > 0) {
						for ($j = 1; $j <= $cols_dd; $j++) {
							$col_infos = isset($_POST['wbtm_dd_seat' . $j])
								? array_map('sanitize_text_field', wp_unslash((array) $_POST['wbtm_dd_seat' . $j]))
								: null;
							$col_rotation_infos = isset($_POST['wbtm_dd_seat' . $j . '_rotation'])
								? array_map('sanitize_text_field', wp_unslash((array) $_POST['wbtm_dd_seat' . $j . '_rotation']))
								: null;
							$col_layout_infos = isset($_POST['wbtm_dd_seat' . $j . '_layout'])
								? array_map([WBTM_Seat_Configuration::class, 'normalize_seat_layout_type'], wp_unslash((array) $_POST['wbtm_dd_seat' . $j . '_layout']))
								: [];
							if ($col_infos === null) {
								$col_infos = [];
							} elseif (is_array($col_infos)) {
								$col_infos = array_values($col_infos);
							} else {
								$col_infos = [$col_infos];
							}
							if ($col_rotation_infos === null) {
								$col_rotation_infos = [];
							} elseif (is_array($col_rotation_infos)) {
								$col_rotation_infos = array_values($col_rotation_infos);
							} else {
								$col_rotation_infos = [$col_rotation_infos];
							}
							$col_layout_infos = array_values((array) $col_layout_infos);
							for ($i = 0; $i < $rows_dd; $i++) {
								$seat_value = WBTM_Seat_Configuration::normalize_saved_seat_value($col_infos[$i] ?? '');
								$rotation_value = $col_rotation_infos[$i] ?? '0';
								$upper_deck_info[$i]['dd_seat' . $j] = $seat_value;
								if ($wbtm_enable_seat_rotation_dd == 'yes') {
									$upper_deck_info[$i]['dd_seat' . $j . '_rotation'] = $rotation_value;
								}
								if ($seat_value && !WBTM_Seat_Configuration::is_non_seat_item($seat_value)) {
									if (($col_layout_infos[$i] ?? 'seater') === 'sleeper') {
										$upper_deck_layouts[$i]['dd_seat' . $j] = 'sleeper';
									}
									if ($wbtm_show_upper_desk == 'yes') {
										$total_seat++;
									}
								}
							}
						}
					}
					update_post_meta($post_id, 'wbtm_bus_seats_info_dd', $upper_deck_info);
					update_post_meta($post_id, 'wbtm_bus_seat_layouts_dd', $upper_deck_layouts);
					/***********************/
					$has_cabin_config = $cabin_mode_enabled === 'yes' && !empty($cabin_config) && count(array_filter($cabin_config, function ($c) { return ($c['enabled'] ?? 'yes') === 'yes'; })) > 0;
					if (!$has_cabin_config) {
						$current_seat = isset($_POST['wbtm_get_total_seat']) ? sanitize_text_field(wp_unslash($_POST['wbtm_get_total_seat'])) : 0;
						$total_seat = $seat_type == 'wbtm_seat_plan' ? $total_seat : $current_seat;
						update_post_meta($post_id, 'wbtm_get_total_seat', $total_seat);
					}
					// Per-seat ticket price overrides (modal in seat plan admin; JSON object of scope key => [ type_id => raw price ]).
					if (array_key_exists('wbtm_seat_price_overrides', $_POST)) {
						$raw = wp_unslash((string) $_POST['wbtm_seat_price_overrides']);
						if ($raw !== '') {
							$decoded = json_decode($raw, true);
							if (JSON_ERROR_NONE === json_last_error() && is_array($decoded)) {
								$clean = [];
								foreach ($decoded as $scope => $rows) {
									$scope_s = (string) $scope;
									// Keys must match l|Seat, u|Seat, c|N|l|Seat, c|N|u|Seat, or legacy c|N|Seat — reject anything malformed.
									if ( ! preg_match( '/^(l|u)\|[^|]+$|^c\|\d+\|(l|u)\|[^|]+$|^c\|\d+\|[^|]+$/', $scope_s ) || ! is_array( $rows ) ) {
										continue;
									}
									$clean[ $scope_s ] = [];
									foreach ($rows as $tid => $price) {
										$t_s = sanitize_text_field((string) $tid);
										if ($t_s === '' || $price === '' || $price === null) {
											continue;
										}
										if (!is_numeric($price)) {
											continue;
										}
										$clean[ $scope_s ][ $t_s ] = (string) max(0, floatval($price));
									}
									if (empty($clean[ $scope_s ])) {
										unset($clean[ $scope_s ]);
									}
								}
								update_post_meta($post_id, 'wbtm_seat_price_overrides', $clean);
							}
						}
					}
				}
				//Extra service configuration
				if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
					$new_extra_service = array();
					$extra_names = isset($_POST['ex_option_name']) ? array_map('sanitize_text_field', wp_unslash($_POST['ex_option_name'])) : [];
					$extra_price = isset($_POST['ex_option_price']) ? array_map('sanitize_text_field', wp_unslash($_POST['ex_option_price'])) : [];
					$extra_qty = isset($_POST['ex_option_qty']) ? array_map('sanitize_text_field', wp_unslash($_POST['ex_option_qty'])) : [];
					$extra_qty_type = isset($_POST['ex_option_qty_type']) ? array_map('sanitize_text_field', wp_unslash($_POST['ex_option_qty_type'])) : [];
					$extra_charge_type = isset($_POST['ex_option_charge_type']) ? array_map('sanitize_text_field', wp_unslash($_POST['ex_option_charge_type'])) : [];
					$extra_count = count($extra_names);
					for ($i = 0; $i < $extra_count; $i++) {
						if ($extra_names[$i] !== '' && isset($extra_price[$i]) && $extra_price[$i] !== '' && is_numeric($extra_price[$i]) && floatval($extra_price[$i]) >= 0 && ($extra_qty[$i] ?? 0) > 0) {
							$new_extra_service[$i]['option_name'] = $extra_names[$i];
							$new_extra_service[$i]['option_price'] = $extra_price[$i];
							$new_extra_service[$i]['option_qty'] = $extra_qty[$i];
							$new_extra_service[$i]['option_qty_type'] = $extra_qty_type[$i] ?? 'inputbox';
							// Charging mode: only 'per_passenger' or 'per_booking' are
							// valid; anything else (incl. missing) falls back to the
							// legacy 'per_booking' behaviour.
							$charge_type = $extra_charge_type[$i] ?? 'per_booking';
							$new_extra_service[$i]['option_charge_type'] = ($charge_type === 'per_passenger') ? 'per_passenger' : 'per_booking';
						}
					}
					update_post_meta($post_id, 'wbtm_extra_services', $new_extra_service);
					$display_ex = isset($_POST['show_extra_service']) && sanitize_text_field(wp_unslash($_POST['show_extra_service'])) ? 'yes' : 'no';
					update_post_meta($post_id, 'show_extra_service', $display_ex);
				}
				//tax configuration
				if (get_post_type($post_id) == WBTM_Functions::get_cpt()) {
					$tax_status = isset($_POST['_tax_status']) ? sanitize_text_field(wp_unslash($_POST['_tax_status'])) : 'none';
					$tax_class = isset($_POST['_tax_class']) ? sanitize_text_field(wp_unslash($_POST['_tax_class'])) : '';
					update_post_meta($post_id, '_tax_status', $tax_status);
					update_post_meta($post_id, '_tax_class', $tax_class);
				}
				do_action('wbtm_settings_save', $post_id);
			}
		}
		new WBTM_Settings();
	}
