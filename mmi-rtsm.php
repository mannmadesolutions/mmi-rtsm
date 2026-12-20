<?php
/**
 * Plugin Name: MMI Real-Time Server Monitor
 * Plugin URI: https://mannmade.solutions/plugins/mmi-rtsm
 * Description: Real-time server performance monitoring for WordPress. Included with all MMI Suite licenses.
 * Version: 2.12.1
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Author: MannMade Solutions
 * Author URI: https://mannmade.solutions
 * Requires PHP: 7.4
 * Requires at least: 5.8
 * Text Domain: mmi-rtsm
 */

// ────────────────────────────────────────────────────────────────
// 1. Prevent Direct Access
// ────────────────────────────────────────────────────────────────
if (!defined('ABSPATH')) {
    exit;
}

// ────────────────────────────────────────────────────────────────
// 2. Plugin Constants
// ────────────────────────────────────────────────────────────────
define('RTSM_VERSION', '2.12.1');
define('RTSM_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('RTSM_PLUGIN_URL', plugin_dir_url(__FILE__));

// Crawler pace: answers a crawler past its pages-a-minute pace before anything
// else loads. Normally the mu-plugins stub has already run it; this call is the
// fallback for hosts where the stub couldn't be written (a second call does nothing).
require_once RTSM_PLUGIN_DIR . 'includes/crawler-pace.php';
RTSM_Crawler_Pace::run();

/**
 * The one capability that gates every RTSM admin screen and AJAX action.
 *
 * Defaults to manage_options (unchanged from before). A site can grant
 * least-privilege access to a custom role via the filter, e.g.
 * add_filter( 'rtsm_required_capability', fn() => 'rtsm_monitor' ).
 *
 * @return string
 */
function rtsm_required_capability() {
    $cap = apply_filters( 'rtsm_required_capability', 'manage_options' );
    return ( is_string( $cap ) && $cap !== '' ) ? $cap : 'manage_options';
}

/**
 * Whether the current user may use RTSM (view traffic/visitor data, kill
 * processes, change settings).
 *
 * @return bool
 */
function rtsm_user_can() {
    return current_user_can( rtsm_required_capability() );
}

/**
 * Record a security-relevant event in the shared audit log (no-op when the
 * shared MMI_Audit_Log class isn't loaded). Never pass secret values.
 *
 * @param string $action Dot-separated verb, e.g. 'process.kill'.
 * @param array  $args   object_type, object_id, outcome, details.
 */
function rtsm_audit( $action, array $args = [] ) {
    if ( class_exists( 'MMI_Audit_Log' ) ) {
        MMI_Audit_Log::record( 'mmi-rtsm', $action, $args );
    }
}

/**
 * A page left open longer than a nonce's life (12-24 h) fetches a fresh
 * rtsm_nonce through the shared library's mmi-nonce-refresh script; only
 * users who may use RTSM get one.
 */
add_filter( 'mmi_refreshable_nonces', function ( $nonces ) {
    $nonces['rtsm_nonce'] = 'rtsm_user_can';
    return $nonces;
} );

// ── MMI Shared Library (ADR-0006, mmi-admin/docs/decisions/) ────────
// Registers this plugin's bundled copy of MMI_Settings/MMI_Logger/
// MMI_API_Throttler/MMI_Resource_Guard/MMI_Model/MMI_Product/
// MMI_Media_Helper as a version-negotiation candidate; the newest bundled
// copy across the suite wins (ADR-0006). Must load before anything below
// could reference any of those class names, including mmi_shared_lib_log_dir().
require_once RTSM_PLUGIN_DIR . 'includes/mmi-shared/bootstrap.php';

// ────────────────────────────────────────────────────────────────
// 3. Load Core Files
// ────────────────────────────────────────────────────────────────
// UI Helpers and Utilities
require_once RTSM_PLUGIN_DIR . 'includes/class-ui-helpers.php';
require_once RTSM_PLUGIN_DIR . 'includes/class-tier-branding.php';

// Server Monitoring Core
require_once RTSM_PLUGIN_DIR . 'includes/class-settings-manager.php';
require_once RTSM_PLUGIN_DIR . 'includes/class-platform-detector.php';
require_once RTSM_PLUGIN_DIR . 'includes/class-shared-hosting-metrics.php';
require_once RTSM_PLUGIN_DIR . 'includes/class-stats-collector.php';
require_once RTSM_PLUGIN_DIR . 'includes/class-license-manager.php';
require_once RTSM_PLUGIN_DIR . 'includes/class-traffic-logger.php';
require_once RTSM_PLUGIN_DIR . 'includes/class-active-visitors.php';
require_once RTSM_PLUGIN_DIR . 'includes/class-visitor-profiles.php';
require_once RTSM_PLUGIN_DIR . 'includes/class-server-monitor.php';

// RTSM Admin Interface
require_once RTSM_PLUGIN_DIR . 'includes/class-rtsm-admin.php';

// ────────────────────────────────────────────────────────────────
// 4. Initialize Plugin
// ────────────────────────────────────────────────────────────────
add_action('plugins_loaded', 'rtsm_init');
/**
 * Boots the plugin: the admin menu always, the monitoring features only
 * when the license gate is open.
 */
function rtsm_init() {
    // No dependency checks: MMI_Logger/MMI_Settings come from the bundled
    // includes/mmi-shared/ copy (ADR-0006), and this plugin doesn't use
    // WooCommerce (it's server/traffic monitoring, not commerce).

    // Admin menu registration always runs, licensed or not — a customer
    // with an expired trial and no active license must still be able to
    // find this plugin's own settings page to see why nothing works and
    // enter a real key (same reasoning as mmi-data-pipeline's boot gate).
    // RTSM_Admin::render_page() itself checks MMI_License_Gate::is_open()
    // before rendering the real dashboard.
    if (is_admin()) {
        RTSM_Admin::init();
        add_action('admin_notices', 'rtsm_admin_notices');
    }

    // License-or-trial guard (MMI_License_Gate, shared library). It sits
    // below the menu registration so an unlicensed customer still has a
    // page to activate on. Everything past this point is the real feature set.
    $rtsm_gate_open = class_exists( 'MMI_License_Gate' ) && MMI_License_Gate::is_open( 'mmi-rtsm' );

    // The crawler pace follows the gate. Kept in step from admin and cron
    // requests only, so visitors' pages never touch its file.
    if ( is_admin() || wp_doing_cron() ) {
        RTSM_Crawler_Pace::sync( $rtsm_gate_open );
        if ( $rtsm_gate_open && is_admin() ) {
            RTSM_Crawler_Pace::install_stub();
        }
    }

    if ( ! $rtsm_gate_open ) {
        return;
    }

    // Counts visitors from WordPress requests on hosts with no usable access log.
    RTSM_Active_Visitors::boot();

    // Initialize shared hosting metrics (FREE tier)
    RTSM_Shared_Hosting_Metrics::instance();

    // Initialize server monitoring
    if (class_exists('RTSM_Server_Monitor')) {
        new RTSM_Server_Monitor();
    }
}

/**
 * Admin notices: a missing core class, and an active incident (from the
 * active-incident.flag file) on every admin page but the monitor's own.
 */
function rtsm_admin_notices() {
    // Check if monitoring is properly configured
    if (!class_exists('RTSM_Server_Monitor')) {
        echo '<div class="notice notice-error"><p>';
        echo '<strong>MMI Real-Time Server Monitor:</strong> Core monitoring class not found. Please reinstall the plugin.';
        echo '</p></div>';
        return;
    }

    // The monitor page shows the incident in its own "Active Incident in
    // Progress" card, so the banner (which only links back here) is skipped.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check.
    if (isset($_GET['page']) && 'mmi-rtsm' === sanitize_key(wp_unslash($_GET['page']))) {
        return;
    }

    // Show a global admin-bar notice when an incident flag is active so admins
    // see it on every other admin page. The path comes from
    // mmi_shared_lib_log_dir(), the same resolver the traffic logger writes with.
    $incident_file = rtrim(mmi_shared_lib_log_dir(), '/') . '/active-incident.flag';

    if (!file_exists($incident_file)) {
        return;
    }

    $incident = json_decode(file_get_contents($incident_file), true);
    $severity = isset($incident['severity']) ? strtoupper(esc_html($incident['severity'])) : 'CRITICAL';
    $started  = isset($incident['started_at']) ? esc_html($incident['started_at']) : '';
    $rtsm_url = esc_url(admin_url('admin.php?page=mmi-rtsm'));

    echo '<div id="mmi-incident-notice" class="notice notice-error">';
    echo '<p>';
    echo '<strong>⚠️ MMI Server Monitor — Active Incident (' . $severity . ')</strong>';
    if ($started) {
        echo ' &mdash; Started: ' . $started;
    }
    echo '. <a href="' . $rtsm_url . '">View monitor →</a>';
    echo '</p>';
    echo '</div>';
}

// ────────────────────────────────────────────────────────────────
// 5. Activation Hook
// ────────────────────────────────────────────────────────────────
register_activation_hook(__FILE__, 'rtsm_activate');
/** Seeds the default display settings (admin bar, dashboard widget, 10 s refresh) on activation. */
function rtsm_activate() {
    // Create upload directory for logs
    $upload_dir = WP_CONTENT_DIR . '/uploads';
    if (!file_exists($upload_dir)) {
        wp_mkdir_p($upload_dir);
    }
    
    // Initialize settings manager (will create table and migrate settings)
    $settings = RTSM_Settings_Manager::get_instance();
    
    // Set defaults for new installations (migration will preserve existing)
    if (!$settings->get('rtsm_show_admin_bar')) {
        $settings->set('rtsm_show_admin_bar', 1);
    }
    if (!$settings->get('rtsm_show_dashboard_widget')) {
        $settings->set('rtsm_show_dashboard_widget', 1);
    }
    if (!$settings->get('rtsm_refresh_interval')) {
        $settings->set('rtsm_refresh_interval', 10);
    }
    
    // Flush rewrite rules
    flush_rewrite_rules();
}

// ────────────────────────────────────────────────────────────────
// 6. Deactivation Hook
// ────────────────────────────────────────────────────────────────
register_deactivation_hook(__FILE__, 'rtsm_deactivate');
/** Clears RTSM's scheduled cron events on deactivation. */
function rtsm_deactivate() {
    RTSM_Crawler_Pace::remove_stub();
    // Clear all scheduled cron events.
    wp_clear_scheduled_hook( 'rtsm_periodic_check' );
    wp_clear_scheduled_hook( 'rtsm_cron_health_check' );
    wp_clear_scheduled_hook( 'rtsm_daily_license_check' );

    // Flush rewrite rules
    flush_rewrite_rules();

    // Guarded so deactivation never fatals if the shared logger isn't loaded.
    if ( class_exists( 'MMI_Logger' ) ) {
        MMI_Logger::info( 'Plugin deactivated', [], 'general', 'RTSM' );
    }
}

// ────────────────────────────────────────────────────────────────
// 7. WP-CLI Command Registration
// ────────────────────────────────────────────────────────────────
if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
    // @phpstan-ignore-next-line WP_CLI is available when this code runs
    \WP_CLI::add_command('rtsm stats', function() {
        // @phpstan-ignore-next-line RTSM_Settings_Manager is loaded by the requires above, which PHPStan doesn't follow
        $settings = RTSM_Settings_Manager::get_instance();
        
        // @phpstan-ignore-next-line WP_CLI exists only when WP-CLI runs this command
        \WP_CLI::log('Real-Time Server Monitor Statistics:');
        // @phpstan-ignore-next-line WP_CLI exists only when WP-CLI runs this command
        \WP_CLI::log('  Admin Bar: ' . ($settings->get('rtsm_show_admin_bar', 1) ? 'Enabled' : 'Disabled'));
        // @phpstan-ignore-next-line WP_CLI exists only when WP-CLI runs this command
        \WP_CLI::log('  Dashboard Widget: ' . ($settings->get('rtsm_show_dashboard_widget', 1) ? 'Enabled' : 'Disabled'));
        // @phpstan-ignore-next-line WP_CLI exists only when WP-CLI runs this command
        \WP_CLI::log('  Refresh Interval: ' . $settings->get_refresh_interval() . ' seconds');
        
        // Show current system stats if available
        if (class_exists('RTSM_Stats_Collector')) {
            $load = sys_getloadavg();
            // @phpstan-ignore-next-line WP_CLI exists only when WP-CLI runs this command
            \WP_CLI::log('  Current Load: ' . round($load[0], 2));
        }

        if (class_exists('RTSM_Active_Visitors')) {
            $visitors = RTSM_Active_Visitors::get();
            // @phpstan-ignore-next-line WP_CLI exists only when WP-CLI runs this command
            \WP_CLI::log('  Visitors (last minute): ' . $visitors['count'] . ' — ' . $visitors['explain']);
        }
    });
}

