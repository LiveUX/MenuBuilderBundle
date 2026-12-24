<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Url;

use LiveUX\MenuBuilderBundle\Contract\UrlResolverInterface;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class RouteUrlResolver implements UrlResolverInterface
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function supports(MenuItemNode $node): bool
    {
        return $node->route !== null && $node->route !== '';
    }

    public function resolve(MenuItemNode $node): ?string
    {
        if ($node->route === null || $node->route === '') {
            return null;
        }

        try {
            return $this->urlGenerator->generate($node->route, $node->routeParams);
        } catch (ExceptionInterface) {
            return null;
        }
    }

    /**
     * Returns a RequestContext cache-key fingerprint and whether the current routing context
     * is safe to write into shared PSR-6 caches (skipping front-controller .php URLs and malformed hosts).
     *
     * @return array{key: string, cacheable: bool}
     */
    public function getCacheContextState(): array
    {
        $ctx = $this->urlGenerator->getContext();
        $scheme = strtolower($ctx->getScheme());
        $host = strtolower($ctx->getHost());
        $baseUrl = $ctx->getBaseUrl();

        $params = $ctx->getParameters();
        ksort($params);
        $paramsCacheable = count($params) <= 16;
        $paramParts = [];
        $paramBytes = 0;
        foreach ($params as $pKey => $pVal) {
            $paramParts[] = $this->encodeContextParameter($pKey, $pVal, $paramsCacheable, $paramBytes);
        }

        $key = $scheme . "\0" . $host . "\0" . $ctx->getHttpPort() . "\0" . $ctx->getHttpsPort() . "\0" . $baseUrl
            . ($paramParts !== [] ? "\0" . implode(';', $paramParts) : '');

        $hasScriptSegment = preg_match('/\.php(?:\/|\z)/i', $baseUrl) === 1;
        $hasSuspiciousHost = $host !== '' && preg_match('/^[a-z0-9.\-:\[\]]+\z/i', $host) !== 1;

        return [
            'key' => $key,
            'cacheable' => !$hasScriptSegment && !$hasSuspiciousHost && $paramsCacheable,
        ];
    }

    private function encodeContextParameter(int|string $key, mixed $val, bool &$cacheable, int &$bytes): string
    {
        $keyStr = (string) $key;
        if (!is_string($key) || $key === '' || preg_match('/[\x00-\x1F\x7F]/', $key) === 1) {
            $cacheable = false;
        }

        if ($val === null) {
            $type = 'null';
            $serialized = '';
        } elseif (is_bool($val)) {
            $type = 'bool';
            $serialized = $val ? '1' : '0';
        } elseif (is_int($val)) {
            $type = 'int';
            $serialized = (string) $val;
        } elseif (is_float($val)) {
            $type = 'float';
            $serialized = (string) $val;
        } elseif (is_string($val)) {
            $type = 'str';
            $serialized = $val;
            if (preg_match('/[\x00-\x1F\x7F]/', $val) === 1) {
                $cacheable = false;
            }
        } elseif ($val instanceof \Stringable) {
            try {
                $type = 'stringable';
                $serialized = (string) $val;
            } catch (\Throwable) {
                $type = 'obj';
                $serialized = get_debug_type($val) . ':' . spl_object_id($val);
            }
            $cacheable = false;
        } elseif (is_object($val)) {
            $type = 'obj';
            $serialized = get_debug_type($val) . ':' . spl_object_id($val);
            $cacheable = false;
        } elseif (is_resource($val)) {
            $type = 'resource';
            $serialized = get_resource_type($val) . ':' . get_resource_id($val);
            $cacheable = false;
        } else {
            $type = get_debug_type($val);
            try {
                $serialized = hash('sha256', serialize($val));
            } catch (\Throwable) {
                $encoded = json_encode($this->normalizeUnserializableValue($val), \JSON_PARTIAL_OUTPUT_ON_ERROR);
                $serialized = hash('sha256', is_string($encoded) ? $encoded : $type);
            }
            $cacheable = false;
        }

        $bytes += \strlen($keyStr) + \strlen($serialized);
        if ($bytes > 512) {
            $cacheable = false;
        }

        return sprintf('%s:%d:%s=%s:%d:%s', is_int($key) ? 'i' : 's', \strlen($keyStr), $keyStr, $type, \strlen($serialized), $serialized);
    }

    private function normalizeUnserializableValue(mixed $val, int $depth = 0): mixed
    {
        if ($depth >= 8) {
            return '__max_depth__';
        }
        if ($val === null || is_scalar($val)) {
            return $val;
        }
        if (is_array($val)) {
            $out = [];
            foreach ($val as $k => $item) {
                $out[$k] = $this->normalizeUnserializableValue($item, $depth + 1);
            }

            return $out;
        }
        if (is_object($val)) {
            return get_debug_type($val) . ':' . spl_object_id($val);
        }
        if (is_resource($val)) {
            return 'resource:' . get_resource_id($val);
        }

        return get_debug_type($val);
    }
}
