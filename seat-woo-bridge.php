<?php
/*
Plugin Name: Seat Woo Bridge
Description: Bridges SeatReg bookings into WooCommerce checkout and marks bookings paid on Woo payment completion.
Author: Frontline Coder
Version: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Text Domain: seat-woo-bridge
*/

if (!defined('ABSPATH')) { exit; }


// Always allow guest checkout for SeatReg flow (prevents login requirement on checkout)
add_filter('pre_option_woocommerce_enable_guest_checkout', function ($value) {
    return 'yes';
}, 99);
// Do not require registration at checkout
add_filter('woocommerce_checkout_registration_required', '__return_false', 99);
// Hide the login reminder block on checkout
add_filter('woocommerce_checkout_show_login', '__return_false', 99);

// Build a base URL that uses the CURRENT request host but the PATH from home_url('/').
// This makes redirects work on Live Links/tunnels and on subdirectory installs.
function srwb_get_current_hosted_home() {
    $scheme = is_ssl() ? 'https' : 'http';
    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
    $homePath = parse_url(home_url('/'), PHP_URL_PATH);
    if ($homePath === null || $homePath === false) { $homePath = '/'; }
    if ($homePath === '') { $homePath = '/'; }
    // Normalize trailing slash
    $homePath = rtrim($homePath, '/') . '/';
    return $scheme . '://' . $host . $homePath;
}

// Force SeatReg front-end routes to load from site root (prevents theme/product wrappers breaking the layout)
add_action('template_redirect', function () {
    if (is_admin()) { return; }
    if (!isset($_GET['seatreg'])) { return; }
    $route = sanitize_text_field($_GET['seatreg']);
    // Only for SeatReg public views
    $public_routes = array('registration', 'booking-status', 'booking-confirm', 'payment-return');
    if (!in_array($route, $public_routes, true)) { return; }

    // If current request path is not site root, redirect to root (on current host) with same query args
    $current_path = parse_url(add_query_arg(array()), PHP_URL_PATH);
    $root_path = parse_url(home_url('/'), PHP_URL_PATH) ?: '/';
    if ($current_path !== $root_path) {
        $target = srwb_get_current_hosted_home();
        // Preserve all current query args
        $query = $_GET;
        // Safety: keep only scalar values
        foreach ($query as $k => $v) {
            if (is_array($v) || is_object($v)) { unset($query[$k]); }
        }
        wp_safe_redirect(add_query_arg($query, $target), 302);
        exit;
    }
}, 0);

// Send SeatReg approved email if enabled in SeatReg settings; avoid duplicate by using order meta
function srwb_maybe_send_approved_email($order, $bookingId) {
    if (!class_exists('SeatregBookingRepository') || !function_exists('seatreg_send_approved_booking_email')) { return; }
    try {
        // prevent duplicate sends if multiple hooks fire
        $meta_key = '_srwb_email_sent_' . $bookingId;
        if ($order && $order->get_meta($meta_key) === 'yes') { return; }

        $data = SeatregBookingRepository::getDataRelatedToBooking($bookingId);
        if (!$data) { return; }
        $should_send = isset($data->send_approved_booking_email) && $data->send_approved_booking_email === '1';
        if (!$should_send) { return; }

        $template = isset($data->approved_booking_email_template) ? $data->approved_booking_email_template : null;
        // Remove booking status link placeholder if present
        if (!empty($template)) {
            $template = str_replace('[status-link]', '', $template);
        } else {
            // Provide a minimal custom template (no status link)
            // Includes booking id, booking table, payment table and custom text
            $template =
                '<p>' . esc_html__('Thank you for your booking. Your booking is now approved.', 'seatreg') . '</p>' .
                '<p>' . esc_html__('Booking ID:', 'seatreg') . ' [booking-id]</p>' .
                '[booking-table]' .
                '[payment-table]' .
                '<p>[custom-approved-email-text]</p>';
        }

        // If a custom template is used, inject transaction id via the booking's custom_text_for_approved_email placeholder
        $txnId = ($order && method_exists($order, 'get_transaction_id')) ? $order->get_transaction_id() : '';
        $originalCustomText = '';
        $modified = false;
        if (!empty($template) && !empty($txnId) && class_exists('SeatregBookingService')) {
            $rows = SeatregBookingRepository::getBookingsById($bookingId);
            $row = is_array($rows) ? ($rows[0] ?? null) : $rows;
            $originalCustomText = $row && isset($row->custom_text_for_approved_email) ? (string)$row->custom_text_for_approved_email : '';
            $append = 'Transaction ID: ' . $txnId;
            $newText = trim($originalCustomText) !== '' ? ($originalCustomText . "\n\n" . $append) : $append;
            SeatregBookingService::updateBookingCustomTextForApprovedEmail($bookingId, $newText);
            $modified = true;
        }

        seatreg_send_approved_booking_email($bookingId, $data->registration_code ?? '', $template);

        // Restore original custom text to avoid persisting the injection
        if ($modified) {
            SeatregBookingService::updateBookingCustomTextForApprovedEmail($bookingId, $originalCustomText);
        }
        if (class_exists('SeatregActionsService')) {
            SeatregActionsService::triggerBookingApprovedAction($bookingId);
        }
        if ($order) {
            $order->update_meta_data($meta_key, 'yes');
            $order->save();
        }
    } catch (\Throwable $e) {
        // no-op
    }
}

