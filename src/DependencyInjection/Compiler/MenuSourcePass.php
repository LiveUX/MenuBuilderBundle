<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Deduplicates liveux_menu_builder.source tags when a service both implements
 * MenuSourceInterface and uses #[AsMenuSource(priority: ...)], preserving explicit
 * priorities (including negative values) over the implicit autoconfigured 0 priority.
 */
final class MenuSourcePass implements CompilerPassInterface
{
    public const string TAG = 'liveux_menu_builder.source';

    public function process(ContainerBuilder $container): void
    {
        foreach ($container->findTaggedServiceIds(self::TAG) as $serviceId => $tags) {
            if (count($tags) <= 1) {
                continue;
            }

            $bestExplicit = null;
            $mergedAttributes = [];
            foreach ($tags as $attributes) {
                if (!is_array($attributes)) {
                    continue;
                }
                foreach ($attributes as $attrKey => $attrVal) {
                    if ($attrKey !== 'priority' && is_string($attrKey)) {
                        $mergedAttributes[$attrKey] = $attrVal;
                    }
                }

                $rawPriority = $attributes['priority'] ?? null;
                if (is_string($rawPriority) && str_contains($rawPriority, '%')) {
                    try {
                        $rawPriority = $container->getParameterBag()->resolveValue($rawPriority);
                    } catch (\Throwable) {
                        // Keep unresolved placeholder untouched if parameter is dynamic/env.
                    }
                }
                $parsedPriority = null;
                if (is_int($rawPriority)) {
                    $parsedPriority = $rawPriority;
                } elseif (is_string($rawPriority) && preg_match('/^-?\d+\z/', trim($rawPriority)) === 1) {
                    $parsedPriority = (int) trim($rawPriority);
                }

                if ($parsedPriority !== null && ($bestExplicit === null || $parsedPriority > $bestExplicit)) {
                    $bestExplicit = $parsedPriority;
                }
            }

            $mergedAttributes['priority'] = $bestExplicit ?? 0;

            $definition = $container->getDefinition($serviceId);
            $definition->clearTag(self::TAG);
            $definition->addTag(self::TAG, $mergedAttributes);
        }
    }
}
