<?php
declare(strict_types=1);

namespace App\Plugin\Redis\Hook;

use App\Plugin\Redis\Redis;
use App\Util\Client;
use App\Util\Plugin;
use Kernel\Annotation\Hook;

class Main
{
    public const CACHE_URL = [
        'user/api/index/data',
        'user/api/index/commodity',
        'user/api/index/commodityDetail',
    ];

    #[\Kernel\Annotation\Plugin(state: \Kernel\Annotation\Plugin::START)]
    public function start(): void
    {
        Redis::inst()->getRedis();
    }

    private function canCache(string $route): bool
    {
        // 会话及认证请求不共享缓存。
        return in_array($route, self::CACHE_URL, true)
            && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
            && empty($_COOKIE)
            && empty($_SESSION)
            && empty($_SERVER['HTTP_COOKIE'])
            && empty($_SERVER['HTTP_AUTHORIZATION'])
            && empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])
            && !isset($_SERVER['PHP_AUTH_USER'])
            && !isset($_SERVER['PHP_AUTH_PW']);
    }

    private function cacheKey(string $route): string
    {
        $input = json_encode([
            'url' => Client::getUrl(),
            'route' => $route,
            'get' => $_GET,
        ], JSON_THROW_ON_ERROR);
        return 'redis:public:json:v3:' . hash('sha256', $input);
    }

    private function successResponse(mixed $response): bool
    {
        return is_array($response)
            && isset($response['code'])
            && ($response['code'] === 200 || $response['code'] === '200');
    }

    private function canStoreResponse(): bool
    {
        $status = http_response_code();
        if ($status !== false && $status !== 200) {
            return false;
        }
        foreach (headers_list() as $header) {
            if (stripos($header, 'Set-Cookie:') === 0
                || stripos($header, 'Vary:') === 0
                || (stripos($header, 'Cache-Control:') === 0
                    && preg_match('/\b(private|no-store|no-cache)\b/i', $header))) {
                return false;
            }
        }
        return true;
    }

    #[Hook(point: \App\Consts\Hook::HTTP_ROUTE_RESPONSE)]
    public function routeAccess(string $route, mixed $response): void
    {
        $route = trim($route, '/');
        if (!$this->canCache($route)) {
            return;
        }
        try {
            if (!$this->canStoreResponse()) {
                return;
            }
            $decoded = is_string($response)
                ? json_decode($response, true, 512, JSON_THROW_ON_ERROR)
                : $response;
            if (!$this->successResponse($decoded)) {
                return;
            }
            $config = Plugin::getConfig('Redis');
            $expire = min(3600, (int)($config['expire'] ?? 60));
            if ($expire <= 0) {
                return;
            }
            $body = json_encode($decoded, JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $redis = Redis::inst()->getRedis();
            if ($redis !== null && !@$redis->setex($this->cacheKey($route), $expire, $body)) {
                Redis::inst()->disable('write');
            }
        } catch (\Throwable $e) {
            Redis::inst()->disable('write');
        }
    }

    #[Hook(point: \App\Consts\Hook::KERNEL_INIT)]
    public function routeCache(): void
    {
        $value = $_GET['s'] ?? '';
        if (!is_string($value)) {
            return;
        }
        $route = trim($value, '/');
        if (!$this->canCache($route) || headers_sent()) {
            return;
        }
        try {
            $redis = Redis::inst()->getRedis();
            if ($redis === null) {
                return;
            }
            $response = @$redis->get($this->cacheKey($route));
            if ($response === false) {
                return;
            }
            if (!is_string($response)) {
                Redis::inst()->disable('read');
                return;
            }
            $decoded = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
            if (!$this->successResponse($decoded)) {
                return;
            }
            $body = json_encode($decoded, JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            Redis::inst()->disable('read');
            return;
        }
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo $body;
        exit;
    }
}
