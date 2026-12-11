<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Command;

use LiveUX\MenuBuilderBundle\Bridge\FileManager\FileManagerBridge;
use LiveUX\MenuBuilderBundle\Contract\BatchResolvableMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\IconProviderInterface;
use LiveUX\MenuBuilderBundle\Contract\MenuStorageInterface;
use LiveUX\MenuBuilderBundle\MenuBuilderBundle;
use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Source\MenuSourceRegistry;
use LiveUX\MenuBuilderBundle\Storage\DoctrineDbalMenuStorage;
use LiveUX\MenuBuilderBundle\Storage\JsonFileMenuStorage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'liveux:menu-builder:doctor',
    description: 'Inspect LiveUX MenuBuilderBundle configuration, storage, and registered menu sources.',
)]
final class DoctorCommand extends Command
{
    public function __construct(
        private readonly MenuStorageInterface $storage,
        private readonly MenuSourceRegistry $sourceRegistry,
        private readonly string $skin,
        private readonly int $maxDepth,
        private readonly string $editorRole,
        private readonly ?IconProviderInterface $iconProvider = null,
        private readonly ?MenuManager $menuManager = null,
        private readonly ?MenuSecurityChecker $securityChecker = null,
        private readonly ?FileManagerBridge $fileManagerBridge = null,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title(sprintf('LiveUX MenuBuilderBundle v%s — Doctor', MenuBuilderBundle::VERSION));

        $storageHealthy = true;
        try {
            if ($this->storage instanceof DoctrineDbalMenuStorage || $this->storage instanceof JsonFileMenuStorage) {
                $storedMenusDisplay = (string) $this->storage->countAll();
            } else {
                $storedMenusDisplay = (string) count($this->storage->findAll());
            }
        } catch (\Throwable $e) {
            $storageHealthy = false;
            $storedMenusDisplay = 'ERROR: ' . OutputFormatter::escape($e->getMessage());
        }

        $uxIconsStatus = 'Disabled';
        if ($this->iconProvider !== null && $this->iconProvider->isAvailable()) {
            $uxIconsStatus = sprintf(
                'Enabled (Iconify: %s, Lock: %s)',
                $this->iconProvider->isRemoteSearchAvailable() ? 'On' : 'Off',
                $this->iconProvider->isLockAllowed() ? 'On' : 'Off',
            );
        }

        $fileManagerStatus = 'Disabled';
        if ($this->fileManagerBridge !== null && $this->fileManagerBridge->isConfigured()) {
            $fileManagerStatus = sprintf(
                'Enabled (Profile: %s)',
                OutputFormatter::escape($this->fileManagerBridge->getDefaultProfile()),
            );
        }

        $io->definitionList(
            ['Storage Driver' => OutputFormatter::escape($this->storage::class)],
            ['UI Skin' => OutputFormatter::escape($this->skin)],
            ['Max Depth' => (string) $this->maxDepth],
            ['Editor Role' => $this->editorRole !== '' ? OutputFormatter::escape($this->editorRole) : '(unrestricted / demo)'],
            ['Cache' => $this->menuManager !== null && $this->menuManager->isCacheEnabled() ? 'Enabled' : 'Disabled'],
            ['UX Icons Bridge' => $uxIconsStatus],
            ['FileManager Bridge' => $fileManagerStatus],
            ['ExpressionLanguage' => $this->securityChecker !== null && $this->securityChecker->isExpressionLanguageAvailable() ? 'Enabled' : 'Disabled'],
            ['Stored Menus' => $storedMenusDisplay],
        );

        $sources = $this->sourceRegistry->all();
        if ($sources === []) {
            $io->warning('No #[AsMenuSource] services registered. Only Custom Link will be available.');
        } else {
            $rows = [];
            foreach ($sources as $source) {
                $rows[] = [
                    OutputFormatter::escape($source->getKey()),
                    OutputFormatter::escape($source->getLabel()),
                    $source->isSearchable() ? 'Yes' : 'No',
                    $source instanceof BatchResolvableMenuSourceInterface ? 'Yes (Batch IN)' : 'Single',
                ];
            }
            $io->section('Registered Menu Sources');
            $io->table(['Key', 'Label', 'Searchable', 'URL Resolution'], $rows);
        }

        if ($this->editorRole !== '' && $this->securityChecker !== null && !$this->securityChecker->hasAuthorizationChecker()) {
            $io->warning(sprintf(
                'editor_role is set to "%s", but Symfony SecurityBundle AuthorizationChecker is not available — editor & API endpoints will fail closed (403). Install symfony/security-bundle or set editor_role: "" for demo mode.',
                OutputFormatter::escape($this->editorRole),
            ));
        }

        if (!$storageHealthy) {
            $io->error('Storage backend check failed.');

            return Command::FAILURE;
        }

        $io->success('MenuBuilderBundle diagnostics completed.');

        return Command::SUCCESS;
    }
}
