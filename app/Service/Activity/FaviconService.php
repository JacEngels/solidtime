<?php

declare(strict_types=1);

namespace App\Service\Activity;

use Closure;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Fetches the favicon of a website so the activity timeline can show it.
 *
 * Only public websites are contacted: the host must resolve to public IP addresses only, the connection is pinned to
 * the checked address (no DNS rebinding) and redirects are followed manually, each one checked again.
 */
class FaviconService
{
    private const int MAX_REDIRECTS = 3;

    private const int MAX_PAGE_BYTES = 512 * 1024;

    private const int MAX_ICON_BYTES = 100 * 1024;

    private const array IMAGE_TYPES = [
        'image/png' => 'image/png',
        'image/jpeg' => 'image/jpeg',
        'image/webp' => 'image/webp',
        'image/gif' => 'image/gif',
        'image/x-icon' => 'image/x-icon',
        'image/vnd.microsoft.icon' => 'image/vnd.microsoft.icon',
        'image/svg+xml' => 'image/svg+xml',
    ];

    /**
     * @var Closure(string): array<int, string> Resolves a host name to its IP addresses
     */
    private Closure $resolver;

    /**
     * @param  (Closure(string): array<int, string>)|null  $resolver
     */
    public function __construct(?Closure $resolver = null)
    {
        $this->resolver = $resolver ?? static function (string $host): array {
            $ips = [];
            foreach (dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                if (is_string($ip)) {
                    $ips[] = $ip;
                }
            }

            return $ips;
        };
    }

