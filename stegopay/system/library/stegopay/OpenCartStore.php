<?php
/**
 * The Store interface on top of OpenCart 4. Orders are changed only through OpenCart's own checkout order model
 * (addHistory, editTransactionId), so stock, coupons, fraud checks and the customer's emails work as for any
 * other payment method.
 *
 * Unpaid crypto orders stay at order status 0 ("missing order") until paid, the way OpenCart's checkout expects a
 * redirect payment to work: the customer can go back, change the cart or pick another method, and the same order is
 * reused.
 *
 * @license GPL-3.0-or-later
 */

namespace StegoPay\OpenCart;

final class OpenCartStore implements Store
{
    const RATES = 'https://api.frankfurter.dev/v1/latest';   // European Central Bank reference rates, daily
    const RATE_TTL = 3600;

    /** @var object OpenCart's DB (query, escape, countAffected) */
    private $db;
    /** @var string table prefix */
    private $prefix;
    /** @var object OpenCart's Config (get) */
    private $config;
    /** @var object OpenCart's Cache (get, set) */
    private $cache;
    /** @var object catalog/model/checkout/order (getOrder, addHistory, editTransactionId) */
    private $orders;
    /** @var object a Log (write) */
    private $logger;
    /** @var callable fn(string $url): ?string */
    private $http;
    /** @var callable fn(): int */
    private $clock;

    public function __construct($db, string $prefix, $config, $cache, $orders, $logger, ?callable $http = null, ?callable $clock = null)
    {
        $this->db = $db;
        $this->prefix = $prefix;
        $this->config = $config;
        $this->cache = $cache;
        $this->orders = $orders;
        $this->logger = $logger;
        $this->http = $http ?: [self::class, 'httpGet'];
        $this->clock = $clock ?: 'time';
    }

