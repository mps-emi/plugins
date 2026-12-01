<?php
/**
 * Stand-ins for the few Magento classes the add-on and the two Mps_Payments classes it reuses touch, so
 * tests/run.php runs on plain php:cli. Hyvä Checkout's own classes come from tests/hyva-checkout-stub.
 */

declare(strict_types=1);

namespace Magento\Framework\App\Config {
    interface ScopeConfigInterface
    {
        public function getValue($path, $scopeType = 'default', $scopeCode = null);
    }
}

namespace Magento\Store\Model {
    interface ScopeInterface
    {
        public const SCOPE_STORE = 'store';
    }
}

namespace Magento\Framework {
    interface UrlInterface
    {
        public function getUrl($routePath = null, $routeParams = null);
    }

    class Phrase implements \Stringable
    {
        /** Translations the test loads, keyed by the English text. */
        public static array $dictionary = [];

        public function __construct(private readonly string $text, private readonly array $arguments = [])
        {
        }

        public function __toString(): string
        {
            $text = self::$dictionary[$this->text] ?? $this->text;
            foreach ($this->arguments as $i => $argument) {
                $text = str_replace('%' . ($i + 1), (string) $argument, $text);
            }
            return $text;
        }
    }

    class Escaper
    {
        public function escapeHtml($value): string
        {
            return htmlspecialchars((string) $value, ENT_QUOTES);
        }
    }
}

namespace Magento\Framework\View\Element\Block {
    interface ArgumentInterface
    {
    }
}

namespace Magento\Framework\View\Element {
    class Template
    {
        public function __construct(private readonly array $data = [])
        {
        }

        public function getData(string $key)
        {
            return $this->data[$key] ?? null;
        }
    }
}

namespace Magento\Checkout\Model {
    interface ConfigProviderInterface
    {
        public function getConfig();
    }
}

namespace Magento\Quote\Api {
    interface CartManagementInterface
    {
        public function placeOrder($cartId, $paymentMethod = null);
    }
}

namespace Magento\Quote\Model {
    class Quote
    {
        public function __construct(private readonly int $id = 1)
        {
        }

        public function getId(): int
        {
            return $this->id;
        }
    }
}

namespace {
    if (!function_exists('__')) {
        function __(...$arguments): \Magento\Framework\Phrase
        {
            $text = array_shift($arguments);
            return new \Magento\Framework\Phrase((string) $text, $arguments);
        }
    }
}
