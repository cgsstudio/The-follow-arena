<?php
/**
 * User Type Detection + Magic Link System
 * - tfp_user_type: 'student' | 'customer'
 * - Magic Link login exclusively for students
 */

if (!defined('ABSPATH')) exit;

/* =========================================================================
 * USER TYPE HELPERS
 * ========================================================================= */

/**
 * Get user type for a user
 */
function tfp_get_user_type($user_id = null)
{
    $user_id = $user_id ?: get_current_user_id();
    if (!$user_id) return 'customer';

    $type = get_user_meta($user_id, 'tfp_user_type', true);
    return in_array($type, ['student', 'customer'], true) ? $type : 'customer';
}

/**
 * Check if current user is a student (EDU)
 */
function tfp_is_student($user_id = null)
{
    return tfp_get_user_type($user_id) === 'student';
}

/**
 * Check if current user is a customer (ECOM / Book buyer)
 */
function tfp_is_customer($user_id = null)
{
    return tfp_get_user_type($user_id) === 'customer';
}

/**
 * Set user type
 */
function tfp_set_user_type($user_id, $type)
{
    if (!in_array($type, ['student', 'customer'], true)) {
        $type = 'customer';
    }
    update_user_meta($user_id, 'tfp_user_type', $type);
}

/* =========================================================================
 * MAGIC LINK SYSTEM
 * ========================================================================= */

/**
 * Create magic login tokens table on activation
 */
function tfp_create_magic_login_table()
{
    global $wpdb;
    $table = $wpdb->prefix . 'tfp_magic_logins';

    $charset_collate = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE IF NOT EXISTS {$table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id BIGINT UNSIGNED NOT NULL,
        token VARCHAR(64) NOT NULL,
        expires_at DATETIME NOT NULL,
        used TINYINT(1) DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY token (token),
        KEY user_id (user_id),
        KEY expires_at (expires_at)
    ) {$charset_collate};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);
}

// Run on plugin activation (we'll hook it in main plugin file)
add_action('init', function () {
    // Table creation is handled via activation hook in main file
});

/**
 * Generate a secure magic token
 */
function tfp_generate_magic_token($user_id, $expiry_minutes = 30)
{
    global $wpdb;
    $table = $wpdb->prefix . 'tfp_magic_logins';

    // Clean old tokens for this user
    $wpdb->delete($table, [
        'user_id' => $user_id,
        'used'    => 0
    ], ['%d', '%d']);

    $token = wp_generate_password(32, false, false);
    $expires_at = date('Y-m-d H:i:s', strtotime("+{$expiry_minutes} minutes"));

    $wpdb->insert($table, [
        'user_id'    => $user_id,
        'token'      => $token,
        'expires_at' => $expires_at,
        'used'       => 0
    ]);

    return $token;
}

/**
 * Validate and consume a magic token
 */
function tfp_validate_magic_token($token)
{
    global $wpdb;
    $table = $wpdb->prefix . 'tfp_magic_logins';

    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$table} WHERE token = %s AND used = 0 AND expires_at > NOW()",
        $token
    ));

    if (!$row) {
        return false;
    }

    // Mark as used
    $wpdb->update($table, ['used' => 1], ['id' => $row->id], ['%d'], ['%d']);

    return (int) $row->user_id;
}

/**
 * Send magic login email to student
 */
function tfp_send_magic_login_email($user_id, $token)
{
    $user = get_userdata($user_id);
    if (!$user) return false;

    $magic_url = add_query_arg([
        'tfp_magic_login' => $token,
        'redirect_to'     => urlencode(tfp_get_student_dashboard_url())
    ], home_url('/'));

    $subject = sprintf(__('[%s] Your Magic Login Link', 'tfp-authentication'), get_bloginfo('name'));

    $message = sprintf(
        __("Hi %s,\n\nClick the link below to securely log into your student dashboard:\n\n%s\n\nThis link will expire in 30 minutes.\n\nIf you did not request this, please ignore this email.\n\n— The Follow Project", 'tfp-authentication'),
        $user->first_name ?: $user->display_name,
        $magic_url
    );

    $headers = ['Content-Type: text/plain; charset=UTF-8'];

    return wp_mail($user->user_email, $subject, $message, $headers);
}

/**
 * Get the EDU student dashboard URL (customize as needed)
 */
