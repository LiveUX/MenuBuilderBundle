<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Storage;

use LiveUX\MenuBuilderBundle\Contract\MenuStorageInterface;
use LiveUX\MenuBuilderBundle\Exception\InvalidMenuTreeException;
use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;

final class JsonFileMenuStorage implements MenuStorageInterface
{
    private const int MAX_FILE_BYTES = 8388608; // 8 MB safety cap per menu JSON file

    public function __construct(
        private readonly string $storageDir,
        private readonly TreeSerializer $serializer,
    ) {
    }

    public function find(string $code, ?string $locale = null): ?MenuDefinition
    {
        $normalizedLocale = $locale !== null && $locale !== '' ? $locale : null;
        $normalizedDir = $this->normalizedStorageDir();
        if (!is_dir($normalizedDir) || is_link($normalizedDir)) {
            return null;
        }

        $path = $this->resolveFilePath($code, $normalizedLocale);
        $decoded = $this->readJsonFile($path);
        if ($decoded === null || !$this->matchesIdentity($decoded, $code, $normalizedLocale)) {
            return null;
        }

        return $this->hydrateDefinition($decoded, $code, $normalizedLocale);
    }

    public function findAll(?string $locale = null): array
    {
        $normalizedDir = $this->normalizedStorageDir();
        if (!is_dir($normalizedDir) || is_link($normalizedDir)) {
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
            if ($decoded === null || !isset($decoded['code']) || !is_string($decoded['code']) || $decoded['code'] === '') {
                continue;
            }

            $menuLocale = isset($decoded['locale']) && is_string($decoded['locale']) && $decoded['locale'] !== ''
                ? $decoded['locale']
                : null;
            $expectedLocale = $locale === '' ? null : $locale;
            if ($locale !== null && $menuLocale !== $expectedLocale) {
                continue;
            }

            $menus[] = $this->hydrateDefinition($decoded, $decoded['code'], $menuLocale);
        }

        return $menus;
    }

    public function save(MenuDefinition $menu): void
    {
        if ($this->isStorageDirSymlink()) {
            throw new \RuntimeException(sprintf('Refusing to write into symlinked menu storage directory "%s".', $this->storageDir));
        }

        if (!is_dir($this->storageDir) && !@mkdir($this->storageDir, 0755, true) && !is_dir($this->storageDir)) {
            throw new \RuntimeException(sprintf('Unable to create menu storage directory "%s".', $this->storageDir));
        }

        $normalizedDir = $this->normalizedStorageDir();
        clearstatcache(true, $normalizedDir);
        if (is_link($normalizedDir)) {
            throw new \RuntimeException(sprintf('Refusing to write into symlinked menu storage directory "%s".', $this->storageDir));
        }

        $path = $this->resolveFilePath($menu->code, $menu->locale);
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new \RuntimeException(sprintf('Refusing to overwrite symlinked menu file "%s".', $path));
        }

        $this->assertPathInsideStorageDir($path);

        if (is_file($path)) {
            $existing = $this->readJsonFile($path);
            if ($existing !== null && !$this->matchesIdentity($existing, $menu->code, $menu->locale)) {
                throw new InvalidMenuTreeException(sprintf('Menu "%s" collides with an existing file that differs only by letter case on this filesystem.', $menu->code));
            }
            if ($existing === null) {
                clearstatcache(true, $path);
                if (is_file($path) && !$this->hasExactBasenameOnDisk($path)) {
                    throw new InvalidMenuTreeException(sprintf('Menu "%s" collides with an existing file that differs only by letter case on this filesystem.', $menu->code));
                }
            }
        }

        $json = json_encode($menu->toArray(), \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        if (\strlen($json) > self::MAX_FILE_BYTES) {
            throw new \RuntimeException(sprintf('Serialized menu "%s" exceeds the maximum allowed JSON file size (%d bytes).', $menu->code, self::MAX_FILE_BYTES));
        }

        $tmpPath = $path . '.tmp.' . bin2hex(random_bytes(4));
        $written = @file_put_contents($tmpPath, $json, \LOCK_EX);
        if ($written === false || $written !== \strlen($json)) {
            @unlink($tmpPath);
            throw new \RuntimeException(sprintf('Unable to write menu file "%s".', $path));
        }

        $renamed = @rename($tmpPath, $path);
        if (!$renamed && \DIRECTORY_SEPARATOR === '\\') {
            for ($attempt = 0; $attempt < 5 && !$renamed; ++$attempt) {
                usleep(10_000);
                $renamed = @rename($tmpPath, $path);
            }
        }
        if (!$renamed) {
            @unlink($tmpPath);
            throw new \RuntimeException(sprintf('Unable to atomically save menu file "%s".', $path));
        }
    }

