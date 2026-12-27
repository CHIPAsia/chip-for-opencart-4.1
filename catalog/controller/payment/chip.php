<?php
namespace Opencart\Catalog\Controller\Extension\Chip\Payment;
// Version reported to the gateway. Keep in step with install.json.
if (!defined('CHIP_OPENCART_VERSION')) {
	define('CHIP_OPENCART_VERSION', '1.4.1');
}
class Chip extends \Opencart\System\Engine\Controller {
	/*
	 * Gateway statuses that prove no payment was taken. Any other status -
	 * paid/cleared/settled/pending_refund/chargeback, in-progress or
	 * authorized states, empty, or unknown - is refused, so a browser
	 * cancel/failure redirect can never overwrite a payment in flight.
	 */
	private const UNPAID_PURCHASE_STATUSES = [
		'created',
		'sent',
		'viewed',
		'overdue',
		'error',
		'blocked',
		'cancelled',
		'canceled',
		'failed',
		'expired',
		'released',
	];
	public function index(): string {
		$this->load->language('extension/chip/payment/chip');

		$data['payment_chip_allow_instruction'] = $this->config->get('payment_chip_allow_instruction');
		$data['payment_chip_instruction'] = nl2br($this->config->get('payment_chip_instruction_' . $this->config->get('config_language_id')));


		if (isset($this->session->data['payment_method'])) {
			// Card storage
			if ($this->session->data['payment_method']['code'] == 'chip.chip') {
				return $this->load->view('extension/chip/payment/chip', $data);
			} else {
				$data['text_title'] = $this->session->data['payment_method']['name'];

				return $this->load->view('extension/chip/payment/stored', $data);
			}
		}

		return '';
	}

