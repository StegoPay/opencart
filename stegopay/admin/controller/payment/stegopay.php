<?php
namespace Opencart\Admin\Controller\Extension\Stegopay\Payment;

require_once DIR_EXTENSION . 'stegopay/system/library/stegopay/Money.php';
require_once DIR_EXTENSION . 'stegopay/system/library/stegopay/Client.php';
require_once DIR_EXTENSION . 'stegopay/system/library/stegopay/Store.php';
require_once DIR_EXTENSION . 'stegopay/system/library/stegopay/Logic.php';
require_once DIR_EXTENSION . 'stegopay/system/library/stegopay/OpenCartStore.php';

use StegoPay\OpenCart\OpenCartStore;

/**
 * Settings page, install and uninstall.
 *
 * @license GPL-3.0-or-later
 */
class Stegopay extends \Opencart\System\Engine\Controller {
	const SECRETS = ['payment_stegopay_live_api_key', 'payment_stegopay_live_webhook_secret', 'payment_stegopay_test_api_key', 'payment_stegopay_test_webhook_secret'];
	/** Not on the form: kept on every save. (api_base is only for local tests.) */
	const KEEP = ['payment_stegopay_api_base'];

	public function index(): void {
		$this->load->language('extension/stegopay/payment/stegopay');
		$this->document->setTitle($this->language->get('heading_title'));
		$token = 'user_token=' . $this->session->data['user_token'];

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
			['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=payment')],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link('extension/stegopay/payment/stegopay', $token)],
		];
		$data['save'] = $this->url->link('extension/stegopay/payment/stegopay.save', $token);
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=payment');
		$data['webhook_url'] = HTTP_CATALOG . 'index.php?route=extension/stegopay/payment/stegopay.callback';

		foreach (['title', 'description', 'test_mode', 'accept_late', 'powered_by', 'paid_status_id', 'review_status_id', 'geo_zone_id', 'status', 'sort_order'] as $k) {
			$data['payment_stegopay_' . $k] = $this->config->get('payment_stegopay_' . $k);
		}
		$data['payment_stegopay_powered_by'] = $data['payment_stegopay_powered_by'] ?? '1';   // on until switched off
		foreach (self::SECRETS as $k) {
			$data['saved_' . substr($k, 17)] = (string)$this->config->get($k) !== '';
		}

		$this->load->model('localisation/order_status');
		$data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();
		$this->load->model('localisation/geo_zone');
		$data['geo_zones'] = $this->model_localisation_geo_zone->getGeoZones();

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');
		$this->response->setOutput($this->load->view('extension/stegopay/payment/stegopay', $data));
	}

	public function save(): void {
		$this->load->language('extension/stegopay/payment/stegopay');
		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/stegopay/payment/stegopay')) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}
		$post = $this->request->post;
		if (!(int)($post['payment_stegopay_paid_status_id'] ?? 0)) {
			$json['error']['paid-status'] = $this->language->get('error_paid_status');
		}

		if (!$json) {
			$this->load->model('setting/setting');
			$current = $this->model_setting_setting->getSetting('payment_stegopay');
			$data = [];
			foreach (['title', 'description', 'test_mode', 'accept_late', 'powered_by', 'paid_status_id', 'review_status_id', 'geo_zone_id', 'status', 'sort_order'] as $k) {
				$data['payment_stegopay_' . $k] = trim((string)($post['payment_stegopay_' . $k] ?? ''));
			}
			if ($data['payment_stegopay_title'] === '') {
				$data['payment_stegopay_title'] = 'Cryptocurrency';
			}
			foreach (self::SECRETS as $k) {
				$v = trim((string)($post[$k] ?? ''));
				// password boxes come back empty: keep what's saved
				$data[$k] = $v !== '' ? $v : (string)($current[$k] ?? '');
			}
			foreach (self::KEEP as $k) {
				$data[$k] = (string)($current[$k] ?? '');
			}
			$this->model_setting_setting->editSetting('payment_stegopay', $data);
			$json['success'] = $this->language->get('text_success');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/** Called by Extensions > Payments > Install: tables, a "check needed" order status, defaults. */
	public function install(): void {
		foreach (OpenCartStore::schema(DB_PREFIX) as $sql) {
			$this->db->query($sql);
		}
		$this->load->model('setting/setting');
		$current = $this->model_setting_setting->getSetting('payment_stegopay');

		// kept apart from the payment_stegopay settings, which OpenCart deletes on uninstall: orders paid after a
		// reinstall must still match their key
		if (!$this->model_setting_setting->getValue('stegopay_internal_store_key')) {
			$this->model_setting_setting->editSetting('stegopay_internal', ['stegopay_internal_store_key' => bin2hex(random_bytes(32))]);
		}

		$review = (int)($current['payment_stegopay_review_status_id'] ?? 0);
		if (!$review) {
			$found = $this->db->query("SELECT `order_status_id` FROM `" . DB_PREFIX . "order_status` WHERE `name` = 'Crypto payment: check needed' ORDER BY `order_status_id` LIMIT 1");
			$review = (int)($found->row['order_status_id'] ?? 0);
		}
		if (!$review) {
			$this->load->model('localisation/language');
			$this->load->model('localisation/order_status');
			$names = [];
			foreach ($this->model_localisation_language->getLanguages() as $language) {
				$names[(int)$language['language_id']] = ['name' => 'Crypto payment: check needed'];
			}
			$review = (int)$this->model_localisation_order_status->addOrderStatus(['order_status' => $names]);
		}

		$this->model_setting_setting->editSetting('payment_stegopay', $current + [
			'payment_stegopay_title'            => 'Cryptocurrency',
			'payment_stegopay_description'      => 'Pay with USDT, USDC, Bitcoin and other coins.',
			'payment_stegopay_test_mode'        => '0',
			'payment_stegopay_accept_late'      => '1',
			'payment_stegopay_powered_by'       => '1',
			'payment_stegopay_paid_status_id'   => '2',
			'payment_stegopay_review_status_id' => (string)$review,
			'payment_stegopay_status'           => '0',
		]);
	}

	/** Keeps the tables, the order status and the settings: past orders still point at them. */
	public function uninstall(): void {
	}
}
