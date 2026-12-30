<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Command;

use LiveUX\MenuBuilderBundle\Exception\InvalidMenuTreeException;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'liveux:menu-builder:import',
    description: 'Import and validate a menu definition from a JSON file.',
)]
final class ImportMenuCommand extends Command
{
    private const int MAX_IMPORT_BYTES = 1048576; // 1 MB

    private readonly int $configuredMaxDepth;

    public function __construct(
        private readonly MenuManager $menuManager,
        int $configuredMaxDepth = 4,
    ) {
        $this->configuredMaxDepth = min(10, max(1, $configuredMaxDepth));
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('file', InputArgument::REQUIRED, 'Path to menu JSON file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rawFile = $input->getArgument('file');
        $file = is_string($rawFile) ? trim($rawFile) : '';
        if ($file === '' || str_contains($file, "\0") || str_contains($file, '://') || ExportMenuCommand::hasWindowsReservedSegment($file)) {
            $output->writeln('<error>Invalid file path (stream wrappers, reserved device names, and NUL bytes are not allowed).</error>');

            return Command::FAILURE;
        }

        $normalizedFile = rtrim($file, '/\\');
        if ($normalizedFile === '' || ExportMenuCommand::hasSymlinkInPathHierarchy($normalizedFile)) {
            $output->writeln(sprintf('<error>Refusing to import from symlink "%s".</error>', OutputFormatter::escape($file)));

            return Command::FAILURE;
        }

        $lstat = @lstat($normalizedFile);
        if ($lstat !== false && (($lstat['mode'] & 0170000) === 0120000)) {
            $output->writeln(sprintf('<error>Refusing to import from symlink "%s".</error>', OutputFormatter::escape($file)));

            return Command::FAILURE;
        }

        if ($lstat === false || (($lstat['mode'] & 0170000) !== 0100000) || !is_readable($normalizedFile)) {
            $output->writeln(sprintf('<error>File "%s" does not exist or is not readable.</error>', OutputFormatter::escape($file)));

            return Command::FAILURE;
        }

        $handle = @fopen($normalizedFile, 'rb');
        if ($handle === false) {
            $output->writeln(sprintf('<error>Failed to read file "%s".</error>', OutputFormatter::escape($file)));

            return Command::FAILURE;
        }

        try {
            $fstat = @fstat($handle);
            if (
                $fstat === false
                || (($fstat['mode'] & 0170000) !== 0100000)
                || ($lstat['ino'] !== 0 && ($fstat['dev'] !== $lstat['dev'] || $fstat['ino'] !== $lstat['ino']))
            ) {
                $output->writeln(sprintf('<error>Refusing to import from symlink "%s".</error>', OutputFormatter::escape($file)));

                return Command::FAILURE;
            }
            $raw = stream_get_contents($handle, self::MAX_IMPORT_BYTES + 1);
        } finally {
            fclose($handle);
        }

        if (!is_string($raw)) {
            $output->writeln(sprintf('<error>Failed to read file "%s".</error>', OutputFormatter::escape($file)));

            return Command::FAILURE;
        }

        if (strlen($raw) > self::MAX_IMPORT_BYTES) {
            $output->writeln('<error>Import file exceeds 1 MB limit.</error>');

            return Command::FAILURE;
        }

        try {
            $data = json_decode($raw, true, 32, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $output->writeln(sprintf('<error>Invalid JSON syntax: %s</error>', OutputFormatter::escape($e->getMessage())));

            return Command::FAILURE;
        }

        if (!is_array($data) || !isset($data['code']) || !is_string($data['code']) || trim($data['code']) === '') {
            $output->writeln('<error>Invalid menu JSON structure: "code" string is required.</error>');

            return Command::FAILURE;
        }

        if (!array_key_exists('items', $data) || !is_array($data['items']) || !array_is_list($data['items'])) {
            $output->writeln('<error>Invalid menu JSON structure: "items" list is required.</error>');

            return Command::FAILURE;
        }

        $name = isset($data['name']) && is_string($data['name']) && trim($data['name']) !== ''
            ? trim($data['name'])
            : null;
        $explicitMaxDepth = isset($data['maxDepth']) && is_int($data['maxDepth'])
            ? min($this->configuredMaxDepth, max(1, $data['maxDepth']))
            : null;
        if (array_key_exists('locale', $data) && $data['locale'] !== null && !is_string($data['locale'])) {
            $output->writeln('<error>JSON field "locale" must be a string or null.</error>');

            return Command::FAILURE;
        }
        $locale = isset($data['locale']) && is_string($data['locale']) && trim($data['locale']) !== ''
            ? trim($data['locale'])
            : null;

        try {
            $saved = $this->menuManager->saveRawTree(
                code: trim($data['code']),
                rawItems: $data['items'],
                name: $name,
                maxDepth: $explicitMaxDepth,
                locale: $locale,
                forceOverwrite: true,
                defaultMaxDepth: $this->configuredMaxDepth,
                maxDepthCeiling: $this->configuredMaxDepth,
            );
        } catch (InvalidMenuTreeException|\InvalidArgumentException $e) {
            $output->writeln(sprintf('<error>Validation failed: %s</error>', OutputFormatter::escape($e->getMessage())));

            return Command::FAILURE;
        } catch (\JsonException|\RuntimeException $e) {
            $output->writeln(sprintf('<error>Import failed: %s</error>', OutputFormatter::escape($e->getMessage())));

            return Command::FAILURE;
        }

        $output->writeln(sprintf('<info>Imported menu "%s" (%d root items).</info>', OutputFormatter::escape($saved->code), count($saved->items)));

        return Command::SUCCESS;
    }
}