// Basic dependencies check
if (!function_exists('add_action')) { return; }

// Constants / options
const SRWB_OPTION_PRODUCT_ID = 'srwb_booking_product_id';

// Utility: ensure WooCommerce functions/classes exist
function srwb_is_woocommerce_active() {
	return class_exists('WooCommerce') && function_exists('WC');
}

// On activation, create/find a hidden product used for SeatReg bridge
register_activation_hook(__FILE__, function () {
	if (!srwb_is_woocommerce_active()) { return; }

	$product_id = (int) get_option(SRWB_OPTION_PRODUCT_ID, 0);
	if ($product_id > 0 && get_post($product_id)) { return; }

	// Create product
	$product = new WC_Product_Simple();
	$product->set_name('Booking Info');
	$product->set_catalog_visibility('hidden');
	$product->set_status('publish');
	$product->set_virtual(true);
	$product->set_sold_individually(true);
	$product->set_regular_price(0);
	$product_id = $product->save();

	if ($product_id) {
		update_post_meta($product_id, '_srwb_booking_product', 'yes');
		update_option(SRWB_OPTION_PRODUCT_ID, $product_id);
	}
});

function srwb_get_booking_product_id() {
	$product_id = (int) get_option(SRWB_OPTION_PRODUCT_ID, 0);
	if ($product_id > 0 && get_post($product_id)) { return $product_id; }
	return 0;
}

