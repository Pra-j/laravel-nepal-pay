<?php

namespace NepalPay\Gateways;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use NepalPay\Contracts\Gateway;
use NepalPay\Exceptions\GatewayException;
use Throwable;

abstract class HttpGateway implements Gateway
{
    /**
     * @param  array{timeout: int, retries: int}  $httpOptions
     */
    public function __construct(
        protected readonly Factory $http,
        protected readonly bool $sandbox,
        protected readonly array $httpOptions,
    ) {}

    protected function client(): PendingRequest
    {
        // TLS verification stays on: there is deliberately no option to disable it.
        return $this->http
            ->timeout($this->httpOptions['timeout'])
            ->connectTimeout(min(5, $this->httpOptions['timeout']))
            ->acceptJson()
            ->withUserAgent('laravel-nepal-pay');
    }

    /**
     * Run a read-only request, retrying only when the connection failed.
     *
     * @param  callable(PendingRequest): Response  $send
     */
    protected function lookup(string $gatewayName, callable $send): Response
    {
        $request = $this->client()->retry(
            $this->httpOptions['retries'] + 1,
            250,
            fn (Throwable $e) => $e instanceof ConnectionException,
            throw: false,
        );

        try {
            return $send($request);
        } catch (ConnectionException $e) {
            throw new GatewayException("Could not reach {$gatewayName}.", previous: $e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function decode(Response $response, string $gatewayName): array
    {
        $body = $response->json();

        if (! is_array($body)) {
            throw new GatewayException("{$gatewayName} returned a non-JSON response (HTTP {$response->status()}).");
        }

        return $body;
    }
}
