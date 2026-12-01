<?php
/**
 * The module's pure rules and its gateway calls, tested without Drupal: `php tests/run.php` (build.sh runs it in
 * a php:cli container). tests/stubs.php stands in for the two Guzzle interfaces the API client touches. Exits
 * non-zero when anything failed.
 */

declare(strict_types=1);

require __DIR__ . '/stubs.php';
foreach (['Signature', 'CallbackUrl', 'Notification', 'Outcome', 'PaymentAttempt', 'Schedule', 'Refund', 'GatewayException', 'Api'] as $class) {
    require __DIR__ . '/../commerce_mps/src/' . $class . '.php';
}

use Drupal\commerce_mps\Api;
use Drupal\commerce_mps\CallbackUrl;
use Drupal\commerce_mps\GatewayException;
use Drupal\commerce_mps\Notification;
use Drupal\commerce_mps\Outcome;
use Drupal\commerce_mps\PaymentAttempt;
use Drupal\commerce_mps\Refund;
use Drupal\commerce_mps\Schedule;
use Drupal\commerce_mps\Signature;
use Tests\FakeHttp;

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    echo ($condition ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    if (!$condition) {
        $failures++;
    }
}

// The worked example from the public docs (webhooks.mdx, "A notification you can test against") — the same one
// the Magento and WooCommerce tests check, so the plugins cannot drift apart on the scheme.
$secret    = 'whsec_EXAMPLE_not_a_real_secret_000000000000';
$timestamp = '1791892905';
$signature = 'v1=bbd5ffb9283e5095b326e21ccf9f102756bd36ffe30a8fba22e38cd984ae7b3a';
$body      = '{"eventType":"payment.received","paymentId":"98dcf1df-2e04-4684-84cd-d47ec8c23c80","paymentReference":"98dcf1df-2e04-4684-84cd-d47ec8c23c80","merchantReference":"order-1042","amount":100,"currency":"EUR","status":"completed","channel":"internet","valutaDate":"2026-10-13T12:01:42.658852Z","occurredAt":"2026-10-13T12:01:44.0678776Z"}';
$now       = 1791892905;

check('signature: the documented example is valid', Signature::isValid($secret, $body, $timestamp, $signature, $now));
check('signature: valid when it is the second of two during a rotation', Signature::isValid($secret, $body, $timestamp, 'v1=' . str_repeat('0', 64) . ', ' . $signature, $now));
check('signature: a re-encoded body is refused', !Signature::isValid($secret, $body . "\n", $timestamp, $signature, $now));
check('signature: a wrong secret is refused', !Signature::isValid('whsec_other', $body, $timestamp, $signature, $now));
check('signature: older than five minutes is refused', !Signature::isValid($secret, $body, $timestamp, $signature, $now + 301));
check('signature: five minutes old is accepted', Signature::isValid($secret, $body, $timestamp, $signature, $now + 300));
check('signature: five minutes ahead is accepted, more is refused', Signature::isValid($secret, $body, $timestamp, $signature, $now - 300) && !Signature::isValid($secret, $body, $timestamp, $signature, $now - 301));
check('signature: a non-numeric timestamp is refused', !Signature::isValid($secret, $body, 'abc', $signature, $now));
check('signature: a missing header is refused', !Signature::isValid($secret, $body, $timestamp, '', $now));
check('signature: an unprefixed value is refused', !Signature::isValid($secret, $body, $timestamp, substr($signature, 3), $now));

check('notification: without a secret it is ignored, whatever it carries', Notification::IGNORE === Notification::decide('', $body, $timestamp, $signature, $now));
check('notification: without a secret even a garbage body is ignored, never read', Notification::IGNORE === Notification::decide('', 'not json', '', '', $now));
check('notification: with a secret and a bad signature it is refused', Notification::REFUSE === Notification::decide($secret, $body, $timestamp, 'v1=' . str_repeat('0', 64), $now));
check('notification: with a secret and no signature it is refused', Notification::REFUSE === Notification::decide($secret, $body, '', '', $now));
check('notification: with a secret and a valid signature the payment is read', Notification::READ === Notification::decide($secret, $body, $timestamp, $signature, $now));

