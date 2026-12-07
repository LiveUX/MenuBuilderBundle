<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Storage;

use LiveUX\MenuBuilderBundle\Contract\MenuStorageInterface;
use LiveUX\MenuBuilderBundle\Exception\InvalidMenuTreeException;
use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;

final class JsonFileMenuStorage implements MenuStorageInterface
{
    private const int MAX_FILE_BYTES = 4194304; // 4 MB safety cap per menu JSON file

    public function __construct(
        private readonly string $storageDir,
        private readonly TreeSerializer $serializer,
    ) {
    }

    public function find(string $code, ?string $locale = null): ?MenuDefinition
    {
        $path = $this->resolveFilePath($code, $locale);
        $decoded = $this->readJsonFile($path);
        if ($decoded === null) {
            return null;
        }

        return $this->hydrateDefinition($decoded, $code, $locale);
    }

    public function findAll(?string $locale = null): array
    {
        if (!is_dir($this->storageDir) || is_link($this->storageDir)) {
            return [];
        }

        $menus = [];
        try {
            $iterator = new \DirectoryIterator($this->storageDir);
        } catch (\UnexpectedValueException) {
            return [];
        }

        foreach ($iterator as $entry) {
            if ($entry->isDot() || $entry->isLink() || !$entry->isFile()) {
                continue;
            }

            if (strtolower($entry->getExtension()) !== 'json') {
                continue;
            }

            $decoded = $this->readJsonFile($entry->getPathname());
            if ($decoded === null || !isset($decoded['code']) || !is_string($decoded['code'])) {
                continue;
            }

            $menuLocale = isset($decoded['locale']) && is_string($decoded['locale']) && $decoded['locale'] !== ''
                ? $decoded['locale']
                : null;
            if ($locale !== null && $menuLocale !== $locale) {
                continue;
            }

            $menus[] = $this->hydrateDefinition($decoded, $decoded['code'], $menuLocale);
        }

        return $menus;
    }

    public function save(MenuDefinition $menu): void
    {
        if (is_link($this->storageDir)) {
            throw new \RuntimeException(sprintf('Refusing to write into symlinked menu storage directory "%s".', $this->storageDir));
        }

        if (!is_dir($this->storageDir) && !@mkdir($this->storageDir, 0755, true) && !is_dir($this->storageDir)) {
            throw new \RuntimeException(sprintf('Unable to create menu storage directory "%s".', $this->storageDir));
        }

        $path = $this->resolveFilePath($menu->code, $menu->locale);
        if (is_link($path)) {
            throw new \RuntimeException(sprintf('Refusing to overwrite symlinked menu file "%s".', $path));
        }

        $this->assertPathInsideStorageDir($path);

        $json = json_encode($menu->toArray(), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);

        $tmpPath = $path . '.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmpPath, $json, \LOCK_EX) === false) {
            @unlink($tmpPath);
            throw new \RuntimeException(sprintf('Unable to write menu file "%s".', $path));
        }