// ────────────────────────────────────────────────────────────────
// 9. Cron Health Monitor
// Runs hourly. Emails the admin when WP-Cron events are backing up
// (> 50 overdue events), throttled to one alert per 6 hours.
// ────────────────────────────────────────────────────────────────

add_action( 'plugins_loaded', 'rtsm_schedule_cron_health_check', 5 );
/** Schedules the hourly cron health check if it isn't scheduled yet. */
function rtsm_schedule_cron_health_check() {
    if ( ! wp_next_scheduled( 'rtsm_cron_health_check' ) ) {
        wp_schedule_event( time(), 'hourly', 'rtsm_cron_health_check' );
    }
}

add_action( 'rtsm_cron_health_check', 'rtsm_run_cron_health_check' );
/**
 * Counts WP-Cron events more than 5 minutes overdue and opens (or resolves)
 * the "cron-backlog" owner notice when the count passes 50.
 */
function rtsm_run_cron_health_check() {
    $crons    = _get_cron_array();
    $now      = time();
    $overdue  = 0;
    $total    = 0;

    // Events must be more than 5 minutes past due before counting as overdue.
    // A 5-minute buffer prevents false positives from the 2-minute cron runner
    // lag and from events whose scheduled time just ticked past.
    $overdue_threshold = $now - 300;

    if ( ! empty( $crons ) ) {
        foreach ( $crons as $timestamp => $hooks ) {
            if ( ! is_int( $timestamp ) || empty( $hooks ) ) {
                continue;
            }
            $count = 0;
            foreach ( $hooks as $args ) {
                $count += count( $args );
            }
            $total += $count;
            if ( $timestamp < $overdue_threshold ) {
                $overdue += $count;
            }
        }
    }

    // More than 50 overdue events is a sign something is wrong. One open
    // notice on the MannMade dashboard while it lasts (urgent: emailed at
    // once, at most once a day); it closes on the next healthy check.
    $threshold = 50;
    if ( $overdue <= $threshold ) {
        MMI_Notifications::resolve( 'mmi-rtsm', 'cron-backlog' );
        return;
    }

    MMI_Notifications::notify( [
        'source'   => 'mmi-rtsm',
        'key'      => 'cron-backlog',
        'severity' => 'critical',
        'urgent'   => true,
        'title'    => sprintf( 'WP-Cron is backing up: %d overdue events', $overdue ),
        'body'     => sprintf(
            "%d of %d scheduled events are more than 5 minutes overdue (alert above %d).\n\nScheduled product syncs, WooCommerce background processing, SEO and plugin maintenance tasks may not be running. Check that a server cron job runs WP-Cron.",
            $overdue,
            $total,
            $threshold
        ),
        'url'      => admin_url( 'admin.php?page=mmi-rtsm' ),
    ] );
    // This cron is scheduled unconditionally at plugins_loaded/5 (below),
    // independent of rtsm_init(), so guard the logger call anyway.
    if ( class_exists( 'MMI_Logger' ) ) {
        MMI_Logger::info( 'Cron health check: queue backing up', [ 'overdue' => $overdue, 'total' => $total ], 'general', 'RTSM' );
    }
}
