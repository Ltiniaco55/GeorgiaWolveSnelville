<?php

namespace Tests\Fakes;

use Closure;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

/**
 * Stripe's HTTP client in tests: no request leaves the machine. Every test gets
 * one (TestCase); a request without a canned response gets a Stripe error, as
 * if Stripe were down. Responses are keyed by "METHOD /v1/path".
 */
final class FakeStripe implements ClientInterface
{
    /**
     * @var array<string, array<string, mixed>|Closure(array<string, mixed>): array<string, mixed>>
     */
    private array $responses = [];

    /**
     * @var list<array{method: string, path: string, params: array<string, mixed>}>
     */
    public array $requests = [];

    public static function install(): self
    {
        $fake = new self;
        ApiRequestor::setHttpClient($fake);

        return $fake;
    }

    /**
     * @param  array<string, mixed>|Closure(array<string, mixed>): array<string, mixed>  $response
     */
    public function on(string $method, string $path, array|Closure $response): self
    {
        $this->responses[strtoupper($method).' '.$path] = $response;

        return $this;
    }

    /**
     * Parameters of every request sent to this endpoint.
     *
     * @return list<array<string, mixed>>
     */
    public function sent(string $method, string $path): array
    {
        return array_values(array_map(
            fn (array $request): array => $request['params'],
            array_filter($this->requests, fn (array $request): bool => $request['method'] === strtoupper($method) && $request['path'] === $path),
        ));
    }

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $key = strtoupper($method).' '.parse_url($absUrl, PHP_URL_PATH);
        $this->requests[] = ['method' => strtoupper($method), 'path' => (string) parse_url($absUrl, PHP_URL_PATH), 'params' => $params ?? []];

        if (! isset($this->responses[$key])) {
            return [json_encode(['error' => ['type' => 'api_error', 'message' => "FakeStripe has no response for {$key}"]]), 500, []];
        }

        $response = $this->responses[$key];

        return [json_encode($response instanceof Closure ? $response($params ?? []) : $response), 200, []];
    }
}