    /**
     * Whether the value is a plain domain name (no scheme, port, path or IP address)
     */
    public function isValidDomain(string $domain): bool
    {
        if (strlen($domain) > 253 || filter_var($domain, FILTER_VALIDATE_IP) !== false) {
            return false;
        }

        return preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $domain) === 1;
    }

    /**
     * The favicon of the domain as data URL, or null if it could not be found
     */
    public function fetch(string $domain): ?string
    {
        if (! $this->isValidDomain($domain)) {
            return null;
        }

        try {
            $candidates = [];
            $page = $this->get('https://'.$domain.'/', self::MAX_PAGE_BYTES);
            if ($page !== null) {
                $candidates = $this->iconLinks($page['body'], $page['url']);
            }
            $candidates[] = 'https://'.$domain.'/favicon.ico';

            foreach (array_unique($candidates) as $candidate) {
                $icon = $this->get($candidate, self::MAX_ICON_BYTES);
                if ($icon === null) {
                    continue;
                }
                $dataUrl = $this->toDataUrl($icon['body'], $icon['type']);
                if ($dataUrl !== null) {
                    return $dataUrl;
                }
            }
        } catch (Throwable $exception) {
            Log::debug('Fetching favicon failed', ['domain' => $domain, 'exception' => $exception->getMessage()]);
        }

        return null;
    }

    /**
     * Icon URLs declared in the HTML of a page, best first (sized icons around 32-64 px, then the rest)
     *
     * @return array<int, string>
     */
    public function iconLinks(string $html, string $baseUrl): array
    {
        if (preg_match_all('/<link\b[^>]*>/i', $html, $matches) === false) {
            return [];
        }
        $links = [];
        foreach ($matches[0] as $tag) {
            if (preg_match('/\brel\s*=\s*["\']?([^"\'>]+)/i', $tag, $rel) !== 1) {
                continue;
            }
            $rels = preg_split('/\s+/', strtolower(trim($rel[1]))) ?: [];
            if (! in_array('icon', $rels, true) && ! in_array('apple-touch-icon', $rels, true)) {
                continue;
            }
            if (preg_match('/\bhref\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $href) !== 1) {
                continue;
            }
            $url = $this->resolveUrl(html_entity_decode($href[2] ?? '' ?: ($href[3] ?? '' ?: ($href[4] ?? ''))), $baseUrl);
            if ($url === null) {
                continue;
            }
            $size = 0;
            if (preg_match('/\bsizes\s*=\s*["\']?(\d+)x\d+/i', $tag, $sizes) === 1) {
                $size = (int) $sizes[1];
            }
            // Prefer small sized icons, then unsized ones, then large (apple touch) icons
            $score = $size >= 16 && $size <= 64 ? 0 : ($size === 0 && in_array('icon', $rels, true) ? 1 : 2);
            $links[] = ['url' => $url, 'score' => $score];
        }
        usort($links, fn (array $a, array $b): int => $a['score'] <=> $b['score']);

        return array_map(fn (array $link): string => $link['url'], $links);
    }

    private function resolveUrl(string $href, string $baseUrl): ?string
    {
        $href = trim($href);
        if ($href === '' || str_starts_with($href, 'data:')) {
            return null;
        }
        if (preg_match('/^https?:\/\//i', $href) === 1) {
            return $href;
        }
        $base = parse_url($baseUrl);
        if (! is_array($base) || ! isset($base['scheme'], $base['host'])) {
            return null;
        }
        $origin = $base['scheme'].'://'.$base['host'].(isset($base['port']) ? ':'.$base['port'] : '');
        if (str_starts_with($href, '//')) {
            return $base['scheme'].':'.$href;
        }
        if (str_starts_with($href, '/')) {
            return $origin.$href;
        }
        $path = $base['path'] ?? '/';
        $directory = substr($path, 0, (int) strrpos($path, '/') + 1);

        return $origin.($directory === '' ? '/' : $directory).$href;
    }

    /**
     * GET a public URL, following redirects; null on errors, non-public hosts or too large responses
     *
     * @return array{body: string, type: string, url: string}|null
     */
    private function get(string $url, int $maxBytes): ?array
    {
        for ($redirect = 0; $redirect <= self::MAX_REDIRECTS; $redirect++) {
            $parts = parse_url($url);
            if (! is_array($parts) || ! isset($parts['host']) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
                return null;
            }
            if (isset($parts['port']) || isset($parts['user']) || isset($parts['pass'])) {
                return null;
            }
            $host = strtolower($parts['host']);
            $ip = $this->publicIp($host);
            if ($ip === null) {
                return null;
            }
            $port = strtolower($parts['scheme']) === 'https' ? 443 : 80;

            try {
                $response = Http::withOptions([
                    'allow_redirects' => false,
                    // Connect to the checked address, not to whatever the host resolves to next
                    'curl' => [CURLOPT_RESOLVE => [$host.':'.$port.':'.(str_contains($ip, ':') ? '['.$ip.']' : $ip)]],
                    // Abort downloads that get too large
                    'progress' => function (int $downloadTotal, int $downloaded) use ($maxBytes): void {
                        if ($downloadTotal > $maxBytes || $downloaded > $maxBytes) {
                            throw new RuntimeException('Response too large');
                        }
                    },
                ])
                    ->withHeaders(['User-Agent' => 'solidtime favicon fetcher', 'Accept' => '*/*'])
                    ->connectTimeout(2)
                    ->timeout(3)
                    ->get($url);
            } catch (Throwable) {
                return null;
            }

            if ($response->redirect()) {
                $location = $response->header('Location');
                if ($location === '') {
                    return null;
                }
                $url = $this->resolveUrl($location, $url) ?? '';

                continue;
            }
            if (! $response->successful()) {
                return null;
            }
            $body = $response->body();
            if (strlen($body) > $maxBytes) {
                return null;
            }

            return [
                'body' => $body,
                'type' => strtolower(trim(explode(';', $response->header('Content-Type'))[0])),
                'url' => $url,
            ];
        }

        return null;
    }

    /**
     * The first IP address of the host if all its addresses are public, otherwise null
     */
    private function publicIp(string $host): ?string
    {
        $ips = ($this->resolver)($host);
        if ($ips === []) {
            return null;
        }
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return null;
            }
        }

        return $ips[0];
    }

    private function toDataUrl(string $body, string $type): ?string
    {
        if ($body === '') {
            return null;
        }
        $mime = self::IMAGE_TYPES[$type] ?? $this->sniffType($body);
        if ($mime === null) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode($body);
    }

    /**
     * Image type by its first bytes, for servers that send icons with a wrong content type
     */
    private function sniffType(string $body): ?string
    {
        return match (true) {
            str_starts_with($body, "\x89PNG") => 'image/png',
            str_starts_with($body, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($body, "\x00\x00\x01\x00") => 'image/x-icon',
            str_starts_with($body, 'GIF8') => 'image/gif',
            str_starts_with($body, 'RIFF') && substr($body, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
    }
}
