<?php
/*
* @Author 		MagePeople Team
* Copyright: 	mage-people.com
*/
if (!defined('ABSPATH')) {
    die;
} // Cannot access pages directly.
if (!class_exists('WBTM_Single_Bus_Details')) {
    class WBTM_Single_Bus_Details{
        public function __construct() {
            add_action('wp_ajax_wbtm_load_bus_details', array( $this, 'wbtm_load_bus_details' ) );
            add_action('wp_ajax_nopriv_wbtm_load_bus_details',array( $this,  'wbtm_load_bus_details' ) );
        }

        function wbtm_load_bus_details() {
            check_ajax_referer( 'wtbm_ajax_nonce', 'nonce' );

            $post_id = isset( $_POST['post_id'] ) ? intval( wp_unslash( $_POST['post_id'] ) ) : 0;
            if ( $post_id <= 0 ) {
                wp_die();
            }

            // The popup describes a bus: never render any other post type
            // (posts, pages, products...) through this public endpoint.
            $post = get_post( $post_id );
            if ( ! $post instanceof WP_Post || WBTM_Functions::get_cpt() !== $post->post_type ) {
                wp_die();
            }

            // Access Control: Check if user can view this post
            // For private posts, only authors/editors should be able to view
            if ( 'private' === $post->post_status && ! current_user_can( 'edit_post', $post_id ) ) {
                wp_die();
            }

            // Additional check: Verify post is published or user has edit capability
            $post_status = get_post_status( $post_id );

            if ( ! in_array( $post_status, [ 'publish', 'private' ], true ) ) {
                if ( ! current_user_can( 'edit_post', $post_id ) ) {
                    wp_die();
                }
            }

            // Password-protected bus: WordPress withholds it until this visitor
            // has entered the password (wp-postpass cookie), so do the same.
            if ( post_password_required( $post ) ) {
                wp_die();
            }

            ob_start();
            self::wbtm_render_bus_details_popup( $post_id );
            echo ob_get_clean();
            wp_die();
        }

        public static function wbtm_render_bus_details_popup( $post_id = 0 ) {

            if ( ! defined( 'ABSPATH' ) ) {
                return;
            }

            $post_id = $post_id ? intval( $post_id ) : get_the_ID();
            if ( ! $post_id ) {
                return;
            }

            // Make post data available
            $post = get_post( $post_id );
            if ( ! $post instanceof WP_Post || WBTM_Functions::get_cpt() !== $post->post_type ) {
                return;
            }
            setup_postdata( $post );

            $full_route_infos = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_route_info', [] );
            $bus_id           = WBTM_Global_Function::get_post_info( $post_id, 'wbtm_bus_no' );

            // Terms & Conditions
            $all_term_condition   = get_option( 'wbtm_term_condition_list', [] );
            $added_term_condition = get_post_meta( $post_id, 'wbtm_term_condition_list', true );
            $selected_term_condition = [];

            if ( ! empty( $added_term_condition ) && ! empty( $all_term_condition ) ) {
                foreach ( $added_term_condition as $term_key ) {
                    if ( isset( $all_term_condition[ $term_key ] ) ) {
                        $selected_term_condition[ $term_key ] = $all_term_condition[ $term_key ];
                    }
                }
            }

            // Features
            $all_features        = WTBM_Features_Seating::get_all_bus_features();
            $selected_feature_ids= get_post_meta( $post_id, 'wbbm_bus_features_term_id', true );
            $feature_lists       = WBTM_Functions::getSelectedFeatures( $all_features, $selected_feature_ids );
            $popup_tabs          = WBTM_Functions::single_bus_details_tabs_filtered($post_id);
            $tab_content         = WBTM_Functions::single_bus_details_tabs($post_id);
            $tab_keys = array_keys( $tab_content );
            ?>

            <div class="_dLayout_dShadow_1" style="border-radius: 10px">
                <div class="flexWrap">
                    <div class="wbtm_bus_details_container" >
                        <div class="wbtm_bus_detail_popup_tabs">
                            <?php foreach($popup_tabs as $key => $value): ;?>

                                <div class="wbtm_bus_detail_popup_tab" id="<?php echo esc_html($key); ?>_popup_tab" data-tab-id="<?php echo esc_html($key); ?>_content"><?php echo esc_html($value); ?></div>
                            <?php  endforeach; ?>
                        </div>

                        <div class="wbtm_bus_popup_holder dLayout_xs" id="<?php echo esc_html($tab_keys[0].'_content'); ?>">
                            <p>
                                <strong>
                                    <?php echo esc_html( get_the_title( $post_id ) ); ?>
                                </strong>
                            </p>
                            <div class="divider"></div>
                            <?php if ( $bus_id ) : ?>
                                <p>
                                    <span><?php esc_html_e("Bus No:", 'bus-ticket-booking-with-seat-reservation'); ?></span>
                                    <strong><?php echo esc_html( $bus_id ); ?></strong>
                                </p>
                            <?php endif; ?>
                            <p>
                                <span><?php echo esc_html( WBTM_Translations::text_coach_type() ); ?> :</span>
                                <strong><?php echo esc_html( WBTM_Global_Function::get_post_info( $post_id, 'wbtm_bus_category' ) ); ?></strong>
                            </p>

                            <p>
                                <span><?php echo esc_html( WBTM_Translations::text_passenger_capacity() ); ?> :</span>
                                <strong><?php echo esc_html( WBTM_Global_Function::get_post_info( $post_id, 'wbtm_get_total_seat', 0 ) ); ?></strong>
                            </p>

                            <div class="mp_wp_editor">
                                <?php echo self::description_html( $post ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core password form / the_content filter output ?>
                            </div>
                        </div>

                        <div class="wbtm_bus_popup_holder" id="<?php echo esc_html($tab_keys[1].'_content'); ?>">
                            <!-- Boarding Points -->
                            <div class="flexEqual">
                                <div class="dLayout_xs mR_xs">
                                    <strong><?php echo esc_html( WBTM_Translations::text_bp() ); ?></strong>
                                    <div class="divider"></div>
                                    <?php if ( ! empty( $full_route_infos ) ) : ?>
                                        <ul class="mp_list">
                                            <?php foreach ( $full_route_infos as $info ) : ?>
                                                <?php if ( WBTM_Functions::is_route_stop_enabled( $info ) && ( $info['type'] === 'bp' || $info['type'] === 'both' ) ) : ?>
                                                    <li>
                                                        <i class="mi mi-marker _mR_xs_textTheme"></i>
                                                        <?php
                                                        echo esc_html(
                                                            $info['place'] . ' (' .
                                                            WBTM_Global_Function::date_format( $info['time'], 'time' ) . ')'
                                                        );
                                                        ?>
                                                    </li>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                </div>
                                <!-- Dropping Points -->
                                <div class="dLayout_xs" >
                                    <strong><?php echo esc_html( WBTM_Translations::text_dp() ); ?></strong>
                                    <div class="divider"></div>

                                    <?php if ( ! empty( $full_route_infos ) ) : ?>
                                        <ul class="mp_list">
                                            <?php foreach ( $full_route_infos as $info ) : ?>
                                                <?php if ( WBTM_Functions::is_route_stop_enabled( $info ) && ( $info['type'] === 'dp' || $info['type'] === 'both' ) ) : ?>
                                                    <li>
                                                        <i class="mi mi-marker _mR_xs_textTheme"></i>
                                                        <?php
                                                        echo esc_html(
                                                            $info['place'] . ' (' .
                                                            WBTM_Global_Function::date_format( $info['time'], 'time' ) . ')'
                                                        );
                                                        ?>
                                                    </li>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <!-- Features -->
                        <?php if ( ! empty( $feature_lists ) ) : ?>
                            <div class="wbtm_bus_popup_holder wtbm_term_wrapper_popup" id="<?php echo esc_html($tab_keys[2].'_content'); ?>">
                                <h4><?php esc_html_e( 'Features', 'bus-ticket-booking-with-seat-reservation' ); ?></h4>
                                <?php foreach ( $feature_lists as $feature ) : ?>
                                    <div class="wbtm_bus_feature_items">
                                        <div class="wtbm_term_content">
                                            <span><?php echo esc_html( $feature['name'] ); ?></span>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <!-- Terms & Conditions -->
                        <?php if ( ! empty( $selected_term_condition ) ) : ?>
                            <div class="wbtm_bus_popup_holder wtbm_term_wrapper_popup" id="<?php echo esc_html($tab_keys[3].'_content'); ?>">
                                <h4><?php esc_html_e( 'Terms & Condition', 'bus-ticket-booking-with-seat-reservation' ); ?></h4>

                                <?php foreach ( $selected_term_condition as $term ) : ?>
                                    <div class="wtbm_term_item">
                                        <div class="wtbm_term_header">
                                            <h5 class="wtbm_term_title"><?php echo esc_html( $term['title'] ); ?></h5>
                                        </div>
                                        <div class="wtbm_term_content">
                                            <p><?php echo wp_kses_post( $term['answer'] ); ?></p>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <div class="wbtm_bus_popup_holder wbtm_bus_photos_wrapper_popup" id="<?php echo esc_html($tab_keys[4].'_content'); ?>">
                            <?php WBTM_Custom_Layout::bg_image_new( $post_id ); ?>
                        </div>
                    </div>
                </div>
            </div>

            <?php
            wp_reset_postdata();
        }

        /**
         * A bus description as the current visitor may see it.
         *
         * While the bus is password protected and this visitor has not entered
         * the password, this is WordPress's password form, exactly what
         * the_content() shows on a protected post; otherwise it is the body run
         * through the 'the_content' filters. Every place that prints a bus
         * description goes through here, so none of them can skip the password.
         *
         * @param int|WP_Post $post Bus post or ID.
         * @return string HTML.
         */
        public static function description_html( $post ): string {
            $post = get_post( $post );
            if ( ! $post instanceof WP_Post ) {
                return '';
            }
            if ( post_password_required( $post ) ) {
                return get_the_password_form( $post );
            }
            return (string) apply_filters( 'the_content', $post->post_content );
        }
    }

    new WBTM_Single_Bus_Details();
}