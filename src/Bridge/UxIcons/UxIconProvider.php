<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Bridge\UxIcons;

use LiveUX\MenuBuilderBundle\Contract\IconProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\UX\Icons\IconRendererInterface;

final class UxIconProvider implements IconProviderInterface
{
    private const string ICONIFY_ENDPOINT = 'https://api.iconify.design';
    private const string LOCAL_NAME_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,79}\z/i';
    private const string LOCKABLE_ICON_PATTERN = '/^([a-z0-9][a-z0-9-]{0,39}):([a-z0-9][a-z0-9-]{0,79})\z/i';
    private const string LOCAL_PREFIXED_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,39}(?::[a-z0-9][a-z0-9_-]{0,79})+\z/i';
    private const string CSS_ICON_PREFIX_PATTERN = '/^(?:fa|bi|ri|ti|icon)-/i';
    private const int REMOTE_CACHE_TTL = 3600;
    private const int MAX_SINGLE_RESPONSE_BYTES = 262144; // 256 KB
    private const int MAX_BATCH_RESPONSE_BYTES = 1048576; // 1 MB
    private const int MAX_SVG_BODY_BYTES = 65536; // 64 KB
    private const int MAX_ICONIFY_QUERY_CHARS = 400;
    private const int MAX_SVG_DOM_DEPTH = 24;
    private const int MAX_SVG_DOM_ELEMENTS = 500;

    /** @var array<string, string> lowercase => canonical SVG element name */
    private const array ALLOWED_SVG_TAGS = [
        'g' => 'g',
        'path' => 'path',
        'circle' => 'circle',
        'ellipse' => 'ellipse',
        'rect' => 'rect',
        'line' => 'line',
        'polyline' => 'polyline',
        'polygon' => 'polygon',
        'defs' => 'defs',
        'clippath' => 'clipPath',
        'mask' => 'mask',
        'lineargradient' => 'linearGradient',
        'radialgradient' => 'radialGradient',
        'stop' => 'stop',
    ];

    /** @var array<string, string> lowercase => canonical SVG attribute name */
    private const array ALLOWED_SVG_ATTRS = [
        'd' => 'd',
        'fill' => 'fill',
        'fill-opacity' => 'fill-opacity',
        'fill-rule' => 'fill-rule',
        'stroke' => 'stroke',
        'stroke-width' => 'stroke-width',
        'stroke-linecap' => 'stroke-linecap',
        'stroke-linejoin' => 'stroke-linejoin',
        'stroke-miterlimit' => 'stroke-miterlimit',
        'stroke-dasharray' => 'stroke-dasharray',
        'stroke-dashoffset' => 'stroke-dashoffset',
        'stroke-opacity' => 'stroke-opacity',
        'opacity' => 'opacity',
        'transform' => 'transform',
        'cx' => 'cx',
        'cy' => 'cy',
        'r' => 'r',
        'rx' => 'rx',
        'ry' => 'ry',
        'x' => 'x',
        'y' => 'y',
        'x1' => 'x1',
        'y1' => 'y1',
        'x2' => 'x2',
        'y2' => 'y2',
        'width' => 'width',
        'height' => 'height',
        'points' => 'points',
        'clip-rule' => 'clip-rule',
        'clip-path' => 'clip-path',
        'mask' => 'mask',
        'id' => 'id',
        'offset' => 'offset',
        'stop-color' => 'stop-color',
        'stop-opacity' => 'stop-opacity',
        'gradientunits' => 'gradientUnits',
        'gradienttransform' => 'gradientTransform',
        'fx' => 'fx',
        'fy' => 'fy',
        'fr' => 'fr',
        'vector-effect' => 'vector-effect',
        'paint-order' => 'paint-order',
    ];

    /**
     * @param list<string> $remotePrefixes
     */
    public function __construct(
        private readonly IconRendererInterface $iconRenderer,
        private readonly string $iconDir,
        private readonly ?HttpClientInterface $httpClient = null,
        private readonly ?CacheInterface $cache = null,
        private readonly bool $remoteSearchEnabled = true,
        private readonly array $remotePrefixes = ['lucide', 'tabler', 'heroicons', 'bi'],
        private readonly bool $allowLock = true,
    ) {
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function isRemoteSearchAvailable(): bool
    {
        return $this->remoteSearchEnabled && $this->httpClient !== null;
    }

    public function isLockAllowed(): bool
    {
        return $this->allowLock && $this->iconDir !== '' && $this->httpClient !== null;
    }

    public function getRemotePrefixes(): array
    {
        return $this->remotePrefixes;
    }

    public function render(string $name, array $attributes = []): string
    {
        $trimmed = trim($name);
        if ($trimmed === '' || preg_match(self::CSS_ICON_PREFIX_PATTERN, $trimmed) === 1) {
            return '';
        }

        if (str_contains($trimmed, ':')) {
            if (preg_match(self::LOCKABLE_ICON_PATTERN, $trimmed, $matches) === 1) {
                $prefix = strtolower($matches[1]);
                $normalized = $prefix . ':' . strtolower($matches[2]);
                if (!$this->isIconLocked($normalized) && (!$this->remoteSearchEnabled || !$this->isPrefixAllowed($prefix))) {
                    return '';
                }
                $trimmed = $normalized;
            } elseif (preg_match(self::LOCAL_PREFIXED_PATTERN, $trimmed) === 1 && $this->isIconLocked($trimmed)) {
                $trimmed = strtolower($trimmed);
            } else {
                return '';
            }
        } elseif (preg_match(self::LOCAL_NAME_PATTERN, $trimmed) !== 1) {
            return '';
        }

        try {
            return $this->iconRenderer->renderIcon($trimmed, $attributes);
        } catch (\Throwable) {
            return '';
        }
    }

    public function warmAndRender(string $name, int $size = 18): string
    {
        $safeSize = (string) min(48, max(10, $size));

        return $this->render($name, [
            'class' => 'lmb-icon',
            'width' => $safeSize,
            'height' => $safeSize,
            'aria-hidden' => 'true',
        ]);
    }

    public function isIconLocked(string $name): bool
    {
        $targetPath = $this->resolveLocalSvgPath($name);

        return $targetPath !== null && !is_link($targetPath) && is_file($targetPath);
    }

    public function searchRemote(string $query, ?string $prefix = null, int $limit = 36): array
    {
        $trimmed = trim($query);
        if (!$this->isRemoteSearchAvailable() || mb_strlen($trimmed, 'UTF-8') < 2) {
            return ['items' => [], 'total' => 0];
        }

        $safeLimit = min(48, max(1, $limit));
        $safePrefix = $this->resolveAllowedPrefix($prefix);
        if ($prefix !== null && trim($prefix) !== '' && $safePrefix === null) {
            return ['items' => [], 'total' => 0];
        }

        $result = $this->loadCachedSearch($trimmed, $safePrefix, $safeLimit);

        // Compute live lock status fresh so recently imported icons show as locked immediately.
        $enriched = [];
        foreach ($result['items'] as $entry) {
            $enriched[] = [
                'name' => $entry['name'],
                'svg' => $entry['svg'],
                'locked' => $this->isIconLocked($entry['name']),
            ];
        }

        return [
            'items' => $enriched,
            'total' => $result['total'],
        ];
    }

    public function lockIcon(string $name): array
    {
        $trimmed = strtolower(trim($name));
        if (preg_match(self::LOCKABLE_ICON_PATTERN, $trimmed, $matches) !== 1) {
            return ['locked' => false, 'alreadyLocked' => false, 'path' => null, 'svg' => ''];
        }

        $prefix = $matches[1];
        $short = $matches[2];
        if (!$this->isPrefixAllowed($prefix)) {
            return ['locked' => false, 'alreadyLocked' => false, 'path' => null, 'svg' => ''];
        }

        $relativePath = $prefix . '/' . $short . '.svg';
        $targetPath = $this->resolveLocalSvgPath($trimmed);
        if ($targetPath === null) {
            return ['locked' => false, 'alreadyLocked' => false, 'path' => null, 'svg' => ''];
        }

        if (!is_link($targetPath) && is_file($targetPath)) {
            return [
                'locked' => true,
                'alreadyLocked' => true,
                'path' => $relativePath,
                'svg' => $this->warmAndRender($trimmed, 18),
            ];
        }

        if (!$this->isLockAllowed()) {
            return ['locked' => false, 'alreadyLocked' => false, 'path' => null, 'svg' => ''];
        }

        $safeSvg = $this->fetchSingleIconifySvgFile($prefix, $short);
        if ($safeSvg === null || !$this->writeIconAtomically($targetPath, $safeSvg)) {
            return ['locked' => false, 'alreadyLocked' => false, 'path' => null, 'svg' => ''];
        }

        $previewSvg = $this->warmAndRender($trimmed, 18);

        return [
            'locked' => true,
            'alreadyLocked' => false,
            'path' => $relativePath,
            'svg' => $previewSvg !== '' ? $previewSvg : $safeSvg,
        ];
    }

    /**
     * @return array{items: list<array{name: string, svg: string}>, total: int}
     */
    private function loadCachedSearch(string $query, ?string $prefix, int $limit): array
    {
        if ($this->cache === null) {
            $fetched = $this->fetchRemoteSearch($query, $prefix, $limit);

            return ['items' => $fetched['items'], 'total' => $fetched['total']];
        }

        $cacheKey = 'liveux_mb_iconify_v4_' . substr(
            hash('sha256', mb_strtolower($query, 'UTF-8') . '|' . ($prefix ?? implode(',', $this->remotePrefixes)) . '|' . $limit),
            0,
            28,
        );

        /** @var array{items: list<array{name: string, svg: string}>, total: int} $result */
        $result = $this->cache->get($cacheKey, function (ItemInterface $item, bool &$save) use ($query, $prefix, $limit): array {
            $fetched = $this->fetchRemoteSearch($query, $prefix, $limit);
            if (!$fetched['ok']) {
                $save = false;
            } else {
                $item->expiresAfter(self::REMOTE_CACHE_TTL);
            }

            return ['items' => $fetched['items'], 'total' => $fetched['total']];
        });

        return $result;
    }

    private function resolveAllowedPrefix(?string $prefix): ?string
    {
        if ($prefix === null || trim($prefix) === '') {
            return null;
        }

        $normalized = strtolower(trim($prefix));
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,39}\z/', $normalized) !== 1) {
            return null;
        }

        return $this->isPrefixAllowed($normalized) ? $normalized : null;
    }

    private function isPrefixAllowed(string $prefix): bool
    {
        if ($this->remotePrefixes === []) {
            return true;
        }

        return in_array(strtolower($prefix), $this->remotePrefixes, true);
    }

    private function resolveLocalSvgPath(string $name): ?string
    {
        if ($this->iconDir === '') {
            return null;
        }

        $trimmed = trim($name);
        if (preg_match(self::LOCKABLE_ICON_PATTERN, $trimmed, $matches) === 1) {
            return rtrim($this->iconDir, '/\\') . '/' . strtolower($matches[1]) . '/' . strtolower($matches[2]) . '.svg';
        }

        if (preg_match(self::LOCAL_PREFIXED_PATTERN, $trimmed) === 1) {
            $segments = array_map('strtolower', explode(':', $trimmed));

            return rtrim($this->iconDir, '/\\') . '/' . implode('/', $segments) . '.svg';
        }

        if (preg_match(self::LOCAL_NAME_PATTERN, $trimmed) === 1) {
            return rtrim($this->iconDir, '/\\') . '/' . $trimmed . '.svg';
        }

        return null;
    }

    private function writeIconAtomically(string $targetPath, string $svgContent): bool
    {
        if (is_link($targetPath)) {
            return false;
        }

        if (!is_dir($this->iconDir) && !@mkdir($this->iconDir, 0755, true) && !is_dir($this->iconDir)) {
            return false;
        }

        $realBase = realpath($this->iconDir);
        if ($realBase === false || is_link($this->iconDir)) {
            return false;
        }

        $targetDir = \dirname($targetPath);
        if (is_link($targetDir)) {
            return false;
        }

        if (!is_dir($targetDir) && !@mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            return false;
        }

        $realTargetDir = realpath($targetDir);
        if ($realTargetDir === false) {
            return false;
        }

        $normalizedBase = rtrim(str_replace('\\', '/', $realBase), '/');
        $normalizedDir = rtrim(str_replace('\\', '/', $realTargetDir), '/');
        if ($normalizedDir !== $normalizedBase && !str_starts_with($normalizedDir, $normalizedBase . '/')) {
            return false;
        }

        $tmpPath = $targetPath . '.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmpPath, $svgContent, \LOCK_EX) === false) {
            @unlink($tmpPath);

            return false;
        }

        if (!@rename($tmpPath, $targetPath)) {
            @unlink($tmpPath);

            // If another concurrent request won the race and wrote the exact target SVG, treat as success.
            return !is_link($targetPath) && is_file($targetPath);
        }

        return true;
    }

    /**
     * @return array{ok: bool, items: list<array{name: string, svg: string}>, total: int}
     */
    private function fetchRemoteSearch(string $query, ?string $prefix, int $limit): array
    {
        if ($this->httpClient === null) {
            return ['ok' => false, 'items' => [], 'total' => 0];
        }

        $queryParams = [
            'query' => $query,
            'limit' => $limit,
        ];
        if ($prefix !== null) {
            $queryParams['prefix'] = $prefix;
        } elseif ($this->remotePrefixes !== []) {
            $queryParams['prefixes'] = implode(',', $this->remotePrefixes);
        }

        $data = $this->requestJson(self::ICONIFY_ENDPOINT . '/search', $queryParams, self::MAX_BATCH_RESPONSE_BYTES);
        if ($data === null) {
            return ['ok' => false, 'items' => [], 'total' => 0];
        }

        $rawIcons = isset($data['icons']) && is_array($data['icons']) ? $data['icons'] : [];
        $total = isset($data['total']) && is_int($data['total']) ? $data['total'] : count($rawIcons);

        $grouped = [];
        $orderedNames = [];
        $seenNames = [];
        foreach ($rawIcons as $fullName) {
            if (!is_string($fullName) || preg_match(self::LOCKABLE_ICON_PATTERN, $fullName, $matches) !== 1) {
                continue;
            }
            $set = strtolower($matches[1]);
            $short = strtolower($matches[2]);
            if (!$this->isPrefixAllowed($set)) {
                continue;
            }
            $normalizedFull = $set . ':' . $short;
            if (isset($seenNames[$normalizedFull])) {
                continue;
            }
            $seenNames[$normalizedFull] = true;
            $grouped[$set][] = $short;
            $orderedNames[] = $normalizedFull;
        }

        if ($grouped === []) {
            return ['ok' => true, 'items' => [], 'total' => $total];
        }

        $svgMap = $this->fetchIconifyBatchSvgs($grouped);
        $items = [];
        foreach ($orderedNames as $fullName) {
            if (isset($svgMap[$fullName])) {
                $items[] = [
                    'name' => $fullName,
                    'svg' => $svgMap[$fullName],
                ];
            }
        }

        return [
            'ok' => $items !== [],
            'items' => $items,
            'total' => $total,
        ];
    }

    private function fetchSingleIconifySvgFile(string $prefix, string $short): ?string
    {
        $payload = $this->requestJson(
            self::ICONIFY_ENDPOINT . '/' . rawurlencode($prefix) . '.json',
            ['icons' => $short],
            self::MAX_SINGLE_RESPONSE_BYTES,
        );
        if ($payload === null) {
            return null;
        }

        $meta = $this->resolveIconMeta($payload, $short);
        if ($meta === null) {
            return null;
        }

        $idPrefix = 'lmb_' . substr(hash('sha256', $prefix . ':' . $short), 0, 8) . '_';
        $safeBody = $this->sanitizeSvgBody($meta['body'], $idPrefix);
        if ($safeBody === '') {
            return null;
        }

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="%s %s %s %s">%s</svg>',
            $this->formatViewBoxNumber($meta['left']),
            $this->formatViewBoxNumber($meta['top']),
            $this->formatViewBoxNumber(max(1.0, $meta['width'])),
            $this->formatViewBoxNumber(max(1.0, $meta['height'])),
            $safeBody,
        );
    }

    /**
     * Fires Iconify icon-set batch requests concurrently and resolves icons + aliases.
     *
     * @param array<string, list<string>> $grouped prefix => short icon names
     *
     * @return array<string, string> fullName => sanitized preview SVG string
     */
    private function fetchIconifyBatchSvgs(array $grouped): array
    {
        if ($this->httpClient === null) {
            return [];
        }

        $pending = [];
        foreach ($grouped as $set => $shortNames) {
            foreach ($this->chunkIconNamesByUrlLength(array_values(array_unique($shortNames))) as $chunk) {
                try {
                    $pending[] = [
                        'set' => $set,
                        'requested' => $chunk,
                        'response' => $this->httpClient->request('GET', self::ICONIFY_ENDPOINT . '/' . rawurlencode($set) . '.json', [
                            'query' => ['icons' => implode(',', $chunk)],
                            'timeout' => 3.5,
                            'max_duration' => 5.0,
                            'max_redirects' => 0,
                            'headers' => ['Accept' => 'application/json'],
                        ]),
                    ];
                } catch (\Throwable) {
                    continue;
                }
            }
        }

        $svgMap = [];
        foreach ($pending as $entry) {
            $payload = $this->readBoundedJsonResponse($entry['response'], self::MAX_BATCH_RESPONSE_BYTES);
            if ($payload === null) {
                continue;
            }

            foreach ($entry['requested'] as $short) {
                $meta = $this->resolveIconMeta($payload, $short);
                if ($meta === null) {
                    continue;
                }

                $fullName = $entry['set'] . ':' . $short;
                $idPrefix = 'lmb_' . substr(hash('sha256', $fullName), 0, 8) . '_';
                $safeBody = $this->sanitizeSvgBody($meta['body'], $idPrefix);
                if ($safeBody === '') {
                    continue;
                }

                $svgMap[$fullName] = sprintf(
                    '<svg class="lmb-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="%s %s %s %s" fill="currentColor" aria-hidden="true">%s</svg>',
                    $this->formatViewBoxNumber($meta['left']),
                    $this->formatViewBoxNumber($meta['top']),
                    $this->formatViewBoxNumber(max(1.0, $meta['width'])),
                    $this->formatViewBoxNumber(max(1.0, $meta['height'])),
                    $safeBody,
                );
            }
        }

        return $svgMap;
    }

    /**
     * @param list<string> $names
     *
     * @return list<list<string>>
     */
    private function chunkIconNamesByUrlLength(array $names): array
    {
        $chunks = [];
        $current = [];
        $currentLen = 0;

        foreach ($names as $name) {
            $addLen = strlen($name) + ($current === [] ? 0 : 1);
            if ($current !== [] && ($currentLen + $addLen > self::MAX_ICONIFY_QUERY_CHARS || count($current) >= 25)) {
                $chunks[] = $current;
                $current = [];
                $currentLen = 0;
            }
            $current[] = $name;
            $currentLen += $addLen;
        }

        if ($current !== []) {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<mixed, mixed>|null
     */
    private function requestJson(string $url, array $query, int $maxBytes): ?array
    {
        if ($this->httpClient === null) {
            return null;
        }

        try {
            $response = $this->httpClient->request('GET', $url, [
                'query' => $query,
                'timeout' => 3.5,
                'max_duration' => 5.0,
                'max_redirects' => 0,
                'headers' => ['Accept' => 'application/json'],
            ]);

            return $this->readBoundedJsonResponse($response, $maxBytes);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Streams the response incrementally to enforce $maxBytes even on chunked responses without Content-Length.
     *
     * @return array<mixed, mixed>|null
     */
    private function readBoundedJsonResponse(\Symfony\Contracts\HttpClient\ResponseInterface $response, int $maxBytes): ?array
    {
        if ($this->httpClient === null) {
            return null;
        }

        try {
            if ($response->getStatusCode() !== 200) {
                $response->cancel();

                return null;
            }

            $headers = $response->getHeaders(false);
            $contentLength = $headers['content-length'][0] ?? null;
            if (is_string($contentLength) && is_numeric($contentLength) && (int) $contentLength > $maxBytes) {
                $response->cancel();

                return null;
            }

            $raw = '';
            $bytesRead = 0;
            foreach ($this->httpClient->stream($response) as $chunk) {
                if ($chunk->isTimeout()) {
                    $response->cancel();

                    return null;
                }
                $piece = $chunk->getContent();
                $bytesRead += strlen($piece);
                if ($bytesRead > $maxBytes) {
                    $response->cancel();

                    return null;
                }
                $raw .= $piece;
            }

            $decoded = json_decode($raw, true, 32);

            return is_array($decoded) ? $decoded : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Resolves an icon (following up to 5 alias hops), preserving alias transforms (hFlip/vFlip/rotate) and viewBox.
     *
     * @param array<mixed, mixed> $payload
     *
     * @return array{body: string, left: float, top: float, width: float, height: float}|null
     */
    private function resolveIconMeta(array $payload, string $short): ?array
    {
        $iconsData = isset($payload['icons']) && is_array($payload['icons']) ? $payload['icons'] : [];
        $aliases = isset($payload['aliases']) && is_array($payload['aliases']) ? $payload['aliases'] : [];

        $current = $short;
        $hops = 0;
        $hFlip = false;
        $vFlip = false;
        $rotate = 0;
        $overrideLeft = null;
        $overrideTop = null;
        $overrideW = null;
        $overrideH = null;

        while (!isset($iconsData[$current]) && isset($aliases[$current]) && is_array($aliases[$current]) && $hops < 5) {
            $alias = $aliases[$current];
            if (($alias['hFlip'] ?? false) === true) {
                $hFlip = !$hFlip;
            }
            if (($alias['vFlip'] ?? false) === true) {
                $vFlip = !$vFlip;
            }
            if (isset($alias['rotate']) && is_int($alias['rotate'])) {
                $rotate = ($rotate + $alias['rotate']) % 4;
            }
            if ($overrideLeft === null && isset($alias['left']) && (is_int($alias['left']) || is_float($alias['left']))) {
                $overrideLeft = (float) $alias['left'];
            }
            if ($overrideTop === null && isset($alias['top']) && (is_int($alias['top']) || is_float($alias['top']))) {
                $overrideTop = (float) $alias['top'];
            }
            if ($overrideW === null && isset($alias['width']) && (is_int($alias['width']) || is_float($alias['width']))) {
                $overrideW = (float) $alias['width'];
            }
            if ($overrideH === null && isset($alias['height']) && (is_int($alias['height']) || is_float($alias['height']))) {
                $overrideH = (float) $alias['height'];
            }

            $parent = $alias['parent'] ?? null;
            if (!is_string($parent) || $parent === '') {
                break;
            }
            $current = $parent;
            ++$hops;
        }

        $meta = $iconsData[$current] ?? null;
        if (!is_array($meta) || !isset($meta['body']) || !is_string($meta['body']) || trim($meta['body']) === '') {
            return null;
        }

        if (($meta['hFlip'] ?? false) === true) {
            $hFlip = !$hFlip;
        }
        if (($meta['vFlip'] ?? false) === true) {
            $vFlip = !$vFlip;
        }
        if (isset($meta['rotate']) && is_int($meta['rotate'])) {
            $rotate = ($rotate + $meta['rotate']) % 4;
        }

        $defaultLeft = $this->readNumericDimension($payload, 'left', 0.0);
        $defaultTop = $this->readNumericDimension($payload, 'top', 0.0);
        $defaultW = $this->readNumericDimension($payload, 'width', 24.0);
        $defaultH = $this->readNumericDimension($payload, 'height', 24.0);

        $left = $overrideLeft ?? $this->readNumericDimension($meta, 'left', $defaultLeft);
        $top = $overrideTop ?? $this->readNumericDimension($meta, 'top', $defaultTop);
        $width = $overrideW ?? $this->readNumericDimension($meta, 'width', $defaultW);
        $height = $overrideH ?? $this->readNumericDimension($meta, 'height', $defaultH);

        $body = $meta['body'];
        $transform = $this->buildAliasTransform($hFlip, $vFlip, ($rotate + 4) % 4, $left, $top, $width, $height);
        if ($transform !== '') {
            $body = sprintf('<g transform="%s">%s</g>', $transform, $body);
        }

        return [
            'body' => $body,
            'left' => $left,
            'top' => $top,
            'width' => $width,
            'height' => $height,
        ];
    }

    /**
     * @param array<mixed, mixed> $source
     */
    private function readNumericDimension(array $source, string $key, float $default): float
    {
        $val = $source[$key] ?? null;
        if (!is_int($val) && !is_float($val)) {
            return $default;
        }
        if (!is_finite((float) $val)) {
            return $default;
        }

        return (float) $val;
    }

    private function formatViewBoxNumber(float $value): string
    {
        if (abs($value - round($value)) < 0.0001) {
            return (string) (int) round($value);
        }

        return rtrim(rtrim(sprintf('%.4F', $value), '0'), '.');
    }

    private function buildAliasTransform(bool $hFlip, bool $vFlip, int $rotate, float $left, float $top, float $width, float $height): string
    {
        $parts = [];
        $cx = $left + ($width / 2.0);
        $cy = $top + ($height / 2.0);

        if ($rotate !== 0) {
            $parts[] = sprintf('rotate(%d %s %s)', $rotate * 90, $this->formatViewBoxNumber($cx), $this->formatViewBoxNumber($cy));
        }
        if ($hFlip || $vFlip) {
            $sx = $hFlip ? -1 : 1;
            $sy = $vFlip ? -1 : 1;
            $parts[] = sprintf(
                'translate(%s %s) scale(%d %d) translate(%s %s)',
                $this->formatViewBoxNumber($cx),
                $this->formatViewBoxNumber($cy),
                $sx,
                $sy,
                $this->formatViewBoxNumber(-$cx),
                $this->formatViewBoxNumber(-$cy),
            );
        }

        return implode(' ', $parts);
    }

    /**
     * Strict XML DOM allowlist SVG sanitizer: parses safely with LIBXML_NONET, rebuilds clean
     * allowlisted SVG elements into a fresh DOMDocument (dropping all foreign xmlns declarations,
     * comments, CDATA, PIs, text nodes, and unsafe attributes), and namespaces per-icon IDs.
     */
    private function sanitizeSvgBody(string $body, string $idPrefix = ''): string
    {
        if (!class_exists(\DOMDocument::class)) {
            return '';
        }

        $trimmed = trim($body);
        if ($trimmed === '' || strlen($trimmed) > self::MAX_SVG_BODY_BYTES) {
            return '';
        }

        if (preg_match('/<!(?:DOCTYPE|ENTITY)|<\?/i', $trimmed) === 1) {
            return '';
        }

        $wrapped = '<svg xmlns="http://www.w3.org/2000/svg">' . $trimmed . '</svg>';
        $sourceDom = new \DOMDocument('1.0', 'UTF-8');
        $prevErrors = libxml_use_internal_errors(true);
        try {
            $loaded = $sourceDom->loadXML($wrapped, \LIBXML_NONET | \LIBXML_NOERROR | \LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevErrors);
        }

        if (!$loaded || !$sourceDom->documentElement instanceof \DOMElement) {
            return '';
        }

        $cleanDom = new \DOMDocument('1.0', 'UTF-8');
        $cleanRoot = $cleanDom->createElement('svg');
        $cleanDom->appendChild($cleanRoot);

        $elementCount = 0;
        $this->copySanitizedChildren($sourceDom->documentElement, $cleanDom, $cleanRoot, $idPrefix, 0, $elementCount);

        $output = '';
        foreach ($cleanRoot->childNodes as $child) {
            $chunk = $cleanDom->saveXML($child);
            if (is_string($chunk)) {
                $output .= $chunk;
            }
        }

        return trim($output);
    }

    private function copySanitizedChildren(
        \DOMElement $sourceParent,
        \DOMDocument $targetDoc,
        \DOMElement $targetParent,
        string $idPrefix,
        int $depth,
        int &$elementCount,
    ): void {
        if ($depth >= self::MAX_SVG_DOM_DEPTH || $elementCount >= self::MAX_SVG_DOM_ELEMENTS) {
            return;
        }

        foreach ($sourceParent->childNodes as $child) {
            if ($elementCount >= self::MAX_SVG_DOM_ELEMENTS) {
                break;
            }
            if (!$child instanceof \DOMElement) {
                continue;
            }

            if ($child->prefix !== '' || $child->namespaceURI !== 'http://www.w3.org/2000/svg') {
                continue;
            }

            $tagKey = strtolower($child->localName ?? $child->tagName);
            $canonicalTag = self::ALLOWED_SVG_TAGS[$tagKey] ?? null;
            if ($canonicalTag === null) {
                continue;
            }

            ++$elementCount;
            $cleanEl = $targetDoc->createElement($canonicalTag);
            $this->copySafeElementAttributes($child, $cleanEl, $idPrefix);
            $this->copySanitizedChildren($child, $targetDoc, $cleanEl, $idPrefix, $depth + 1, $elementCount);
            $targetParent->appendChild($cleanEl);
        }
    }

    private function copySafeElementAttributes(\DOMElement $source, \DOMElement $target, string $idPrefix): void
    {
        foreach ($source->attributes as $attr) {
            if ($attr->namespaceURI !== null) {
                continue;
            }

            $attrKey = strtolower($attr->nodeName);
            $canonicalAttr = self::ALLOWED_SVG_ATTRS[$attrKey] ?? null;
            if ($canonicalAttr === null) {
                continue;
            }

            $rawValue = $attr->nodeValue ?? '';
            if (!$this->isSafeSvgAttributeValue($attrKey, $rawValue)) {
                continue;
            }

            $finalValue = $this->rewriteSvgAttributeIdReference($attrKey, $rawValue, $idPrefix);
            if ($finalValue === null) {
                continue;
            }

            $target->setAttribute($canonicalAttr, $finalValue);
        }
    }

    private function rewriteSvgAttributeIdReference(string $attrKey, string $value, string $idPrefix): ?string
    {
        if ($attrKey === 'id') {
            $trimmed = trim($value);
            if (preg_match('/^[a-zA-Z0-9_-]{1,64}\z/', $trimmed) !== 1) {
                return null;
            }

            return $idPrefix !== '' ? $idPrefix . $trimmed : $trimmed;
        }

        if ($idPrefix !== '' && in_array($attrKey, ['clip-path', 'mask', 'fill', 'stroke'], true)) {
            $trimmed = trim($value);
            if (preg_match('/^url\(#([a-zA-Z0-9_-]{1,64})\)\z/i', $trimmed, $m) === 1) {
                return 'url(#' . $idPrefix . $m[1] . ')';
            }
        }

        return $value;
    }

    private function isSafeSvgAttributeValue(string $attrName, string $value): bool
    {
        if (str_contains($value, '\\')) {
            return false;
        }

        $compact = preg_replace('/[\x00-\x20\x7F]+/', '', strtolower($value)) ?? '';
        if (
            str_contains($compact, 'javascript:')
            || str_contains($compact, 'vbscript:')
            || str_contains($compact, 'data:')
            || str_contains($compact, 'expression(')
            || str_contains($compact, 'image-set(')
            || str_contains($compact, 'cross-fade(')
            || str_contains($compact, 'element(')
            || str_contains($compact, '@import')
        ) {
            return false;
        }

        if (str_contains($compact, 'url(')) {
            if (!in_array($attrName, ['clip-path', 'mask', 'fill', 'stroke'], true)) {
                return false;
            }

            // Only allow local fragment references like url(#clip0), never external URLs.
            return preg_match('/^url\(#[-a-z0-9_]+\)\z/i', trim($value)) === 1;
        }

        return true;
    }
}