// Route: ?seatreg=wc-checkout&booking-id=...
add_action('template_redirect', function () {
    if (!isset($_GET['seatreg']) || $_GET['seatreg'] !== 'wc-checkout') { return; }

    $bookingId = isset($_GET['booking-id']) ? sanitize_text_field($_GET['booking-id']) : '';
    if ($bookingId === '') { wp_die('Missing booking-id'); }

    if (!srwb_is_woocommerce_active()) { wp_die('WooCommerce is required'); }
    if (!class_exists('SeatregBookingRepository') || !class_exists('SeatregBookingService')) {
        wp_die('SeatReg plugin is required');
    }

    // Fetch booking data
    $bookingData = SeatregBookingRepository::getDataRelatedToBooking($bookingId);
    if (!$bookingData) { wp_die('Booking not found'); }
    $registrationId = isset($bookingData->registration_code) ? $bookingData->registration_code : '';

    // Compute total cost using SeatReg
    try {
        $total = SeatregBookingService::getBookingTotalCost($bookingId, $bookingData->registration_layout);
        if (class_exists('SeatregCouponRepository')) {
            $couponsEnabled = SeatregCouponRepository::areCouponsEnabled($registrationId);
            if ($couponsEnabled) {
                $applied = SeatregCouponRepository::getBookingAppliedCoupon($bookingId);
                if ($applied) {
                    $total = SeatregBookingService::applyCouponDiscountToTotalCost($total, $applied);
                }
            }
        }
    } catch (\Throwable $e) {
        wp_die('Failed calculating total');
    }

    if ($total <= 0) { wp_die('Nothing to pay for this booking'); }

    // Prepare Woo cart
    $product_id = srwb_get_booking_product_id();
    if ($product_id <= 0) { wp_die('Bridge product missing'); }

    WC()->cart->empty_cart();
    $cart_item_data = array(
        'seat_booking_id' => $bookingId,
        'seat_registration_code' => $registrationId,
        'seat_total' => wc_format_decimal($total, 2),
    );
    WC()->cart->add_to_cart($product_id, 1, 0, array(), $cart_item_data);

    // Prefill Woo customer billing data from SeatReg booking (first, last, email)
    try {
        $rows = SeatregBookingRepository::getBookingsById($bookingId);
        if (!empty($rows)) {
            $row = is_array($rows) ? $rows[0] : $rows;
            $first = isset($row->first_name) ? $row->first_name : '';
            $last  = isset($row->last_name) ? $row->last_name : '';
            $email = isset($row->booker_email) ? $row->booker_email : '';
            if (function_exists('WC') && WC()->customer) {
                $customer = WC()->customer;
                if (!empty($first)) { $customer->set_billing_first_name($first); }
                if (!empty($last))  { $customer->set_billing_last_name($last); }
                if (!empty($email)) { $customer->set_billing_email($email); }
                $customer->save();
            }
        }
    } catch (\Throwable $e) { /* no-op */ }

    // Redirect to checkout (prevents showing cart page inside iframes)
    $checkout_url = wc_get_checkout_url();
    $did = wp_safe_redirect($checkout_url);
    if (!$did && !headers_sent()) { header('Location: ' . $checkout_url, true, 302); }
    exit;
});

// Dynamic pricing: set the line item price to the SeatReg total
add_action('woocommerce_before_calculate_totals', function ($cart) {
	if (is_admin() && !defined('DOING_AJAX')) { return; }
	if (empty($cart) || empty($cart->get_cart())) { return; }

	foreach ($cart->get_cart() as $cart_item_key => $cart_item) {
		if (!empty($cart_item['seat_total'])) {
			$price = (float) $cart_item['seat_total'];
			if (isset($cart_item['data']) && $cart_item['data'] instanceof WC_Product) {
				$cart_item['data']->set_price($price);
			}
		}
	}
}, 20);


add_action('wp_footer', function () {
    if (is_admin()) { return; }
    // Only run on front-end when SeatReg registration UI is present
    if (!isset($_GET['seatreg'])) {
        // Heuristic: detect SeatReg registration DOM
        echo '<script>(function(){
            function bridge(url){
                try{ var u=new URL(url, window.location.origin); var id=u.searchParams.get("id"); if(!id){return;}
                    var base=(window.location.protocol+"//"+window.location.host+"/");
                    var target=base+"?seatreg=wc-checkout&booking-id="+encodeURIComponent(id);
                    if(window.top && window.top!==window.self){ window.top.location.href=target; } else { window.location.href=target; }
                }catch(e){}
            }
            function scan(){
                var a=document.querySelector("a.booking-check-url[href*=\'id=\']");
                if(a){ bridge(a.href); return true; }
                return false;
            }
            if(!scan()){
                var mo=new MutationObserver(function(){ if(scan()){ try{mo.disconnect();}catch(e){} } });
                mo.observe(document.documentElement,{subtree:true,childList:true,attributes:true});
                // safety timeout
                setTimeout(function(){ try{mo.disconnect();}catch(e){} }, 30000);
            }
        })();</script>';
    }
}, 25);

