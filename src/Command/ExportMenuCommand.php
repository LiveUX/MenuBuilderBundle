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
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'liveux:menu-builder:export',
    description: 'Export a menu definition to JSON (stdout or file).',
)]
final class ExportMenuCommand extends Command
{
    public function __construct(
        private readonly MenuManager $menuManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('code', InputArgument::REQUIRED, 'Menu code to export')
            ->addOption('locale', 'l', InputOption::VALUE_OPTIONAL, 'Optional menu locale')
            ->addOption('output', 'o', InputOption::VALUE_OPTIONAL, 'Write JSON to file path instead of stdout')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite output file if it already exists')
            ->addOption('include-metadata', null, InputOption::VALUE_NONE, 'Include internal metadata (revisions, drafts, audit fields)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rawCode = $input->getArgument('code');
        $code = is_string($rawCode) ? trim($rawCode) : '';
        $rawLocale = $input->getOption('locale');
        $locale = is_string($rawLocale) && trim($rawLocale) !== '' ? trim($rawLocale) : null;
        $rawOutputFile = $input->getOption('output');
        $outputFile = is_string($rawOutputFile) && trim($rawOutputFile) !== '' ? trim($rawOutputFile) : null;
        $force = (bool) $input->getOption('force');
        $includeMetadata = (bool) $input->getOption('include-metadata');

        try {
            $menu = $this->menuManager->getMenu($code, $locale);
        } catch (InvalidMenuTreeException|\InvalidArgumentException $e) {
            $output->writeln(sprintf('<error>%s</error>', OutputFormatter::escape($e->getMessage())));

            return Command::FAILURE;
        }

        if ($menu === null) {
            $output->writeln(sprintf('<error>Menu "%s" not found.</error>', OutputFormatter::escape($code)));

            return Command::FAILURE;
        }

        $payload = $menu->toArray();
        $payload['items'] = $menu->items;
        if (!$includeMetadata) {
            unset($payload['metadata']);
        } elseif (isset($payload['metadata']) && is_array($payload['metadata'])) {
            $payload['metadata'] = (object) $payload['metadata'];
        }

        $json = json_encode($payload, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);

        if ($outputFile !== null) {
            return $this->writeExportFile($outputFile, $json, $code, $force, $includeMetadata, $output);
        }

        $output->writeln($json, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }

    private function writeExportFile(
        string $outputFile,
        string $json,
        string $code,
        bool $force,
        bool $restrictPermissions,
        OutputInterface $output,
    ): int {
        if (str_contains($outputFile, "\0") || str_contains($outputFile, '://') || self::hasWindowsReservedSegment($outputFile)) {
            $output->writeln('<error>Invalid --output path (stream wrappers, reserved device names, and NUL bytes are not allowed).</error>');

            return Command::FAILURE;
        }

        $normalizedOutput = rtrim($outputFile, '/\\');
        if ($normalizedOutput === '' || self::hasSymlinkInPathHierarchy($normalizedOutput)) {
            $output->writeln(sprintf('<error>Refusing to write to symlink "%s".</error>', OutputFormatter::escape($outputFile)));

            return Command::FAILURE;
        }

        if (is_dir($outputFile)) {
            $output->writeln(sprintf('<error>Output path "%s" is a directory.</error>', OutputFormatter::escape($outputFile)));

            return Command::FAILURE;
        }

        if (file_exists($outputFile) && !$force) {
            $output->writeln(sprintf('<error>File "%s" already exists. Pass --force to overwrite.</error>', OutputFormatter::escape($outputFile)));

            return Command::FAILURE;
        }

        $dir = \dirname($normalizedOutput);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            $output->writeln(sprintf('<error>Failed to create directory "%s".</error>', OutputFormatter::escape($dir)));

            return Command::FAILURE;
        }

        clearstatcache(true, $dir);
        if (realpath($dir) === false || self::hasSymlinkInPathHierarchy($dir)) {
            $output->writeln(sprintf('<error>Unable to resolve output directory "%s".</error>', OutputFormatter::escape($dir)));

            return Command::FAILURE;
        }

        $tmpPath = $normalizedOutput . '.tmp.' . bin2hex(random_bytes(6));
        if (!$this->writeTempFile($tmpPath, $json, $restrictPermissions)) {
            @unlink($tmpPath);
            $output->writeln(sprintf('<error>Failed to write to "%s".</error>', OutputFormatter::escape($outputFile)));

            return Command::FAILURE;
        }

        if (!$this->publishTempFile($tmpPath, $normalizedOutput, $force, $outputFile, $output)) {
            @unlink($tmpPath);

            return Command::FAILURE;
        }

        $output->writeln(sprintf('<info>Exported menu "%s" to %s</info>', OutputFormatter::escape($code), OutputFormatter::escape($outputFile)));

        return Command::SUCCESS;
    }

    private function publishTempFile(
        string $tmpPath,
        string $normalizedOutput,
        bool $force,
        string $displayOutput,
        OutputInterface $output,
    ): bool {
        clearstatcache(true, $normalizedOutput);
        if (is_link($normalizedOutput)) {
            $output->writeln(sprintf('<error>Refusing to write to symlink "%s".</error>', OutputFormatter::escape($displayOutput)));

            return false;
        }
        if (is_dir($normalizedOutput)) {
            $output->writeln(sprintf('<error>Output path "%s" is a directory.</error>', OutputFormatter::escape($displayOutput)));

            return false;
        }

        if (!$force) {
            if (@link($tmpPath, $normalizedOutput)) {
                @unlink($tmpPath);

                return true;
            }
            clearstatcache(true, $normalizedOutput);
            if (is_link($normalizedOutput) || file_exists($normalizedOutput)) {
                $output->writeln(sprintf('<error>File "%s" already exists. Pass --force to overwrite.</error>', OutputFormatter::escape($displayOutput)));

                return false;
            }
        }

        $renamed = @rename($tmpPath, $normalizedOutput);
        if (!$renamed && \DIRECTORY_SEPARATOR === '\\') {
            for ($attempt = 0; $attempt < 6 && !$renamed; ++$attempt) {
                usleep((1 + $attempt) * 10_000);
                clearstatcache(true, $normalizedOutput);
                if (is_link($normalizedOutput) || (!$force && file_exists($normalizedOutput))) {
                    break;
                }
                $renamed = @rename($tmpPath, $normalizedOutput);
            }
        }
        if (!$renamed) {
            $output->writeln(sprintf('<error>Failed to atomically save "%s".</error>', OutputFormatter::escape($displayOutput)));

            return false;
        }

        return true;
    }

    private function writeTempFile(string $tmpPath, string $content, bool $restrictPermissions): bool
    {
        $previousUmask = $restrictPermissions ? umask(0077) : null;
        try {
            $handle = @fopen($tmpPath, 'xb');
        } finally {
            if ($previousUmask !== null) {
                umask($previousUmask);
            }
        }

        if ($handle === false) {
            return false;
        }

        try {
            if ($restrictPermissions) {
                @chmod($tmpPath, 0600);
            }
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

    public static function hasWindowsReservedSegment(string $path): bool
    {
        foreach (preg_split('/[\/\\\\]+/', $path) ?: [] as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                continue;
            }
            $stem = explode('.', $segment, 2)[0];
            if (preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])\z/i', $stem) === 1) {
                return true;
            }
        }

        return false;
    }

    public static function hasSymlinkInPathHierarchy(string $path): bool
    {
        $cursor = rtrim($path, '/\\');
        $hops = 0;
        while ($cursor !== '' && $cursor !== '.' && $hops < 64) {
            ++$hops;
            $parent = \dirname($cursor);
            if ($parent === $cursor) {
                break;
            }
            // Skip standard macOS top-level POSIX root directory aliases (/var -> private/var, /tmp -> private/tmp, /etc -> private/etc) when walking ancestor directories.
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
}
