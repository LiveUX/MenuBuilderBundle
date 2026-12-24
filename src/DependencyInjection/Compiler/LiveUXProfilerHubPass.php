<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\DependencyInjection\Compiler;

use LiveUX\MenuBuilderBundle\DataCollector\LiveUXHubDataCollector;
use LiveUX\MenuBuilderBundle\DataCollector\MenuDataCollector;
use LiveUX\MenuBuilderBundle\Profiler\MenuProfilerRecorder;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * Registers the shared "liveux" Web Profiler hub collector once across all installed LiveUX bundles.
 *
 * Runs before Symfony's FrameworkBundle ProfilerPass (priority 10 > 0). The first LiveUX bundle
 * to execute creates `liveux.profiler.hub_collector` aggregating every service tagged
 * `liveux.profiler_panel`; subsequent LiveUX bundles see the existing service and exit idempotently.
 */
final class LiveUXProfilerHubPass implements CompilerPassInterface
{
    public const string HUB_SERVICE_ID = 'liveux.profiler.hub_collector';
    public const string PANEL_TAG = 'liveux.profiler_panel';

    public function __construct(
        private readonly string $hubTemplate = '@LiveUXMenuBuilder/profiler/liveux_hub.html.twig',
    ) {
    }

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('profiler')) {
            // WebProfilerBundle may be enabled in APP_ENV=test while framework.profiler is disabled;
            // strip MenuBuilder profiler services so MenuManager does zero profiling overhead.
            if ($container->hasDefinition(MenuManager::class)) {
                $container->getDefinition(MenuManager::class)->setArgument('$profilerRecorder', null);
            }
            if ($container->hasDefinition(MenuDataCollector::class)) {
                $container->removeDefinition(MenuDataCollector::class);
            }
            if ($container->hasDefinition(MenuProfilerRecorder::class)) {
                $container->removeDefinition(MenuProfilerRecorder::class);
            }

            return;
        }

        $panels = $this->collectPanels($container);
        if ($panels === []) {
            return;
        }

        if ($container->hasDefinition(self::HUB_SERVICE_ID) || $container->hasAlias(self::HUB_SERVICE_ID)) {
            $this->mergePanelsIntoExistingHub($container, $panels);

            return;
        }

        $definition = new Definition(LiveUXHubDataCollector::class, [$panels]);
        $definition->addTag('data_collector', [
            'id' => 'liveux',
            'template' => $this->hubTemplate,
            'priority' => 250,
        ]);

        $container->setDefinition(self::HUB_SERVICE_ID, $definition);
    }

    /**
     * @param list<array{id: string, label: string, template: string, priority: int}> $discoveredPanels
     */
    private function mergePanelsIntoExistingHub(ContainerBuilder $container, array $discoveredPanels): void
    {
        $targetId = self::HUB_SERVICE_ID;
        $visited = [];
        while ($container->hasAlias($targetId)) {
            if (isset($visited[$targetId])) {
                return;
            }
            $visited[$targetId] = true;
            $targetId = (string) $container->getAlias($targetId);
        }

        if (!$container->hasDefinition($targetId)) {
            return;
        }

        $definition = $container->getDefinition($targetId);
        $args = $definition->getArguments();
        $existingArg = $args[0] ?? $args['$panels'] ?? null;
        if (!is_array($existingArg)) {
            return;
        }

        $byId = [];
        foreach ($existingArg as $entry) {
            $normalized = $this->normalizePanelEntry($entry);
            if ($normalized !== null) {
                $byId[$normalized['id']] = $normalized;
            }
        }
        foreach ($discoveredPanels as $panel) {
            $byId[$panel['id']] ??= $panel;
        }

        $merged = $this->sortPanels(array_values($byId));
        if (array_key_exists(0, $args)) {
            $definition->replaceArgument(0, $merged);
        } else {
            $definition->setArgument('$panels', $merged);
        }
    }

    /**
     * @return list<array{id: string, label: string, template: string, priority: int}>
     */
    private function collectPanels(ContainerBuilder $container): array
    {
        $byId = [];
        foreach ($container->findTaggedServiceIds(self::PANEL_TAG, true) as $tags) {
            foreach ($tags as $attrs) {
                $normalized = $this->normalizePanelEntry($attrs);
                if ($normalized !== null) {
                    $byId[$normalized['id']] = $normalized;
                }
            }
        }

        return $this->sortPanels(array_values($byId));
    }

    /**
     * @return array{id: string, label: string, template: string, priority: int}|null
     */
    private function normalizePanelEntry(mixed $attrs): ?array
    {
        if (!is_array($attrs)) {
            return null;
        }

        $id = is_string($attrs['id'] ?? null) ? trim($attrs['id']) : '';
        $template = is_string($attrs['template'] ?? null) ? trim($attrs['template']) : '';
        if ($id === '' || $template === '') {
            return null;
        }

        $label = is_string($attrs['label'] ?? null) && trim($attrs['label']) !== ''
            ? trim($attrs['label'])
            : $id;
        $priority = is_int($attrs['priority'] ?? null) ? $attrs['priority'] : 0;

        return [
            'id' => $id,
            'label' => $label,
            'template' => $template,
            'priority' => $priority,
        ];
    }

    /**
     * @param list<array{id: string, label: string, template: string, priority: int}> $panels
     *
     * @return list<array{id: string, label: string, template: string, priority: int}>
     */
    private function sortPanels(array $panels): array
    {
        usort($panels, static function (array $a, array $b): int {
            if ($a['priority'] !== $b['priority']) {
                return $b['priority'] <=> $a['priority'];
            }

            return strcmp($a['label'], $b['label']);
        });

        return $panels;
    }
}