function tfp_get_student_dashboard_url()
{
    // You can change this to the actual dashboard page
    if (function_exists('tfp_dashboard_get_url')) {
        $url = tfp_dashboard_get_url('tfp-dashboard-home');
        if ($url && $url !== '#') return $url;
    }
    return home_url('/student-dashboard/'); // fallback
}

/* =========================================================================
 * MAGIC LINK HANDLER (runs on every page load)
 * ========================================================================= */
add_action('init', function () {
    if (!isset($_GET['tfp_magic_login'])) {
        return;
    }

    $token = sanitize_text_field($_GET['tfp_magic_login']);
    $user_id = tfp_validate_magic_token($token);

    if ($user_id) {
        $user = get_user_by('id', $user_id);
        if ($user) {
            // Force student type if not set
            if (tfp_get_user_type($user_id) !== 'student') {
                tfp_set_user_type($user_id, 'student');
            }

            wp_set_current_user($user_id);
            wp_set_auth_cookie($user_id, true, is_ssl());

            // Redirect
            $redirect = !empty($_GET['redirect_to']) 
                ? esc_url_raw(urldecode($_GET['redirect_to'])) 
                : tfp_get_student_dashboard_url();

            wp_safe_redirect($redirect);
            exit;
        }
    }

    // Invalid token
    wp_safe_redirect(add_query_arg('tfp_magic_error', '1', home_url()));
    exit;
});

/* =========================================================================
 * REDIRECT LOGIC AFTER LOGIN
 * ========================================================================= */

/**
 * After successful login, redirect based on user type
 */
add_filter('woocommerce_login_redirect', 'tfp_custom_login_redirect', 10, 2);
add_filter('login_redirect', 'tfp_custom_login_redirect', 10, 3);

function tfp_custom_login_redirect($redirect, $user)
{
    if (is_wp_error($user)) {
        return $redirect;
    }

    $user_id = $user->ID;
    $user_type = tfp_get_user_type($user_id);

    if ($user_type === 'student') {
        return tfp_get_student_dashboard_url();
    }

    // Default: WooCommerce My Account for customers
    if (function_exists('wc_get_page_permalink')) {
        return wc_get_page_permalink('myaccount');
    }

    return $redirect;
}

/* =========================================================================
 * SHORTCODE: Student Magic Link Login Form
 * ========================================================================= */
add_shortcode('tfp_student_magic_login', function () {
    if (is_user_logged_in()) {
        if (tfp_is_student()) {
            return '<p>' . esc_html__('You are already logged in as a student.', 'tfp-authentication') . '</p>';
        }
        return '<p>' . esc_html__('Please log out first.', 'tfp-authentication') . '</p>';
    }

    ob_start();
    ?>
    <div class="tfp-magic-login-form">
        <form method="post" class="tfp-magic-form">
            <p>
                <label for="magic_email"><?php esc_html_e('Email Address', 'tfp-authentication'); ?></label>
                <input type="email" name="magic_email" id="magic_email" required>
            </p>
            <p>
                <button type="submit" name="tfp_magic_submit" class="tfp-btn tfp-btn-primary">
                    <?php esc_html_e('Send Magic Login Link', 'tfp-authentication'); ?>
                </button>
            </p>
            <?php wp_nonce_field('tfp_magic_login', 'tfp_magic_nonce'); ?>
        </form>
    </div>
    <?php
    return ob_get_clean();
});

/**
 * Handle magic link form submission
 */
add_action('init', function () {
    if (!isset($_POST['tfp_magic_submit'])) return;

    if (!isset($_POST['tfp_magic_nonce']) || !wp_verify_nonce($_POST['tfp_magic_nonce'], 'tfp_magic_login')) {
        return;
    }

    $email = sanitize_email($_POST['magic_email']);
    $user = get_user_by('email', $email);

    if (!$user) {
        wc_add_notice(__('No account found with this email.', 'tfp-authentication'), 'error');
        return;
    }

    // Only allow magic link for students
    if (tfp_get_user_type($user->ID) !== 'student') {
        wc_add_notice(__('This login method is only available for students.', 'tfp-authentication'), 'error');
        return;
    }

    $token = tfp_generate_magic_token($user->ID);
    tfp_send_magic_login_email($user->ID, $token);

    wc_add_notice(__('Magic login link has been sent to your email.', 'tfp-authentication'), 'success');
});