// Also run inside the SeatReg registration iframe: detect booking completion and redirect TOP to Woo checkout
add_action('wp_footer', function () {
    if (is_admin()) { return; }
    if (!isset($_GET['seatreg']) || $_GET['seatreg'] !== 'registration') { return; }
    // This page is the SeatReg registration UI (usually inside an iframe). When booking completes,
    // SeatReg renders a link with class .booking-check-url containing the booking id as ?id=...
    // We observe the DOM and when found, we redirect the TOP window to our wc-checkout bridge on the current host.
    $base = srwb_get_current_hosted_home();
    echo '<script>(function(){
        function toCheckout(id){
            try{
                var base=' . json_encode($base) . ';
                var url=base+"?seatreg=wc-checkout&booking-id="+encodeURIComponent(id);
                if(window.top && window.top!==window.self){ window.top.location.href=url; } else { window.location.href=url; }
            }catch(e){}
        }
        function scan(){
            var a=document.querySelector("a.booking-check-url[href*=\'id=\']");
            if(a){ try{ var u=new URL(a.href, window.location.origin); var id=u.searchParams.get("id"); if(id){ toCheckout(id); return true; } }catch(e){} }
            return false;
        }
        if(!scan()){
            var mo=new MutationObserver(function(){ if(scan()){ try{mo.disconnect();}catch(e){} } });
            mo.observe(document.documentElement,{subtree:true,childList:true,attributes:true});
            setTimeout(function(){ try{mo.disconnect();}catch(e){} }, 30000);
        }
    })();</script>';
}, 26);

// ---------- Prevent Woo Checkout/Cart from rendering inside iframes ----------
add_action('wp_head', function () {
    if (function_exists('is_checkout') && is_checkout()) {
        echo '<script>try{if(window.top&&window.top!==window.self){window.top.location.href=window.location.href;}}catch(e){}</script>';
    } elseif (function_exists('is_cart') && is_cart()) {
        echo '<script>try{if(window.top&&window.top!==window.self){window.top.location.href=window.location.href;}}catch(e){}</script>';
    }
}, 0);

// Additionally, prevent Woo checkout/cart from being framed at all (optional)
// NOTE: Enabling hard headers here can cause "refused to connect" when a theme embeds
// SeatReg flows in an iframe. We default this OFF and rely on JS breakout instead.
add_action('send_headers', function () {
    // Allow sites to opt-in to hard anti-iframe headers
    if (!apply_filters('srwb_send_anti_iframe_headers', false)) { return; }
    $is_checkout = function_exists('is_checkout') && is_checkout();
    $is_cart = function_exists('is_cart') && is_cart();
    if (!$is_checkout && !$is_cart) { return; }
    if (!headers_sent()) {
        header('X-Frame-Options: DENY');
        // CSP frame-ancestors is the modern header
        header("Content-Security-Policy: frame-ancestors 'none'");
    }
}, 0);

// ---------- Auto-redirect booking status -> Woo checkout (early) ----------
// Use early init so we run before SeatReg includes booking_status and exits
add_action('init', function () {
    // Allow disabling auto-redirect (default ON). Use add_filter('srwb_enable_auto_redirect', '__return_false') to disable.
    if (!apply_filters('srwb_enable_auto_redirect', true)) { return; }
    if (is_admin()) { return; }
    if (isset($_GET['seatreg']) && $_GET['seatreg'] === 'wc-checkout') { return; }
        // Detect SeatReg booking status request via query vars (be tolerant: if id is present, assume booking status)
    if (empty($_GET['id'])) { return; }
    if (!class_exists('SeatregBookingRepository') || !class_exists('SeatregBookingService') || !class_exists('SeatregPaymentRepository')) { return; }

    $bookingId = sanitize_text_field($_GET['id']);

    // Load booking data and determine if payment needed
    $bookingData = SeatregBookingRepository::getDataRelatedToBooking($bookingId);
    if (!$bookingData) { return; }

    // If payment already completed or processing, do not redirect
    if (!empty($bookingData->payment_status) && $bookingData->payment_status !== SEATREG_PAYMENT_NONE) { return; }

    // Compute total; if zero, skip redirect
    try {
        $total = SeatregBookingService::getBookingTotalCost($bookingId, $bookingData->registration_layout);
        if (class_exists('SeatregCouponRepository')) {
            $couponsEnabled = SeatregCouponRepository::areCouponsEnabled($bookingData->registration_code ?? '');
            if ($couponsEnabled) {
                $applied = SeatregCouponRepository::getBookingAppliedCoupon($bookingId);
                if ($applied) { $total = SeatregBookingService::applyCouponDiscountToTotalCost($total, $applied); }
            }
        }
    } catch (\Throwable $e) { return; }

    if ($total <= 0) { return; }

    // Redirect to our Woo checkout bridge route (use current host)
    $base = srwb_get_current_hosted_home();
    $url = add_query_arg(array('seatreg' => 'wc-checkout', 'booking-id' => $bookingId), $base);
    wp_safe_redirect($url);
    exit;
}, 1);

