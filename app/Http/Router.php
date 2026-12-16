<?php
declare(strict_types=1);

namespace SmsApp\Http;

use SmsApp\Security\Csrf;
use SmsApp\Support\HttpException;

final class Router
{
    /** @var list<array{method: string, regex: string, handler: callable, csrf: bool}> */
    private array $routes = [];

    public function __construct(private readonly Csrf $csrf)
    {
    }

    public function get(string $pattern, callable $handler): void
    {
        $this->add('GET', $pattern, $handler, false);
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->add('POST', $pattern, $handler, true);
    }

    /** Machine-to-machine ingress only; all browser POST routes must use post(). */
    public function postWebhook(string $pattern, callable $handler): void
    {
        $this->add('POST', $pattern, $handler, false);
    }

    public function dispatch(Request $request): Response
    {
        foreach ($this->routes as $route) {
            if ($route['method'] !== $request->method || preg_match($route['regex'], $request->path, $matches) !== 1) {
                continue;
            }
            if ($route['csrf']) {
                $this->csrf->validate($request->csrfToken());
            }
            $params = [];
            foreach ($matches as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = rawurldecode((string) $value);
                }
            }
            $response = ($route['handler'])($request, $params);
            if (!$response instanceof Response) {
                throw new \LogicException('Route handlers must return an HTTP response.');
            }
            return $response;
        }
        throw new HttpException(404, 'not_found', 'The requested page was not found.');
    }

    private function add(string $method, string $pattern, callable $handler, bool $csrf): void
    {
        $pieces = explode('/', trim($pattern, '/'));
        $compiled = [];
        foreach ($pieces as $piece) {
            if (preg_match('/^\{([A-Za-z][A-Za-z0-9_]*)\}$/D', $piece, $match) === 1) {
                $compiled[] = '(?P<' . $match[1] . '>[^/]+)';
            } else {
                $compiled[] = preg_quote($piece, '~');
            }
        }
        $this->routes[] = [
            'method' => $method,
            'regex' => '~^/' . implode('/', $compiled) . '$~D',
            'handler' => $handler,
            'csrf' => $csrf,
        ];
    }
}
