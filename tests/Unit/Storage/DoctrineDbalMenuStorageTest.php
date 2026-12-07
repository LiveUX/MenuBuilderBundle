<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tests\Unit\Storage;

use Doctrine\DBAL\DriverManager;
use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Storage\DoctrineDbalMenuStorage;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use PHPUnit\Framework\TestCase;

final class DoctrineDbalMenuStorageTest extends TestCase
{
    public function testTransactionalSaveUpdateFindAndDeleteOnSqlite(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite extension is not enabled.');
        }

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $storage = new DoctrineDbalMenuStorage($connection, new TreeSerializer(), 'liveux_mb_', true);

        $initial = new MenuDefinition(
            code: 'main',
            name: 'Main Nav',
            items: [new MenuItemNode(id: 'i1', type: 'custom', label: 'Home', url: '/')],
            maxDepth: 4,
            locale: 'tr',
        );

        $storage->save($initial);
        $found = $storage->find('main', 'tr');
        self::assertNotNull($found);
        self::assertSame('Main Nav', $found->name);
        self::assertCount(1, $found->items);

        // Update existing row transactionally
        $updated = $initial->withItems([
            new MenuItemNode(id: 'i1', type: 'custom', label: 'Home', url: '/'),
            new MenuItemNode(id: 'i2', type: 'custom', label: 'Contact', url: '/iletisim'),
        ]);
        $storage->save($updated);

        $reloaded = $storage->find('main', 'tr');
        self::assertNotNull($reloaded);
        self::assertCount(2, $reloaded->items);
        self::assertCount(1, $storage->findAll('tr'));

        $storage->delete('main', 'tr');
        self::assertNull($storage->find('main', 'tr'));
    }

    public function testRejectsUnsafeTablePrefix(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite extension is not enabled.');
        }

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $this->expectException(\InvalidArgumentException::class);
        new DoctrineDbalMenuStorage($connection, new TreeSerializer(), 'bad-prefix!;--');
    }
}