// ---------- Intercept SeatReg booking confirm and redirect straight to Woo checkout ----------
// If the URL contains ?confirmation-code=... (SeatReg confirm step), confirm then redirect to wc-checkout
add_action('init', function () {
    // Allow disabling auto-redirect (default ON). Use add_filter('srwb_enable_auto_redirect', '__return_false') to disable.
    if (!apply_filters('srwb_enable_auto_redirect', true)) { return; }
    if (empty($_GET['confirmation-code'])) { return; }
    if (!class_exists('SeatregBookingRepository')) { return; }

    $conf = sanitize_text_field($_GET['confirmation-code']);
    $rows = SeatregBookingRepository::getBookingByConfCode($conf);
    if (!$rows) { return; } // SeatReg will handle its own messaging

    // Get booking id before confirmation toggles status
    $bookingId = is_array($rows) ? $rows[0]->booking_id : (isset($rows->booking_id) ? $rows->booking_id : '');
    if (!$bookingId) { return; }

    // Execute SeatReg confirmation silently so booking becomes pending/approved as per settings
    if (!class_exists('SeatregConfirmBooking') && defined('SEATREG_PLUGIN_FOLDER_DIR')) {
        $file = trailingslashit(SEATREG_PLUGIN_FOLDER_DIR) . 'php/SeatregConfirmBooking.php';
        if (file_exists($file)) { require_once $file; }
    }
    if (class_exists('SeatregConfirmBooking')) {
        ob_start();
        try {
            $validator = new SeatregConfirmBooking($conf);
            $validator->startConfirm();
        } catch (\Throwable $e) {
            // fall through; let SeatReg page handle if needed
        }
        // Discard SeatReg confirm output; we will redirect
        ob_end_clean();
    }

    // Redirect to our Woo checkout route for this booking
    $url = add_query_arg(array('seatreg' => 'wc-checkout', 'booking-id' => $bookingId), srwb_get_current_hosted_home());
    wp_safe_redirect($url);
    exit;
}, 9);

// Copy SeatReg meta to order item
add_action('woocommerce_checkout_create_order_line_item', function ($item, $cart_item_key, $values, $order) {
	$keys = array('seat_booking_id', 'seat_registration_code', 'seat_total');
	foreach ($keys as $k) {
		if (!empty($values[$k])) {
			$item->add_meta_data($k, sanitize_text_field($values[$k]), true);
		}
	}
}, 10, 4);

// Payment complete: mark SeatReg booking as paid
add_action('woocommerce_payment_complete', function ($order_id) {
	if (!class_exists('SeatregPaymentService')) { return; }
	$order = wc_get_order($order_id);
	if (!$order) { return; }

	foreach ($order->get_items() as $item) {
		$bookingId = $item->get_meta('seat_booking_id');
		if (!$bookingId) { continue; }

		$txnId = $order->get_transaction_id();
		$currency = $order->get_currency();
		$total = $order->get_total();

		// Update payment table to COMPLETED
		if (defined('SEATREG_PAYMENT_COMPLETED')) {
			SeatregPaymentService::insertOrUpdatePayment($bookingId, SEATREG_PAYMENT_COMPLETED, $txnId, $currency, $total);
		}

		// Also approve the SeatReg booking so it moves out of Pending
		if (class_exists('SeatregBookingService') && defined('SEATREG_BOOKING_APPROVED')) {
			SeatregBookingService::changeBookingStatus(SEATREG_BOOKING_APPROVED, $bookingId);
		}

		// Send approved email if enabled
		srwb_maybe_send_approved_email($order, $bookingId);
	}
}, 10);

