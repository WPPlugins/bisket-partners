<?php
/**
 * Removes Bisket Partners' settings and scheduled jobs when the plugin is deleted.
 *
 * Orders keep their Bisket details (the creator link code and gift id saved on
 * each order), since they are part of the store's order history.
 *
 * @package Bisket_Partners
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
	exit;
}

$bisket_partners_options = array(
	'bisket_partners_key_id',
	'bisket_partners_secret',
	'bisket_partners_last_result',
	'bisket_partners_products_result',
);
foreach ($bisket_partners_options as $bisket_partners_option) {
	delete_option($bisket_partners_option);
}

$bisket_partners_hooks = array(
	'bisket_partners_send_order',
	'bisket_partners_gift_poll',
	'bisket_partners_gift_status',
	'bisket_partners_send_products',
);
foreach ($bisket_partners_hooks as $bisket_partners_hook) {
	if (function_exists('as_unschedule_all_actions')) {
		as_unschedule_all_actions($bisket_partners_hook, array(), 'bisket-partners');
	}
	// Clears WP-Cron events for the hook whatever their arguments (order sends carry an order id).
	wp_unschedule_hook($bisket_partners_hook);
	wp_clear_scheduled_hook($bisket_partners_hook);
}
