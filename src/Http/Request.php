<?php

declare(strict_types=1);

namespace App\Http;

final class Request
{
    /**
     * @param array<string, mixed> $query PHP transforme les champs "foo[]"/"foo[bar]" en tableaux imbriqués.
     * @param array<string, mixed> $post
     * @param array<string, string> $cookies
     * @param array<string, string> $headers
     * @param array<string, mixed> $files Structure $_FILES (name/tmp_name/error/size par champ).
     */
    private function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $post,
        public readonly array $cookies,
        public readonly array $headers,
        public readonly array $files = [],
    ) {
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, string> $cookies
     * @param array<string, string> $headers
     * @param array<string, mixed> $files
     */
    public static function create(
        string $method,
        string $path,
        array $query = [],
        array $post = [],
        array $cookies = [],
        array $headers = [],
        array $files = [],
    ): self {
        return new self(strtoupper($method), $path, $query, $post, $cookies, $headers, $files);
    }

    public static function fromGlobals(): self
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '/';

        return new self(
            method: strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            path: rawurldecode((string) parse_url($uri, PHP_URL_PATH)),
            query: $_GET,
            post: $_POST,
            cookies: $_COOKIE,
            headers: self::extractHeaders(),
            files: $_FILES,
        );
    }

    /** @return array<string, string> */
    private static function extractHeaders(): array
    {
        if (function_exists('getallheaders')) {
            /** @var array<string, string> $headers */
            $headers = getallheaders() ?: [];

            return $headers;
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = str_replace(' ', '-', ucwords(str_replace('_', ' ', strtolower(substr($key, 5)))));
                $headers[$name] = (string) $value;
            }
        }

        return $headers;
    }

    /** Pour les champs scalaires uniquement — utiliser la propriété $post directement pour "foo[]". */
    public function post(string $key, ?string $default = null): ?string
    {
        $value = $this->post[$key] ?? null;

        return is_scalar($value) ? (string) $value : $default;
    }

    public function cookie(string $key): ?string
    {
        return $this->cookies[$key] ?? null;
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $headerName => $value) {
            if (strcasecmp($headerName, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /** @return array{0: string, 1: string}|null [username, password] */
    public function basicAuthCredentials(): ?array
    {
        $header = $this->header('Authorization');
        if ($header === null || !str_starts_with($header, 'Basic ')) {
            return null;
        }

        $decoded = base64_decode(substr($header, 6), true);
        if ($decoded === false || !str_contains($decoded, ':')) {
            return null;
        }

        [$username, $password] = explode(':', $decoded, 2);

        return [$username, $password];
    }

    public function clientIp(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    public function userAgent(): string
    {
        return (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    }
}