// Some gateways only set orders to "processing" and may not invoke payment_complete immediately.
// Mirror the same SeatReg payment + approval logic on processing status.
add_action('woocommerce_order_status_processing', function ($order_id) {
    if (!class_exists('SeatregPaymentService')) { return; }
    $order = wc_get_order($order_id);
    if (!$order) { return; }

    foreach ($order->get_items() as $item) {
        $bookingId = $item->get_meta('seat_booking_id');
        if (!$bookingId) { continue; }

        $txnId = $order->get_transaction_id();
        $currency = $order->get_currency();
        $total = $order->get_total();

        if (defined('SEATREG_PAYMENT_COMPLETED')) {
            SeatregPaymentService::insertOrUpdatePayment($bookingId, SEATREG_PAYMENT_COMPLETED, $txnId, $currency, $total);
        }
        if (class_exists('SeatregBookingService') && defined('SEATREG_BOOKING_APPROVED')) {
            SeatregBookingService::changeBookingStatus(SEATREG_BOOKING_APPROVED, $bookingId);
        }

        // Send approved email if enabled
        srwb_maybe_send_approved_email($order, $bookingId);
    }
}, 10);

// Also set customer defaults before checkout renders (helps Woo Blocks checkout)
add_action('woocommerce_before_checkout_form', function () {
    if (!function_exists('WC') || !WC()->cart) { return; }
    if (!class_exists('SeatregBookingRepository')) { return; }
    $bookingId = srwb_get_booking_id_from_cart();
    if (!$bookingId) { return; }
    try {
        $rows = SeatregBookingRepository::getBookingsById($bookingId);
        if (empty($rows)) { return; }
        $row = is_array($rows) ? $rows[0] : $rows;
        $first = isset($row->first_name) ? $row->first_name : '';
        $last  = isset($row->last_name) ? $row->last_name : '';
        $email = isset($row->booker_email) ? $row->booker_email : '';

        $customer = WC()->customer;
        if (!$customer) { return; }
        if (!empty($first) && empty($customer->get_billing_first_name())) {
            $customer->set_billing_first_name($first);
        }
        if (!empty($last) && empty($customer->get_billing_last_name())) {
            $customer->set_billing_last_name($last);
        }
        if (!empty($email) && empty($customer->get_billing_email())) {
            $customer->set_billing_email($email);
        }
        $customer->save();
    } catch (\Throwable $e) {
        // no-op
    }
}, 5);

// Fallback: force default values for checkout inputs when rendering fields
add_filter('woocommerce_checkout_get_value', function ($value, $input) {
    $mapping = array(
        'billing_first_name' => 'first_name',
        'billing_last_name'  => 'last_name',
        'billing_email'      => 'booker_email',
    );
    if (!isset($mapping[$input])) { return $value; }
    if (!function_exists('WC') || !WC()->cart) { return $value; }
    if (!class_exists('SeatregBookingRepository')) { return $value; }
    $bookingId = srwb_get_booking_id_from_cart();
    if (!$bookingId) { return $value; }
    try {
        $rows = SeatregBookingRepository::getBookingsById($bookingId);
        if (empty($rows)) { return $value; }
        $row = is_array($rows) ? $rows[0] : $rows;
        $key = $mapping[$input];
        if (isset($row->$key) && !empty($row->$key) && empty($value)) {
            return $row->$key;
        }
    } catch (\Throwable $e) { }
    return $value;
}, 10, 2);

