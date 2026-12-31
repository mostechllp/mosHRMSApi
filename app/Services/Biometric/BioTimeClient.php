<?php

namespace App\Services\Biometric;

use App\Models\BiometricServer;
use Carbon\CarbonInterface;
use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Read-only client for the ZKTeco BioTime 8.5 REST API.
 */
class BioTimeClient
{
    private const AUTH = [
        'jwt' => ['path' => '/jwt-api-token-auth/', 'scheme' => 'JWT'],
        'token' => ['path' => '/api-token-auth/', 'scheme' => 'Token'],
    ];

    private const TOKEN_TTL_MINUTES = 60;

    public function __construct(private readonly BiometricServer $server)
    {
        if (!preg_match('#^https?://#i', (string) $server->base_url)) {
            throw new BioTimeException('The BioTime URL must start with http:// or https://.');
        }

        if (!isset(self::AUTH[$this->authType()])) {
            throw new BioTimeException("Unsupported BioTime auth type \"{$server->auth_type}\".");
        }
    }

    /**
     * Log in with the saved credentials and read one punch record.
     *
     * @return array{total_transactions: int|null, sample: array|null}
     */
    public function testConnection(): array
    {
        Cache::forget($this->tokenCacheKey());

        $page = $this->getPage('/iclock/api/transactions/', ['page' => 1, 'page_size' => 1]);

        return [
            'total_transactions' => isset($page['count']) ? (int) $page['count'] : null,
            'sample' => $page['data'][0] ?? null,
        ];
    }

    /**
     * Punches made between two moments, converted to the BioTime server's local time.
     *
     * @return Generator<int, array>
     */
    public function transactions(CarbonInterface $from, ?CarbonInterface $to = null, int $pageSize = 200): Generator
    {
        $query = ['start_time' => $this->toServerTime($from)];

        if ($to) {
            $query['end_time'] = $this->toServerTime($to);
        }

        return $this->paginate('/iclock/api/transactions/', $query, $pageSize);
    }

    /**
     * @return Generator<int, array>
     */
    public function employees(int $pageSize = 200): Generator
    {
        return $this->paginate('/personnel/api/employees/', [], $pageSize);
    }

    private function paginate(string $path, array $query, int $pageSize): Generator
    {
        $previousRows = null;

        for ($page = 1; ; $page++) {
            // Pages are requested by number: "next" may hold an internal host we cannot reach.
            $body = $this->getPage($path, $query + ['page' => $page, 'page_size' => $pageSize]);
            $rows = $body['data'];

            if ($rows !== [] && $rows === $previousRows) {
                throw new BioTimeException("BioTime returned the same page twice for {$path}.");
            }

            foreach ($rows as $row) {
                yield $row;
            }

            if ($rows === [] || empty($body['next'])) {
                return;
            }

            $previousRows = $rows;
        }
    }

    private function getPage(string $path, array $query): array
    {
        $response = $this->send(fn () => $this->authorized()->get($path, $query), $path);

        if ($response->status() === 401) {
            // The cached token expired or was revoked: log in again, once.
            Cache::forget($this->tokenCacheKey());
            $response = $this->send(fn () => $this->authorized()->get($path, $query), $path);
        }

        $this->ensureSuccessful($response, $path);
        $body = $response->json();

        if (!is_array($body) || !is_array($body['data'] ?? null) || (int) ($body['code'] ?? 0) !== 0) {
            throw new BioTimeException("BioTime returned an unexpected response for {$path}.");
        }

        return $body;
    }

    private function token(): string
    {
        $key = $this->tokenCacheKey();

        if ($cached = Cache::get($key)) {
            try {
                return Crypt::decryptString($cached);
            } catch (Throwable) {
                Cache::forget($key);
            }
        }

        $path = self::AUTH[$this->authType()]['path'];
        $response = $this->send(fn () => $this->http()->post($path, [
            'username' => $this->server->username,
            'password' => $this->server->password,
        ]), $path);

        if (in_array($response->status(), [400, 401, 403], true)) {
            throw new BioTimeException('BioTime rejected the username or password.');
        }

        $this->ensureSuccessful($response, $path);
        $token = $response->json('token');

        if (!is_string($token) || $token === '') {
            throw new BioTimeException('BioTime login did not return a token.');
        }

        Cache::put($key, Crypt::encryptString($token), now()->addMinutes(self::TOKEN_TTL_MINUTES));

        return $token;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim($this->server->base_url, '/'))
            ->acceptJson()
            ->asJson()
            ->connectTimeout(10)
            ->timeout(30)
            // Never forward credentials to another address.
            ->withoutRedirecting()
            ->retry(
                3,
                fn (int $attempt) => $attempt * 500,
                fn (Throwable $e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException
                        && ($e->response->serverError() || $e->response->status() === 429)),
                throw: false
            );
    }

    private function authorized(): PendingRequest
    {
        return $this->http()->withToken($this->token(), self::AUTH[$this->authType()]['scheme']);
    }

    private function send(callable $request, string $path): Response
    {
        try {
            return $request();
        } catch (ConnectionException $e) {
            throw new BioTimeException("Could not reach the BioTime server for {$path}.", 0, $e);
        }
    }

    private function ensureSuccessful(Response $response, string $path): void
    {
        if (!$response->successful()) {
            throw new BioTimeException("BioTime returned HTTP {$response->status()} for {$path}.", $response->status());
        }
    }

    private function toServerTime(CarbonInterface $time): string
    {
        return $time->copy()->setTimezone($this->server->timezone ?: 'Asia/Dubai')->format('Y-m-d H:i:s');
    }

    private function authType(): string
    {
        return $this->server->auth_type ?: 'jwt';
    }

    private function tokenCacheKey(): string
    {
        // Keyed by the credentials, so changing them never reuses an old token.
        return 'biotime_token_' . hash_hmac('sha256', implode('|', [
            $this->server->base_url,
            $this->authType(),
            $this->server->username,
            $this->server->password,
        ]), (string) config('app.key'));
    }
}
