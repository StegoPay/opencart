<?php
/**
 * OpenCartStore against stand-ins for OpenCart's DB (SQLite in memory, created from the extension's own schema),
 * Config, Cache, Log and the catalog checkout order model.
 */

use StegoPay\OpenCart\{Client, Logic, OpenCartStore};

final class OcDb
{
    public $pdo;
    private $affected = 0;
    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach (OpenCartStore::schema('oc_') as $sql) {
            $this->query($sql);
        }
    }
    public function query(string $sql)
    {
        $sql = str_replace(['INSERT IGNORE', 'AUTO_INCREMENT'], ['INSERT OR IGNORE', 'AUTOINCREMENT'], $sql);
        $sql = preg_replace('/\) ENGINE=\w+ DEFAULT CHARSET=\w+$/', ')', $sql);
        $st = $this->pdo->prepare($sql);
        $st->execute();
        $this->affected = $st->rowCount();
        $rows = $st->columnCount() ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
        return (object) ['row' => $rows[0] ?? [], 'rows' => $rows, 'num_rows' => count($rows)];
    }
    public function escape(string $v): string { return str_replace(["\\", "'"], ["\\\\", "''"], $v); }
    public function countAffected(): int { return $this->affected; }
    public function count(string $t): int { return (int) $this->pdo->query("SELECT COUNT(*) FROM `oc_$t`")->fetchColumn(); }
}

final class OcConfig
{
    public $v = [];
    public function get($k) { return $this->v[$k] ?? null; }
}

final class OcCache
{
    public $v = [];
    public $ttl = [];
    public function get($k) { return $this->v[$k] ?? null; }
    public function set($k, $val, $expire = 0) { $this->v[$k] = $val; $this->ttl[$k] = $expire; }
}

final class OcLog
{
    public $lines = [];
    public function write($m) { $this->lines[] = $m; }
}

final class OcOrders
{
    public $orders = [];
    public $history = [];   // [order, status, comment, notify]
    public $txids = [];     // order => transaction id
    public $fail = false;
    public $names = [0 => '', 1 => 'Pending', 2 => 'Processing', 3 => 'Shipped', 5 => 'Complete', 7 => 'Canceled', 17 => 'Crypto payment: check needed'];
    public function getOrder(int $id): array
    {
        if (!isset($this->orders[$id])) { return []; }
        $o = $this->orders[$id];
        return $o + ['order_status' => $this->names[$o['order_status_id']] ?? null];
    }
    public function addHistory(int $id, int $status, string $comment = '', bool $notify = false, bool $override = false): int
    {
        if ($this->fail) { throw new RuntimeException('db down'); }
        $this->orders[$id]['order_status_id'] = $status;
        $this->history[] = [$id, $status, $comment, $notify];
        return count($this->history);
    }
    public function editTransactionId(int $id, string $txid): void { $this->txids[$id] = $txid; }
}

final class OcNet
{
    public $calls = 0;
    public $last;
    public $body = '{"amount":1.0,"base":"EUR","date":"2026-12-30","rates":{"USD":1.0597}}';
    public function fn(): callable { return function ($url) { $this->calls++; $this->last = $url; return $this->body; }; }
}

const OC_REVIEW = 17;

function ocWorld(array $order = []): object
{
    $db = new OcDb();
    $cfg = new OcConfig();
    $cfg->v = ['stegopay_internal_store_key' => str_repeat('ab', 32), 'payment_stegopay_paid_status_id' => '2',
               'payment_stegopay_review_status_id' => (string) OC_REVIEW, 'config_complete_status' => ['5', '3'],
               'config_processing_status' => ['5', '1', '2', '12', '3']];
    $orders = new OcOrders();
    $orders->orders[7] = $order + ['order_id' => '7', 'total' => '52.0000', 'currency_code' => 'EUR', 'currency_value' => '1.00000000', 'order_status_id' => '0'];
    $cache = new OcCache(); $log = new OcLog(); $net = new OcNet();
    $clock = new class { public $t = NOW; };
    $st = new OpenCartStore($db, 'oc_', $cfg, $cache, $orders, $log, $net->fn(), function () use ($clock) { return $clock->t; });
    return (object) compact('db', 'cfg', 'orders', 'cache', 'log', 'net', 'clock', 'st');
}

// ------------------------------------------------------------------ adapter tests

