<?php
/**
 * Plugin Name:          Bisket Partners for WooCommerce
 * Plugin URI:           https://bisket.io/partners
 * Description:          Credits your Bisket Partners creators for the sales they bring in, and makes free gift orders for creators. Keeps the creator's link on each visit and sends Bisket your orders (never your customers' names, emails or addresses).
 * Version:              1.1.2
 * Author:               Bisket
 * Author URI:           https://bisket.io
 * License:              GPLv2 or later
 * Requires at least:    6.7
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.0
 * WC tested up to:      11.3
 * Text Domain:          bisket-partners
 *
 * How it works:
 * 1. A shopper arrives from a creator's link (?bsk=<click id>). The click id
 *    is kept in a first-party cookie for 90 days.
 * 2. At checkout it's saved on the order.
 * 3. When an order is placed, and again when it's cancelled or refunded, the
 *    order's totals, coupon codes and click id are sent to Bisket in the
 *    background, signed with your key's secret. Bisket keeps only orders a
 *    creator brought in (their coupon code, or their link within the
 *    program's window).
 * 4. Gifting (1.1.0): your products are sent to Bisket daily (and from the
 *    settings page) so you can pick which ones creators may choose. Every 15
 *    minutes the plugin asks Bisket for approved gifts and makes each one as
 *    a free order (marked "Bisket gift", shipped to the creator's address,
 *    which the creator agreed to share with your store). Its status and
 *    tracking go back to Bisket as you ship it. Gift orders are never sent
 *    as sales and never earn a commission.
 */

if (!defined('ABSPATH')) {
	exit;
}

final class Bisket_Partners {
	const VERSION      = '1.1.2';
	const ENDPOINT     = 'https://partners.bisket.io/api/partners/orders';
	const COOKIE       = '_bisket_click';
	const META         = '_bisket_click';
	const OPT_KEY      = 'bisket_partners_key_id';
	const OPT_SECRET   = 'bisket_partners_secret';
	const OPT_LAST     = 'bisket_partners_last_result';
	const HOOK         = 'bisket_partners_send_order';
	const GROUP        = 'bisket-partners';
	const MAX_ATTEMPTS = 5;
	const UUID_RE      = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
	const GIFT_META    = '_bisket_gift_id';
	const GIFT_SENT    = '_bisket_gift_sent';
	const GIFT_HOOK    = 'bisket_partners_gift_poll';
	const STATUS_HOOK  = 'bisket_partners_gift_status';
	const PRODUCT_HOOK = 'bisket_partners_send_products';
	const OPT_PRODUCTS = 'bisket_partners_products_result';
	const MAX_PRODUCTS = 500;

	public static function init() {
		add_action('init', array(__CLASS__, 'capture_click'));
		// Tells the WP Consent API this plugin asks for consent before its cookie.
		add_filter('wp_consent_api_registered_' . plugin_basename(__FILE__), '__return_true');
		add_action('wp_enqueue_scripts', array(__CLASS__, 'click_script'));
		// Classic checkout and block checkout.
		add_action('woocommerce_checkout_order_created', array(__CLASS__, 'save_click'));
		add_action('woocommerce_store_api_checkout_order_processed', array(__CLASS__, 'save_click'));
		// Placed, paid, changed or refunded: send the order's current state.
		add_action('woocommerce_new_order', array(__CLASS__, 'queue'), 20, 1);
		add_action('woocommerce_payment_complete', array(__CLASS__, 'queue'), 20, 1);
		add_action('woocommerce_order_status_changed', array(__CLASS__, 'queue'), 20, 1);
		add_action('woocommerce_order_refunded', array(__CLASS__, 'queue'), 20, 1);
		add_action(self::HOOK, array(__CLASS__, 'send'), 10, 2);
		add_action('admin_menu', array(__CLASS__, 'menu'));
		add_action('admin_init', array(__CLASS__, 'register_settings'));
		add_action('admin_init', array(__CLASS__, 'privacy_content'));
		// The page is for shop managers (manage_woocommerce); let them save it through options.php too.
		add_filter('option_page_capability_bisket_partners', array(__CLASS__, 'settings_capability'));
		add_action('admin_post_bisket_partners_check', array(__CLASS__, 'check_connection'));
		// Gifting (1.1.0).
		add_action(self::GIFT_HOOK, array(__CLASS__, 'poll_gifts'));
		add_action(self::PRODUCT_HOOK, array(__CLASS__, 'send_products'));
		add_action(self::STATUS_HOOK, array(__CLASS__, 'send_gift_status'), 10, 1);
		add_action('woocommerce_order_status_changed', array(__CLASS__, 'queue_gift_status'), 30, 1);
		add_action('woocommerce_update_order', array(__CLASS__, 'queue_gift_status'), 30, 1);
		add_action('admin_init', array(__CLASS__, 'schedule'));
		add_action('admin_post_bisket_partners_products', array(__CLASS__, 'send_products_now'));
		add_action('admin_post_bisket_partners_gifts', array(__CLASS__, 'poll_gifts_now'));
		add_filter('plugin_action_links_' . plugin_basename(__FILE__), array(__CLASS__, 'settings_link'));
	}