$event = json_decode($body, true);
check('notification: the payment reference is taken from the event', '98dcf1df-2e04-4684-84cd-d47ec8c23c80' === Notification::field($event, 'paymentReference'));
check('notification: the merchant reference is taken from the event', 'order-1042' === Notification::field($event, 'merchantReference'));
check('notification: a missing field is empty', '' === Notification::field(['paymentReference' => 'abc'], 'merchantReference'));
check('notification: a non-string field is empty', '' === Notification::field(['merchantReference' => 1042], 'merchantReference'));
check('notification: a body that is not an object has no fields', '' === Notification::field(null, 'paymentReference'));
check('notification: for the order whose ID MPS echoes back', Notification::isForOrder('42', '42'));
check('notification: not for an order with another ID (another shop on the key)', !Notification::isForOrder('43', '42'));
check('notification: one without a merchant reference is taken by the payment reference', Notification::isForOrder('', '42'));

check('callback: a public HTTPS host can receive webhooks', CallbackUrl::canReceiveWebhooks('https://shop.example.be/payment/notify/mps'));
check('callback: plain HTTP cannot', !CallbackUrl::canReceiveWebhooks('http://shop.example.be/payment/notify/mps'));
check('callback: localhost cannot', !CallbackUrl::canReceiveWebhooks('https://localhost/payment/notify/mps'));
check('callback: a .localhost, .test or .internal name cannot', !CallbackUrl::canReceiveWebhooks('https://shop.localhost/x') && !CallbackUrl::canReceiveWebhooks('https://shop.test/x') && !CallbackUrl::canReceiveWebhooks('https://host.containers.internal/x'));
check('callback: a private or loopback address cannot', !CallbackUrl::canReceiveWebhooks('https://192.168.1.10/x') && !CallbackUrl::canReceiveWebhooks('https://127.0.0.1/x') && !CallbackUrl::canReceiveWebhooks('https://[::1]/x'));
check('callback: a public address can', CallbackUrl::canReceiveWebhooks('https://8.8.8.8/x'));
check('callback: a single-label host cannot', !CallbackUrl::canReceiveWebhooks('https://drupal/x'));
check('callback: not a URL cannot', !CallbackUrl::canReceiveWebhooks('not a url'));

check('outcome: executed for the full amount is paid', Outcome::PAID === Outcome::of(['state' => 'executed', 'amount' => 1234], 1234));
check('outcome: executed for more is paid', Outcome::PAID === Outcome::of(['state' => 'executed', 'amount' => 1300], 1234));
check('outcome: executed for less is a partial approval', Outcome::PARTIAL === Outcome::of(['state' => 'executed', 'amount' => 1000], 1234));
check('outcome: executed without an amount is partial, never paid', Outcome::PARTIAL === Outcome::of(['state' => 'executed'], 1234));
check('outcome: failed', Outcome::FAILED === Outcome::of(['state' => 'failed'], 1234));
check('outcome: abandoned', Outcome::ABANDONED === Outcome::of(['state' => 'abandoned'], 1234));
check('outcome: created is pending', Outcome::PENDING === Outcome::of(['state' => 'created'], 1234));
check('outcome: an unknown state is pending, never paid', Outcome::PENDING === Outcome::of(['state' => 'settled-maybe', 'amount' => 1234], 1234));
check('outcome: nothing read is pending', Outcome::PENDING === Outcome::of([], 1234));
check('outcome: only pending is not final', !Outcome::isFinal(Outcome::PENDING) && Outcome::isFinal(Outcome::PAID) && Outcome::isFinal(Outcome::ABANDONED));
check('outcome: a payment in EUR for the order is the order\'s', Outcome::isForOrder(['currency' => 'EUR', 'reference' => '42'], '42'));
check('outcome: a payment without currency or reference is taken as the order\'s', Outcome::isForOrder([], '42'));
check('outcome: a payment in another currency is not', !Outcome::isForOrder(['currency' => 'USD', 'reference' => '42'], '42'));
check('outcome: a payment for another order is not', !Outcome::isForOrder(['currency' => 'EUR', 'reference' => '43'], '42'));
check('outcome: a numeric reference compares as text', Outcome::isForOrder(['reference' => 42], '42'));
check('outcome: a non-scalar reference is not the order\'s', !Outcome::isForOrder(['reference' => ['42']], '42'));