t('oc order(): a not-yet-confirmed order (status 0) awaits payment; key ties it to this shop', function () {
    $w = ocWorld();
    $o = $w->st->order(7);
    eq([$o['id'], $o['total'], $o['currency'], $o['needs_payment'], $o['paid'], $o['status']], [7, '52.00', 'EUR', true, false, 'not confirmed']);
    eq($o['key'], substr(hash_hmac('sha256', 'order:7', str_repeat('ab', 32)), 0, 32));
    $w->cfg->v['stegopay_internal_store_key'] = str_repeat('cd', 32);
    eq($w->st->order(7)['key'] === $o['key'], false, 'another shop, another key');
});
t('oc order(): the total in the order\'s own currency, as the customer saw it', function () {
    $w = ocWorld(['total' => '52.0000', 'currency_code' => 'USD', 'currency_value' => '1.06050000']);
    eq([$w->st->order(7)['total'], $w->st->order(7)['currency']], ['55.15', 'USD']);   // 55.146
});
t('oc order(): check-needed still takes a payment; Pending (even though OpenCart counts it as processing) is not paid', function () {
    foreach ([[OC_REVIEW, true, false], [2, false, true], [5, false, true], [3, false, true], [1, false, false], [7, false, false]] as list($s, $needs, $paid)) {
        $w = ocWorld(['order_status_id' => (string) $s]);
        $o = $w->st->order(7);
        eq([$o['needs_payment'], $o['paid']], [$needs, $paid], "status $s");
    }
    eq(ocWorld(['order_status_id' => '7'])->st->order(7)['status'], 'Canceled');
});
t('oc order(): unknown order, and no store key, are refused', function () {
    $w = ocWorld();
    eq([$w->st->order(8), $w->st->order(0)], [null, null]);
    unset($w->cfg->v['stegopay_internal_store_key']);
    throwsMsg(function () use ($w) { $w->st->order(7); }, '/store key missing/');
});
t('oc usdRate(): ECB rate fetched once, cached for an hour, then fetched again', function () {
    $w = ocWorld();
    eq($w->st->usdRate('EUR'), '1.0597');
    eq($w->net->last, 'https://api.frankfurter.dev/v1/latest?base=EUR&symbols=USD');
    eq($w->cache->ttl['stegopay.usd.eur'], 3600);
    $w->net->body = '{"rates":{"USD":1.2}}';
    $w->clock->t += 3599;
    eq([$w->st->usdRate('EUR'), $w->net->calls], ['1.0597', 1]);
    $w->clock->t += 2;
    eq([$w->st->usdRate('EUR'), $w->net->calls], ['1.2', 2]);
});
t('oc usdRate(): failed or odd answers give no rate and a log line; bad codes are not fetched', function () {
    $w = ocWorld();
    foreach ([null, 'x', '{"rates":{"USD":-1}}', '{}'] as $b) {
        $w->net->body = $b;
        eq($w->st->usdRate('EUR'), null);
    }
    eq(substr($w->log->lines[0], 0, 6), 'ERROR ');
    $n = $w->net->calls;
    eq([$w->st->usdRate('eur'), $w->st->usdRate('EU'), $w->net->calls], [null, null, $n]);
});
t('oc savePayment()/lastPayment(): newest payment of that order, quotes escaped', function () {
    $w = ocWorld();
    eq($w->st->lastPayment(7), null);
    $w->st->savePayment(7, 'pay_a', '55.10', '52.00', 'EUR', NOW);
    $w->st->savePayment(7, "pay_b'x", '56.00', '52.85', 'EUR', NOW);
    $w->st->savePayment(9, 'pay_c', '1.00', '1.00', 'USD', NOW + 1);
    eq($w->st->lastPayment(7), ['payment_id' => "pay_b'x", 'amount_usd' => '56.00', 'amount' => '52.85', 'currency' => 'EUR', 'created_at' => NOW]);
});
t('oc claim(): once per payment id; unclaim() lets a retry claim it', function () {
    $w = ocWorld();
    eq([$w->st->claim('pay_x'), $w->st->claim('pay_x'), $w->st->claim('pay_y')], [true, false, true]);
    $w->st->unclaim('pay_x');
    eq([$w->st->claim('pay_x'), $w->st->claim('pay_x')], [true, false]);
    eq($w->db->count('stegopay_claim'), 2);
});
t('oc complete(): transaction id = payment id, then the paid status with the customer notified', function () {
    $w = ocWorld();
    $w->st->complete(7, 'pay_1', 'Crypto payment pay_1 received.');
    eq($w->orders->txids, [7 => 'pay_1']);
    eq($w->orders->history, [[7, 2, 'Crypto payment pay_1 received.', true]]);
    $w = ocWorld();
    $w->cfg->v['payment_stegopay_paid_status_id'] = '15';
    $w->st->complete(7, 'pay_1', 'x');
    eq($w->orders->history[0][1], 15);
});
t('oc complete(): unknown order, no paid status, or a failing model all throw', function () {
    $w = ocWorld();
    throwsMsg(function () use ($w) { $w->st->complete(8, 'pay_1', 'x'); }, '/not found/');
    $w->cfg->v['payment_stegopay_paid_status_id'] = '0';
    throwsMsg(function () use ($w) { $w->st->complete(7, 'pay_1', 'x'); }, '/paid order status/');
    eq([$w->orders->history, $w->orders->txids], [[], []]);
    $w = ocWorld();
    $w->orders->fail = true;
    throwsMsg(function () use ($w) { $w->st->complete(7, 'pay_1', 'x'); }, '/db down/');
});
t('oc hold(): the check-needed status, no customer email; note(): same status, a private comment', function () {
    $w = ocWorld(['order_status_id' => '1']);
    $w->st->note(7, 'seen');
    $w->st->hold(7, 'short');
    $w->st->note(8, 'nobody');
    eq($w->orders->history, [[7, 1, 'seen', false], [7, OC_REVIEW, 'short', false]]);
    throwsMsg(function () use ($w) { $w->st->hold(8, 'x'); }, '/not found/');
    $w->cfg->v['payment_stegopay_review_status_id'] = '';
    throwsMsg(function () use ($w) { $w->st->hold(7, 'x'); }, '/review order status/');
});
t('oc log(): level and context in the line', function () {
    $w = ocWorld();
    $w->st->log('warning', 'hm', ['order' => 7]);
    eq($w->log->lines, ['WARNING hm {"order":7}']);
});
t('oc end to end: EUR 52.00 order -> USD 55.10, paid webhook confirms it once with the payment id', function () use ($OPTS, $URLS) {
    $w = ocWorld();
    $api = new FakeApi();
    $c = new Client('https://api.stegopay.com', 'stego_live_x', $api->transport());
    $s = Logic::settings($OPTS);
    Logic::startPayment(7, $URLS, $s, $c, $w->st, NOW);
    eq($api->calls[0][2]['amount_usd'], '55.10');   // 52 × 1.0597 = 55.1044
    eq($api->calls[0][2]['metadata'], ['order_id' => 7, 'order_key' => $w->st->orderKey(7), 'amount' => '52.00', 'currency' => 'EUR']);
    eq($w->orders->history[0][2], 'Crypto payment pay_test1 started for 55.10 USD (52.00 EUR).');
    $api->payments['pay_test1']['status'] = 'paid';
    eq(hook($api, $c, $w->st, 'payment.paid', 'pay_test1', $s), [200, 'ok']);
    eq(hook($api, $c, $w->st, 'payment.paid', 'pay_test1', $s), [200, 'already recorded']);
    eq([$w->orders->txids, count(array_filter($w->orders->history, function ($h) { return $h[1] === 2; }))], [[7 => 'pay_test1'], 1]);
});
t('oc end to end: a payment made by a sibling shop (other store key) is ignored', function () use ($OPTS, $URLS) {
    $w = ocWorld();
    $api = new FakeApi();
    $c = new Client('https://api.stegopay.com', 'stego_live_x', $api->transport());
    $s = Logic::settings($OPTS);
    Logic::startPayment(7, $URLS, $s, $c, $w->st, NOW);
    $api->payments['pay_test1']['status'] = 'paid';
    $w->cfg->v['stegopay_internal_store_key'] = str_repeat('ef', 32);
    eq(hook($api, $c, $w->st, 'payment.paid', 'pay_test1', $s), [200, 'ignored']);
    eq($w->orders->txids, []);
});
t('oc end to end: the model fails while recording -> 500, unclaimed, and the retry records it', function () use ($OPTS, $URLS) {
    $w = ocWorld();
    $api = new FakeApi();
    $c = new Client('https://api.stegopay.com', 'stego_live_x', $api->transport());
    $s = Logic::settings($OPTS);
    Logic::startPayment(7, $URLS, $s, $c, $w->st, NOW);
    $api->payments['pay_test1']['status'] = 'paid';
    $w->orders->fail = true;
    eq(hook($api, $c, $w->st, 'payment.paid', 'pay_test1', $s)[0], 500);
    eq($w->db->count('stegopay_claim'), 0);
    $w->orders->fail = false;
    eq(hook($api, $c, $w->st, 'payment.paid', 'pay_test1', $s), [200, 'ok']);
});
t('oc settings: options() reads the extension settings; the powered-by line shows unless switched off', function () {
    $cfg = new OcConfig();
    $cfg->v = ['payment_stegopay_live_api_key' => 'stego_live_x', 'payment_stegopay_test_mode' => '0', 'payment_stegopay_accept_late' => '1'];
    $o = OpenCartStore::options($cfg);
    eq([$o['live_api_key'], $o['test_mode'], $o['accept_late'], $o['test_api_key']], ['stego_live_x', '0', '1', '']);
    eq(Logic::poweredBy(Logic::settings($o)) !== '', true, 'saved before the setting existed: shown');
    $cfg->v['payment_stegopay_powered_by'] = '0';
    eq(Logic::poweredBy(Logic::settings(OpenCartStore::options($cfg))), '', 'switched off');
    $cfg->v['payment_stegopay_powered_by'] = '1';
    eq(Logic::poweredBy(Logic::settings(OpenCartStore::options($cfg))) !== '', true, 'switched on');
});