// ---------- UI: Shortcode to render Pay via Woo button ----------
// Usage: [seatreg_pay_via_woo booking_id="..."]
add_shortcode('seatreg_pay_via_woo', function ($atts) {
    $atts = shortcode_atts(array('booking_id' => ''), $atts, 'seatreg_pay_via_woo');
    $bookingId = $atts['booking_id'];
    if (!$bookingId && isset($_GET['id'])) { $bookingId = sanitize_text_field($_GET['id']); }
    if (!$bookingId) { return ''; }
    // Do not render if booking is already approved or payment completed
    try {
        if (class_exists('SeatregBookingRepository')) {
            $data = SeatregBookingRepository::getDataRelatedToBooking($bookingId);
            if ($data) {
                if (defined('SEATREG_PAYMENT_COMPLETED') && $data->payment_status === SEATREG_PAYMENT_COMPLETED) {
                    return '';
                }
                // Also check booking status directly
                $rows = SeatregBookingRepository::getBookingsById($bookingId);
                $row = is_array($rows) ? ($rows[0] ?? null) : $rows;
                if ($row && (string)$row->status === '2') { // approved
                    return '';
                }
            }
        }
    } catch (\Throwable $e) { /* ignore and fall back to showing */ }
    $url = add_query_arg(array('seatreg' => 'wc-checkout', 'booking-id' => $bookingId), srwb_get_current_hosted_home());
    $html = '<div class="srwb-pay-btn" style="margin:12px 0">'
          . '<a class="button alt" target="_top" href="' . esc_url($url) . '">' . esc_html__('Pay via Woo Checkout', 'seatreg') . '</a>'
          . '</div>';
    return $html;
});

// ---------- UI: Auto-inject button on SeatReg booking status page ----------
add_action('wp_footer', function () {
    // Only on SeatReg booking status page if available
    $isSeatregCheck = function_exists('seatreg_is_booking_check_page') ? seatreg_is_booking_check_page() : (isset($_GET['registration'], $_GET['id']) && !isset($_GET['seatreg']));
    if (!$isSeatregCheck) { return; }
    $bookingId = isset($_GET['id']) ? sanitize_text_field($_GET['id']) : '';
    if ($bookingId === '') { return; }
    // Hide button if payment completed or booking approved
    try {
        if (class_exists('SeatregBookingRepository')) {
            $data = SeatregBookingRepository::getDataRelatedToBooking($bookingId);
            if ($data && defined('SEATREG_PAYMENT_COMPLETED') && $data->payment_status === SEATREG_PAYMENT_COMPLETED) { return; }
            $rows = SeatregBookingRepository::getBookingsById($bookingId);
            $row = is_array($rows) ? ($rows[0] ?? null) : $rows;
            if ($row && (string)$row->status === '2') { return; }
        }
    } catch (\Throwable $e) { /* ignore */ }
    $url = add_query_arg(array('seatreg' => 'wc-checkout', 'booking-id' => $bookingId), srwb_get_current_hosted_home());
    // Auto-redirect top window to checkout to avoid iframe rendering of cart/checkout
    echo '<script>(function(){var u=' . json_encode(esc_url($url)) . ';try{if(window.top && window.top!==window.self){window.top.location.href=u;return;}}catch(e){}window.location.href=u;})();</script>';
    echo '<div class="srwb-pay-btn" style="text-align:center; margin:16px 0">';
    echo '<a class="button alt" style="padding:10px 16px; font-size:16px" href="' . esc_url($url) . '">' . esc_html__('Pay via Woo Checkout', 'seatreg') . '</a>';
    echo '</div>';
}, 20);

// ---------- Helpers ----------
function srwb_cart_has_booking_item() {
    if (!function_exists('WC') || !WC()->cart) { return false; }
    $pid = srwb_get_booking_product_id();
    if ($pid <= 0) { return false; }
    foreach (WC()->cart->get_cart() as $cart_item) {
        if (isset($cart_item['product_id']) && (int)$cart_item['product_id'] === (int)$pid) {
            return true;
        }
    }
    return false;
}

function srwb_get_booking_id_from_cart() {
    if (!function_exists('WC') || !WC()->cart) { return null; }
    foreach (WC()->cart->get_cart() as $cart_item) {
        if (!empty($cart_item['seat_booking_id'])) {
            return $cart_item['seat_booking_id'];
        }
    }
    return null;
}

// ---------- Disable coupons when paying a SeatReg booking ----------
add_filter('woocommerce_coupons_enabled', function ($enabled) {
    // Avoid accessing cart before it's initialized
    if (!did_action('wp_loaded')) { return $enabled; }
    if (srwb_cart_has_booking_item()) {
        return false; // hide coupon UI and prevent usage
    }
    return $enabled;
}, 20);