$key = PaymentAttempt::newKey('42');
check('attempt: a new key names the order and has a random part', 1 === preg_match('/^drupal-42-[0-9a-f]{32}$/', $key));
check('attempt: two new keys differ', PaymentAttempt::newKey('42') !== PaymentAttempt::newKey('42'));
check('attempt: no attempt yet makes a new key', str_starts_with(PaymentAttempt::keyFor(null, '42', 1234, false), 'drupal-42-'));
check('attempt: the same amount before MPS answered reuses the key (a resend after a timeout)', $key === PaymentAttempt::keyFor(['key' => $key, 'amount' => 1234], '42', 1234, false));
check('attempt: the same amount with the payment still open reuses the key (the payment step loaded again)', $key === PaymentAttempt::keyFor(['key' => $key, 'amount' => 1234, 'paymentReference' => 'test_1'], '42', 1234, true));
check('attempt: a payment that is no longer open (declined, abandoned, paid) starts a new attempt', $key !== PaymentAttempt::keyFor(['key' => $key, 'amount' => 1234, 'paymentReference' => 'test_1'], '42', 1234, false));
check('attempt: a changed amount starts a new attempt', $key !== PaymentAttempt::keyFor(['key' => $key, 'amount' => 1234, 'paymentReference' => 'test_1'], '42', 1500, true));
check('attempt: an attempt without a key starts a new one', '' !== PaymentAttempt::keyFor(['amount' => 1234], '42', 1234, false));

check('schedule: nothing is due before 10 minutes', !Schedule::isDue(1000, 0, 1000 + 599));
check('schedule: the first check is due at 10 minutes', Schedule::isDue(1000, 0, 1000 + 600));
check('schedule: the second waits for 30 minutes', !Schedule::isDue(1000, 1, 1000 + 1799) && Schedule::isDue(1000, 1, 1000 + 1800));
check('schedule: the fourth is due at 6 hours', Schedule::isDue(1000, 3, 1000 + 21600));
check('schedule: after four checks nothing more is due', !Schedule::isDue(1000, 4, 1000 + 999999));
check('schedule: a payment without an opening time is never checked', !Schedule::isDue(0, 0, 999999));

check('refund: the body is the amount and the fixed reason, never the payment', ['amount' => 500, 'reason' => 'requested_by_customer'] === Refund::request(500));
check('refund: the key names the payment, what was refunded before and the amount', 'drupal-test_abc-refund-0-500' === Refund::idempotencyKey('test_abc', 0, 500, 0));
check('refund: the same refund submitted again gets the same key', Refund::idempotencyKey('test_abc', 200, 500, 0) === Refund::idempotencyKey('test_abc', 200, 500, 0));
check('refund: the next refund of the payment gets its own key', Refund::idempotencyKey('test_abc', 0, 500, 0) !== Refund::idempotencyKey('test_abc', 500, 500, 0));
check('refund: an attempt after a refusal is numbered', 'drupal-test_abc-refund-0-500-2' === Refund::idempotencyKey('test_abc', 0, 500, 1));
check('refund: the key never exceeds 255 characters', 255 === strlen(Refund::idempotencyKey(str_repeat('x', 400), 0, 500, 3)) && str_ends_with(Refund::idempotencyKey(str_repeat('x', 400), 0, 500, 3), '-refund-0-500-4'));
check('refund: refunded, failed and canceled are read as they are', Refund::REFUNDED === Refund::status(['status' => 'refunded']) && Refund::FAILED === Refund::status(['status' => 'failed']) && Refund::CANCELED === Refund::status(['status' => 'canceled']));
check('refund: an unknown status is pending, as the API asks', Refund::PENDING === Refund::status(['status' => 'queued']) && Refund::PENDING === Refund::status([]));
check('refund: cancelableUntil is shown in UTC to the minute', '2026-10-30 14:05 UTC' === Refund::time('2026-10-30T15:05:59+01:00'));
check('refund: no cancelableUntil shows nothing', '' === Refund::time(null) && '' === Refund::time('') && '' === Refund::time('not a date'));
check('refund: a 400 names what was wrong per field', 'Amount exceeds what is left. Too small.' === Refund::errors('{"errors":{"amount":["Amount exceeds what is left.","Too small."]}}'));
check('refund: a 400 problem detail is used without field errors', 'Not refundable.' === Refund::errors('{"title":"x","detail":"Not refundable."}'));
check('refund: an unreadable 400 says nothing', '' === Refund::errors('<html>') && '' === Refund::errors('{}'));
check('refund: the details keep only the known fields', ['refundId' => 'r1', 'status' => 'pending', 'amount' => 500] === Refund::details(['refundId' => 'r1', 'status' => 'pending', 'amount' => 500, 'paymentReference' => 'p', 'x' => ['y']]));
check('refund: each refusal status means what the other plugins say', [
    Refund::REFUSED_INVALID, Refund::REFUSED_KEY, Refund::REFUSED_SCOPE, Refund::REFUSED_UNKNOWN_PAYMENT, Refund::REFUSED_BUSY, Refund::REFUSED_BUSY, Refund::REFUSED_NO_ANSWER, Refund::REFUSED_NO_ANSWER,
] === array_map([Refund::class, 'refusal'], [400, 401, 403, 404, 409, 429, 0, 503]));

