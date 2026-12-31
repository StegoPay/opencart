<?php
namespace Opencart\Catalog\Controller\Extension\Stegopay\Payment;

require_once DIR_EXTENSION . 'stegopay/system/library/stegopay/Money.php';
require_once DIR_EXTENSION . 'stegopay/system/library/stegopay/Client.php';
require_once DIR_EXTENSION . 'stegopay/system/library/stegopay/Store.php';
require_once DIR_EXTENSION . 'stegopay/system/library/stegopay/Logic.php';
require_once DIR_EXTENSION . 'stegopay/system/library/stegopay/OpenCartStore.php';

use StegoPay\OpenCart\Client;
use StegoPay\OpenCart\Logic;
use StegoPay\OpenCart\OpenCartStore;

/**
 * Checkout button, the redirect to the hosted checkout, and StegoPay's signed webhooks
 * (index.php?route=extension/stegopay/payment/stegopay.callback).
 *
 * @license GPL-3.0-or-later
 */
class Stegopay extends \Opencart\System\Engine\Controller {
	/** The confirm button under the order summary. */
	public function index(): string {
		$this->load->language('extension/stegopay/payment/stegopay');
		$data['description'] = (string)$this->config->get('payment_stegopay_description');
		$data['language'] = $this->config->get('config_language');
		return $this->load->view('extension/stegopay/payment/stegopay', $data);
	}

	/** Confirm button: start (or reuse) the order's crypto payment and send the customer there. */
	public function confirm(): void {
		$this->load->language('extension/stegopay/payment/stegopay');
		$this->load->model('checkout/order');
		$json = [];

		$order_id = (int)($this->session->data['order_id'] ?? 0);
		if (!$order_id || !$this->model_checkout_order->getOrder($order_id)) {
			$json['error'] = $this->language->get('error_order');
		} elseif (($this->session->data['payment_method']['code'] ?? '') !== 'stegopay.stegopay') {
			$json['error'] = $this->language->get('error_payment_method');
		}

		if (!$json) {
			$lang = 'language=' . $this->config->get('config_language');
			$s = Logic::settings(self::options($this->config));
			try {
				$json['redirect'] = Logic::startPayment($order_id, [
					'success' => $this->url->link('checkout/success', $lang, true),
					'cancel'  => $this->url->link('checkout/checkout', $lang, true),
				], $s, new Client($s['api'], $s['key']), $this->store(), time());
			} catch (\RuntimeException $e) {
				$json['error'] = $e->getMessage();
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/** StegoPay's webhooks. Answers 2xx once handled; anything else is retried by StegoPay. */
	public function callback(): void {
		$this->load->model('checkout/order');
		$raw = (string)file_get_contents('php://input');
		$ts = isset($this->request->server['HTTP_X_STEGO_TIMESTAMP']) ? (string)$this->request->server['HTTP_X_STEGO_TIMESTAMP'] : null;
		$sig = isset($this->request->server['HTTP_X_STEGO_SIGNATURE']) ? (string)$this->request->server['HTTP_X_STEGO_SIGNATURE'] : null;
		$now = time();
		$s = Logic::webhookMode(self::options($this->config), $raw, $ts, $sig, $now);
		if ($s === null) {
			[$code, $text] = [401, 'bad signature'];
		} else {
			[$code, $text] = Logic::webhook($raw, $ts, $sig, $s, new Client($s['api'], $s['key']), $this->store(), $now);
		}
		http_response_code($code);
		$this->response->addHeader('Content-Type: text/plain; charset=utf-8');
		$this->response->addHeader('Cache-Control: no-store');
		$this->response->setOutput($text);
	}

	/** The extension's settings, named as the shared logic expects them. */
	public static function options($config): array {
		$o = [];
		foreach (['live_api_key', 'live_webhook_secret', 'test_mode', 'test_api_key', 'test_webhook_secret', 'accept_late', 'api_base'] as $k) {
			$o[$k] = (string)$config->get('payment_stegopay_' . $k);
		}
		return $o;
	}

	private function store(): OpenCartStore {
		return new OpenCartStore($this->db, DB_PREFIX, $this->config, $this->cache, $this->model_checkout_order, new \Opencart\System\Library\Log('stegopay.log'));
	}
}