// ---------- Auto-complete orders for SeatReg booking-only purchases ----------
// If an order contains the SeatReg booking product, set completed after payment.
add_filter('woocommerce_payment_complete_order_status', function ($status, $order_id, $order) {
    try {
        $booking_product_id = srwb_get_booking_product_id();
        if ($booking_product_id <= 0) { return $status; }
        $contains_only_booking = true;
        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            if (!$product) { continue; }
            if ((int)$product->get_id() !== (int)$booking_product_id) {
                $contains_only_booking = false;
                break;
            }
        }
        if ($contains_only_booking) {
            return 'completed';
        }
    } catch (\Throwable $e) {
        // fall back to original status
    }
    return $status;
}, 10, 3);

// ---------- Checkout summary (Booking ID and Event Name) ----------
add_action('woocommerce_checkout_before_customer_details', function () {
    if (!class_exists('SeatregBookingRepository')) { return; }
    $bookingId = srwb_get_booking_id_from_cart();
    if (!$bookingId) { return; }
    try {
        $data = SeatregBookingRepository::getDataRelatedToBooking($bookingId);
        if (!$data) { return; }
        $eventName = isset($data->registration_name) ? $data->registration_name : '';
        echo '<div class="srwb-summary" style="margin:12px 0;padding:12px;border:1px solid #e2e2e2;border-radius:4px;background:#fafafa">';
        echo '<strong>' . esc_html__('Booking Summary', 'seatreg') . '</strong><br/>';
        if (!empty($eventName)) {
            echo esc_html__('Event', 'seatreg') . ': ' . esc_html($eventName) . '<br/>';
        }
        echo esc_html__('Booking ID', 'seatreg') . ': ' . esc_html($bookingId);
        echo '</div>';
    } catch (\Throwable $e) {
        // no-op
    }
}, 10);

// Optional: handle refunds/cancellations -> set reversed/refunded in SeatReg
add_action('woocommerce_order_status_refunded', function ($order_id) {
	if (!class_exists('SeatregPaymentService')) { return; }
	$order = wc_get_order($order_id);
	if (!$order) { return; }
	$statusConst = defined('SEATREG_PAYMENT_REFUNDED') ? SEATREG_PAYMENT_REFUNDED : null;
	if (!$statusConst) { return; }
	foreach ($order->get_items() as $item) {
		$bookingId = $item->get_meta('seat_booking_id');
		if (!$bookingId) { continue; }
		SeatregPaymentService::changePaymentStatus($statusConst, $bookingId);
	}
}, 10);

// Prefill Woo checkout fields (email, first name, last name) from SeatReg booking data
add_filter('woocommerce_checkout_fields', function ($fields) {
    if (!srwb_is_woocommerce_active()) { return $fields; }
    if (!function_exists('WC') || !WC()->cart) { return $fields; }
    if (!class_exists('SeatregBookingRepository')) { return $fields; }

    // Find SeatReg booking id from cart
    $bookingId = null;
    foreach (WC()->cart->get_cart() as $cart_item) {
        if (!empty($cart_item['seat_booking_id'])) {
            $bookingId = $cart_item['seat_booking_id'];
            break;
        }
    }
    if (!$bookingId) { return $fields; }

    // Fetch booking row (contains first_name, last_name, booker_email)
    try {
        $rows = SeatregBookingRepository::getBookingsById($bookingId);
        if (!empty($rows)) {
            $row = is_array($rows) ? $rows[0] : $rows;
            $first = isset($row->first_name) ? $row->first_name : '';
            $last  = isset($row->last_name) ? $row->last_name : '';
            $email = isset($row->booker_email) ? $row->booker_email : '';

            if (!empty($fields['billing']['billing_first_name']) && !empty($first)) {
                $fields['billing']['billing_first_name']['default'] = $first;
            }
            if (!empty($fields['billing']['billing_last_name']) && !empty($last)) {
                $fields['billing']['billing_last_name']['default'] = $last;
            }
            if (!empty($fields['billing']['billing_email']) && !empty($email)) {
                $fields['billing']['billing_email']['default'] = $email;
            }
        }
    } catch (\Throwable $e) {
        // no-op on failure
    }

    return $fields;
}, 10);
