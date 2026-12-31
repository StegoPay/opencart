<?php
namespace Opencart\Catalog\Model\Extension\Stegopay\Payment;

/**
 * Offers the payment method at checkout when it is set up for the active mode.
 *
 * @license GPL-3.0-or-later
 */
class Stegopay extends \Opencart\System\Engine\Model {
	public function getMethods(array $address = []): array {
		$this->load->language('extension/stegopay/payment/stegopay');

		$test = (bool)$this->config->get('payment_stegopay_test_mode');
		$ready = trim((string)$this->config->get($test ? 'payment_stegopay_test_api_key' : 'payment_stegopay_live_api_key')) !== ''
			&& trim((string)$this->config->get($test ? 'payment_stegopay_test_webhook_secret' : 'payment_stegopay_live_webhook_secret')) !== '';

		if (!$ready || !$this->config->get('payment_stegopay_status') || $this->cart->hasSubscription()) {
			$status = false;
		} elseif (!$this->config->get('payment_stegopay_geo_zone_id') || !$this->config->get('config_checkout_payment_address')) {
			$status = true;
		} else {
			$this->load->model('localisation/geo_zone');
			$status = (bool)$this->model_localisation_geo_zone->getGeoZone((int)$this->config->get('payment_stegopay_geo_zone_id'), (int)($address['country_id'] ?? 0), (int)($address['zone_id'] ?? 0));
		}

		if (!$status) {
			return [];
		}
		$title = trim((string)$this->config->get('payment_stegopay_title')) ?: $this->language->get('heading_title');
		return [
			'code'       => 'stegopay',
			'name'       => $title,
			'option'     => ['stegopay' => ['code' => 'stegopay.stegopay', 'name' => $title]],
			'sort_order' => $this->config->get('payment_stegopay_sort_order')
		];
	}
}