    /**
     * Atomically creates a brand-new menu JSON file using O_EXCL (`xb`) so concurrent creates cannot overwrite.
     */
    public function insertIfAbsent(MenuDefinition $menu): bool
    {
        if ($this->isStorageDirSymlink()) {
            throw new \RuntimeException(sprintf('Refusing to write into symlinked menu storage directory "%s".', $this->storageDir));
        }

        if (!is_dir($this->storageDir) && !@mkdir($this->storageDir, 0755, true) && !is_dir($this->storageDir)) {
            throw new \RuntimeException(sprintf('Unable to create menu storage directory "%s".', $this->storageDir));
        }

        $normalizedDir = $this->normalizedStorageDir();
        clearstatcache(true, $normalizedDir);
        if (is_link($normalizedDir)) {
            throw new \RuntimeException(sprintf('Refusing to write into symlinked menu storage directory "%s".', $this->storageDir));
        }

        $path = $this->resolveFilePath($menu->code, $menu->locale);
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new \RuntimeException(sprintf('Refusing to overwrite symlinked menu file "%s".', $path));
        }

        $this->assertPathInsideStorageDir($path);

        if (is_file($path)) {
            $existing = $this->readJsonFile($path);
            if ($existing !== null) {
                if (!$this->matchesIdentity($existing, $menu->code, $menu->locale)) {
                    throw new InvalidMenuTreeException(sprintf('Menu "%s" collides with an existing file that differs only by letter case on this filesystem.', $menu->code));
                }

                return false;
            }
            clearstatcache(true, $path);
            if (is_file($path)) {
                if (!$this->hasExactBasenameOnDisk($path)) {
                    throw new InvalidMenuTreeException(sprintf('Menu "%s" collides with an existing file that differs only by letter case on this filesystem.', $menu->code));
                }

                return false;
            }
        }

        $json = json_encode($menu->toArray(), \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        if (\strlen($json) > self::MAX_FILE_BYTES) {
            throw new \RuntimeException(sprintf('Serialized menu "%s" exceeds the maximum allowed JSON file size (%d bytes).', $menu->code, self::MAX_FILE_BYTES));
        }

        // Write complete payload to a temp file first, then publish atomically without overwriting existing files
        // so concurrent readers never see a 0-byte file and short writes never unlink another writer's file.
        $tmpPath = $path . '.tmp.' . bin2hex(random_bytes(4));
        $written = @file_put_contents($tmpPath, $json, \LOCK_EX);
        if ($written === false || $written !== \strlen($json)) {
            @unlink($tmpPath);
            throw new \RuntimeException(sprintf('Unable to write menu file "%s".', $path));
        }

        if (@link($tmpPath, $path)) {
            @unlink($tmpPath);

            return true;
        }

        clearstatcache(true, $path);
        if (is_link($path)) {
            @unlink($tmpPath);
            throw new \RuntimeException(sprintf('Refusing to overwrite symlinked menu file "%s".', $path));
        }

        if (file_exists($path)) {
            @unlink($tmpPath);
            if (!$this->hasExactBasenameOnDisk($path)) {
                throw new InvalidMenuTreeException(sprintf('Menu "%s" collides with an existing file that differs only by letter case on this filesystem.', $menu->code));
            }

            return false;
        }

        // Fallback for filesystems that do not support hard links: guard O_EXCL creation with a full write loop.
        @unlink($tmpPath);
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            clearstatcache(true, $path);
            if (is_link($path)) {
                throw new \RuntimeException(sprintf('Refusing to overwrite symlinked menu file "%s".', $path));
            }
            if (file_exists($path)) {
                if (!$this->hasExactBasenameOnDisk($path)) {
                    throw new InvalidMenuTreeException(sprintf('Menu "%s" collides with an existing file that differs only by letter case on this filesystem.', $menu->code));
                }

                return false;
            }

            throw new \RuntimeException(sprintf('Unable to create menu file "%s".', $path));
        }

        try {
            if (!flock($handle, \LOCK_EX)) {
                throw new \RuntimeException(sprintf('Unable to lock menu file "%s".', $path));
            }
            $total = \strlen($json);
            $offset = 0;
            while ($offset < $total) {
                $chunk = fwrite($handle, substr($json, $offset));
                if ($chunk === false || $chunk === 0) {
                    throw new \RuntimeException(sprintf('Unable to write menu file "%s".', $path));
                }
                $offset += $chunk;
            }
            fflush($handle);
            flock($handle, \LOCK_UN);
        } catch (\Throwable $e) {
            fclose($handle);
            @unlink($path);
            throw $e;
        }

        fclose($handle);

