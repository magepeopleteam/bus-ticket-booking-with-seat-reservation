<?php
	/*
	* @Author 		MagePeople Team
	* Copyright: 	mage-people.com
	*/
	if (!defined('ABSPATH')) {
		die;
	} // Cannot access pages directly.
	if (!class_exists('WBTM_Settings_Pickup_Point')) {
		class WBTM_Settings_Pickup_Point {
			public function __construct() {
				add_action('wbtm_add_settings_tab_content', [$this, 'tab_content']);
				add_action('wp_ajax_wbtm_get_stop_points', [$this, 'ajax_get_stop_points']);
			}

			/**
			 * Boarding/Dropping Point select (wbtm_bp_pickup / wbtm_dp_pickup) is a
			 * wbtm_bus_stops term name — this resolves it to that term, then
			 * returns the names of every Pickup/Drop-Off Point term whose "Under
			 * Bus Stop" (see WBTM_Taxonomy_Modern) points at the same stop, so the
			 * JS can auto-add one Pickup/Drop-Off Info row per match, leaving only
			 * the time for the admin to fill in.
			 */
			public function ajax_get_stop_points() {
				if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'wbtm_admin_nonce')) {
					wp_send_json_error(esc_html__('Invalid nonce!', 'bus-ticket-booking-with-seat-reservation'));
				}
				if (!current_user_can('edit_posts')) {
					wp_send_json_error(esc_html__('You do not have permission to perform this action.', 'bus-ticket-booking-with-seat-reservation'));
				}

				$stop_name = isset($_POST['stop_name']) ? sanitize_text_field(wp_unslash($_POST['stop_name'])) : '';
				$point_type = isset($_POST['point_type']) ? sanitize_key($_POST['point_type']) : 'pickup';
				$taxonomy = 'drop_off' === $point_type ? 'wbtm_bus_drop_off' : 'wbtm_bus_pickpoint';

				if ($stop_name === '') {
					wp_send_json_success(['points' => []]);
				}

				$stop_term = get_term_by('name', $stop_name, 'wbtm_bus_stops');
				if (!$stop_term) {
					wp_send_json_success(['points' => []]);
				}

				$under_stop_meta_key = class_exists('WBTM_Taxonomy_Modern') ? WBTM_Taxonomy_Modern::UNDER_STOP_META : 'wbtm_under_bus_stop';
				$terms = get_terms(
					[
						'taxonomy'   => $taxonomy,
						'hide_empty' => false,
						'orderby'    => 'name',
						'order'      => 'ASC',
						'meta_query' => [
							[
								'key'   => $under_stop_meta_key,
								'value' => $stop_term->term_id,
							],
						],
					]
				);
				$names = is_wp_error($terms) ? [] : wp_list_pluck($terms, 'name');

				wp_send_json_success(['points' => array_values($names)]);
			}

			public function tab_content($post_id) {
				//echo '<pre>'; print_r($pickup_points); echo '</pre>';
				?>
                <div class="tabsItem" data-tabs="#wbtm_settings_pickup_point">
                    <h3><?php esc_html_e('Pickup And Drop-Off Point Settings', 'bus-ticket-booking-with-seat-reservation'); ?></h3>
                    <p><?php esc_html_e('Here you can set bus pick up and drop off point settings.', 'bus-ticket-booking-with-seat-reservation'); ?></p>
					<?php $this->pickup_point($post_id); ?>
					<?php $this->drop_off_point($post_id); ?>
                </div>
				<?php
			}
			//*********//
			public function pickup_point($post_id) {
				$pickup_points_list = WBTM_Global_Function::get_all_term_data('wbtm_bus_pickpoint');
				$display_pickup_point = WBTM_Global_Function::get_post_info($post_id, 'show_pickup_point', 'no');
				$active_pickup_point = $display_pickup_point == 'no' ? '' : 'mActive';
				$checked_pickup_point = $display_pickup_point == 'no' ? '' : 'checked';
				$pickup_points = WBTM_Global_Function::get_post_info($post_id, 'wbtm_pickup_point', []);
				$bp_points = WBTM_Global_Function::get_post_info($post_id, 'wbtm_bus_bp_stops', []);
				foreach ( (array) WBTM_Global_Function::get_post_info( $post_id, 'wbtm_route_info', [] ) as $route_stop ) {
					if ( is_array( $route_stop ) && ! empty( $route_stop['place'] ) && isset( $route_stop['type'] ) && ( $route_stop['type'] === 'bp' || $route_stop['type'] === 'both' ) ) {
						$bp_points[] = $route_stop['place'];
					}
				}
				$bp_points = array_values( array_unique( array_filter( $bp_points ) ) );
				$wbtm_pickup_point_required = WBTM_Global_Function::get_post_info($post_id, 'wbtm_pickup_point_required', 'no');
				$checked_wbtm_pickup_point_required = $wbtm_pickup_point_required == 'no' ? '' : 'checked';
				?>
                <div class="">
                    <div class="_dLayout dFlex _justifyBetween ">
                        <div class="col_10_dFlex_fdColumn">
                            <label>
								<?php esc_html_e('On/Off Pickup Point', 'bus-ticket-booking-with-seat-reservation'); ?>
                            </label>
							<?php WBTM_Settings::info_text('show_pickup_point'); ?>
                        </div>
                        <div class="col_2_dFlex _justifyEnd">
							<?php WBTM_Custom_Layout::switch_button('show_pickup_point', $checked_pickup_point); ?>
                        </div>
                    </div>
                    <div data-collapse="#show_pickup_point" class="<?php echo esc_attr($active_pickup_point); ?>">
						<?php if (sizeof($bp_points) > 0) { ?>
							<?php if (sizeof($pickup_points_list) > 0) { ?>
                                <div class="wbtm_settings_area">
                                    <div class="_dLayout dFlex _justifyBetween ">
                                        <div class="col_10_dFlex_fdColumn">
                                            <label><?php esc_html_e('Boarding point Required?', 'bus-ticket-booking-with-seat-reservation'); ?></label>
                                            <span><?php esc_html_e('Turn On or Off Boarding point Required?', 'bus-ticket-booking-with-seat-reservation'); ?></span>
                                        </div>
                                        <div class="col_2_dFlex _justifyEnd">
											<?php WBTM_Custom_Layout::switch_button('wbtm_pickup_point_required', $checked_wbtm_pickup_point_required); ?>
                                        </div>
                                    </div>
                                    <div class="_dLayout">
                                        <div class="ovAuto wbtm_point_groups">
                                            <table class="wbtm_point_group_table">
                                                <thead>
                                                <tr>
                                                    <th><?php esc_html_e('Boarding Point', 'bus-ticket-booking-with-seat-reservation'); ?></th>
                                                    <th colspan="3"><?php esc_html_e('Pickup Info', 'bus-ticket-booking-with-seat-reservation'); ?></th>
                                                    <th class="_w_100"><?php echo esc_html(WBTM_Translations::text_action()); ?></th>
                                                </tr>
                                                </thead>
                                                <tbody class="wbtm_sortable_area wbtm_item_insert">
												<?php
													if (sizeof($pickup_points) > 0) {
														foreach ($pickup_points as $pickup_point) {
															$this->bp_point_item($pickup_points_list, $bp_points, $pickup_point);
														}
													}
												?>
                                                </tbody>
                                            </table>
                                        </div>
										<?php WBTM_Custom_Layout::add_new_button(esc_html__('Add More Point', 'bus-ticket-booking-with-seat-reservation'), 'wbtm_add_group_pickup'); ?>
                                        <div class="wbtm_hidden_content">
                                            <table>
                                                <tbody class="wbtm_hidden_item">
												<?php $this->bp_point_item($pickup_points_list, $bp_points); ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
							<?php } else { ?>
								<?php WBTM_Layout::msg(esc_html__('You have no Pickup Point . Please add Pickup Point and save ,then you can edit pickup point.', 'bus-ticket-booking-with-seat-reservation')); ?>
							<?php } ?>
						<?php } else { ?>
							<?php WBTM_Layout::msg(esc_html__('You have no Bus route . Please add Price and Route and save ,then you can edit pickup point.', 'bus-ticket-booking-with-seat-reservation')); ?>
						<?php } ?>
                    </div>
                </div>
                <div class="_mB"></div>
				<?php
			}
			public function bp_point_item($pickup_points, $bp_points, $pickup_data = []) {
				$pickup_data = $pickup_data ?: array();
				$bp_pickup_point = array_key_exists('bp_point', $pickup_data) ? $pickup_data['bp_point'] : '';
				$pickup_infos = array_key_exists('pickup_info', $pickup_data) ? $pickup_data['pickup_info'] : [];
				if (sizeof($bp_points) > 0 && sizeof($pickup_points) > 0) {
					$unique_name = uniqid();
					?>
                    <tr class="wbtm_remove_area wbtm_point_group">
                        <td class="wbtm_point_group_stop">
                            <label>
                                <span class="wbtm_point_label wbtm_point_group_label"><?php esc_html_e('Boarding Point', 'bus-ticket-booking-with-seat-reservation'); ?></span>
                                <input type="hidden" name="wbtm_pickup_unique_id[]" value="<?php echo esc_attr($unique_name); ?>"/>
                                <select name="wbtm_bp_pickup[<?php echo esc_attr($unique_name); ?>]" class='formControl'>
                                    <option selected disabled><?php echo esc_html(WBTM_Translations::text_please_select() . ' ' . WBTM_Translations::text_bp()); ?></option>
									<?php foreach ($bp_points as $bp_point) { ?>
                                        <option value="<?php echo esc_attr($bp_point); ?>" <?php echo esc_attr($bp_point == $bp_pickup_point ? 'selected' : ''); ?>><?php echo esc_html($bp_point); ?></option>
									<?php } ?>
                                </select>
                            </label>
                        </td>
                        <td colspan="3" class="wbtm_point_group_points">
                            <div class="wbtm_settings_area">
                                <table class="wbtm_point_rows">
                                    <tbody class="wbtm_sortable_area wbtm_item_insert">
									<?php if (sizeof($pickup_infos) > 0) { ?>
										<?php foreach ($pickup_infos as $pickup_info) { ?>
											<?php $this->pickup_point_item($unique_name, $pickup_points, $pickup_info); ?>
										<?php } ?>
									<?php } ?>
                                    </tbody>
                                </table>
								<?php WBTM_Custom_Layout::add_new_button(esc_html__('Add Pickup Point', 'bus-ticket-booking-with-seat-reservation')); ?>
                                <div class="wbtm_hidden_content">
                                    <table>
                                        <tbody class="wbtm_hidden_item">
										<?php $this->pickup_point_item($unique_name, $pickup_points); ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </td>
                        <td class="_w_100 wbtm_point_group_actions"><?php WBTM_Custom_Layout::move_remove_button(); ?></td>
                    </tr>
					<?php
				}
			}
			public function pickup_point_item($unique_name, $pickup_points, $pickup_info = []) {
				$bp_point = array_key_exists('pickup_point', $pickup_info) ? $pickup_info['pickup_point'] : '';
				$bp_time = array_key_exists('time', $pickup_info) ? $pickup_info['time'] : '';
				$bp_gate = array_key_exists('gate', $pickup_info) ? $pickup_info['gate'] : '';
				$bp_landmark = array_key_exists('landmark', $pickup_info) ? $pickup_info['landmark'] : '';
				$bp_map_url = array_key_exists('map_url', $pickup_info) ? $pickup_info['map_url'] : '';
				?>
				<?php
				// One labelled field per cell. wbtm_admin.css wraps the row onto two lines
				// (point, time, add-on cells, buttons / gate, landmark, map URL) instead of
				// squeezing seven inputs into one line. The cells stay plain <td>s so the
				// add / remove / drag-sort JS and add-on cells keep working unchanged.
				?>
                <tr class="wbtm_remove_area wbtm_point_row wbtm_point_row_details">
                    <td class="wbtm_point_cell_main">
                        <label>
                            <span class="wbtm_point_label"><?php echo esc_html(WBTM_Translations::text_pickup_point()); ?></span>
                            <select name="wbtm_pickup_name[<?php echo esc_attr($unique_name); ?>][]" class='formControl'>
                                <option selected disabled><?php echo esc_html(WBTM_Translations::text_please_select() . ' ' . WBTM_Translations::text_pickup_point()); ?></option>
								<?php foreach ($pickup_points as $pickup_point) { ?>
                                    <option value="<?php echo esc_attr($pickup_point); ?>" <?php echo esc_attr(strtolower($pickup_point) == strtolower($bp_point) ? 'selected' : ''); ?>><?php echo esc_html($pickup_point); ?></option>
								<?php } ?>
                            </select>
                        </label>
                    </td>
                    <td class="wbtm_point_cell_time">
                        <label>
                            <span class="wbtm_point_label"><?php esc_html_e('Time', 'bus-ticket-booking-with-seat-reservation'); ?></span>
                            <input type="time" name="wbtm_pickup_time[<?php echo esc_attr($unique_name); ?>][]" class='formControl' value="<?php echo esc_attr($bp_time); ?>"/>
                        </label>
                    </td>
                    <td class="wbtm_point_detail">
                        <label>
                            <span class="wbtm_point_label"><?php esc_html_e('Gate / Bay', 'bus-ticket-booking-with-seat-reservation'); ?></span>
                            <input type="text" name="wbtm_pickup_gate[<?php echo esc_attr($unique_name); ?>][]" class="formControl" placeholder="<?php esc_attr_e('e.g. Hotel lobby, Counter B', 'bus-ticket-booking-with-seat-reservation'); ?>" value="<?php echo esc_attr($bp_gate); ?>"/>
                        </label>
                    </td>
                    <td class="wbtm_point_detail">
                        <label>
                            <span class="wbtm_point_label"><?php esc_html_e('Landmark', 'bus-ticket-booking-with-seat-reservation'); ?></span>
                            <input type="text" name="wbtm_pickup_landmark[<?php echo esc_attr($unique_name); ?>][]" class="formControl" placeholder="<?php esc_attr_e('e.g. Opposite the 7-Eleven', 'bus-ticket-booking-with-seat-reservation'); ?>" value="<?php echo esc_attr($bp_landmark); ?>"/>
                        </label>
                    </td>
                    <td class="wbtm_point_detail wbtm_point_detail_url">
                        <label>
                            <span class="wbtm_point_label"><?php esc_html_e('Map URL', 'bus-ticket-booking-with-seat-reservation'); ?></span>
                            <input type="url" name="wbtm_pickup_map_url[<?php echo esc_attr($unique_name); ?>][]" class="formControl" placeholder="https://maps.app.goo.gl/..." value="<?php echo esc_attr($bp_map_url); ?>"/>
                        </label>
                    </td>
					<?php do_action('wbtm_pickup_point_item_fields', $unique_name, $pickup_info); ?>
                    <td class="_w_100 wbtm_point_cell_actions"><?php WBTM_Custom_Layout::move_remove_button(); ?></td>
                </tr>
				<?php
			}
			//*********//
			public function drop_off_point($post_id) {
				$drop_off_points_list = WBTM_Global_Function::get_all_term_data('wbtm_bus_drop_off');
				$display_drop_off_point = WBTM_Global_Function::get_post_info($post_id, 'show_drop_off_point', 'no');
				$active_drop_off_point = $display_drop_off_point == 'no' ? '' : 'mActive';
				$checked_drop_off_point = $display_drop_off_point == 'no' ? '' : 'checked';
				$drop_off_points = WBTM_Global_Function::get_post_info($post_id, 'wbtm_drop_off_point', []);
				$dp_points = WBTM_Global_Function::get_post_info($post_id, 'wbtm_bus_next_stops', []);
				foreach ( (array) WBTM_Global_Function::get_post_info( $post_id, 'wbtm_route_info', [] ) as $route_stop ) {
					if ( is_array( $route_stop ) && ! empty( $route_stop['place'] ) && isset( $route_stop['type'] ) && ( $route_stop['type'] === 'dp' || $route_stop['type'] === 'both' ) ) {
						$dp_points[] = $route_stop['place'];
					}
				}
				$dp_points = array_values( array_unique( array_filter( $dp_points ) ) );
				$wbtm_dropping_point_required = WBTM_Global_Function::get_post_info($post_id, 'wbtm_dropping_point_required', 'no');
				$checked_wbtm_dropping_point_required = $wbtm_dropping_point_required == 'no' ? '' : 'checked';
				?>
                <div class="">
                    <div class="_dLayout_dFlex_justifyBetween ">
                        <div class="col_8 _dFlex_fdColumn">
                            <label>
								<?php esc_html_e('Drop-Off Point Settings', 'bus-ticket-booking-with-seat-reservation'); ?>
                            </label>
                            <span>
                            <?php WBTM_Settings::info_text('show_drop_off_point'); ?>
                        </span>
                        </div>
                        <div class="col_2 dFlex _justifyEnd">
							<?php WBTM_Custom_Layout::switch_button('show_drop_off_point', $checked_drop_off_point); ?>
                        </div>
                    </div>
                    <div data-collapse="#show_drop_off_point" class="_dLayout <?php echo esc_attr($active_drop_off_point); ?>">
						<?php if (sizeof($dp_points) > 0) { ?>
							<?php if (sizeof($drop_off_points_list) > 0) { ?>
                                <div class=" wbtm_settings_area">
                                    <div class="_dLayout_dFlex_justifyBetween">
                                        <div class="_dFlex_fdColumn">
                                            <label><?php esc_html_e('Dropping point Required?', 'bus-ticket-booking-with-seat-reservation'); ?></label>
                                            <span><?php esc_html_e('Turn On or Off Dropping point Required?', 'bus-ticket-booking-with-seat-reservation'); ?></span>
                                        </div>
                                        <div class="col_2_dFlex _justifyEnd">
											<?php WBTM_Custom_Layout::switch_button('wbtm_dropping_point_required', $checked_wbtm_dropping_point_required); ?>
                                        </div>
                                    </div>
                                    <div class="_dLayout">
                                        <div class="ovAuto wbtm_point_groups">
                                            <table class="wbtm_point_group_table">
                                                <thead>
                                                <tr>
                                                    <th><?php esc_html_e('Dropping Point', 'bus-ticket-booking-with-seat-reservation'); ?></th>
                                                    <th colspan="3"><?php esc_html_e('Drop-Off Info', 'bus-ticket-booking-with-seat-reservation'); ?></th>
                                                    <th class="_w_100"><?php echo esc_html(WBTM_Translations::text_action()); ?></th>
                                                </tr>
                                                </thead>
                                                <tbody class="wbtm_sortable_area wbtm_item_insert">
												<?php
													if (sizeof($drop_off_points) > 0) {
														foreach ($drop_off_points as $drop_off) {
															$this->dp_point_item($drop_off_points_list, $dp_points, $drop_off);
														}
													}
												?>
                                                </tbody>
                                            </table>
                                        </div>
										<?php WBTM_Custom_Layout::add_new_button(esc_html__('Add More Point', 'bus-ticket-booking-with-seat-reservation'), 'wbtm_add_group_drop_off'); ?>
                                        <div class="wbtm_hidden_content">
                                            <table>
                                                <tbody class="wbtm_hidden_item">
												<?php $this->dp_point_item($drop_off_points_list, $dp_points); ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
							<?php } else { ?>
								<?php WBTM_Layout::msg(esc_html__('You have no Drop-Off Point. Please add Drop-Off Point from left sidebar menu.', 'bus-ticket-booking-with-seat-reservation')); ?>
							<?php } ?>
						<?php } else { ?>
							<?php WBTM_Layout::msg(esc_html__('You have no Bus route. Please add Price and Route and save ,then you can edit Drop-Off point.', 'bus-ticket-booking-with-seat-reservation')); ?>
						<?php } ?>
                    </div>
					<?php do_action('wbtm_pickup_point_settings_after', $post_id); ?>
                </div>
				<?php
			}
			public function dp_point_item($drop_off_points, $dp_points, $drop_off_data = []) {
				$drop_off_data = $drop_off_data ?: array();
				$drop_off_point = array_key_exists('dp_point', $drop_off_data) ? $drop_off_data['dp_point'] : '';
				$drop_off_infos = array_key_exists('drop_off_info', $drop_off_data) ? $drop_off_data['drop_off_info'] : [];
				if (sizeof($dp_points) > 0 && sizeof($drop_off_points) > 0) {
					$unique_name = uniqid();
					?>
                    <tr class="wbtm_remove_area wbtm_point_group">
                        <td class="wbtm_point_group_stop">
                            <label>
                                <span class="wbtm_point_label wbtm_point_group_label"><?php esc_html_e('Dropping Point', 'bus-ticket-booking-with-seat-reservation'); ?></span>
                                <input type="hidden" name="wbtm_drop_off_unique_id[]" value="<?php echo esc_attr($unique_name); ?>"/>
                                <select name="wbtm_dp_pickup[<?php echo esc_attr($unique_name); ?>]" class='formControl'>
                                    <option selected disabled><?php echo esc_html(WBTM_Translations::text_please_select() . ' ' . WBTM_Translations::text_dp()); ?></option>
									<?php foreach ($dp_points as $dp_point) { ?>
                                        <option value="<?php echo esc_attr($dp_point); ?>" <?php echo esc_attr($dp_point == $drop_off_point ? 'selected' : ''); ?>><?php echo esc_html($dp_point); ?></option>
									<?php } ?>
                                </select>
                            </label>
                        </td>
                        <td colspan="3" class="wbtm_point_group_points">
                            <div class="wbtm_settings_area">
                                <table class="wbtm_point_rows">
                                    <tbody class="wbtm_sortable_area wbtm_item_insert">
									<?php if (sizeof($drop_off_infos) > 0) { ?>
										<?php foreach ($drop_off_infos as $drop_off_info) { ?>
											<?php $this->drop_off_point_item($unique_name, $drop_off_points, $drop_off_info); ?>
										<?php } ?>
									<?php } ?>
                                    </tbody>
                                </table>
								<?php WBTM_Custom_Layout::add_new_button(esc_html__('Add Drop-Off Point', 'bus-ticket-booking-with-seat-reservation')); ?>
                                <div class="wbtm_hidden_content">
                                    <table>
                                        <tbody class="wbtm_hidden_item">
										<?php $this->drop_off_point_item($unique_name, $drop_off_points); ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </td>
                        <td class="_w_100 wbtm_point_group_actions"><?php WBTM_Custom_Layout::move_remove_button(); ?></td>
                    </tr>
					<?php
				}
			}
			public function drop_off_point_item($unique_name, $drop_off_points, $drop_off_info = []) {
				$dp_point = array_key_exists('drop_off_point', $drop_off_info) ? $drop_off_info['drop_off_point'] : '';
				$dp_time = array_key_exists('time', $drop_off_info) ? $drop_off_info['time'] : '';
				?>
                <tr class="wbtm_remove_area wbtm_point_row">
                    <td class="wbtm_point_cell_main">
                        <label>
                            <span class="wbtm_point_label"><?php echo esc_html(WBTM_Translations::text_drop_off_point()); ?></span>
                            <select name="wbtm_drop_off_name[<?php echo esc_attr($unique_name); ?>][]" class='formControl'>
                                <option selected disabled><?php echo esc_html(WBTM_Translations::text_please_select() . ' ' . WBTM_Translations::text_drop_off_point()); ?></option>
								<?php foreach ($drop_off_points as $drop_off_point) { ?>
                                    <option value="<?php echo esc_attr($drop_off_point); ?>" <?php echo esc_attr(strtolower($drop_off_point) == strtolower($dp_point) ? 'selected' : ''); ?>><?php echo esc_html($drop_off_point); ?></option>
								<?php } ?>
                            </select>
                        </label>
                    </td>
                    <td class="wbtm_point_cell_time">
                        <label>
                            <span class="wbtm_point_label"><?php esc_html_e('Time', 'bus-ticket-booking-with-seat-reservation'); ?></span>
                            <input type="time" name="wbtm_drop_off_time[<?php echo esc_attr($unique_name); ?>][]" class='formControl' value="<?php echo esc_attr($dp_time); ?>"/>
                        </label>
                    </td>
					<?php do_action('wbtm_drop_off_point_item_fields', $unique_name, $drop_off_info); ?>
                    <td class="_w_100 wbtm_point_cell_actions"><?php WBTM_Custom_Layout::move_remove_button(); ?></td>
                </tr>
				<?php
			}
		}
		new WBTM_Settings_Pickup_Point();
	}