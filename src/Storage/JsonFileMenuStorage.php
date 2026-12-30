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
        if (!is_dir($normalizedDir) || $this->isStorageDirSymlink()) {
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
        if (!is_dir($normalizedDir) || $this->isStorageDirSymlink()) {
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

    /**
     * Loads all stored menus while stripping historical revision snapshots (`metadata['revisions']`)
     * before retention so bulk link, icon, and media-usage scans allocate minimal memory.
     *
     * @return list<MenuDefinition>
     */
    public function findAllForInspection(bool $includeDraftMetadata = false): array
    {
        $normalizedDir = $this->normalizedStorageDir();
        if (!is_dir($normalizedDir) || $this->isStorageDirSymlink()) {
            return [];
        }

        $menus = [];
        try {
            $iterator = new \DirectoryIterator($this->storageDir);
        } catch (\UnexpectedValueException) {
            return [];
        }

        foreach ($iterator as $entry) {
            if ($entry->isDot() || $entry->isLink() || !$entry->isFile() || strtolower($entry->getExtension()) !== 'json') {
                continue;
            }

            $decoded = $this->readJsonFile($entry->getPathname());
            if ($decoded === null || !isset($decoded['code']) || !is_string($decoded['code']) || $decoded['code'] === '') {
                continue;
            }

            if (!$includeDraftMetadata) {
                unset($decoded['metadata']);
            } elseif (isset($decoded['metadata']) && is_array($decoded['metadata'])) {
                unset($decoded['metadata']['revisions']);
            }

            $menuLocale = isset($decoded['locale']) && is_string($decoded['locale']) && $decoded['locale'] !== ''
                ? $decoded['locale']
                : null;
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
        if ($this->isStorageDirSymlink()) {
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

        $json = json_encode($this->serializeMenuPayload($menu), \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);
        if (\strlen($json) > self::MAX_FILE_BYTES) {
            throw new \RuntimeException(sprintf('Serialized menu "%s" exceeds the maximum allowed JSON file size (%d bytes).', $menu->code, self::MAX_FILE_BYTES));
        }

        $tmpPath = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (!$this->writeExclusiveTempFile($tmpPath, $json)) {
            @unlink($tmpPath);
            throw new \RuntimeException(sprintf('Unable to write menu file "%s".', $path));
        }

        try {
            clearstatcache(true, $path);
            if (is_link($path)) {
                throw new \RuntimeException(sprintf('Refusing to overwrite symlinked menu file "%s".', $path));
            }

            $renamed = @rename($tmpPath, $path);
            if (!$renamed && \DIRECTORY_SEPARATOR === '\\') {
                for ($attempt = 0; $attempt < 6 && !$renamed; ++$attempt) {
                    usleep((1 + $attempt) * 10_000);
                    clearstatcache(true, $path);
                    if (is_link($path)) {
                        throw new \RuntimeException(sprintf('Refusing to overwrite symlinked menu file "%s".', $path));
                    }
                    $renamed = @rename($tmpPath, $path);
                }
            }
            if (!$renamed) {
                throw new \RuntimeException(sprintf('Unable to atomically save menu file "%s".', $path));
            }
        } finally {
            if (is_file($tmpPath)) {
                @unlink($tmpPath);
            }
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
        if ($this->isStorageDirSymlink()) {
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

        $json = json_encode($this->serializeMenuPayload($menu), \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);
        if (\strlen($json) > self::MAX_FILE_BYTES) {
            throw new \RuntimeException(sprintf('Serialized menu "%s" exceeds the maximum allowed JSON file size (%d bytes).', $menu->code, self::MAX_FILE_BYTES));
        }

        // Write complete payload to an O_EXCL temp file first, then publish atomically without overwriting existing files
        // so concurrent readers never see a 0-byte file and short writes never unlink another writer's file.
        $tmpPath = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (!$this->writeExclusiveTempFile($tmpPath, $json)) {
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

    /**
     * Lightweight published-menu check (including localized-to-global fallback) reading only
     * the 2 KB `_summary` header when `neverPublished` is recorded, without hydrating `MenuItemNode` trees.
     */
    public function hasPublishedMenu(string $code, ?string $locale = null): bool
    {
        $normalizedDir = $this->normalizedStorageDir();
        if (!is_dir($normalizedDir) || $this->isStorageDirSymlink()) {
            return false;
        }

        $candidates = ($locale !== null && $locale !== '') ? [$locale, null] : [null];
        foreach ($candidates as $candidateLocale) {
            $path = $this->resolveFilePath($code, $candidateLocale);
            $header = $this->readSummaryHeaderWithFlags($path);
            if ($header !== null) {
                if (!$this->matchesIdentity($header, $code, $candidateLocale)) {
                    continue;
                }
                if ($header['neverPublished'] !== null) {
                    if ($header['neverPublished'] === false) {
                        return true;
                    }
                    continue;
                }
            }

            $decoded = $this->readJsonFile($path);
            if ($decoded === null || !$this->matchesIdentity($decoded, $code, $candidateLocale)) {
                continue;
            }
            $meta = isset($decoded['metadata']) && is_array($decoded['metadata']) ? $decoded['metadata'] : [];
            if (($meta['neverPublished'] ?? false) === true) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * Resolves the published menu record for storefront rendering (with localized-to-global fallback)
     * while short-circuiting unpublished drafts via the 2 KB `_summary` header and discarding
     * historical revision/draft metadata arrays before tree hydration.
     */
    public function findPublishedForRender(string $code, ?string $locale = null): ?MenuDefinition
    {
        $normalizedDir = $this->normalizedStorageDir();
        if (!is_dir($normalizedDir) || $this->isStorageDirSymlink()) {
            return null;
        }

        $candidates = ($locale !== null && $locale !== '') ? [$locale, null] : [null];
        foreach ($candidates as $candidateLocale) {
            $path = $this->resolveFilePath($code, $candidateLocale);
            $header = $this->readSummaryHeaderWithFlags($path);
            if ($header !== null) {
                if (!$this->matchesIdentity($header, $code, $candidateLocale)) {
                    continue;
                }
                if ($header['neverPublished'] === true) {
                    continue;
                }
            }

            $decoded = $this->readJsonFile($path);
            if ($decoded === null || !$this->matchesIdentity($decoded, $code, $candidateLocale)) {
                continue;
            }
            $meta = isset($decoded['metadata']) && is_array($decoded['metadata']) ? $decoded['metadata'] : [];
            if (($meta['neverPublished'] ?? false) === true) {
                continue;
            }
            unset($decoded['metadata']);

            return $this->hydrateDefinition($decoded, $code, $candidateLocale);
        }

        return null;
    }

    /**
     * Resolves display name and maxDepth of the first persisted variant of a menu code
     * by inspecting only matching `$code.*` 2 KB `_summary` headers (with full-JSON fallback for legacy files).
     *
     * @return array{name: string, maxDepth: int}|null
     */
    public function findFirstSiblingDefaults(string $code): ?array
    {
        if (
            preg_match('/^[a-zA-Z0-9_\-]{1,120}\z/', $code) !== 1
            || preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])\z/i', $code) === 1
        ) {
            return null;
        }

        $normalizedDir = $this->normalizedStorageDir();
        if (!is_dir($normalizedDir) || $this->isStorageDirSymlink()) {
            return null;
        }

        $globalPath = $this->resolveFilePath($code, null);
        $globalIdentity = $this->readIdentityRecord($globalPath);
        if ($globalIdentity !== null && $this->matchesIdentity($globalIdentity, $code, null)) {
            $name = $globalIdentity['name'] !== '' ? $globalIdentity['name'] : $code;

            return ['name' => $name, 'maxDepth' => $globalIdentity['maxDepth']];
        }

        try {
            $iterator = new \DirectoryIterator($this->storageDir);
        } catch (\UnexpectedValueException) {
            return null;
        }

        $prefix = $code . '.';
        $matchedFiles = [];
        foreach ($iterator as $entry) {
            if ($entry->isDot() || $entry->isLink() || !$entry->isFile() || strtolower($entry->getExtension()) !== 'json') {
                continue;
            }
            $filename = $entry->getFilename();
            if (str_starts_with($filename, $prefix)) {
                $matchedFiles[$filename] = $entry->getPathname();
            }
        }

        ksort($matchedFiles);
        foreach ($matchedFiles as $pathname) {
            $identity = $this->readIdentityRecord($pathname);
            if ($identity === null || $identity['code'] !== $code) {
                continue;
            }
            $name = $identity['name'] !== '' ? $identity['name'] : $code;

            return ['name' => $name, 'maxDepth' => $identity['maxDepth']];
        }

        return null;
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
            $globalIdentity = $this->readIdentityRecord($globalPath);
            if ($globalIdentity !== null && $globalIdentity['code'] === $code) {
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
            $identity = $this->readIdentityRecord($entry->getPathname());
            if ($identity !== null && $identity['code'] === $code) {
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
            $identity = $this->readIdentityRecord($path);
            $matches = ($filename === $exactGlobal && ($identity === null || $identity['code'] === $code))
                || ($identity !== null && $identity['code'] === $code)
                || ($identity === null && preg_match($localeFilePattern, $filename) === 1);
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
            $pathname = $entry->getPathname();
            $header = $this->readSummaryHeader($pathname);
            if ($header !== null) {
                ++$count;
                continue;
            }
            $decoded = $this->readJsonFile($pathname);
            if ($decoded !== null && is_string($decoded['code'] ?? null) && $decoded['code'] !== '') {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * Lightweight menu summary list reading only the 2 KB `_summary` file header when present
     * (avoiding multi-megabyte disk reads and full tree JSON decoding), with legacy fallback.
     *
     * @return list<array{code: string, name: string, locale: ?string, maxDepth: int, itemCount: int, hasDraft: bool}>
     */
    public function listSummaries(): array
    {
        $normalizedDir = $this->normalizedStorageDir();
        if (!is_dir($normalizedDir) || $this->isStorageDirSymlink()) {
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
            $pathname = $entry->getPathname();
            $fastSummary = $this->readSummaryHeader($pathname);
            if ($fastSummary !== null) {
                $list[] = $fastSummary;
                continue;
            }
            $decoded = $this->readJsonFile($pathname);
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
        $maxDepth = isset($decoded['maxDepth']) && is_int($decoded['maxDepth']) ? min(10, max(1, $decoded['maxDepth'])) : 4;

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

    /**
     * @return array<string, mixed>
     */
    private function serializeMenuPayload(MenuDefinition $menu): array
    {
        $draftMeta = isset($menu->metadata['draft']) && is_array($menu->metadata['draft']) ? $menu->metadata['draft'] : null;
        if ($draftMeta !== null && isset($draftMeta['itemCount']) && is_int($draftMeta['itemCount'])) {
            $itemCount = max(0, $draftMeta['itemCount']);
        } elseif ($draftMeta !== null && isset($draftMeta['items']) && is_array($draftMeta['items'])) {
            $itemCount = self::countRawArrayNodes($draftMeta['items']);
        } else {
            $itemCount = self::countMenuNodes($menu->items);
        }

        return [
            '_summary' => [
                'code' => $menu->code,
                'name' => $menu->name,
                'locale' => $menu->locale,
                'maxDepth' => min(10, max(1, $menu->maxDepth)),
                'itemCount' => $itemCount,
                'hasDraft' => $draftMeta !== null,
                'neverPublished' => ($menu->metadata['neverPublished'] ?? false) === true,
            ],
            'code' => $menu->code,
            'name' => $menu->name,
            'maxDepth' => $menu->maxDepth,
            'locale' => $menu->locale,
            'metadata' => $menu->metadata,
            'updatedAt' => $menu->updatedAt?->format(\DateTimeInterface::ATOM),
            'items' => $menu->items,
        ];
    }

    /**
     * @param list<\LiveUX\MenuBuilderBundle\Model\MenuItemNode> $nodes
     */
    private static function countMenuNodes(array $nodes): int
    {
        $count = 0;
        foreach ($nodes as $node) {
            ++$count;
            if ($node->children !== []) {
                $count += self::countMenuNodes($node->children);
            }
        }

        return $count;
    }

    /**
     * Reads at most 2 KB from the head of a menu JSON file and parses its leading `_summary` object
     * without loading or decoding `items` / `revisions`.
     *
     * @return array{code: string, name: string, locale: ?string, maxDepth: int, itemCount: int, hasDraft: bool}|null
     */
    private function readSummaryHeader(string $path): ?array
    {
        $header = $this->readSummaryHeaderWithFlags($path);
        if ($header === null) {
            return null;
        }
        unset($header['neverPublished']);

        return $header;
    }

    /**
     * @return array{code: string, name: string, locale: ?string, maxDepth: int, itemCount: int, hasDraft: bool, neverPublished: ?bool}|null
     */
    private function readSummaryHeaderWithFlags(string $path): ?array
    {
        clearstatcache(true, $path);
        $lstat = @lstat($path);
        if ($lstat === false || (($lstat['mode'] & 0170000) !== 0100000) || $lstat['size'] > self::MAX_FILE_BYTES) {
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
            if (!flock($handle, \LOCK_SH)) {
                return null;
            }
            $head = stream_get_contents($handle, 2048);
            flock($handle, \LOCK_UN);
        } finally {
            fclose($handle);
        }

        if (!is_string($head) || !str_starts_with($head, '{"_summary":{')) {
            return null;
        }

        $objSlice = self::extractBalancedJsonObject($head, 12);
        if ($objSlice === null) {
            return null;
        }

        $decoded = json_decode($objSlice, true, 8);
        if (!is_array($decoded) || !is_string($decoded['code'] ?? null) || $decoded['code'] === '') {
            return null;
        }

        $rawLocale = $decoded['locale'] ?? null;

        return [
            'code' => $decoded['code'],
            'name' => is_string($decoded['name'] ?? null) ? $decoded['name'] : $decoded['code'],
            'locale' => is_string($rawLocale) && $rawLocale !== '' ? $rawLocale : null,
            'maxDepth' => isset($decoded['maxDepth']) && is_int($decoded['maxDepth']) ? min(10, max(1, $decoded['maxDepth'])) : 4,
            'itemCount' => isset($decoded['itemCount']) && is_int($decoded['itemCount']) ? max(0, $decoded['itemCount']) : 0,
            'hasDraft' => ($decoded['hasDraft'] ?? false) === true,
            'neverPublished' => is_bool($decoded['neverPublished'] ?? null) ? $decoded['neverPublished'] : null,
        ];
    }

    /**
     * Reads exact case-sensitive identity fields (`code`, `locale`, `name`, `maxDepth`) via the 2 KB
     * `_summary` header fast path, falling back to `readJsonFile()` only for legacy files without `_summary`.
     *
     * @return array{code: string, name: string, locale: ?string, maxDepth: int}|null
     */
    private function readIdentityRecord(string $path): ?array
    {
        $header = $this->readSummaryHeader($path);
        if ($header !== null) {
            return [
                'code' => $header['code'],
                'name' => $header['name'],
                'locale' => $header['locale'],
                'maxDepth' => $header['maxDepth'],
            ];
        }

        $decoded = $this->readJsonFile($path);
        if ($decoded === null || !is_string($decoded['code'] ?? null) || $decoded['code'] === '') {
            return null;
        }

        $rawLocale = $decoded['locale'] ?? null;

        return [
            'code' => $decoded['code'],
            'name' => is_string($decoded['name'] ?? null) ? $decoded['name'] : $decoded['code'],
            'locale' => is_string($rawLocale) && $rawLocale !== '' ? $rawLocale : null,
            'maxDepth' => isset($decoded['maxDepth']) && is_int($decoded['maxDepth']) ? min(10, max(1, $decoded['maxDepth'])) : 4,
        ];
    }

    private static function extractBalancedJsonObject(string $buffer, int $startOffset): ?string
    {
        $len = \strlen($buffer);
        if ($startOffset >= $len || $buffer[$startOffset] !== '{') {
            return null;
        }

        $depth = 0;
        $inString = false;
        $escaped = false;
        for ($i = $startOffset; $i < $len; ++$i) {
            $ch = $buffer[$i];
            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($ch === '\\') {
                    $escaped = true;
                } elseif ($ch === '"') {
                    $inString = false;
                }
                continue;
            }
            if ($ch === '"') {
                $inString = true;
            } elseif ($ch === '{') {
                ++$depth;
            } elseif ($ch === '}') {
                --$depth;
                if ($depth === 0) {
                    return substr($buffer, $startOffset, $i - $startOffset + 1);
                }
            }
        }

        return null;
    }

    /**
     * @phpstan-impure
     */
    private function isStorageDirSymlink(): bool
    {
        $cursor = $this->normalizedStorageDir();
        $hops = 0;
        while ($cursor !== '' && $cursor !== '.' && $hops < 64) {
            ++$hops;
            $parent = \dirname($cursor);
            if ($parent === $cursor) {
                break;
            }
            if (!($hops > 1 && in_array($cursor, ['/var', '/tmp', '/etc', '/private'], true))) {
                clearstatcache(true, $cursor);
                if (is_link($cursor)) {
                    return true;
                }
            }
            $cursor = rtrim($parent, '/\\');
        }

        return false;
    }

    private function writeExclusiveTempFile(string $tmpPath, string $content): bool
    {
        $handle = @fopen($tmpPath, 'xb');
        if ($handle === false) {
            return false;
        }

        try {
            if (!flock($handle, \LOCK_EX)) {
                return false;
            }
            $total = \strlen($content);
            $offset = 0;
            while ($offset < $total) {
                $chunk = fwrite($handle, substr($content, $offset));
                if ($chunk === false || $chunk === 0) {
                    return false;
                }
                $offset += $chunk;
            }
            fflush($handle);
            flock($handle, \LOCK_UN);

            return true;
        } finally {
            fclose($handle);
        }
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
            maxDepth: isset($data['maxDepth']) && is_int($data['maxDepth']) ? min(10, max(1, $data['maxDepth'])) : 4,
            locale: ($fallbackLocale !== null && $fallbackLocale !== '') ? $fallbackLocale : null,
            metadata: $metadata,
            updatedAt: $updatedAt,
        );
    }
}