        return true;
    }

    /**
     * Verifies exact case-sensitive code and locale match to prevent aliasing on case-insensitive filesystems.
     *
     * @param array<string, mixed> $decoded
     */
    private function matchesIdentity(array $decoded, string $code, ?string $locale): bool
    {
        $storedCode = is_string($decoded['code'] ?? null) ? $decoded['code'] : null;
        if ($storedCode === null || $storedCode !== $code) {
            return false;
        }

        $expectedLocale = ($locale !== null && $locale !== '') ? $locale : null;
        if (\array_key_exists('locale', $decoded)) {
            $rawStoredLocale = $decoded['locale'];
            $storedLocale = (is_string($rawStoredLocale) && $rawStoredLocale !== '') ? $rawStoredLocale : null;

            return $storedLocale === $expectedLocale;
        }

        return $expectedLocale === null;
    }

    public function delete(string $code, ?string $locale = null): void
    {
        if (!is_dir($this->normalizedStorageDir()) || $this->isStorageDirSymlink()) {
            return;
        }

        $path = $this->resolveFilePath($code, $locale);
        clearstatcache(true, $path);
        $this->assertPathInsideStorageDir($path);
        if (!is_link($path) && is_file($path)) {
            $decoded = $this->readJsonFile($path);
            if ($decoded !== null) {
                if ($this->matchesIdentity($decoded, $code, $locale)) {
                    @unlink($path);
                }
            } elseif ($this->hasExactBasenameOnDisk($path)) {
                @unlink($path);
            }
        }
    }

    private function hasExactBasenameOnDisk(string $path): bool
    {
        $expectedName = basename($path);
        $dir = dirname($path);
        if (!is_dir($dir)) {
            return false;
        }

        try {
            $iterator = new \DirectoryIterator($dir);
        } catch (\UnexpectedValueException) {
            return false;
        }

        foreach ($iterator as $file) {
            if ($file->isDot() || $file->isLink() || !$file->isFile()) {
                continue;
            }
            if ($file->getFilename() === $expectedName) {
                return true;
            }
        }

        return false;
    }

    public function hasCode(string $code): bool
    {
        if (
            preg_match('/^[a-zA-Z0-9_\-]{1,120}\z/', $code) !== 1
            || preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])\z/i', $code) === 1
        ) {
            throw new \InvalidArgumentException(sprintf('Invalid menu code "%s".', $code));
        }

        if (!is_dir($this->normalizedStorageDir()) || $this->isStorageDirSymlink()) {
            return false;
        }

        $globalPath = $this->resolveFilePath($code, null);
        if (!is_link($globalPath) && is_file($globalPath)) {
            $globalDecoded = $this->readJsonFile($globalPath);
            if ($globalDecoded !== null && ($globalDecoded['code'] ?? null) === $code) {
                return true;
            }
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
        if (
            preg_match('/^[a-zA-Z0-9_\-]{1,120}\z/', $code) !== 1
            || preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])\z/i', $code) === 1
        ) {
            throw new \InvalidArgumentException(sprintf('Invalid menu code "%s".', $code));
        }

        if (!is_dir($this->normalizedStorageDir()) || $this->isStorageDirSymlink()) {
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
        $localeFilePattern = '/^' . preg_quote($code, '/') . '\.[a-zA-Z0-9_\-]{1,16}\.json\z/';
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
            $matches = ($filename === $exactGlobal && ($decoded === null || ($decoded['code'] ?? null) === $code))
                || ($decoded !== null && ($decoded['code'] ?? null) === $code)
                || ($decoded === null && preg_match($localeFilePattern, $filename) === 1);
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
        if (!is_dir($this->normalizedStorageDir()) || $this->isStorageDirSymlink()) {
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
        $normalizedDir = $this->normalizedStorageDir();
        if (!is_dir($normalizedDir) || is_link($normalizedDir)) {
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
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            clearstatcache(true, $path);
            $lstat = @lstat($path);
            if ($lstat === false || (($lstat['mode'] & 0170000) !== 0100000)) {
                return null;
            }

            if ($lstat['size'] > self::MAX_FILE_BYTES) {
                return null;
            }

            $handle = @fopen($path, 'rb');
            if ($handle === false) {
                return null;
            }

            try {
                $fstat = @fstat($handle);
                if ($fstat === false || (($fstat['mode'] & 0170000) !== 0100000)) {
                    return null;
                }

                if ($lstat['ino'] !== 0 && ($fstat['dev'] !== $lstat['dev'] || $fstat['ino'] !== $lstat['ino'])) {
                    // Concurrent atomic rename() replaces the inode on POSIX; re-verify $path is still a regular file
                    // matching the opened handle so symlink swaps stay rejected while concurrent saves never read as null.
                    clearstatcache(true, $path);
                    $postLstat = @lstat($path);
                    if (
                        !is_array($postLstat)
                        || (($postLstat['mode'] & 0170000) !== 0100000)
                        || $postLstat['size'] > self::MAX_FILE_BYTES
                    ) {
                        return null;
                    }
                    if ($postLstat['dev'] !== $fstat['dev'] || $postLstat['ino'] !== $fstat['ino']) {
                        continue;
                    }
                }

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

        return null;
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

    private function normalizedStorageDir(): string
    {
        $trimmed = rtrim($this->storageDir, '/\\');

        return $trimmed !== '' ? $trimmed : $this->storageDir;
    }

    private function isStorageDirSymlink(): bool
    {
        return is_link($this->normalizedStorageDir());
    }

    private function resolveFilePath(string $code, ?string $locale): string
    {
        if (
            preg_match('/^[a-zA-Z0-9_\-]{1,120}\z/', $code) !== 1
            || preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])\z/i', $code) === 1
        ) {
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
            locale: ($fallbackLocale !== null && $fallbackLocale !== '') ? $fallbackLocale : null,
            metadata: $metadata,
            updatedAt: $updatedAt,
        );
    }
}