// The gateway calls, against a recorded HTTP client.
$logged = [];
$log = function (string $message, string $level) use (&$logged): void {
    $logged[] = [$level, $message];
};
$http = new FakeHttp();
$api = new Api($http, 'https://gateway.example', 'mps_test_abcdef123456_secretpart', $log(...));

$http->answers = [[201, '{"data":{"paymentReference":"test_1","checkoutUrl":"https://pay.example/c/test_1"}}']];
$created = $api->createPayment(['amount' => 1234, 'reference' => '42', 'successUrl' => 'https://s', 'failureUrl' => 'https://f'], 'drupal-42-abc');
$sent = $http->requests[0];
check('api: create posts to /api/payments/internet/create', 'POST' === $sent['method'] && 'https://gateway.example/api/payments/internet/create' === $sent['url']);
check('api: the API key is the bearer', 'Bearer mps_test_abcdef123456_secretpart' === $sent['options']['headers']['Authorization']);
check('api: the Idempotency-Key is sent', 'drupal-42-abc' === $sent['options']['headers']['Idempotency-Key']);
check('api: the body is JSON with the amount in cents', '{"amount":1234,"reference":"42","successUrl":"https://s","failureUrl":"https://f"}' === $sent['options']['body'] && 'application/json' === $sent['options']['headers']['Content-Type']);
check('api: HTTP errors are answers, not exceptions (http_errors off)', false === $sent['options']['http_errors']);
check('api: the answer\'s data is returned', 'test_1' === $created['paymentReference']);
check('api: the log names the key and never the API key or the checkout URL', str_contains(end($logged)[1], 'key drupal-42-abc') && !str_contains(implode(' ', array_column($logged, 1)), 'secretpart') && !str_contains(implode(' ', array_column($logged, 1)), 'pay.example'));

$http->requests = [];
$http->answers = [[409, '{"title":"in progress"}'], [201, '{"data":{"paymentReference":"test_1","checkoutUrl":"https://pay.example/c/test_1"}}']];
$created = $api->createPayment(['amount' => 1234, 'reference' => '42', 'successUrl' => 'https://s', 'failureUrl' => 'https://f'], 'drupal-42-abc', 0);
check('api: a 409 is resent once with the same key and body', 2 === count($http->requests) && $http->requests[0]['options'] === $http->requests[1]['options'] && 'test_1' === $created['paymentReference']);

$http->requests = [];
$http->answers = [[400, '{"errors":{"amount":["Too small."]}}']];
try {
    $api->createPayment(['amount' => 1, 'reference' => '42', 'successUrl' => 's', 'failureUrl' => 'f'], 'k', 0);
    check('api: a 400 throws', false);
} catch (GatewayException $e) {
    check('api: a 400 throws with the status and the answer, and is not resent', 400 === $e->getCode() && str_contains($e->responseBody, 'Too small.') && 1 === count($http->requests));
}

$http->requests = [];
$http->answers = [[200, '{"data":{"paymentReference":"test_1/x","state":"executed","amount":1234,"currency":"EUR","reference":"42"}}']];
$read = $api->getPayment('test_1/x');
check('api: a payment is read from /api/payments/internet/{reference}, URL-encoded as one segment', 'GET' === $http->requests[0]['method'] && 'https://gateway.example/api/payments/internet/test_1%2Fx' === $http->requests[0]['url'] && !isset($http->requests[0]['options']['body']));
check('api: the read payment is returned', 'executed' === $read['state']);

