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
    name: 'liveux:menu-builder:cache-clear',
    description: 'Invalidate cached resolved menu trees (for a specific menu code or all stored menus).',
)]
final class ClearMenuCacheCommand extends Command
{
    public function __construct(
        private readonly MenuManager $menuManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('code', InputArgument::OPTIONAL, 'Optional menu code (clears all stored menus if omitted)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->menuManager->isCacheEnabled()) {
            $this->menuManager->reset();
            $output->writeln('<comment>MenuBuilder caching is currently disabled (no cache pool or cache_ttl = 0).</comment>');

            return Command::SUCCESS;
        }

        $rawCode = $input->getArgument('code');
        $code = is_string($rawCode) ? trim($rawCode) : '';
        if ($code !== '') {
            try {
                $this->menuManager->invalidateCache($code);
            } catch (InvalidMenuTreeException|\InvalidArgumentException $e) {
                $output->writeln(sprintf('<error>%s</error>', OutputFormatter::escape($e->getMessage())));

                return Command::FAILURE;
            }
            $output->writeln(sprintf('<info>Invalidated menu cache for "%s".</info>', OutputFormatter::escape($code)));

            return Command::SUCCESS;
        }

        $this->menuManager->invalidateAllCaches();
        $output->writeln('<info>Invalidated menu cache for all stored menus.</info>');

        return Command::SUCCESS;
    }
}
