<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Command;

use LiveUX\MenuBuilderBundle\Service\MenuManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'liveux:menu-builder:check-broken',
    description: 'Scan all stored menus for deleted or unpublished entity links (optional --fix to prune them).',
)]
final class CheckBrokenLinksCommand extends Command
{
    public function __construct(
        private readonly MenuManager $menuManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('fix', null, InputOption::VALUE_NONE, 'Automatically remove broken entity nodes from affected menus');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $shouldFix = (bool) $input->getOption('fix');

        try {
            $reports = $this->menuManager->checkAllMenusForBrokenLinks();
        } catch (\Throwable $e) {
            $io->error(sprintf('Failed to scan menus: %s', OutputFormatter::escape($e->getMessage())));

            return Command::FAILURE;
        }
        if ($reports === []) {
            $io->success('All stored menus are healthy — no broken entity links found.');

            return Command::SUCCESS;
        }

        $rows = [];
        $totalBroken = 0;
        foreach ($reports as $report) {
            foreach ($report['brokenItems'] as $broken) {
                ++$totalBroken;
                $rows[] = [
                    OutputFormatter::escape($report['code']),
                    OutputFormatter::escape($report['locale'] ?? '*'),
                    OutputFormatter::escape($broken['type']),
                    OutputFormatter::escape($broken['entityId']),
                    OutputFormatter::escape($broken['label']),
                ];
            }
        }

        $io->table(['Menu Code', 'Locale', 'Source Type', 'Entity ID', 'Label'], $rows);

        if (!$shouldFix) {
            $io->warning(sprintf(
                'Found %d broken entity link(s) across %d menu(s). Re-run with --fix to remove them automatically.',
                $totalBroken,
                count($reports),
            ));

            return Command::FAILURE;
        }

        $prunedTotal = 0;
        $failures = 0;
        foreach ($reports as $report) {
            $brokenIds = array_map(static fn (array $item): string => $item['id'], $report['brokenItems']);
            try {
                $prunedTotal += $this->menuManager->pruneBrokenNodes($report['code'], $report['locale'], $brokenIds);
            } catch (\Throwable $e) {
                ++$failures;
                $io->error(sprintf(
                    'Failed to prune menu "%s" (%s): %s',
                    OutputFormatter::escape($report['code']),
                    OutputFormatter::escape($report['locale'] ?? '*'),
                    OutputFormatter::escape($e->getMessage()),
                ));
            }
        }

        if ($failures > 0) {
            return Command::FAILURE;
        }

        $io->success(sprintf('Pruned %d broken entity node(s) across %d menu(s).', $prunedTotal, count($reports)));

        return Command::SUCCESS;
    }
}