        if (!@rename($tmpPath, $path)) {
            @unlink($tmpPath);
            throw new \RuntimeException(sprintf('Unable to atomically save menu file "%s".', $path));
        }
    }

    public function delete(string $code, ?string $locale = null): void
    {
        $path = $this->resolveFilePath($code, $locale);
        if (!is_link($path) && is_file($path)) {
            @unlink($path);
        }
    }

    public function hasCode(string $code): bool
    {
        if (preg_match('/^[a-zA-Z0-9_\-]{1,120}\z/', $code) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid menu code "%s".', $code));
        }

        if (!is_dir($this->storageDir) || is_link($this->storageDir)) {
            return false;
        }

        $globalPath = $this->resolveFilePath($code, null);
        if (!is_link($globalPath) && is_file($globalPath) && $this->readJsonFile($globalPath) !== null) {
            return true;
        }

        try {
            $iterator = new \DirectoryIterator($this->storageDir);
        } catch (\UnexpectedValueException) {
            return false;
        }

        $prefix = $code . '.';
        foreach ($iterator as $entry) {
            if ($entry->isDot() || $entry->isLink() || !$entry->isFile()) {
                continue;
            }
            $filename = $entry->getFilename();
            if (!str_starts_with($filename, $prefix) || strtolower($entry->getExtension()) !== 'json') {
                continue;
            }
            $decoded = $this->readJsonFile($entry->getPathname());
            if ($decoded !== null && ($decoded['code'] ?? null) === $code) {
                return true;
            }
        }

        return false;
    }

    public function deleteByCode(string $code): int
    {
        if (preg_match('/^[a-zA-Z0-9_\-]{1,120}\z/', $code) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid menu code "%s".', $code));
        }

        if (!is_dir($this->storageDir) || is_link($this->storageDir)) {
            return 0;
        }

        try {
            $iterator = new \DirectoryIterator($this->storageDir);
        } catch (\UnexpectedValueException) {
            return 0;
        }

        $deleted = 0;
        $exactGlobal = $code . '.json';
        $prefix = $code . '.';
        foreach ($iterator as $entry) {
            if ($entry->isDot() || $entry->isLink() || !$entry->isFile()) {
                continue;
            }
            if (strtolower($entry->getExtension()) !== 'json') {
                continue;
            }
            $filename = $entry->getFilename();
            if ($filename !== $exactGlobal && !str_starts_with($filename, $prefix)) {
                continue;
            }
            $path = $entry->getPathname();
            $decoded = $this->readJsonFile($path);
            $matches = $filename === $exactGlobal || ($decoded !== null && ($decoded['code'] ?? null) === $code);
            if ($matches && @unlink($path)) {
                ++$deleted;
            }
        }

        return $deleted;
    }

    /**
     * Lightweight stored menu file count without hydrating MenuItemNode trees.
     */
    public function countAll(): int
    {
        if (!is_dir($this->storageDir) || is_link($this->storageDir)) {
            return 0;
        }

        try {
            $iterator = new \DirectoryIterator($this->storageDir);
        } catch (\UnexpectedValueException) {
            return 0;
        }

        $count = 0;
        foreach ($iterator as $entry) {
            if ($entry->isDot() || $entry->isLink() || !$entry->isFile()) {
                continue;
            }
            if (strtolower($entry->getExtension()) !== 'json') {
                continue;
            }
            $decoded = $this->readJsonFile($entry->getPathname());
            if ($decoded !== null && is_string($decoded['code'] ?? null) && $decoded['code'] !== '') {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * Lightweight menu summary list avoiding MenuItemNode object hydration.
     *
     * @return list<array{code: string, name: string, locale: ?string, maxDepth: int, itemCount: int, hasDraft: bool}>
     */
    public function listSummaries(): array
    {
        if (!is_dir($this->storageDir) || is_link($this->storageDir)) {
            return [];
        }

        try {
            $iterator = new \DirectoryIterator($this->storageDir);
        } catch (\UnexpectedValueException) {
            return [];
        }

        $list = [];
        foreach ($iterator as $entry) {
            if ($entry->isDot() || $entry->isLink() || !$entry->isFile()) {
                continue;
            }
            if (strtolower($entry->getExtension()) !== 'json') {
                continue;
            }
            $decoded = $this->readJsonFile($entry->getPathname());
            if ($decoded === null) {
                continue;
            }
            $summary = $this->buildSummaryFromDecoded($decoded);
            if ($summary !== null) {
                $list[] = $summary;
            }
        }

        return $list;
    }

    /**
     * @param array<mixed, mixed> $decoded
     *
     * @return array{code: string, name: string, locale: ?string, maxDepth: int, itemCount: int, hasDraft: bool}|null
     */
    private function buildSummaryFromDecoded(array $decoded): ?array
    {
        $code = is_string($decoded['code'] ?? null) ? $decoded['code'] : '';
        if ($code === '') {
            return null;
        }

        $name = is_string($decoded['name'] ?? null) ? $decoded['name'] : $code;
        $locale = isset($decoded['locale']) && is_string($decoded['locale']) && $decoded['locale'] !== ''
            ? $decoded['locale']
            : null;
        $maxDepth = isset($decoded['maxDepth']) && is_int($decoded['maxDepth']) ? $decoded['maxDepth'] : 4;

        $metadata = isset($decoded['metadata']) && is_array($decoded['metadata']) ? $decoded['metadata'] : [];
        $draftMeta = isset($metadata['draft']) && is_array($metadata['draft']) ? $metadata['draft'] : null;

        if ($draftMeta !== null && isset($draftMeta['itemCount']) && is_int($draftMeta['itemCount'])) {
            $itemCount = $draftMeta['itemCount'];
        } elseif ($draftMeta !== null && isset($draftMeta['items']) && is_array($draftMeta['items'])) {
            $itemCount = self::countRawArrayNodes($draftMeta['items']);
        } else {
            $rawItems = isset($decoded['items']) && is_array($decoded['items']) ? $decoded['items'] : [];
            $itemCount = self::countRawArrayNodes($rawItems);
        }

        return [
            'code' => $code,
            'name' => $name,
            'locale' => $locale,
            'maxDepth' => $maxDepth,
            'itemCount' => $itemCount,
            'hasDraft' => $draftMeta !== null,
        ];
    }

    /**
     * @param array<mixed, mixed> $items
     */
    private static function countRawArrayNodes(array $items, int $depth = 1): int
    {
        if ($depth > 12) {
            return 0;
        }

        $count = 0;
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            ++$count;
            if (isset($item['children']) && is_array($item['children']) && $item['children'] !== []) {
                $count += self::countRawArrayNodes($item['children'], $depth + 1);
            }
        }

        return $count;
    }

    /**
     * @return array<mixed, mixed>|null
     */
    private function readJsonFile(string $path): ?array
    {
        if (is_link($path) || !is_file($path)) {
            return null;
        }

        $size = @filesize($path);
        if (is_int($size) && $size > self::MAX_FILE_BYTES) {
            return null;
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }

        try {
            if (!flock($handle, \LOCK_SH)) {
                return null;
            }
            $content = stream_get_contents($handle, self::MAX_FILE_BYTES + 1);
            flock($handle, \LOCK_UN);
        } finally {
            fclose($handle);
        }

        if (!is_string($content) || $content === '' || strlen($content) > self::MAX_FILE_BYTES) {
            return null;
        }

        $decoded = json_decode($content, true, 32);

        return is_array($decoded) ? $decoded : null;
    }

    private function assertPathInsideStorageDir(string $path): void
    {
        $realBase = realpath($this->storageDir);
        $realParent = realpath(\dirname($path));
        if ($realBase === false || $realParent === false) {
            throw new \RuntimeException(sprintf('Unable to resolve menu storage directory "%s".', $this->storageDir));
        }

        $normalizedBase = rtrim(str_replace('\\', '/', $realBase), '/');
        $normalizedParent = rtrim(str_replace('\\', '/', $realParent), '/');
        if ($normalizedParent !== $normalizedBase) {
            throw new \RuntimeException(sprintf('Menu path "%s" escapes configured storage directory.', $path));
        }
    }

    private function resolveFilePath(string $code, ?string $locale): string
    {
        if (preg_match('/^[a-zA-Z0-9_\-]{1,120}\z/', $code) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid menu code "%s".', $code));
        }

        $localeSuffix = '';
        if ($locale !== null && $locale !== '') {
            if (preg_match('/^[a-zA-Z0-9_\-]{1,16}\z/', $locale) !== 1) {
                throw new \InvalidArgumentException(sprintf('Invalid menu locale "%s".', $locale));
            }
            $localeSuffix = '.' . $locale;
        }

        return rtrim($this->storageDir, '/\\') . \DIRECTORY_SEPARATOR . $code . $localeSuffix . '.json';
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private function hydrateDefinition(array $data, string $fallbackCode, ?string $fallbackLocale): MenuDefinition
    {
        $rawItems = isset($data['items']) && is_array($data['items']) ? array_values($data['items']) : [];
        $items = [];
        try {
            $items = $this->serializer->denormalizeItems($rawItems);
        } catch (InvalidMenuTreeException) {
            $items = [];
        }

        $metadata = [];
        if (isset($data['metadata']) && is_array($data['metadata'])) {
            foreach ($data['metadata'] as $metaKey => $metaVal) {
                if (is_string($metaKey)) {
                    $metadata[$metaKey] = $metaVal;
                }
            }
        }

        $updatedAt = null;
        if (isset($data['updatedAt']) && is_string($data['updatedAt'])) {
            try {
                $updatedAt = new \DateTimeImmutable($data['updatedAt']);
            } catch (\Exception) {
                $updatedAt = null;
            }
        }

        return new MenuDefinition(
            code: isset($data['code']) && is_string($data['code']) ? $data['code'] : $fallbackCode,
            name: isset($data['name']) && is_string($data['name']) ? $data['name'] : $fallbackCode,
            items: $items,
            maxDepth: isset($data['maxDepth']) && is_int($data['maxDepth']) ? $data['maxDepth'] : 4,
            locale: $fallbackLocale,
            metadata: $metadata,
            updatedAt: $updatedAt,
        );
    }
}
