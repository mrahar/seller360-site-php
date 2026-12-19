<?php

declare(strict_types=1);

use Seller360Site\Transport\Response;
use Seller360Site\Transport\Transport;
use Seller360Site\TransportError;

/**
 * A transport that never touches the network. Answers come from a queue
 * (`push`) or from routes (`on`); every request is recorded.
 */
final class FakeTransport implements Transport
{
    /** @var array<int, array{method: string, url: string, path: string, query: array<string, string>, headers: array<string, string>, body: mixed}> */
    public $requests = [];

    /** @var array<int, Response|Throwable|callable> */
    private $queue = [];

    /** @var array<string, callable> "METHOD path" => handler(request): Response */
    private $routes = [];

    /**
     * Queues an answer (a Response, an exception to throw, or a callable).
     *
     * @param Response|Throwable|callable $answer Answer.
     * @return self
     */
    public function push($answer): self
    {
        $this->queue[] = $answer;
        return $this;
    }

    /**
     * Answers every request to `METHOD path` with a handler.
     *
     * @param string   $method  Method.
     * @param string   $path    Path without query.
     * @param callable $handler Takes the recorded request, returns a Response.
     * @return self
     */
    public function on(string $method, string $path, callable $handler): self
    {
        $this->routes[$method . ' ' . $path] = $handler;
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): Response
    {
        $parts = parse_url($url);
        $query = [];
        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
        }
        $request = [
            'method' => $method,
            'url' => $url,
            'path' => isset($parts['path']) ? rawurldecode($parts['path']) : '',
            'rawPath' => isset($parts['path']) ? $parts['path'] : '',
            'query' => $query,
            'headers' => $headers,
            'body' => $body === null ? null : json_decode($body, true),
            'rawBody' => $body,
        ];
        $this->requests[] = $request;

        $route = $method . ' ' . $request['path'];
        if (isset($this->routes[$route])) {
            return ($this->routes[$route])($request);
        }
        if (!$this->queue) {
            throw new RuntimeException('FakeTransport: no answer for ' . $route);
        }
        $answer = array_shift($this->queue);
        if ($answer instanceof Throwable) {
            throw $answer;
        }
        if (is_callable($answer)) {
            return $answer($request);
        }
        return $answer;
    }

    /**
     * Requests to one `METHOD path`.
     *
     * @param string $method Method.
     * @param string $path   Path.
     * @return array<int, array<string, mixed>>
     */
    public function to(string $method, string $path): array
    {
        return array_values(array_filter($this->requests, static function (array $r) use ($method, $path): bool {
            return $r['method'] === $method && $r['path'] === $path;
        }));
    }

    /**
     * A success answer `{"status":"ok","data":...}` plus extra top-level fields.
     *
     * @param mixed                $data  Data.
     * @param array<string, mixed> $extra Extra fields (`has_more`, `pager`).
     * @return Response
     */
    public static function ok($data, array $extra = []): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(
            array_merge(['status' => 'ok', 'data' => $data], $extra),
            JSON_UNESCAPED_UNICODE
        ));
    }

    /**
     * An error answer.
     *
     * @param int                   $status  HTTP status.
     * @param string                $code    Error code.
     * @param string                $message Persian message.
     * @param array<string, mixed>  $context Context.
     * @param array<string, string> $headers Headers.
     * @return Response
     */
    public static function error(int $status, string $code, string $message = 'خطا', array $context = [], array $headers = []): Response
    {
        $error = [
            'code' => $code,
            'message' => $message,
            'doc_url' => 'https://docs.seller360.ir/errors',
            'request_id' => 'req_test',
        ];
        if ($context) {
            $error['context'] = $context;
        }
        return new Response($status, $headers, (string) json_encode(['status' => 'error', 'error' => $error], JSON_UNESCAPED_UNICODE));
    }

    /**
     * A network failure.
     *
     * @return TransportError
     */
    public static function down(): TransportError
    {
        return new TransportError('connection refused');
    }
}
