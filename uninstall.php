<?php
/**
 * Tezdev Booking - Uninstall
 * Cleanup plugin data when uninstalled via WordPress admin
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Remove all plugin options
$options = [
    'tezdev_api_base_url',
    'tezdev_api_key',
    'tezdev_site_code',
    'tezdev_phone_number',
    'tezdev_phone_message',
    'tezdev_practitioner_name',
    'tezdev_services_page_slug',
    'tezdev_booking_page_slug',
    'tezdev_confirmation_html',
    'tezdev_primary_color',
];

foreach ($options as $option) {
    delete_option($option);
}

// Remove cached transients
delete_transient('tezdev_jwt_token');
delete_transient('tezdev_widget_config');
