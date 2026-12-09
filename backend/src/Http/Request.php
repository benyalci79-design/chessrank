<?php

declare(strict_types=1);

namespace App\Http;

use JsonException;

final class Request
{
    /** @var array<string, string> */
    private array $headers;
    private ?array $json = null;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        private readonly string $rawBody,
        array $headers = []
    ) {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower((string) $name)] = (string) $value;
        }
        $this->headers = $normalized;
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        $path = rtrim($path, '/');
        if ($path === '') {
            $path = '/';
        }

        $headers = [];
        if (function_exists('getallheaders')) {
            $rawHeaders = getallheaders();
            if (is_array($rawHeaders)) {
                $headers = $rawHeaders;
            }
        }
        if ($headers === []) {
            foreach ($_SERVER as $key => $value) {
                if (str_starts_with($key, 'HTTP_')) {
                    $name = str_replace('_', '-', substr($key, 5));
                    $headers[$name] = (string) $value;
                }
            }
        }
        if (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && !isset($headers['Authorization'])) {
            $headers['Authorization'] = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }

        $body = file_get_contents('php://input');
        if ($body === false) {
            $body = '';
        }

        return new self($method, $path, $_GET, $body, $headers);
    }

    /**
     * @return array<string, mixed>
     */
    public function json(): array
    {
        if ($this->json !== null) {
            return $this->json;
        }

        $trimmed = trim($this->rawBody);
        if ($trimmed === '') {
            $this->json = [];
            return $this->json;
        }

        try {
            $decoded = json_decode($trimmed, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ApiException(400, 'INVALID_JSON', 'Request body must be valid JSON.');
        }

        if (!is_array($decoded)) {
            throw new ApiException(400, 'INVALID_JSON', 'Request body must be a JSON object.');
        }

        $this->json = $decoded;
        return $this->json;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function bearerToken(): ?string
    {
        $header = $this->header('Authorization');
        if ($header === null) {
            return null;
        }

        if (preg_match('/^\s*Bearer\s+([A-Za-z0-9._~+\/=-]{16,512})\s*$/i', $header, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    public function queryInt(string $name, int $default): int
    {
        $value = $this->query[$name] ?? null;
        if ($value === null || !is_string($value) || !preg_match('/^\d+$/', $value)) {
            return $default;
        }

        return (int) $value;
    }
}
