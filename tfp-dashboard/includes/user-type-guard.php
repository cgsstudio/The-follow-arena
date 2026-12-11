<?php
/**
 * User Type Guard for TFP Dashboard
 * Only students (EDU users) should access the student dashboard.
 * Customers (book buyers) should be redirected away.
 */

if (!defined('ABSPATH')) exit;

/**
 * Redirect non-students away from dashboard pages
 */
add_action('template_redirect', function () {
    if (!function_exists('tfp_dashboard_is_dashboard_page') || !tfp_dashboard_is_dashboard_page()) {
        return;
    }

    if (!is_user_logged_in()) {
        return; // templates.php already handles guests
    }

    // Load user-type helper if available
    if (function_exists('tfp_is_student')) {
        if (!tfp_is_student()) {
            // Redirect customers to WooCommerce My Account
            $myaccount = function_exists('wc_get_page_permalink') 
                ? wc_get_page_permalink('myaccount') 
                : home_url('/my-account/');

            wp_safe_redirect($myaccount);
            exit;
        }
    } else {
        // Fallback if tfp-authentication is not active
        $type = get_user_meta(get_current_user_id(), 'tfp_user_type', true);
        if ($type !== 'student') {
            $myaccount = function_exists('wc_get_page_permalink') 
                ? wc_get_page_permalink('myaccount') 
                : home_url('/my-account/');
            wp_safe_redirect($myaccount);
            exit;
        }
    }
}, 5);