	public function create_purchase() {
		$this->load->language('extension/chip/payment/chip');

		$json = [];

		if (!isset($this->session->data['order_id'])) {
			$json['error'] = $this->language->get('error_order_id');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		if (!isset($this->session->data['payment_method']) || $this->session->data['payment_method']['code'] != 'chip.chip') {
			$json['error'] = $this->language->get('error_payment_method');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		$this->load->model('extension/chip/payment/chip');
		$this->load->model('checkout/order');

		$order_info = $this->model_checkout_order->getOrder($this->session->data['order_id']);
		$products = $this->model_checkout_order->getProducts($this->session->data['order_id']);

		/* Reject if MYR currency is not set up */

		if (!$this->currency->has('MYR')){
			$json['error'] = $this->language->get('pending_myr_setup');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		$total_override = $order_info['total'];
		
		if ($this->config->get('payment_chip_convert_to_processing') == 0 AND $this->config->get('config_currency') != 'MYR') {
			$json['error'] = $this->language->get('convert_to_processing_disabled');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		if ($this->config->get('config_currency') != 'MYR') {
			$total_override = $this->currency->convert($order_info['total'], $this->config->get('config_currency'), 'MYR');
		}

		$success_callback_url = $this->url->link('extension/chip/payment/chip.success_callback', 'order_id=' . $order_info['order_id'], true);
		$success_redirect_url = $this->url->link('extension/chip/payment/chip.success_redirect', 'order_id=' . $order_info['order_id'], true);

		$params = array(
			'success_callback' => $success_callback_url,
			'success_redirect' => $success_redirect_url,
			'failure_redirect' => $this->url->link('checkout/checkout', 'language=' . $this->config->get('config_language')),
			'cancel_redirect'  => $this->url->link('checkout/cart', 'language=' . $this->config->get('config_language')),
			'creator_agent'    => 'OC41: ' . CHIP_OPENCART_VERSION,
			'reference'        => $this->session->data['order_id'],
			'platform'         => 'opencart',
			'due'              => time() + (abs( (int) $this->config->get('payment_chip_due_strict_timing') ) * 60),
			'brand_id'         => $this->config->get('payment_chip_brand_id'),
			'client'           => [],
			'purchase'         => array(
				'total_override' => round($total_override * 100),
				'timezone'       => $this->config->get('payment_chip_time_zone'),
				'currency'       => 'MYR',
				'due_strict'     => $this->config->get('payment_chip_due_strict'),
				'products'       => array(),
			),
		);

		if ($this->config->get('payment_chip_disable_success_redirect')) {
			unset($params['success_redirect']);
		}

		if ($this->config->get('payment_chip_disable_success_callback')) {
			unset($params['success_callback']);
		}

		if ($this->config->get('payment_chip_canceled_behavior') == 'cancel_order') {
			$cancel_redirect_url = $this->url->link('extension/chip/payment/chip.cancel_redirect', 'order_id=' . $order_info['order_id'], true);
			$params['cancel_redirect'] = $cancel_redirect_url;
		}

		if ($this->config->get('payment_chip_failed_behavior') == 'fail_order') {
			$failure_redirect_url = $this->url->link('extension/chip/payment/chip.failure_redirect', 'order_id=' . $order_info['order_id'], true);
			$params['failure_redirect'] = $failure_redirect_url;
		}

		$payment_method_whitelist = $this->config->get('payment_chip_payment_method_whitelist');
		if (!empty($payment_method_whitelist)) {
			$this->model_extension_chip_payment_chip->setKeys($this->config->get('payment_chip_secret_key'), $this->config->get('payment_chip_brand_id'));
			$params['payment_method_whitelist'] = $this->model_extension_chip_payment_chip->resolve_payment_method_whitelist(
				$payment_method_whitelist,
				'MYR',
				round($total_override * 100)
			);
		}

		/*
		 * Subscription cart: ask CHIP for a recurring token, card only.
		 *
		 * Deliberately overrides the merchant whitelist above - CHIP issues
		 * recurring tokens for card payments only, and leaving a non-card
		 * method in the list would let the customer pick a method that cannot
		 * be charged on a cycle later.
		 */
		foreach ($this->model_extension_chip_payment_chip->recurringPurchaseParams() as $recurring_key => $recurring_value) {
			$params[$recurring_key] = $recurring_value;
		}

		foreach ($products as $product) {
			$product_price = $this->currency->convert($product['price'], $this->config->get('config_currency'), 'MYR');

			$params['purchase']['products'][] = array(
				'name' => substr($product['name'], 0, 256),
				'quantity' => $product['quantity'],
				'price' => round($product_price * 100),
				'category' => $product['product_id']
			);
		}

		if (!empty($order_info['comment'])) {
			$params['purchase']['notes'] = substr($order_info['comment'], 0, 10000);
		}

		if (!empty($order_info['email'])) {
			$params['client']['email'] = $order_info['email'];
		}

		if (!empty($order_info['telephone'])) {
			$params['client']['phone'] = $order_info['telephone'];
		}

		$params_client_full_name = array();
		if ($order_info['payment_firstname']) {
			$params_client_full_name[] = $order_info['payment_firstname'];
		}

		if ($order_info['payment_lastname']) {
			$params_client_full_name[] = ' ' . $order_info['payment_lastname'];
		}

		if (!empty(trim(implode($params_client_full_name)))){
			$params['client']['full_name'] = substr(implode($params_client_full_name), 0, 30);
		}

		/* Start of payment information */

		$params_client_street_address = array();
		if (!empty($order_info['payment_address_1'])) {
			$params_client_street_address[] = $order_info['payment_address_1'];
		}

		if (!empty($order_info['payment_address_2'])) {
			$params_client_street_address[] = $order_info['payment_address_2'];
		}

		if (!empty($params_client_street_address)){
			$params['client']['street_address'] = substr(implode($params_client_street_address), 0, 128);
		}

		if (!empty($order_info['payment_postcode'])) {
			$params['client']['zip_code'] = substr($order_info['payment_postcode'], 0, 32);
		}

		if (!empty($order_info['payment_city'])) {
			$params['client']['city'] = substr($order_info['payment_city'], 0, 128);
		}

		if (!empty($order_info['payment_iso_code_2'])) {
			$params['client']['country'] = $order_info['payment_iso_code_2'];
		}

		/* End of payment information */
		/* Start of shipping information */

		$params_client_shipping_street_address = array();
		if (!empty($order_info['shipping_address_1'])) {
			$params_client_shipping_street_address[] = $order_info['shipping_address_1'];
		}

		if (!empty($order_info['shipping_address_2'])) {
			$params_client_shipping_street_address[] = ' ' . $order_info['shipping_address_2'];
		}

		if (!empty($params_client_shipping_street_address)) {
			$params['client']['shipping_street_address'] = substr(implode($params_client_shipping_street_address), 0, 128);
		}

		if (!empty($order_info['shipping_postcode'])) {
			$params['client']['shipping_zip_code'] = substr($order_info['shipping_postcode'], 0, 32);
		}

		if (!empty($order_info['shipping_city'])) {
			$params['client']['shipping_city'] = substr($order_info['shipping_city'], 0, 128);
		}

		if (!empty($order_info['shipping_iso_code_2'])) {
			$params['client']['shipping_country'] = $order_info['shipping_iso_code_2'];
		}

		/* End of shipping information */

		$this->model_extension_chip_payment_chip->setKeys($this->config->get('payment_chip_secret_key'), 'brand-id');

		$purchase = $this->model_extension_chip_payment_chip->createPurchase($params);

		if ( !is_array($purchase) || !array_key_exists('id', $purchase) ) {
			$json['error'] = print_r($purchase, true);

			if ($this->config->get('payment_chip_debug')) {
				$this->log->write('CHIP API /purchase/ failed for order #' . $this->session->data['order_id'] . '. Response Body: ' . json_encode($purchase));
			}

			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		// Persist any subscription plan before the customer leaves for CHIP.
		// The cart is gone by the time the callback fires.
		$this->saveSubscriptionPlan((int)$this->session->data['order_id']);

		// Save to chip_report table
		$customer_id = $order_info['customer_id'];
		$chip_id = $purchase['id'];
		$order_id = $order_info['order_id'];
		$status = isset($purchase['status']) ? $purchase['status'] : 'pending';
		$amount = $params['purchase']['total_override'] / 100;
		$environment_type = isset($purchase['is_test']) && $purchase['is_test'] ? 'staging' : 'production';

		$this->model_extension_chip_payment_chip->addReport(array(
			'customer_id' => $customer_id,
			'chip_id' => $chip_id,
			'order_id' => $order_id,
			'status' => $status,
			'amount' => $amount,
			'environment_type' => $environment_type
		));

		$json['redirect'] = $purchase['checkout_url'];

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	public function create_purchase_stored() {
		$this->load->language('extension/chip/payment/chip');

		$json = [];

		if (!isset($this->session->data['order_id'])) {
			$json['error'] = $this->language->get('error_order_id');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		if (!isset($this->session->data['payment_method']) || strstr($this->session->data['payment_method']['code'], '.', true) != 'chip') {
			$json['error'] = $this->language->get('error_payment_method');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		// Extract chip_token_id from payment method code (e.g., 'chip.123' -> '123')
		$payment_code = $this->session->data['payment_method']['code'];
		$chip_token_id = str_replace('chip.', '', $payment_code);

		if ($chip_token_id == 'chip' || empty($chip_token_id)) {
			$json['error'] = $this->language->get('error_payment_method');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		if (!$this->customer->isLogged()) {
			$json['error'] = $this->language->get('error_payment_method');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		$this->load->model('extension/chip/payment/chip');
		$this->load->model('checkout/order');

		// Get token data from database, scoped to the logged-in customer.
		// Do this before creating the gateway purchase so an invalid or
		// foreign token leaves no unused purchase, report, or plan behind.
		$token_data = $this->model_extension_chip_payment_chip->getToken((int)$this->customer->getId(), (int)$chip_token_id);

		if (!$token_data || !isset($token_data['token_id'])) {
			$json['error'] = $this->language->get('error_invalid_token');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		$order_info = $this->model_checkout_order->getOrder($this->session->data['order_id']);
		$products = $this->model_checkout_order->getProducts($this->session->data['order_id']);

		/* Reject if MYR currency is not set up */

		if (!$this->currency->has('MYR')){
			$json['error'] = $this->language->get('pending_myr_setup');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		$total_override = $order_info['total'];
		
		if ($this->config->get('payment_chip_convert_to_processing') == 0 AND $this->config->get('config_currency') != 'MYR') {
			$json['error'] = $this->language->get('convert_to_processing_disabled');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		if ($this->config->get('config_currency') != 'MYR') {
			$total_override = $this->currency->convert($order_info['total'], $this->config->get('config_currency'), 'MYR');
		}

		$success_callback_url = $this->url->link('extension/chip/payment/chip.success_callback', 'order_id=' . $order_info['order_id'], true);
		$success_redirect_url = $this->url->link('extension/chip/payment/chip.success_redirect', 'order_id=' . $order_info['order_id'], true);

		$params = array(
			'success_callback' => $success_callback_url,
			'success_redirect' => $success_redirect_url,
			'failure_redirect' => $this->url->link('checkout/checkout', 'language=' . $this->config->get('config_language')),
			'cancel_redirect'  => $this->url->link('checkout/cart', 'language=' . $this->config->get('config_language')),
			'creator_agent'    => 'OC41: ' . CHIP_OPENCART_VERSION,
			'reference'        => $this->session->data['order_id'],
			'platform'         => 'opencart',
			'due'              => time() + (abs( (int) $this->config->get('payment_chip_due_strict_timing') ) * 60),
			'brand_id'         => $this->config->get('payment_chip_brand_id'),
			'client'           => [],
			'purchase'         => array(
				'total_override' => round($total_override * 100),
				'timezone'       => $this->config->get('payment_chip_time_zone'),
				'currency'       => 'MYR',
				'due_strict'     => $this->config->get('payment_chip_due_strict'),
				'products'       => array(),
			),
		);

		if ($this->config->get('payment_chip_disable_success_redirect')) {
			unset($params['success_redirect']);
		}

		if ($this->config->get('payment_chip_disable_success_callback')) {
			unset($params['success_callback']);
		}

		if ($this->config->get('payment_chip_canceled_behavior') == 'cancel_order') {
			$cancel_redirect_url = $this->url->link('extension/chip/payment/chip.cancel_redirect', 'order_id=' . $order_info['order_id'], true);
			$params['cancel_redirect'] = $cancel_redirect_url;
		}

		if ($this->config->get('payment_chip_failed_behavior') == 'fail_order') {
			$failure_redirect_url = $this->url->link('extension/chip/payment/chip.failure_redirect', 'order_id=' . $order_info['order_id'], true);
			$params['failure_redirect'] = $failure_redirect_url;
		}

		$payment_method_whitelist = $this->config->get('payment_chip_payment_method_whitelist');
		if (!empty($payment_method_whitelist)) {
			$this->model_extension_chip_payment_chip->setKeys($this->config->get('payment_chip_secret_key'), $this->config->get('payment_chip_brand_id'));
			$params['payment_method_whitelist'] = $this->model_extension_chip_payment_chip->resolve_payment_method_whitelist(
				$payment_method_whitelist,
				'MYR',
				round($total_override * 100)
			);
		}

		/*
		 * Subscription cart: ask CHIP for a recurring token, card only.
		 *
		 * Deliberately overrides the merchant whitelist above - CHIP issues
		 * recurring tokens for card payments only, and leaving a non-card
		 * method in the list would let the customer pick a method that cannot
		 * be charged on a cycle later.
		 */
		foreach ($this->model_extension_chip_payment_chip->recurringPurchaseParams() as $recurring_key => $recurring_value) {
			$params[$recurring_key] = $recurring_value;
		}

		foreach ($products as $product) {
			$product_price = $this->currency->convert($product['price'], $this->config->get('config_currency'), 'MYR');

			$params['purchase']['products'][] = array(
				'name' => substr($product['name'], 0, 256),
				'quantity' => $product['quantity'],
				'price' => round($product_price * 100),
				'category' => $product['product_id']
			);
		}

		if (!empty($order_info['comment'])) {
			$params['purchase']['notes'] = substr($order_info['comment'], 0, 10000);
		}

		if (!empty($order_info['email'])) {
			$params['client']['email'] = $order_info['email'];
		}

		if (!empty($order_info['telephone'])) {
			$params['client']['phone'] = $order_info['telephone'];
		}

		$params_client_full_name = array();
		if ($order_info['payment_firstname']) {
			$params_client_full_name[] = $order_info['payment_firstname'];
		}

		if ($order_info['payment_lastname']) {
			$params_client_full_name[] = ' ' . $order_info['payment_lastname'];
		}

		if (!empty(trim(implode($params_client_full_name)))){
			$params['client']['full_name'] = substr(implode($params_client_full_name), 0, 30);
		}

		/* Start of payment information */

		$params_client_street_address = array();
		if (!empty($order_info['payment_address_1'])) {
			$params_client_street_address[] = $order_info['payment_address_1'];
		}

		if (!empty($order_info['payment_address_2'])) {
			$params_client_street_address[] = $order_info['payment_address_2'];
		}

		if (!empty($params_client_street_address)){
			$params['client']['street_address'] = substr(implode($params_client_street_address), 0, 128);
		}

		if (!empty($order_info['payment_postcode'])) {
			$params['client']['zip_code'] = substr($order_info['payment_postcode'], 0, 32);
		}

		if (!empty($order_info['payment_city'])) {
			$params['client']['city'] = substr($order_info['payment_city'], 0, 128);
		}

		if (!empty($order_info['payment_iso_code_2'])) {
			$params['client']['country'] = $order_info['payment_iso_code_2'];
		}

		/* End of payment information */
		/* Start of shipping information */

		$params_client_shipping_street_address = array();
		if (!empty($order_info['shipping_address_1'])) {
			$params_client_shipping_street_address[] = $order_info['shipping_address_1'];
		}

		if (!empty($order_info['shipping_address_2'])) {
			$params_client_shipping_street_address[] = ' ' . $order_info['shipping_address_2'];
		}

		if (!empty($params_client_shipping_street_address)) {
			$params['client']['shipping_street_address'] = substr(implode($params_client_shipping_street_address), 0, 128);
		}

		if (!empty($order_info['shipping_postcode'])) {
			$params['client']['shipping_zip_code'] = substr($order_info['shipping_postcode'], 0, 32);
		}

		if (!empty($order_info['shipping_city'])) {
			$params['client']['shipping_city'] = substr($order_info['shipping_city'], 0, 128);
		}

		if (!empty($order_info['shipping_iso_code_2'])) {
			$params['client']['shipping_country'] = $order_info['shipping_iso_code_2'];
		}

		/* End of shipping information */

		$this->model_extension_chip_payment_chip->setKeys($this->config->get('payment_chip_secret_key'), 'brand-id');

		$purchase = $this->model_extension_chip_payment_chip->createPurchase($params);

		if ( !is_array($purchase) || !array_key_exists('id', $purchase) ) {
			$json['error'] = print_r($purchase, true);

			if ($this->config->get('payment_chip_debug')) {
				$this->log->write('CHIP API /purchase/ failed for order #' . $this->session->data['order_id'] . '. Response Body: ' . json_encode($purchase));
			}

			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		// Save to chip_report table
		$customer_id = $order_info['customer_id'];
		$chip_id = $purchase['id'];
		$order_id = $order_info['order_id'];
		$status = isset($purchase['status']) ? $purchase['status'] : 'pending';
		$amount = $params['purchase']['total_override'] / 100;
		$environment_type = isset($purchase['is_test']) && $purchase['is_test'] ? 'staging' : 'production';

		$this->model_extension_chip_payment_chip->addReport(array(
			'customer_id' => $customer_id,
			'chip_id' => $chip_id,
			'order_id' => $order_id,
			'status' => $status,
			'amount' => $amount,
			'environment_type' => $environment_type
		));

		// Persist any subscription plan before the customer leaves for CHIP.
		// The cart is gone by the time the callback fires.
		$this->saveSubscriptionPlan((int)$this->session->data['order_id']);

		// Charge the stored token (validated before the purchase was created).
		$charge_response = $this->model_extension_chip_payment_chip->chargeToken($chip_id, $token_data['token_id']);

		$json['redirect'] = $purchase['checkout_url'];

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	public function success_callback() {
		$this->load->model('checkout/order');
		$this->load->model('extension/chip/payment/chip');
		$this->language->load('extension/chip/payment/chip');

		$public_key = $this->config->get('payment_chip_general_public_key');

		if (!isset($this->request->server['HTTP_X_SIGNATURE'])) {
			exit('No HTTP_X_SIGNATURE detected');
		}

		$HTTP_X_SIGNATURE = $this->request->server['HTTP_X_SIGNATURE'];

		$purchase_json = file_get_contents('php://input');

		if (openssl_verify( $purchase_json,  base64_decode($HTTP_X_SIGNATURE), $public_key, 'sha256WithRSAEncryption' ) != 1) {
			$this->rejectCallback();
		}

		$purchase = json_decode($purchase_json, true);

		if (!is_array($purchase)) {
			$this->rejectCallback();
		}

		/*
		 * X-Signature only proves CHIP signed the body. CHIP signs success
		 * callbacks with one company-wide key pair, so a paid purchase made
		 * under another brand would still verify with this store's public key.
		 * Bind the payload to this store's brand and to the order named by the
		 * callback URL before anything is written.
		 */
		$payload_brand = isset($purchase['brand_id']) && is_scalar($purchase['brand_id']) ? strtolower(trim((string)$purchase['brand_id'])) : '';
		$store_brand   = strtolower(trim((string)$this->config->get('payment_chip_brand_id')));

		if ($payload_brand === '' || $store_brand === '' || $payload_brand !== $store_brand) {
			$this->rejectCallback();
		}

		$reference = isset($purchase['reference']) && is_scalar($purchase['reference']) ? (string)$purchase['reference'] : '';

		if ($reference === '' || !preg_match('/^[0-9]+$/D', $reference)) {
			$this->rejectCallback();
		}

		$order_id = (int)$reference;

		$callback_order_id = null;

		if (isset($this->request->get['order_id'])) {
			$raw_callback_order_id = $this->request->get['order_id'];

			if (!is_scalar($raw_callback_order_id) || !preg_match('/^[1-9][0-9]*$/D', (string)$raw_callback_order_id)) {
				$this->rejectCallback();
			}

			$callback_order_id = (int)$raw_callback_order_id;
		}

		if ($callback_order_id !== null && $callback_order_id !== $order_id) {
			$this->rejectCallback();
		}

		if (!isset($purchase['status']) || $purchase['status'] != 'paid') {
			exit;
		}

		$purchase_id = isset($purchase['id']) && is_scalar($purchase['id']) ? (string)$purchase['id'] : '';

		if ($purchase_id === '') {
			$this->rejectCallback();
		}

		/*
		 * Serialize every state transition on the order, not the purchase:
		 * retries and subscription recovery can record several purchases
		 * against one order, and the status change applies to the whole order.
		 * If the lock cannot be acquired, leave the order untouched and let
		 * CHIP retry the callback.
		 */
		if (!$this->acquireOrderLock($order_id)) {
			if (!headers_sent()) {
				header('HTTP/1.1 503 Service Unavailable', true, 503);
			}

			exit;
		}

		$order_info = $this->model_checkout_order->getOrder($order_id);

		if (!$order_info) {
			$this->releaseOrderLock($order_id);
			exit;
		}

		if ($order_info['order_status_id'] != $this->config->get('payment_chip_paid_order_status_id')) {
			$this->model_checkout_order->addHistory($order_id, $this->config->get('payment_chip_paid_order_status_id'), $this->language->get('payment_successful') . ' ' . $purchase_id, true);
			$this->model_checkout_order->addHistory($order_id, $this->config->get('payment_chip_paid_order_status_id'), $this->language->get('payment_method') . strtoupper($purchase['transaction_data']['payment_method'] ?? ''));

			if (!empty($purchase['is_test'])) {
				$this->model_checkout_order->addHistory($order_id, $this->config->get('payment_chip_paid_order_status_id'), $this->language->get('test_mode_disclaimer'));
			}
		}

		// Update chip_report status to paid
		$this->model_extension_chip_payment_chip->updateReportStatus($purchase_id, 'paid');

		// Save token if is_recurring_token is true
		if (isset($purchase['is_recurring_token']) && $purchase['is_recurring_token'] === true) {
			$this->saveToken($purchase, $order_info['customer_id']);
		}

		// Attach the recurring token so the renewal cron can charge it.
		$this->attachSubscriptionToken($purchase, $order_info, $this->model_extension_chip_payment_chip);

		$this->releaseOrderLock($order_id);

		exit;
	}

	public function success_redirect() {
		$this->language->load('extension/chip/payment/chip');

		// Get order_id from request parameter
		if (!isset($this->request->get['order_id'])) {
			exit($this->language->get('invalid_redirect'));
		}

		$order_id = (int)$this->request->get['order_id'];

		// Load model and get report data
		$this->load->model('extension/chip/payment/chip');
		$report = $this->model_extension_chip_payment_chip->getReportByOrderId($order_id);

		if (!$report) {
			exit($this->language->get('invalid_redirect'));
		}

		$purchase_id = $report['chip_id'];

		$this->load->model('checkout/order');
		$this->load->model('extension/chip/payment/chip');

		$this->model_extension_chip_payment_chip->setKeys($this->config->get('payment_chip_secret_key'), '');
		$purchase = $this->model_extension_chip_payment_chip->getPurchase($purchase_id);

		if ( !is_array($purchase) || !array_key_exists('id', $purchase) || (string)($purchase['reference'] ?? '') !== (string)$order_id ) {
			if ($this->config->get('payment_chip_debug')) {
				$this->log->write('CHIP API /purchase/'.$purchase_id. '/ failed for order #' . $order_id . '. Response Body: ' . json_encode($purchase));
			}

			$this->response->redirect($this->url->link('checkout/failure'));
			return;
		}

		if (($purchase['status'] ?? '') != 'paid') {
			$this->response->redirect($this->url->link('checkout/failure'));
			return;
		}

		if (!$this->acquireOrderLock($order_id)) {
			$this->response->redirect($this->url->link('checkout/failure'));
			return;
		}

		$order_info = $this->model_checkout_order->getOrder($order_id);

		if (!$order_info) {
			$this->releaseOrderLock($order_id);
			$this->response->redirect($this->url->link('checkout/failure'));
			return;
		}

		if ($order_info['order_status_id'] != $this->config->get('payment_chip_paid_order_status_id')) {
			$this->model_checkout_order->addHistory($order_id, $this->config->get('payment_chip_paid_order_status_id'), $this->language->get('payment_successful') .' '. $purchase_id, true);
			$this->model_checkout_order->addHistory($order_id, $this->config->get('payment_chip_paid_order_status_id'), $this->language->get('payment_method') . strtoupper($purchase['transaction_data']['payment_method'] ?? ''));

			if (!empty($purchase['is_test'])) {
				$this->model_checkout_order->addHistory($order_id, $this->config->get('payment_chip_paid_order_status_id'), $this->language->get('test_mode_disclaimer'));
			}
		}

		// Update chip_report status to paid
		$this->model_extension_chip_payment_chip->updateReportStatus($purchase_id, 'paid');

		// Save token if is_recurring_token is true
		if (isset($purchase['is_recurring_token']) && $purchase['is_recurring_token'] === true) {
			$this->saveToken($purchase, $order_info['customer_id']);
		}

		// Attach the recurring token so the renewal cron can charge it.
		$this->attachSubscriptionToken($purchase, $order_info, $this->model_extension_chip_payment_chip);

		$this->releaseOrderLock($order_id);

		$this->response->redirect($this->url->link('checkout/success'));
	}

	public function cancel_redirect() {
		$this->applyUnpaidRedirect(
			'payment_canceled',
			'payment_chip_canceled_order_status_id',
			'canceled'
		);
	}

	public function failure_redirect() {
		$this->applyUnpaidRedirect(
			'payment_failed',
			'payment_chip_failed_order_status_id',
			'failed'
		);
	}

	/**
	 * Apply a canceled/failed status after a browser redirect back from CHIP.
	 *
	 * Both redirect handlers share the same session, report, lock, and
	 * gateway-state guards; only the status, language key, and report status
	 * differ.
	 */
	private function applyUnpaidRedirect(string $language_key, string $status_config_key, string $report_status): void {
		$this->load->language('extension/chip/payment/chip');

		// Get order_id from request parameter
		if (!isset($this->request->get['order_id'])) {
			exit($this->language->get('invalid_redirect'));
		}

		$order_id = (int)$this->request->get['order_id'];

		/*
		 * A cancel/failure redirect is a browser return, not a signed gateway
		 * message. Only the checkout session that placed this order may apply
		 * the merchant's cancel/fail behaviour to it.
		 */
		if (!isset($this->session->data['order_id']) || (int)$this->session->data['order_id'] !== $order_id) {
			exit($this->language->get('invalid_redirect'));
		}

		// Load model and get report data
		$this->load->model('extension/chip/payment/chip');
		$this->load->model('checkout/order');

		/*
		 * Share the per-order lock used by the paid callback and success
		 * redirect. If it cannot be acquired, leave the order unchanged.
		 */
		if (!$this->acquireOrderLock($order_id)) {
			exit($this->language->get('invalid_redirect'));
		}

		$reports = $this->model_extension_chip_payment_chip->getReportsByOrderId($order_id);

		if (!$reports) {
			$this->releaseOrderLock($order_id);
			exit($this->language->get('invalid_redirect'));
		}

		$order_info = $this->model_checkout_order->getOrder($order_id);

		if (!$order_info || $this->isProtectedLocalOrderStatus((int)$order_info['order_status_id'])) {
			$this->releaseOrderLock($order_id);
			exit($this->language->get('invalid_redirect'));
		}

		/*
		 * Re-read every purchase recorded for this order under the lock.
		 * A retried checkout or subscription recovery can leave an earlier
		 * purchase paid while the newest one is still pending, so all of them
		 * must be confirmed unpaid before the whole order is canceled/failed.
		 */
		$this->model_extension_chip_payment_chip->setKeys($this->config->get('payment_chip_secret_key'), '');

		foreach ($reports as $report) {
			$purchase_id = isset($report['chip_id']) ? trim((string)$report['chip_id']) : '';

			if ($purchase_id === '') {
				$this->releaseOrderLock($order_id);
				exit($this->language->get('invalid_redirect'));
			}

			$purchase = $this->model_extension_chip_payment_chip->getPurchase($purchase_id);

			$purchase_status = (is_array($purchase) && isset($purchase['status']) && is_scalar($purchase['status']))
				? strtolower(trim((string)$purchase['status']))
				: '';

			if (!is_array($purchase)
				|| !array_key_exists('id', $purchase)
				|| (string)($purchase['reference'] ?? '') !== (string)$order_id
				|| $purchase_status === ''
				|| !in_array($purchase_status, self::UNPAID_PURCHASE_STATUSES, true)) {
				$this->releaseOrderLock($order_id);
				exit($this->language->get('invalid_redirect'));
			}
		}

		$latest_report = reset($reports);
		$purchase_id = (string)$latest_report['chip_id'];

		$status_id = $this->config->get($status_config_key);

		if ($order_info['order_status_id'] != $status_id) {
			$this->model_checkout_order->addHistory($order_id, $status_id, $this->language->get($language_key) .' '. $purchase_id, true);
		}

		// Update chip_report status to canceled/failed
		$this->model_extension_chip_payment_chip->updateReportStatus($purchase_id, $report_status);

		$this->releaseOrderLock($order_id);

		$this->response->redirect($this->url->link('checkout/failure'));
	}

	/**
	 * Acquire the lock shared by every handler that changes an order's payment
	 * status. The order - not an individual purchase - is the unit being
	 * changed, and several purchases can point at one order.
	 */
	private function acquireOrderLock(int $order_id): bool {
		$lock = 'payment_chip_order_' . (int)$order_id;

		$acquired = $this->db->query("SELECT GET_LOCK('" . $lock . "', 15) AS acquired");

		return isset($acquired->row['acquired']) && (int)$acquired->row['acquired'] === 1;
	}

	private function releaseOrderLock(int $order_id): void {
		$this->db->query("SELECT RELEASE_LOCK('payment_chip_order_" . (int)$order_id . "');");
	}

	/**
	 * Local order statuses a cancel/failure redirect must never overwrite:
	 * the configured paid status, any Complete status, and the configured
	 * refunded status.
	 */
	private function isProtectedLocalOrderStatus(int $order_status_id): bool {
		$protected = [];

		foreach (['payment_chip_paid_order_status_id', 'payment_chip_refunded_order_status_id'] as $config_key) {
			$status_id = (int)$this->config->get($config_key);

			if ($status_id > 0) {
				$protected[] = $status_id;
			}
		}

		foreach ((array)$this->config->get('config_complete_status') as $complete_status_id) {
			$complete_status_id = (int)$complete_status_id;

			if ($complete_status_id > 0) {
				$protected[] = $complete_status_id;
			}
		}

		return in_array($order_status_id, $protected, true);
	}

	/**
	 * Refuse a callback that failed signature or binding checks with a REAL 401.
	 *
	 * `$this->response->addHeader($this->request->server['SERVER_PROTOCOL']
	 * . '/1.1 401 Unauthorized')` never reached the client: the header was
	 * only QUEUED, and Response::output() is what sends it - the exit()
	 * below returns before that, so a rejected callback answered HTTP 200.
	 * A webhook that answers 200 tells the gateway the delivery succeeded and
	 * stops it retrying.
	 *
	 * The status line is sent directly instead, before the exit. Note the
	 * malformed '/1.1' spelling is NOT the problem here - PHP repairs
	 * "HTTP/1.1/1.1 401 Unauthorized" into a correct 401; measured on this
	 * stack, the queued-then-exit shape is what produced the 200.
	 */
	private function rejectCallback(): void {
		if (!headers_sent()) {
			header('HTTP/1.1 401 Unauthorized', true, 401);
		}

		exit('Unauthorized');
	}

	private function saveToken(array $purchase, int $customer_id): void {
		if (!isset($purchase['transaction_data']['extra'])) {
			return;
		}

		$extra = $purchase['transaction_data']['extra'];

		// Check if required fields exist
		if (!isset($extra['card_type']) || !isset($extra['masked_pan']) || 
				!isset($extra['expiry_month']) || !isset($extra['expiry_year'])) {
			return;
		}

		$token_data = array(
			'customer_id' => $customer_id,
			'token_id' => $purchase['id'],
			'type' => $extra['card_brand'],
			'card_name' => isset($extra['cardholder_name']) ? $extra['cardholder_name'] : '',
			'card_number' => $extra['masked_pan'],
			'card_expire_month' => $extra['expiry_month'],
			'card_expire_year' => $extra['expiry_year']
		);

		$this->model_extension_chip_payment_chip->addToken($token_data);
	}

	/**
	 * Record the subscription plans in the cart before the customer is sent to CHIP.
	 *
	 * The cart is gone by the time the callback fires, so the plan has to be
	 * persisted here. The row starts as `pending` and only becomes `active`
	 * once a recurring token exists - a pending row is never charged.
	 */
	private function saveSubscriptionPlan(int $order_id): void {
		$this->load->model('extension/chip/payment/chip');

		if (!$this->model_extension_chip_payment_chip->cartHasSubscription()) {
			return;
		}

		$this->load->model('checkout/order');

		$order_info = $this->model_checkout_order->getOrder($order_id);

		if (!$order_info) {
			return;
		}

		foreach ($this->cart->getProducts() as $product) {
			if (empty($product['subscription'])) {
				continue;
			}

			$this->saveSubscriptionPlanForProduct($order_info, $product['subscription'], $product);
		}
	}

	/**
	 * Persist one cart line's subscription plan.
	 *
	 * @param array $plan    The cart line's `subscription` array.
	 * @param array $product The cart line.
	 */
	private function saveSubscriptionPlanForProduct(array $order_info, array $plan, array $product): void {
		$duration  = (int)$plan['duration'];
		$trial     = (int)$plan['trial_status'];
		$trial_len = (int)$plan['trial_duration'];

		/*
		 * The first cycle follows the trial schedule when the plan has a trial,
		 * otherwise the normal recurring schedule.
		 */
		if ($trial === 1 && $trial_len > 0) {
			$first_frequency = (string)$plan['trial_frequency'];
			$first_cycle     = (int)$plan['trial_cycle'];
		} else {
			$first_frequency = (string)$plan['frequency'];
			$first_cycle     = (int)$plan['cycle'];
		}

		$next = $this->model_extension_chip_payment_chip->nextCycleDate(date('Y-m-d H:i:s'), $first_frequency, $first_cycle);

		if ($next === null) {
			return;
		}

		$this->model_extension_chip_payment_chip->addSubscription([
			'order_id'            => (int)$order_info['order_id'],
			'order_recurring_id'  => (int)$plan['subscription_plan_id'],
			'customer_id'         => (int)$order_info['customer_id'],
			'customer_email'      => (string)$order_info['email'],
			'chip_token_id'       => 0,
			'recurring_token'     => '',
			'product_name'        => (string)$product['name'],
			'product_quantity'    => (int)$product['quantity'],
			'recurring_frequency' => (string)$plan['frequency'],
			'recurring_cycle'     => (int)$plan['cycle'],
			'recurring_duration'  => $duration,
			'recurring_price'     => (float)$plan['price'],
			'trial_price'         => (float)$plan['trial_price'],
			'trial_cycle'         => (int)$plan['trial_cycle'],
			'trial_frequency'     => (string)$plan['trial_frequency'],
			'trial_duration'      => $trial_len,
			'remaining'           => $duration,
			'trial_remaining'     => ($trial === 1 ? $trial_len : 0),
			'status'              => 'pending',
			'date_next'           => $next,
			'date_last_charge'    => '0000-00-00 00:00:00',
			'retry_count'         => 0
		]);
	}

	/**
	 * The next charge date for a subscription that is being re-armed.
	 *
	 * Mirrors the cron's own step choice: while trial cycles remain the plan
	 * advances by the trial schedule, otherwise by the recurring one. Computing
	 * this anywhere else would let the two drift, and a plan that re-arms onto
	 * the wrong cadence bills the customer on a schedule they never agreed to.
	 *
	 * @param array $subscription chip_subscription row.
	 * @param mixed $model        Loaded CHIP payment model. Required: PHP cannot
	 *                           see a caller's variable inside a helper, so the
	 *                           model must be threaded in explicitly.
	 *
	 * @return string Date, or '' when the schedule is unusable.
	 */
	private function rearmDate($subscription, $model) {
		if ((int)$subscription['trial_remaining'] > 0) {
			$frequency = (string)$subscription['trial_frequency'];
			$cycle     = (int)$subscription['trial_cycle'];
		} else {
			$frequency = (string)$subscription['recurring_frequency'];
			$cycle     = (int)$subscription['recurring_cycle'];
		}

		$next = $model->nextCycleDate(date('Y-m-d H:i:s'), $frequency, $cycle);

		return ($next === null) ? '' : $next;
	}

	/**
	 * Attach the recurring token once a recurring purchase is paid.
	 *
	 * The token is the purchase id. Until this runs the subscription stays
	 * `pending` and the cron ignores it, so a plan that never completed payment
	 * can never be charged.
	 *
	 * @param array $purchase   Paid CHIP purchase.
	 * @param array $order_info Order row.
	 * @param mixed $model      Loaded CHIP payment model.
	 */
	private function attachSubscriptionToken(array $purchase, array $order_info, $model): void {
		if (!isset($purchase['is_recurring_token']) || $purchase['is_recurring_token'] !== true) {
			return;
		}

		$subscriptions = $model->getSubscriptionsByOrderId((int)$order_info['order_id']);

		if (!$subscriptions) {
			return;
		}

		foreach ($subscriptions as $subscription) {
			/*
			 * Re-arm a suspended row in the same call.
			 *
			 * Suspension zeroes date_next and leaves the retry ladder spent, so
			 * activating without restoring the schedule leaves a row that
			 * getDueSubscriptions() can never select again - the subscription
			 * reads as active and is never billed.
			 *
			 * A `pending` row is a plan that has never been paid; its schedule
			 * was just written by the checkout, so it is left alone.
			 */
			$rearm = ($subscription['status'] === 'suspended')
				? $this->rearmDate($subscription, $model)
				: '';

			$model->activateSubscription(
				(int)$subscription['chip_subscription_id'],
				(string)$purchase['id'],
				$model->findTokenIdByPurchase((string)$purchase['id']),
				$rearm
			);
		}
	}
}