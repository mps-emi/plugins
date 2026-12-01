<?php
/**
 * The two Guzzle interfaces Api touches, declared here so tests/run.php runs on a bare php:cli without Composer,
 * and a recording client that answers from a list.
 */

declare(strict_types=1);

namespace GuzzleHttp {
    interface ClientInterface
    {
        public function request(string $method, $uri, array $options = []);
    }
}

namespace GuzzleHttp\Exception {
    interface GuzzleException extends \Throwable
    {
    }
}

namespace Tests {
    final class FakeConnectException extends \RuntimeException implements \GuzzleHttp\Exception\GuzzleException
    {
    }

    final class FakeResponse
    {
        public function __construct(private readonly int $status, private readonly string $body)
        {
        }

        public function getStatusCode(): int
        {
            return $this->status;
        }

        public function getBody(): string
        {
            return $this->body;
        }
    }

    /** Records each request and answers with the next of $answers: [status, body], or an exception to throw. */
    final class FakeHttp implements \GuzzleHttp\ClientInterface
    {
        public array $requests = [];
        public array $answers = [];

        public function request(string $method, $uri, array $options = [])
        {
            $this->requests[] = ['method' => $method, 'url' => (string) $uri, 'options' => $options];
            $answer = array_shift($this->answers) ?? [500, ''];
            if ($answer instanceof \Throwable) {
                throw $answer;
            }

            return new FakeResponse($answer[0], $answer[1]);
        }
    }
}
