<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;

/**
 * Calls the REST API (v1) of this application in-process with the currently authenticated user.
 *
 * The MCP tools use this instead of the models directly, so that every tool goes through exactly the same
 * authentication, permission checks, validation and side effects (e.g. recalculating the spent time) as the API.
 */
class InternalApi
{
    public function __construct(
        private readonly Application $app,
    ) {}

    /**
     * @param  array<string, mixed>  $query
     */
    public function get(string $path, array $query = []): InternalApiResponse
    {
        return $this->request('GET', $path, $query);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public function post(string $path, array $body = []): InternalApiResponse
    {
        return $this->request('POST', $path, [], $body);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public function put(string $path, array $body = []): InternalApiResponse
    {
        return $this->request('PUT', $path, [], $body);
    }

    public function delete(string $path): InternalApiResponse
    {
        return $this->request('DELETE', $path);
    }

    /**
     * Fetches all pages of a paginated index endpoint (up to a limit)
     *
     * @param  array<string, mixed>  $query
     * @return InternalApiResponse The response of the last page, with the data of all pages
     */
    public function getAllPages(string $path, array $query = [], int $maxPages = 20): InternalApiResponse
    {
        $data = [];
        $page = 1;
        do {
            $response = $this->get($path, [...$query, 'page' => $page]);
            if (! $response->successful()) {
                return $response;
            }
            /** @var array<int, mixed> $pageData */
            $pageData = $response->json('data', []);
            array_push($data, ...$pageData);
            $lastPage = (int) $response->json('meta.last_page', 1);
            $page++;
        } while ($page <= $lastPage && $page <= $maxPages);

        return new InternalApiResponse($response->status, ['data' => $data]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $body
     */
    public function request(string $method, string $path, array $query = [], ?array $body = null): InternalApiResponse
    {
        /** @var Request $originalRequest */
        $originalRequest = $this->app->make('request');

        $uri = '/api/v1/'.ltrim($path, '/');
        $query = array_filter($query, fn (mixed $value): bool => $value !== null);
        if ($query !== []) {
            $uri .= '?'.http_build_query($query);
        }

        $server = [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => $originalRequest->server('REMOTE_ADDR', '127.0.0.1'),
        ];
        $authorization = $originalRequest->headers->get('Authorization');
        if ($authorization !== null) {
            $server['HTTP_AUTHORIZATION'] = $authorization;
        }

        $subRequest = Request::create(
            $uri,
            $method,
            [],
            [],
            [],
            $server,
            $body !== null ? json_encode($body, JSON_THROW_ON_ERROR) : null
        );

        try {
            $response = $this->app->make(Kernel::class)->handle($subRequest);
        } finally {
            $this->app->instance('request', $originalRequest);
            Facade::clearResolvedInstance('request');
        }

        $content = $response->getContent();
        $decoded = is_string($content) && $content !== '' ? json_decode($content, true) : null;

        return new InternalApiResponse($response->getStatusCode(), is_array($decoded) ? $decoded : null);
    }
}