    /** The extension's two tables (MySQL). */
    public static function schema(string $prefix): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS `{$prefix}stegopay_payment` (
                `stegopay_payment_id` INTEGER PRIMARY KEY AUTO_INCREMENT,
                `payment_id` VARCHAR(64) NOT NULL UNIQUE,
                `order_id` INT NOT NULL,
                `amount_usd` VARCHAR(32) NOT NULL,
                `amount` VARCHAR(32) NOT NULL,
                `currency` VARCHAR(3) NOT NULL,
                `created_at` INT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$prefix}stegopay_claim` (
                `payment_id` VARCHAR(64) NOT NULL PRIMARY KEY,
                `created_at` INT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];
    }

    /** Order key sent with the payment: ties it to this shop, so a sibling shop on the same account can't complete our order. */
    public function orderKey(int $orderId): string
    {
        $secret = (string) $this->config->get('stegopay_internal_store_key');
        if ($secret === '') {
            throw new \RuntimeException('store key missing: reinstall the extension');
        }
        return substr(hash_hmac('sha256', 'order:' . $orderId, $secret), 0, 32);
    }

    private function paidStatus(): int
    {
        return (int) $this->config->get('payment_stegopay_paid_status_id');
    }

    private function reviewStatus(): int
    {
        return (int) $this->config->get('payment_stegopay_review_status_id');
    }

    // ------------------------------------------------------------------ Store

    public function order(int $id): ?array
    {
        $o = $id > 0 ? $this->orders->getOrder($id) : [];
        if (!$o || empty($o['order_id'])) {
            return null;
        }
        $status = (int) $o['order_status_id'];
        // the total in the order's currency, as the customer saw it
        $total = Money::round(bcmul(Money::norm((string) $o['total'], 4), Money::norm((string) $o['currency_value'], 8), 12), 2);
        $paid = array_map('intval', array_merge([$this->paidStatus()], (array) $this->config->get('config_complete_status')));
        return [
            'id' => (int) $o['order_id'],
            'key' => $this->orderKey((int) $o['order_id']),
            'total' => $total,
            'currency' => (string) $o['currency_code'],
            'needs_payment' => $status === 0 || $status === $this->reviewStatus(),
            'paid' => $status !== 0 && in_array($status, $paid, true),
            'status' => $status === 0 ? 'not confirmed' : (string) ($o['order_status'] ?? ('status ' . $status)),
        ];
    }

    public function usdRate(string $currency): ?string
    {
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            return null;
        }
        $key = 'stegopay.usd.' . strtolower($currency);
        $cached = $this->cache->get($key);
        $now = (int) call_user_func($this->clock);
        if (is_array($cached) && isset($cached['rate'], $cached['at']) && $now - (int) $cached['at'] < self::RATE_TTL
            && preg_match('/^\d+(\.\d+)?$/', (string) $cached['rate'])) {
            return (string) $cached['rate'];
        }
        $body = call_user_func($this->http, self::RATES . '?base=' . $currency . '&symbols=USD');
        $j = is_string($body) ? json_decode($body, true) : null;
        $usd = $j['rates']['USD'] ?? null;
        if (!is_numeric($usd) || (float) $usd <= 0) {
            $this->log('error', 'exchange rate lookup failed for ' . $currency);
            return null;
        }
        $rate = rtrim(rtrim(sprintf('%.8F', (float) $usd), '0'), '.');
        $this->cache->set($key, ['rate' => $rate, 'at' => $now], self::RATE_TTL);
        return $rate;
    }

    public function lastPayment(int $orderId): ?array
    {
        $q = $this->db->query('SELECT `payment_id`, `amount_usd`, `amount`, `currency`, `created_at` FROM `' . $this->prefix
            . 'stegopay_payment` WHERE `order_id` = ' . (int) $orderId . ' ORDER BY `stegopay_payment_id` DESC LIMIT 1');
        if (empty($q->row['payment_id'])) {
            return null;
        }
        $row = $q->row;
        $row['created_at'] = (int) $row['created_at'];
        return $row;
    }

    public function savePayment(int $orderId, string $paymentId, string $amountUsd, string $amount, string $currency, int $now): void
    {
        $e = function ($v) { return "'" . $this->db->escape($v) . "'"; };
        $this->db->query('INSERT INTO `' . $this->prefix . 'stegopay_payment` (`payment_id`, `order_id`, `amount_usd`, `amount`, `currency`, `created_at`) VALUES ('
            . $e($paymentId) . ', ' . (int) $orderId . ', ' . $e($amountUsd) . ', ' . $e($amount) . ', ' . $e($currency) . ', ' . (int) $now . ')');
    }

    /** The extension's settings, named as the shared logic expects them. */
    public static function options($config): array
    {
        $o = [];
        foreach (['live_api_key', 'live_webhook_secret', 'test_mode', 'test_api_key', 'test_webhook_secret', 'accept_late', 'api_base'] as $k) {
            $o[$k] = (string) $config->get('payment_stegopay_' . $k);
        }
        // missing on installs saved before the setting existed: left out, so the line shows (its default)
        $p = $config->get('payment_stegopay_powered_by');
        if ($p !== null && $p !== '') {
            $o['powered_by'] = (string) $p;
        }
        return $o;
    }

    public function claim(string $paymentId): bool
    {
        // one row per payment id (primary key): of two webhooks at once, only one inserts it
        $this->db->query('INSERT IGNORE INTO `' . $this->prefix . "stegopay_claim` (`payment_id`, `created_at`) VALUES ('"
            . $this->db->escape($paymentId) . "', " . (int) call_user_func($this->clock) . ')');
        return (int) $this->db->countAffected() === 1;
    }

    public function unclaim(string $paymentId): void
    {
        $this->db->query('DELETE FROM `' . $this->prefix . "stegopay_claim` WHERE `payment_id` = '" . $this->db->escape($paymentId) . "'");
    }

    public function complete(int $orderId, string $paymentId, string $note): void
    {
        if (!$this->orders->getOrder($orderId)) {
            throw new \RuntimeException('order ' . $orderId . ' not found');
        }
        if ($this->paidStatus() <= 0) {
            throw new \RuntimeException('paid order status not set');
        }
        $this->orders->editTransactionId($orderId, $paymentId);
        // notify: the customer gets OpenCart's order email
        $this->orders->addHistory($orderId, $this->paidStatus(), $note, true);
    }

    public function hold(int $orderId, string $note): void
    {
        if (!$this->orders->getOrder($orderId)) {
            throw new \RuntimeException('order ' . $orderId . ' not found');
        }
        if ($this->reviewStatus() <= 0) {
            throw new \RuntimeException('review order status not set');
        }
        $this->orders->addHistory($orderId, $this->reviewStatus(), $note, false);
    }

    public function note(int $orderId, string $note): void
    {
        $o = $this->orders->getOrder($orderId);
        if ($o) {
            // same status, a comment the customer doesn't see
            $this->orders->addHistory($orderId, (int) $o['order_status_id'], $note, false);
        }
    }

    public function log(string $level, string $message, array $context = []): void
    {
        $this->logger->write(strtoupper($level) . ' ' . $message . ($context ? ' ' . json_encode($context) : ''));
    }

    public static function httpGet(string $url): ?string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5,
                                CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true,
                                CURLOPT_HTTPHEADER => ['Accept: application/json']]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return ($body === false || $code !== 200) ? null : (string) $body;
    }
}
