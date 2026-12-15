<?php
/**
 * Plugin Name: Lunara Film Dispatch Automation
 * Plugin URI:  https://lunarafilm.com
 * Description: Aggregates film news, applies the Lunara Film Journal editorial voice, and hands source-traceable draft payloads to the required Lunara Film Journal Foundation plugin.
 * Version:     3.4.10
 * Author:      Lunara Film
 * License:     GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: lunara-dispatch
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('lunara_dispatch_is_embedded_active')) {
    function lunara_dispatch_is_embedded_active() {
        if (defined('LUNARA_JOURNAL_FOUNDATION_DISPATCH_EMBEDDED') && LUNARA_JOURNAL_FOUNDATION_DISPATCH_EMBEDDED) {
            return true;
        }
        if (defined('LUNARA_DISPATCH_FILE') && LUNARA_DISPATCH_FILE === __FILE__) {
            return false;
        }
        return class_exists('Lunara_Dispatch_Plugin', false);
    }
}

if (!function_exists('lunara_dispatch_register_retirement_notice')) {
    function lunara_dispatch_register_retirement_notice() {
        static $registered = false;
        if ($registered) {
            return;
        }
        $registered = true;

        add_action(
            'admin_notices',
            static function () {
                if (!function_exists('current_user_can') || !current_user_can('activate_plugins')) {
                    return;
                }
                echo '<div class="notice notice-warning"><p><strong>Lunara Film Dispatch is built into LUNARA FILM Journal Foundation.</strong> ';
                echo 'The standalone Lunara Film Dispatch Automation plugin stood down because the unified plugin is active. ';
                echo 'You can safely deactivate and remove the standalone Lunara Film Dispatch Automation plugin.</p></div>';
            }
        );
    }
}

if (!function_exists('lunara_dispatch_bootstrap_standalone')) {
    function lunara_dispatch_bootstrap_standalone() {
        static $bootstrapped = false;
        if (lunara_dispatch_is_embedded_active()) {
            lunara_dispatch_register_retirement_notice();
            return;
        }
        if ($bootstrapped) {
            return;
        }
        $bootstrapped = true;

        if (!defined('LUNARA_DISPATCH_VERSION')) {
            define('LUNARA_DISPATCH_VERSION', '3.4.10');
        }
        if (!defined('LUNARA_DISPATCH_FILE')) {
            define('LUNARA_DISPATCH_FILE', __FILE__);
        }
        if (!defined('LUNARA_DISPATCH_DIR')) {
            define('LUNARA_DISPATCH_DIR', plugin_dir_path(__FILE__));
        }
        if (!defined('LUNARA_DISPATCH_URL')) {
            define('LUNARA_DISPATCH_URL', function_exists('plugin_dir_url') ? plugin_dir_url(__FILE__) : '');
        }

        require_once LUNARA_DISPATCH_DIR . 'includes/class-control-plane-client.php';
        require_once LUNARA_DISPATCH_DIR . 'includes/class-journal-ingest-bridge.php';
        require_once LUNARA_DISPATCH_DIR . 'includes/class-prompts.php';
        require_once LUNARA_DISPATCH_DIR . 'includes/class-sources.php';
        require_once LUNARA_DISPATCH_DIR . 'includes/class-blocks.php';
        require_once LUNARA_DISPATCH_DIR . 'includes/class-cadence.php';
        require_once LUNARA_DISPATCH_DIR . 'includes/class-plugin.php';
        require_once LUNARA_DISPATCH_DIR . 'includes/class-pitches.php';
        require_once LUNARA_DISPATCH_DIR . 'includes/class-site-studio.php';
        if (function_exists('is_admin') && is_admin()) {
            require_once LUNARA_DISPATCH_DIR . 'includes/class-admin.php';
        }

        Lunara_Dispatch_Plugin::instance();
        Lunara_Dispatch_Pitches::bootstrap();
    }
}

if (!function_exists('lunara_dispatch_activate_plugin')) {
    function lunara_dispatch_activate_plugin() {
        if (lunara_dispatch_is_embedded_active()) {
            lunara_dispatch_register_retirement_notice();
            return;
        }
        lunara_dispatch_bootstrap_standalone();
        if (class_exists('Lunara_Dispatch_Plugin', false)) {
            Lunara_Dispatch_Plugin::on_activate();
        }
    }
}

if (!function_exists('lunara_dispatch_deactivate_plugin')) {
    function lunara_dispatch_deactivate_plugin() {
        if (defined('LUNARA_JOURNAL_FOUNDATION_DISPATCH_EMBEDDED') && LUNARA_JOURNAL_FOUNDATION_DISPATCH_EMBEDDED) {
            return;
        }
        if (class_exists('Lunara_Dispatch_Plugin', false)) {
            Lunara_Dispatch_Plugin::on_deactivate();
            return;
        }
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook('lunara_dispatch_scheduled');
            wp_clear_scheduled_hook('lunara_dispatch_manual_requested');
        }
    }
}

register_activation_hook(__FILE__, 'lunara_dispatch_activate_plugin');
register_deactivation_hook(__FILE__, 'lunara_dispatch_deactivate_plugin');

if (lunara_dispatch_is_embedded_active()) {
    lunara_dispatch_register_retirement_notice();
    return;
}

if (function_exists('did_action') && did_action('plugins_loaded')) {
    lunara_dispatch_bootstrap_standalone();
} else {
    add_action('plugins_loaded', 'lunara_dispatch_bootstrap_standalone', 15);
}
