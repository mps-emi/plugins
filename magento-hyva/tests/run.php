<?php
/**
 * The add-on tested without Magento or Hyvä Checkout: `php tests/run.php` (build.sh runs it in a php:cli
 * container). Hyvä Checkout's parent class is tests/hyva-checkout-stub, a stand-in written from Hyvä's docs —
 * these tests prove the add-on's own behaviour, not that it fits the licensed Hyvä Checkout.
 * Exits non-zero on the first failure.
 */

declare(strict_types=1);

$base = __DIR__ . '/../../magento/mps-payments';
$addon = __DIR__ . '/../mps-payments-hyva';

require __DIR__ . '/magento.php';
require __DIR__ . '/hyva-checkout-stub/Model/Magewire/Payment/AbstractPlaceOrderService.php';
require $base . '/Model/Config.php';
require $base . '/Model/Ui/ConfigProvider.php';
require $addon . '/Model/PlaceOrderService.php';
require $addon . '/ViewModel/MethodNotice.php';

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Escaper;
use Magento\Framework\Phrase;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Template;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Model\Quote;
use Mps\Payments\Model\Config;
use Mps\Payments\Model\Ui\ConfigProvider;
use Mps\PaymentsHyva\Model\PlaceOrderService;
use Mps\PaymentsHyva\ViewModel\MethodNotice;

$passed = 0;

function check(bool $condition, string $what): void
{
    global $passed;
    if (!$condition) {
        fwrite(STDERR, "not ok - $what\n");
        exit(1);
    }
    $passed++;
    echo "ok - $what\n";
}

function settings(array $values): ScopeConfigInterface
{
    return new class ($values) implements ScopeConfigInterface {
        public function __construct(private readonly array $values)
        {
        }

        public function getValue($path, $scopeType = 'default', $scopeCode = null)
        {
            return $this->values[$path] ?? null;
        }
    };
}

$urls = new class implements UrlInterface {
    public function getUrl($routePath = null, $routeParams = null)
    {
        return 'https://shop.example/' . trim((string) $routePath, '/') . '/';
    }
};

// --- Place Order Service ---------------------------------------------------------------------------------

$placed = [];
$cartManagement = new class ($placed) implements CartManagementInterface {
    public function __construct(private array &$placed)
    {
    }

    public function placeOrder($cartId, $paymentMethod = null)
    {
        $this->placed[] = $cartId;
        return 42;
    }
};
$service = new PlaceOrderService($cartManagement, $urls);

check($service->canRedirect(), 'the browser is redirected after the order is placed');
check(
    'https://shop.example/mpspayments/checkout/redirect/' === $service->getRedirectUrl(new Quote(7), 42),
    "it goes to Mps_Payments' own redirect controller, which opens the payment"
);
check(PlaceOrderService::REDIRECT_ROUTE === 'mpspayments/checkout/redirect', 'the route is the one the Luma renderer uses');
check(42 === $service->placeOrder(new Quote(7)) && [7] === $placed, 'the order itself is placed by the parent, through the cart management');
check(
    Hyva\Checkout\Model\Magewire\Payment\AbstractPlaceOrderService::class === (new ReflectionMethod(PlaceOrderService::class, 'placeOrder'))->getDeclaringClass()->getName(),
    'placing the order is not overridden: no payment logic is duplicated in the add-on'
);
$redirectController = file_get_contents($base . '/Controller/Checkout/Redirect.php');
check(
    str_contains($redirectController, 'restoreQuote()') && str_contains($redirectController, 'getLastRealOrder()'),
    'the redirect controller restores the cart on failure and reads the order the checkout session remembers'
);

// --- What the method shows -------------------------------------------------------------------------------

function render(MethodNotice $notice): string
{
    $block = new Template(['view_model' => $notice]);
    $escaper = new Escaper();
    ob_start();
    include __DIR__ . '/../mps-payments-hyva/view/frontend/templates/component/payment/method/mps-payments.phtml';
    return (string) ob_get_clean();
}

function notice(array $values, UrlInterface $urls): MethodNotice
{
    $settings = settings($values);
    return new MethodNotice(new ConfigProvider($urls, $settings), new Config($settings));
}

$live = render(notice([
    'payment/mps_payments/api_key' => 'mps_live_abcdef123456_secret',
    'payment/mps_payments/instructions' => 'Pay <safely> on the MPS page.',
], $urls));
check(str_contains($live, 'Pay &lt;safely&gt; on the MPS page.'), "the merchant's description is shown, escaped");
check(!str_contains($live, 'data-mps-test-key'), 'no test-mode notice with a live key');

$test = render(notice([
    'payment/mps_payments/api_key' => ' mps_test_abcdef123456_secret ',
    'payment/mps_payments/instructions' => 'Pay by card or with your banking app on the secure MPS payment page.',
], $urls));
check(str_contains($test, 'data-mps-test-key'), 'a test-mode notice with a test key');

$csv = static function (string $file): array {
    $rows = [];
    foreach (array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) as $row) {
        $rows[$row[0]] = $row[1];
    }
    return $rows;
};
Phrase::$dictionary = $csv($addon . '/i18n/nl_BE.csv') + $csv($base . '/i18n/nl_BE.csv');
$dutch = render(notice([
    'payment/mps_payments/api_key' => 'mps_test_abcdef123456_secret',
    'payment/mps_payments/instructions' => 'Pay by card or with your banking app on the secure MPS payment page.',
], $urls));
check(str_contains($dutch, 'Testmodus') && str_contains($dutch, 'Betaal met uw kaart'), 'the notice and the default description are translated');
Phrase::$dictionary = [];

$none = render(notice(['payment/mps_payments/api_key' => 'mps_live_abcdef123456_secret'], $urls));
check(!str_contains($none, '<p></p>'), 'an empty description leaves no empty paragraph');

// --- Translations ----------------------------------------------------------------------------------------

$strings = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($addon, FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if (preg_match('/\.(php|phtml)$/', (string) $file)) {
        preg_match_all("/__\\('((?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents((string) $file), $found);
        array_push($strings, ...array_map('stripslashes', $found[1]));
    }
}
check([] !== $strings, 'the add-on has strings to translate');
foreach (['nl_NL', 'nl_BE', 'fr_FR', 'fr_BE'] as $locale) {
    $rows = $csv($addon . "/i18n/$locale.csv");
    foreach ($strings as $string) {
        check('' !== ($rows[$string] ?? ''), "$locale translates \"$string\"");
    }
    check(count($rows) === count(array_unique($strings)), "$locale has no rows the add-on does not use");
}

echo "# $passed passed\n";