	private static function endpoint() {
		return defined('BISKET_PARTNERS_ENDPOINT') ? BISKET_PARTNERS_ENDPOINT : self::ENDPOINT;
	}

	/** Another Bisket address on the same host as the orders endpoint ("/api/partners/gifts/pending"). */
	private static function url($path) {
		return preg_replace('#/api/partners/orders$#', '', self::endpoint()) . $path;
	}

	/** Whether a key ID and secret are saved (nothing is kept or sent before that). */
	private static function has_key() {
		return (bool) get_option(self::OPT_KEY) && (bool) get_option(self::OPT_SECRET);
	}

	/**
	 * Whether the shopper allows the link cookie. With a consent plugin that
	 * uses the WP Consent API, only after "marketing" consent; without one,
	 * the store's own privacy notice covers it (see privacy_content).
	 */
	private static function consent_ok() {
		return function_exists('wp_has_consent') ? (bool) wp_has_consent('marketing') : true;
	}

	/** Keeps the creator's click id when a shopper arrives from their link. */
	public static function capture_click() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public link parameter from a creator's link, not a form submission.
		if (is_admin() || empty($_GET['bsk']) || !self::has_key()) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public link parameter, checked against the click id format below.
		$click = strtolower(sanitize_text_field(wp_unslash($_GET['bsk'])));
		if (!preg_match(self::UUID_RE, $click) || headers_sent() || !self::consent_ok()) {
			return;
		}
		setcookie(self::COOKIE, $click, array(
			'expires'  => time() + 90 * DAY_IN_SECONDS,
			'path'     => COOKIEPATH ? COOKIEPATH : '/',
			'domain'   => COOKIE_DOMAIN,
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		));
		$_COOKIE[self::COOKIE] = $click;
	}

	/**
	 * The same, in the browser, for pages served from a cache (where
	 * capture_click never runs).
	 */
	public static function click_script() {
		if (!self::has_key()) {
			return;
		}
		// After the WP Consent API (when installed), so its wp_has_consent is ready.
		$deps = wp_script_is('wp-consent-api', 'registered') ? array('wp-consent-api') : array();
		wp_register_script('bisket-partners-click', false, $deps, self::VERSION, true);
		wp_enqueue_script('bisket-partners-click');
		// Waits for "marketing" consent when a consent plugin asks for it, and sets the cookie once it's given.
		wp_add_inline_script('bisket-partners-click', '(function(){try{var p=new URLSearchParams(location.search).get("bsk");if(!p||!/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(p))return;var set=function(){document.cookie="' . self::COOKIE . '="+p.toLowerCase()+";path=/;max-age=7776000;SameSite=Lax"+(location.protocol==="https:"?";Secure":"");};if(typeof wp_has_consent!=="function"||wp_has_consent("marketing")){set();return;}document.addEventListener("wp_listen_for_consent_change",function(e){if(e.detail&&e.detail.marketing==="allow")set();});}catch(e){}})();');
	}

	/** Saves the click id on the order at checkout. */
	public static function save_click($order) {
		if (!$order instanceof WC_Order || empty($_COOKIE[self::COOKIE])) {
			return;
		}
		$click = strtolower(sanitize_text_field(wp_unslash($_COOKIE[self::COOKIE])));
		if (preg_match(self::UUID_RE, $click)) {
			$order->update_meta_data(self::META, $click);
			$order->save();
		}
	}

	/** Sends the order in the background, so checkout is never slowed down. */
	public static function queue($order_id) {
		$order_id = absint($order_id);
		if (!$order_id || !get_option(self::OPT_KEY) || !get_option(self::OPT_SECRET)) {
			return;
		}
		$args = array('order_id' => $order_id, 'attempt' => 1);
		if (function_exists('as_enqueue_async_action')) {
			if (!as_has_scheduled_action(self::HOOK, $args, self::GROUP)) {
				as_enqueue_async_action(self::HOOK, $args, self::GROUP);
			}
		} else {
			wp_schedule_single_event(time(), self::HOOK, $args);
		}
	}

	/** Whether this was the shopper's first paid order. Read here only; never sent who they are. */
	private static function is_new_customer(WC_Order $order) {
		$created = $order->get_date_created();
		if (!$created) {
			return null;
		}
		$query = array(
			'status'       => array('wc-processing', 'wc-completed', 'wc-on-hold'),
			'date_created' => '<' . $created->getTimestamp(),
			'limit'        => 1,
			'return'       => 'ids',
		);
		if ($order->get_customer_id()) {
			$query['customer_id'] = $order->get_customer_id();
		} elseif ($order->get_billing_email()) {
			$query['billing_email'] = $order->get_billing_email();
		} else {
			return null;
		}
		return count(wc_get_orders($query)) === 0;
	}

	/** The order as Bisket reads it: totals, coupon codes, click id. Nothing about the shopper. */
	private static function payload(WC_Order $order) {
		$refunded = 0.0;
		foreach ($order->get_refunds() as $refund) {
			$items = 0.0;
			foreach ($refund->get_items() as $item) {
				$items += abs((float) $item->get_total());
			}
			// An amount refunded without picking items: all of it, less any tax and shipping it covered.
			if ($items <= 0) {
				$items = max(0, abs((float) $refund->get_amount()) - abs((float) $refund->get_total_tax()) - abs((float) $refund->get_shipping_total()));
			}
			$refunded += $items;
		}
		$subtotal = max(0, (float) $order->get_subtotal() - (float) $order->get_discount_total());
		$created  = $order->get_date_created();
		$click    = $order->get_meta(self::META);
		return array(
			'order_id'          => (string) $order->get_id(),
			'order_name'        => '#' . $order->get_order_number(),
			'created_at'        => $created ? $created->date('c') : gmdate('c'),
			'currency'          => $order->get_currency(),
			'subtotal'          => round($subtotal, 2),
			'total'             => round((float) $order->get_total(), 2),
			'discount_codes'    => array_values($order->get_coupon_codes()),
			'click_id'          => $click ? $click : null,
			'refunded_subtotal' => round(min($refunded, $subtotal), 2),
			// A failed payment counts as not sold for now; when the shopper pays after
			// all, the next send (processing) brings the commission back.
			'cancelled'         => in_array($order->get_status(), array('cancelled', 'failed'), true),
			'new_customer'      => self::is_new_customer($order),
		);
	}

	/** Sends one order; retries later (up to 5 times) if Bisket can't be reached. */
	public static function send($order_id, $attempt = 1) {
		$order = wc_get_order(absint($order_id));
		if (!$order instanceof WC_Order || $order instanceof WC_Order_Refund) {
			return;
		}
		// Not placed yet (unpaid or a checkout draft): wait for the next status change.
		if (in_array($order->get_status(), array('pending', 'checkout-draft'), true)) {
			return;
		}
		// A free gift order Bisket asked for: never a sale, never a commission.
		if ($order->get_meta(self::GIFT_META)) {
			return;
		}
		$code = self::post(wp_json_encode(self::payload($order)));
		if ($code === null) {
			return;
		}
		$retry = $code === 0 || $code === 429 || $code >= 500;
		if ($retry && $attempt < self::MAX_ATTEMPTS) {
			$args = array('order_id' => absint($order_id), 'attempt' => $attempt + 1);
			$when = time() + 300 * $attempt;
			if (function_exists('as_schedule_single_action')) {
				as_schedule_single_action($when, self::HOOK, $args, self::GROUP);
			} else {
				wp_schedule_single_event($when, self::HOOK, $args);
			}
		}
	}

	/** Sends a signed body to Bisket and notes the result. Null when there's no key. */
	private static function post($body) {
		$res = self::request('POST', self::endpoint(), $body);
		if ($res === null) {
			return null;
		}
		$code = $res['code'];
		update_option(self::OPT_LAST, array(
			'time'    => time(),
			'code'    => $code,
			'message' => substr($res['body'], 0, 300),
		), false);
		return $code;
	}

	/**
	 * One signed request to Bisket: the key, and an HMAC of "<time>.<body>"
	 * with the secret (an empty body for a GET). Returns the status code (0
	 * when Bisket couldn't be reached) and body, or null when there's no key.
	 */
	private static function request($method, $url, $body) {
		$key    = (string) get_option(self::OPT_KEY);
		$secret = (string) get_option(self::OPT_SECRET);
		if ($key === '' || $secret === '') {
			return null;
		}
		$t    = time();
		$sig  = hash_hmac('sha256', $t . '.' . $body, $secret);
		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array(
				'Content-Type'     => 'application/json',
				'bisket-key'       => $key,
				'bisket-signature' => 't=' . $t . ',v1=' . $sig,
				'User-Agent'       => 'BisketPartnersWooCommerce/' . self::VERSION,
			),
		);
		if ($method !== 'GET') {
			$args['body'] = $body;
		}
		$res = wp_remote_request($url, $args);
		return array(
			'code' => is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res),
			'body' => is_wp_error($res) ? $res->get_error_message() : (string) wp_remote_retrieve_body($res),
		);
	}

	// ── Gifting (1.1.0) ─────────────────────────────────────────────────

	/** Runs the gift check every 15 minutes and the product send daily, once a key is saved. */
	public static function schedule() {
		if (!get_option(self::OPT_KEY) || !get_option(self::OPT_SECRET)) {
			return;
		}
		if (function_exists('as_has_scheduled_action')) {
			if (!as_has_scheduled_action(self::GIFT_HOOK, array(), self::GROUP)) {
				as_schedule_recurring_action(time() + 60, 15 * MINUTE_IN_SECONDS, self::GIFT_HOOK, array(), self::GROUP);
			}
			if (!as_has_scheduled_action(self::PRODUCT_HOOK, array(), self::GROUP)) {
				as_schedule_recurring_action(time() + 300, DAY_IN_SECONDS, self::PRODUCT_HOOK, array(), self::GROUP);
			}
		} else {
			if (!wp_next_scheduled(self::GIFT_HOOK)) {
				wp_schedule_event(time() + 60, 'hourly', self::GIFT_HOOK);
			}
			if (!wp_next_scheduled(self::PRODUCT_HOOK)) {
				wp_schedule_event(time() + 300, 'daily', self::PRODUCT_HOOK);
			}
		}
	}

	public static function unschedule() {
		if (function_exists('as_unschedule_all_actions')) {
			as_unschedule_all_actions(self::GIFT_HOOK, array(), self::GROUP);
			as_unschedule_all_actions(self::PRODUCT_HOOK, array(), self::GROUP);
		}
		wp_clear_scheduled_hook(self::GIFT_HOOK);
		wp_clear_scheduled_hook(self::PRODUCT_HOOK);
	}

	/** One product (and its variations) as Bisket keeps it for the gifting list. */
	private static function product_payload(WC_Product $product) {
		$image = $product->get_image_id() ? wp_get_attachment_image_url($product->get_image_id(), 'woocommerce_thumbnail') : '';
		$out   = array(
			'id'         => (string) $product->get_id(),
			'title'      => $product->get_name(),
			'image'      => $image ? $image : '',
			'price'      => $product->get_price(),
			'in_stock'   => $product->is_in_stock(),
			'variations' => array(),
		);
		if ($product->is_type('variable')) {
			foreach (array_slice($product->get_children(), 0, 50) as $child_id) {
				$variation = wc_get_product($child_id);
				if (!$variation instanceof WC_Product || $variation->get_status() !== 'publish') {
					continue;
				}
				$out['variations'][] = array(
					'id'       => (string) $variation->get_id(),
					'title'    => wc_get_formatted_variation($variation, true, false, false),
					'price'    => $variation->get_price(),
					'in_stock' => $variation->is_in_stock(),
				);
			}
		}
		return $out;
	}

	/** Sends the store's published products to Bisket, 100 at a time (up to 500). */
	public static function send_products() {
		$started = gmdate('c');
		$sent    = 0;
		$code    = null;
		for ($page = 1; $sent < self::MAX_PRODUCTS; $page++) {
			$products = wc_get_products(array('status' => 'publish', 'limit' => 100, 'page' => $page, 'orderby' => 'ID', 'order' => 'ASC'));
			$batch    = array();
			foreach ($products as $product) {
				if ($product instanceof WC_Product && in_array($product->get_type(), array('simple', 'variable'), true)) {
					$batch[] = self::product_payload($product);
				}
			}
			$last = count($products) < 100 || $sent + count($batch) >= self::MAX_PRODUCTS;
			$res  = self::request('POST', self::url('/api/partners/gifts/products'), wp_json_encode(array(
				'currency'     => get_woocommerce_currency(),
				'products'     => $batch,
				'sync_started' => $started,
				'complete'     => $last,
			)));
			$code  = $res === null ? null : $res['code'];
			$sent += count($batch);
			if ($code !== 200 || $last) {
				break;
			}
		}
		update_option(self::OPT_PRODUCTS, array('time' => time(), 'code' => $code, 'count' => $sent), false);
		return $code;
	}

	public static function send_products_now() {
		if (!current_user_can('manage_woocommerce')) {
			wp_die(esc_html__('Not allowed.', 'bisket-partners'));
		}
		check_admin_referer('bisket_partners_products');
		$code = self::send_products();
		wp_safe_redirect(add_query_arg(array('page' => 'bisket-partners', 'products' => $code === null ? 'nokey' : (string) $code), admin_url('admin.php')));
		exit;
	}

	public static function poll_gifts_now() {
		if (!current_user_can('manage_woocommerce')) {
			wp_die(esc_html__('Not allowed.', 'bisket-partners'));
		}
		check_admin_referer('bisket_partners_gifts');
		self::poll_gifts();
		wp_safe_redirect(add_query_arg(array('page' => 'bisket-partners', 'gifts' => '1'), admin_url('admin.php')));
		exit;
	}

	/** Asks Bisket for approved gifts and makes each one as a free order. */
	public static function poll_gifts() {
		$res = self::request('GET', self::url('/api/partners/gifts/pending'), '');
		if ($res === null || $res['code'] !== 200) {
			return;
		}
		$data = json_decode($res['body'], true);
		if (!is_array($data) || empty($data['gifts']) || !is_array($data['gifts'])) {
			return;
		}
		foreach (array_slice($data['gifts'], 0, 50) as $gift) {
			if (is_array($gift)) {
				self::make_gift_order($gift);
			}
		}
	}

	/** The gift's order, if this store already made it. */
	private static function gift_order($gift_id) {
		$ids = wc_get_orders(array(
			'limit'      => 1,
			'return'     => 'ids',
			'status'     => 'any',
			'meta_query' => array(array('key' => self::GIFT_META, 'value' => $gift_id)), // phpcs:ignore WordPress.DB.SlowDBQuery
		));
		return empty($ids) ? null : wc_get_order($ids[0]);
	}

	/** Makes one free gift order (once: a gift that already has an order is only reported again). */
	private static function make_gift_order(array $gift) {
		$gift_id = isset($gift['gift_id']) ? strtolower(sanitize_text_field($gift['gift_id'])) : '';
		if (!preg_match(self::UUID_RE, $gift_id)) {
			return;
		}
		$existing = self::gift_order($gift_id);
		if ($existing instanceof WC_Order) {
			self::report_gift($existing, true);
			return;
		}
		$order = null;
		try {
			$order = wc_create_order(array('created_via' => 'bisket_gift'));
			if (is_wp_error($order)) {
				throw new Exception($order->get_error_message());
			}
			foreach ((array) ($gift['items'] ?? array()) as $item) {
				$id      = absint(!empty($item['variation_id']) ? $item['variation_id'] : ($item['product_id'] ?? 0));
				$product = $id ? wc_get_product($id) : null;
				if (!$product instanceof WC_Product) {
					throw new Exception(sprintf('%s is no longer in the store', sanitize_text_field($item['title'] ?? 'A product')));
				}
				$qty = max(1, absint($item['quantity'] ?? 1));
				if (!$product->is_in_stock() || ($product->managing_stock() && !$product->has_enough_stock($qty))) {
					throw new Exception(sprintf('%s is out of stock', $product->get_name()));
				}
				$order->add_product($product, $qty, array('subtotal' => 0, 'total' => 0));
			}
			$ship = array_map('sanitize_text_field', (array) ($gift['shipping'] ?? array()));
			$order->set_address($ship, 'shipping');
			$order->set_address(array(
				'first_name' => $ship['first_name'] ?? '',
				'last_name'  => $ship['last_name'] ?? '',
				'country'    => $ship['country'] ?? '',
			), 'billing');
			$order->update_meta_data(self::GIFT_META, $gift_id);
			$order->calculate_totals(false);
			$order->save();
			/* translators: %s: the Bisket campaign name. */
			$order->add_order_note(sprintf(__('Bisket gift for %s. Made by Bisket Partners; no charge.', 'bisket-partners'), sanitize_text_field($gift['campaign'] ?? __('a campaign', 'bisket-partners'))));
			$order->update_status('processing', __('Bisket gift:', 'bisket-partners') . ' ');
			self::report_gift($order, true);
		} catch (Exception $e) {
			if ($order instanceof WC_Order && $order->get_id()) {
				$order->delete(true);
			}
			self::request('POST', self::url('/api/partners/gifts/status'), wp_json_encode(array(
				'gift_id' => $gift_id,
				'status'  => 'failed',
				'failure' => substr($e->getMessage(), 0, 300),
			)));
		}
	}

	/** Tracking from WooCommerce Shipment Tracking or Advanced Shipment Tracking, if either is used. */
	private static function tracking(WC_Order $order) {
		$items = $order->get_meta('_wc_shipment_tracking_items');
		if (!is_array($items) || empty($items)) {
			return null;
		}
		$t = end($items);
		$carrier = !empty($t['custom_tracking_provider']) ? $t['custom_tracking_provider'] : ($t['tracking_provider'] ?? '');
		return array(
			'carrier' => (string) $carrier,
			'number'  => (string) ($t['tracking_number'] ?? ''),
			'url'     => (string) ($t['custom_tracking_link'] ?? ''),
		);
	}

	/** Reports a gift order's id, status and tracking to Bisket (skipped when nothing changed, unless forced). */
	private static function report_gift(WC_Order $order, $force = false) {
		$gift_id = (string) $order->get_meta(self::GIFT_META);
		if ($gift_id === '') {
			return;
		}
		$body = wp_json_encode(array(
			'gift_id'          => $gift_id,
			'store_order_id'   => (string) $order->get_id(),
			'store_order_name' => '#' . $order->get_order_number(),
			'order_status'     => $order->get_status(),
			'tracking'         => self::tracking($order),
		));
		$hash = md5($body);
		if (!$force && $order->get_meta(self::GIFT_SENT) === $hash) {
			return;
		}
		$res = self::request('POST', self::url('/api/partners/gifts/status'), $body);
		if ($res !== null && $res['code'] === 200) {
			$order->update_meta_data(self::GIFT_SENT, $hash);
			$order->save_meta_data();
		}
	}

	/** A gift order changed (status, tracking): tell Bisket in the background. */
	public static function queue_gift_status($order_id) {
		$order_id = absint($order_id);
		$order    = $order_id ? wc_get_order($order_id) : null;
		if (!$order instanceof WC_Order || !$order->get_meta(self::GIFT_META)) {
			return;
		}
		$args = array('order_id' => $order_id);
		if (function_exists('as_enqueue_async_action')) {
			if (!as_has_scheduled_action(self::STATUS_HOOK, $args, self::GROUP)) {
				as_enqueue_async_action(self::STATUS_HOOK, $args, self::GROUP);
			}
		} else {
			wp_schedule_single_event(time(), self::STATUS_HOOK, $args);
		}
	}

	public static function send_gift_status($order_id) {
		$order = wc_get_order(absint($order_id));
		if ($order instanceof WC_Order) {
			self::report_gift($order);
		}
	}

	/** "Check connection": sends Bisket an empty batch, so the key is checked and nothing is saved. */
	public static function check_connection() {
		if (!current_user_can('manage_woocommerce')) {
			wp_die(esc_html__('Not allowed.', 'bisket-partners'));
		}
		check_admin_referer('bisket_partners_check');
		$code = self::post(wp_json_encode(array('orders' => array())));
		wp_safe_redirect(add_query_arg(array('page' => 'bisket-partners', 'checked' => $code === null ? 'nokey' : (string) $code), admin_url('admin.php')));
		exit;
	}

	public static function menu() {
		add_submenu_page('woocommerce', __('Bisket Partners', 'bisket-partners'), __('Bisket Partners', 'bisket-partners'), 'manage_woocommerce', 'bisket-partners', array(__CLASS__, 'page'));
	}

	public static function register_settings() {
		register_setting('bisket_partners', self::OPT_KEY, array(
			'type'              => 'string',
			'sanitize_callback' => function ($v) {
				$v = trim((string) $v);
				if ($v !== '' && !preg_match('/^bk_[0-9a-f]{24}$/', $v)) {
					add_settings_error('bisket_partners', 'bad_key', __('That key ID doesn\'t look right. Copy it again from your Bisket Partners Store page (it starts with bk_).', 'bisket-partners'));
					return (string) get_option(Bisket_Partners::OPT_KEY);
				}
				return $v;
			},
		));
		register_setting('bisket_partners', self::OPT_SECRET, array(
			'type'              => 'string',
			// An empty field keeps the saved secret, so it never has to be shown again.
			'sanitize_callback' => function ($v) {
				$v = trim((string) $v);
				if ($v === '') {
					return (string) get_option(Bisket_Partners::OPT_SECRET);
				}
				if (!preg_match('/^bks_[0-9a-f]{64}$/', $v)) {
					add_settings_error('bisket_partners', 'bad_secret', __('That secret doesn\'t look right. Copy it again (it starts with bks_), or make a new key if you no longer have it.', 'bisket-partners'));
					return (string) get_option(Bisket_Partners::OPT_SECRET);
				}
				return $v;
			},
		));
	}

	/** Shop managers can save the settings page (options.php asks for manage_options by default). */
	public static function settings_capability() {
		return 'manage_woocommerce';
	}

	/** Suggested text for the store's privacy policy (Settings > Privacy). */
	public static function privacy_content() {
		if (!function_exists('wp_add_privacy_policy_content')) {
			return;
		}
		$content = '<p>' . esc_html__('This store works with Bisket Partners, which pays creators for the sales they bring in.', 'bisket-partners') . '</p>'
			. '<p>' . esc_html__('When you arrive from a creator\'s link, we keep a cookie named _bisket_click for 90 days. It holds only a random code for that link, so the creator can be credited if you buy. It is not used for ads.', 'bisket-partners') . '</p>'
			. '<p>' . esc_html__('When you place an order, and again if it is paid, changes status, is cancelled or is refunded, we send Bisket (bisket.io) the order number, date, currency, totals, refunded amount, coupon codes, the link code from the cookie, whether it was cancelled, and whether it was your first order with us. We never send your name, email address, phone number or addresses.', 'bisket-partners') . '</p>'
			. '<p>' . esc_html__('See the Bisket privacy policy: https://bisket.io/privacy', 'bisket-partners') . '</p>';
		wp_add_privacy_policy_content(__('Bisket Partners for WooCommerce', 'bisket-partners'), wp_kses_post($content));
	}

	public static function settings_link($links) {
		array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=bisket-partners')) . '">' . esc_html__('Settings', 'bisket-partners') . '</a>');
		return $links;
	}

	public static function page() {
		if (!current_user_can('manage_woocommerce')) {
			return;
		}
		$last       = get_option(self::OPT_LAST);
		$has_secret = (string) get_option(self::OPT_SECRET) !== '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result flag set by our own redirect after a nonce-checked action.
		$checked    = isset($_GET['checked']) ? sanitize_key(wp_unslash($_GET['checked'])) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result flag set by our own redirect after a nonce-checked action.
		$products   = isset($_GET['products']) ? sanitize_key(wp_unslash($_GET['products'])) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result flag set by our own redirect after a nonce-checked action.
		$gifts      = isset($_GET['gifts']) ? sanitize_key(wp_unslash($_GET['gifts'])) : '';
		$last_products = get_option(self::OPT_PRODUCTS);
		?>
		<div class="wrap">
			<h1><?php esc_html_e('Bisket Partners', 'bisket-partners'); ?></h1>
			<?php settings_errors('bisket_partners'); ?>
			<?php if ($checked === '200') : ?>
				<div class="notice notice-success"><p><?php esc_html_e('Connected. Bisket accepted your key.', 'bisket-partners'); ?></p></div>
			<?php elseif ($checked === 'nokey') : ?>
				<div class="notice notice-error"><p><?php esc_html_e('Save your key ID and secret first.', 'bisket-partners'); ?></p></div>
			<?php elseif ($checked !== '') : ?>
				<div class="notice notice-error"><p><?php esc_html_e('Couldn\'t connect. See the last result below.', 'bisket-partners'); ?></p></div>
			<?php endif; ?>
			<p><?php esc_html_e('Create a key on your Bisket Partners Store page, then paste it here. Orders are sent in the background when they\'re placed, cancelled or refunded.', 'bisket-partners'); ?></p>
			<form method="post" action="options.php">
				<?php settings_fields('bisket_partners'); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="bisket_key"><?php esc_html_e('Key ID', 'bisket-partners'); ?></label></th>
						<td><input id="bisket_key" name="<?php echo esc_attr(self::OPT_KEY); ?>" type="text" class="regular-text" value="<?php echo esc_attr(get_option(self::OPT_KEY)); ?>" placeholder="bk_…" autocomplete="off" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="bisket_secret"><?php esc_html_e('Secret', 'bisket-partners'); ?></label></th>
						<td>
							<input id="bisket_secret" name="<?php echo esc_attr(self::OPT_SECRET); ?>" type="password" class="regular-text" value="" placeholder="<?php echo $has_secret ? esc_attr__('Saved. Paste a new one to replace it.', 'bisket-partners') : esc_attr('bks_…'); ?>" autocomplete="new-password" />
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<?php if ($has_secret) : ?>
				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
					<input type="hidden" name="action" value="bisket_partners_check" />
					<?php wp_nonce_field('bisket_partners_check'); ?>
					<?php submit_button(__('Check connection', 'bisket-partners'), 'secondary', 'submit', false); ?>
				</form>
			<?php endif; ?>
			<?php if (is_array($last)) : ?>
				<p>
					<?php esc_html_e('Last result:', 'bisket-partners'); ?> <?php echo esc_html(wp_date('Y-m-d H:i', (int) $last['time'])); ?>,
					<?php
					if ($last['code'] === 200) {
						esc_html_e('OK', 'bisket-partners');
					} else {
						/* translators: 1: HTTP status code, 2: message from Bisket. */
						echo esc_html(sprintf(__('error %1$d: %2$s', 'bisket-partners'), (int) $last['code'], $last['message']));
					}
					?>
				</p>
			<?php endif; ?>
			<?php if ($has_secret) : ?>
				<h2><?php esc_html_e('Gifting', 'bisket-partners'); ?></h2>
				<p><?php esc_html_e('Your products are sent to Bisket once a day so you can choose which ones creators may pick. Approved gifts become free orders here every 15 minutes, marked "Bisket gift". They never count as sales.', 'bisket-partners'); ?></p>
				<?php if ($products !== '') : ?>
					<div class="notice <?php echo $products === '200' ? 'notice-success' : 'notice-error'; ?>"><p><?php echo $products === '200' ? esc_html__('Products sent.', 'bisket-partners') : esc_html__('Couldn\'t send products. Check the connection above.', 'bisket-partners'); ?></p></div>
				<?php endif; ?>
				<?php if ($gifts !== '') : ?>
					<div class="notice notice-success"><p><?php esc_html_e('Checked Bisket for gift orders.', 'bisket-partners'); ?></p></div>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block;margin-right:8px">
					<input type="hidden" name="action" value="bisket_partners_products" />
					<?php wp_nonce_field('bisket_partners_products'); ?>
					<?php submit_button(__('Send products now', 'bisket-partners'), 'secondary', 'submit', false); ?>
				</form>
				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block">
					<input type="hidden" name="action" value="bisket_partners_gifts" />
					<?php wp_nonce_field('bisket_partners_gifts'); ?>
					<?php submit_button(__('Check for gift orders now', 'bisket-partners'), 'secondary', 'submit', false); ?>
				</form>
				<?php if (is_array($last_products)) : ?>
					<p>
						<?php esc_html_e('Last product send:', 'bisket-partners'); ?> <?php echo esc_html(wp_date('Y-m-d H:i', (int) $last_products['time'])); ?>,
						<?php
						if ((int) $last_products['code'] === 200) {
							/* translators: %d: number of products sent. */
							echo esc_html(sprintf(_n('%d product', '%d products', (int) $last_products['count'], 'bisket-partners'), (int) $last_products['count']));
						} else {
							/* translators: %d: HTTP status code. */
							echo esc_html(sprintf(__('error %d', 'bisket-partners'), (int) $last_products['code']));
						}
						?>
					</p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}
}

add_action('before_woocommerce_init', function () {
	if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
	}
});

register_deactivation_hook(__FILE__, function () {
	if (class_exists('Bisket_Partners')) {
		Bisket_Partners::unschedule();
	}
});

add_action('plugins_loaded', function () {
	if (class_exists('WooCommerce')) {
		Bisket_Partners::init();
	}
});