$http->requests = [];
$http->answers = [[201, '{"data":{"refundId":"r1","status":"pending","cancelableUntil":"2026-10-30T19:00:00Z"}}']];
$refund = $api->createRefund('test_1', Refund::request(500), 'drupal-test_1-refund-0-500');
check('api: a refund posts to /api/payments/{reference}/refunds with its key', 'https://gateway.example/api/payments/test_1/refunds' === $http->requests[0]['url'] && 'drupal-test_1-refund-0-500' === $http->requests[0]['options']['headers']['Idempotency-Key'] && '{"amount":500,"reason":"requested_by_customer"}' === $http->requests[0]['options']['body']);
check('api: the refund is returned', 'r1' === $refund['refundId']);

$http->requests = [];
$http->answers = [[404, '{"title":"not found"}']];
$api->verifyCredentials();
check('api: the key check reads a payment that does not exist, and 404 passes', 'https://gateway.example/api/payments/internet/mps-credential-check' === $http->requests[0]['url']);
foreach ([401, 403, 500] as $status) {
    $http->answers = [[$status, '']];
    try {
        $api->verifyCredentials();
        check("api: the key check fails on $status", false);
    } catch (GatewayException $e) {
        check("api: the key check fails on $status", $status === $e->getCode());
    }
}

$http->answers = [new \Tests\FakeConnectException('Connection refused')];
try {
    $api->getPayment('test_1');
    check('api: no answer throws', false);
} catch (GatewayException $e) {
    check('api: no answer throws with code 0', 0 === $e->getCode() && 'error' === end($logged)[0]);
}

$http->requests = [];
$keyless = new Api($http, 'https://gateway.example', '', $log(...));
try {
    $keyless->getPayment('test_1');
    check('api: without a key nothing is sent', false);
} catch (GatewayException) {
    check('api: without a key nothing is sent', [] === $http->requests);
}

// Translations: every string the module passes to t() has a Dutch and a French translation, with the same
// placeholders — English is the source, and a message in one language only is not done.
$sources = '';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../commerce_mps/src')) as $file) {
    if ($file->isFile() && 'php' === $file->getExtension()) {
        $sources .= file_get_contents($file->getPathname());
    }
}
preg_match_all("/\\bt\\('((?:[^'\\\\]|\\\\.)*)'/", $sources, $matches);
$strings = array_unique(array_map('stripslashes', $matches[1]));
check('translations: the module has translatable strings', count($strings) > 20);
foreach (['nl', 'fr'] as $language) {
    $po = (string) file_get_contents(__DIR__ . "/../commerce_mps/translations/$language.po");
    preg_match_all('/^msgid "((?:[^"\\\\]|\\\\.)*)"\nmsgstr "((?:[^"\\\\]|\\\\.)*)"/m', $po, $pairs);
    $catalogue = array_combine(array_map('stripcslashes', $pairs[1]), array_map('stripcslashes', $pairs[2]));
    $missing = [];
    foreach ($strings as $string) {
        $translation = $catalogue[$string] ?? '';
        preg_match_all('/@\w+/', $string, $want);
        preg_match_all('/@\w+/', $translation, $have);
        $sortedWant = $want[0];
        $sortedHave = $have[0];
        sort($sortedWant);
        sort($sortedHave);
        if ('' === $translation || $sortedWant !== $sortedHave) {
            $missing[] = $string;
        }
    }
    check("translations: every string is in $language.po with its placeholders" . ($missing ? ' — missing: ' . implode(' | ', $missing) : ''), [] === $missing);
}

// The name: "Powered by MPS" in the list of gateway plugins and at checkout, the same in every language.
$gatewaySource = (string) file_get_contents(__DIR__ . '/../commerce_mps/src/Plugin/Commerce/PaymentGateway/Mps.php');
check('name: the gateway plugin is labelled Powered by MPS', str_contains($gatewaySource, 'label = @Translation("Powered by MPS"),'));
check('name: the default checkout label is Powered by MPS', str_contains($gatewaySource, 'display_label = @Translation("Powered by MPS"),'));
foreach (['nl', 'fr'] as $language) {
    $po = (string) file_get_contents(__DIR__ . "/../commerce_mps/translations/$language.po");
    check("name: $language.po keeps Powered by MPS untranslated", str_contains($po, "msgid \"Powered by MPS\"\nmsgstr \"Powered by MPS\"\n"));
}

echo PHP_EOL . ($failures ? "$failures failed" : 'All passed.') . PHP_EOL;
exit($failures ? 1 : 0);
