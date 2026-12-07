<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tests\Unit\Storage;

use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Storage\JsonFileMenuStorage;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use PHPUnit\Framework\TestCase;

final class JsonFileMenuStorageTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'liveux_mb_test_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $files = glob($this->tempDir . '/*');
            if (is_array($files)) {
                foreach ($files as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
            }
            rmdir($this->tempDir);
        }
    }

    public function testSaveFindAndDeleteRoundTrip(): void
    {
        $storage = new JsonFileMenuStorage($this->tempDir, new TreeSerializer());
        $menu = new MenuDefinition(
            code: 'header',
            name: 'Header Menu',
            items: [
                new MenuItemNode(id: 'n1', type: 'custom', label: 'Home', url: '/'),
            ],
            maxDepth: 3,
            locale: 'tr',
        );

        $storage->save($menu);
        $loaded = $storage->find('header', 'tr');

        self::assertNotNull($loaded);
        self::assertSame('Header Menu', $loaded->name);
        self::assertSame(3, $loaded->maxDepth);
        self::assertCount(1, $loaded->items);
        self::assertSame('Home', $loaded->items[0]->label);

        $storage->delete('header', 'tr');
        self::assertNull($storage->find('header', 'tr'));
    }
}
