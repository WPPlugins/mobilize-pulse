<?php
/**
 * Removes everything Mobilize Pulse stored in WordPress when the plugin is deleted: its settings, the cached tracker
 * (proxy mode) and its transients, on every site of a multisite network.
 * (The "_mobilize_pulse_tracked" mark on WooCommerce orders is left: it only records that an order was already reported.)
 *
 * @package MobilizePulse
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/** Deletes the plugin's options and transients on the current site. */
function mobilize_pulse_uninstall_site()
{
    global $wpdb;
    delete_option('mobilize_pulse_settings');
    delete_option('mobilize_pulse_tracker_js_backup');
    delete_transient('mobilize_pulse_tracker_js');
    // Per-user connect state and notices and the cached widget numbers (short-lived transients), in case any are left.
    $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time clean-up of this plugin's own transients
        $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
            $wpdb->esc_like('_transient_mobilize_pulse_') . '%',
            $wpdb->esc_like('_transient_timeout_mobilize_pulse_') . '%'
        )
    );
}

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $mobilize_pulse_site_id) {
        switch_to_blog($mobilize_pulse_site_id);
        mobilize_pulse_uninstall_site();
        restore_current_blog();
    }
    delete_site_option('mobilize_pulse_settings');
} else {
    mobilize_pulse_uninstall_site();
}
