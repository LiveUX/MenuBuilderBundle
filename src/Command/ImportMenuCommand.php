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
    private const int MAX_NAME_LENGTH = 180;

    public function __construct(
        private readonly MenuManager $menuManager,
        private readonly int $configuredMaxDepth = 4,
    ) {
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
        if ($file === '' || str_contains($file, '://')) {
            $output->writeln('<error>Invalid file path (stream wrappers are not allowed).</error>');

            return Command::FAILURE;
        }

        if (is_link($file)) {
            $output->writeln(sprintf('<error>Refusing to import from symlink "%s".</error>', OutputFormatter::escape($file)));

            return Command::FAILURE;
        }

        if (!is_file($file) || !is_readable($file)) {
            $output->writeln(sprintf('<error>File "%s" does not exist or is not readable.</error>', OutputFormatter::escape($file)));

            return Command::FAILURE;
        }

        $raw = @file_get_contents($file, false, null, 0, self::MAX_IMPORT_BYTES + 1);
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
            ? mb_substr(trim($data['name']), 0, self::MAX_NAME_LENGTH, 'UTF-8')
            : null;
        $requestedDepth = isset($data['maxDepth']) && is_int($data['maxDepth']) ? $data['maxDepth'] : $this->configuredMaxDepth;
        $maxDepth = min($this->configuredMaxDepth, max(1, $requestedDepth));
        $locale = isset($data['locale']) && is_string($data['locale']) && trim($data['locale']) !== ''
            ? trim($data['locale'])
            : null;

        try {
            $saved = $this->menuManager->saveRawTree(
                code: trim($data['code']),
                rawItems: $data['items'],
                name: $name,
                maxDepth: $maxDepth,
                locale: $locale,
                forceOverwrite: true,
            );
        } catch (InvalidMenuTreeException|\InvalidArgumentException $e) {
            $output->writeln(sprintf('<error>Validation failed: %s</error>', OutputFormatter::escape($e->getMessage())));

            return Command::FAILURE;
        }

        $output->writeln(sprintf('<info>Imported menu "%s" (%d root items).</info>', OutputFormatter::escape($saved->code), count($saved->items)));

        return Command::SUCCESS;
    }
}
