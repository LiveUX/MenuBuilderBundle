<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class Configuration implements ConfigurationInterface
{
    public const string ALIAS = 'liveux_menu_builder';

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder(self::ALIAS);
        /** @var ArrayNodeDefinition $rootNode */
        $rootNode = $treeBuilder->getRootNode();
        $children = $rootNode->children();

        $children->scalarNode('skin')->defaultValue('modern')->end();
        $children->integerNode('max_depth')->defaultValue(4)->min(1)->max(10)->end();
        $children->scalarNode('cache_pool')->defaultValue('cache.app')->end();
        $children->integerNode('cache_ttl')->defaultValue(3600)->min(0)->end();
        $children->booleanNode('allow_menu_management')->defaultTrue()->end();
        $securityChildren = $children->arrayNode('security')
            ->addDefaultsIfNotSet()
            ->children();
        $securityChildren->scalarNode('editor_role')->defaultValue('ROLE_ADMIN')->end();
        $storageChildren = $children->arrayNode('storage')
            ->addDefaultsIfNotSet()
            ->children();
        $storageChildren->enumNode('driver')
            ->values(['doctrine_dbal', 'json', 'memory'])
            ->defaultValue('doctrine_dbal')
        ->end();
        $storageChildren->scalarNode('connection')->defaultValue('default')->end();
        $storageChildren->scalarNode('table_prefix')
            ->defaultValue('liveux_mb_')
            ->validate()
                ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('/^(?:[a-zA-Z_][a-zA-Z0-9_]{0,31})?\z/', $v) !== 1)
                ->thenInvalid('storage.table_prefix must be empty or start with a letter/underscore followed by up to 31 alphanumeric/underscore characters.')
            ->end()
        ->end();
        $storageChildren->booleanNode('auto_create_tables')->defaultTrue()->end();
        $storageChildren->scalarNode('json_dir')->defaultValue('%kernel.project_dir%/var/menu-builder')->end();
        $knpChildren = $children->arrayNode('knp_menu')
            ->addDefaultsIfNotSet()
            ->children();
        $knpChildren->booleanNode('enabled')->defaultTrue()->end();
        $knpChildren->scalarNode('prefix')->defaultValue('liveux:')->end();
        $fmChildren = $children->arrayNode('file_manager')
            ->addDefaultsIfNotSet()
            ->children();
        $fmChildren->booleanNode('enabled')->defaultTrue()->end();
        $fmChildren->scalarNode('profile')->defaultValue('default')->end();
        $uxChildren = $children->arrayNode('ux_icons')
            ->addDefaultsIfNotSet()
            ->children();
        $uxChildren->booleanNode('enabled')->defaultTrue()->end();
        $uxChildren->scalarNode('icon_dir')->defaultValue('%kernel.project_dir%/assets/icons')->end();
        $uxChildren->booleanNode('iconify_search')->defaultTrue()->end();
        $uxChildren->booleanNode('allow_lock')->defaultNull()->end();
        $iconifyPrefixesNode = $uxChildren->arrayNode('iconify_prefixes');
        $iconifyPrefixesNode
            ->scalarPrototype()
                ->validate()
                    ->ifTrue(static fn (mixed $v): bool => !is_string($v) || ($v !== '' && preg_match('/^%env\([^)]+\)%\z/', trim($v)) !== 1 && preg_match('/^[a-z0-9][a-z0-9-]{0,39}\z/i', trim($v)) !== 1))
                    ->thenInvalid('Each ux_icons.iconify_prefixes entry must be a valid Iconify prefix (letters, digits, hyphens).')
                ->end()
            ->end();
        $iconifyPrefixesNode->defaultValue(['lucide', 'tabler', 'heroicons', 'bi']);
        $extraFieldsNode = $children->arrayNode('extra_fields');
        $extraFieldsNode->normalizeKeys(false);
        $extraFieldsNode->useAttributeAsKey('name');
        $extraFieldsNode
            ->validate()
                ->ifTrue(static function (mixed $v): bool {
                    if (!is_array($v)) {
                        return true;
                    }
                    foreach (array_keys($v) as $key) {
                        $keyStr = (string) $key;
                        if (
                            $keyStr === ''
                            || mb_strlen($keyStr, 'UTF-8') > 64
                            || in_array(strtolower($keyStr), ['__proto__', 'constructor', 'prototype'], true)
                            || preg_match('/[\x00-\x1F\x7F]/', $keyStr) === 1
                        ) {
                            return true;
                        }
                    }

                    return false;
                })
                ->thenInvalid('extra_fields keys must be 1..64 non-control characters and cannot use reserved prototype keys (__proto__, constructor, prototype).')
            ->end();
        $extraChildren = $extraFieldsNode->arrayPrototype()->children();
        $extraChildren->scalarNode('label')->isRequired()->cannotBeEmpty()->end();
        $extraChildren->enumNode('type')
            ->values(['text', 'select', 'checkbox', 'color', 'url', 'image'])
            ->defaultValue('text')
        ->end();
        $extraChildren->scalarNode('placeholder')->defaultValue('')->end();
        $extraOptionsNode = $extraChildren->arrayNode('options');
        $extraOptionsNode->normalizeKeys(false);
        $extraOptionsNode->scalarPrototype()->end();
        $children->arrayNode('icons')->scalarPrototype()->end();
        $localesNode = $children->arrayNode('locales');
        $localesNode
            ->scalarPrototype()
                ->validate()
                    ->ifTrue(static fn (mixed $v): bool => !is_string($v) || ($v !== '' && preg_match('/^[a-zA-Z0-9_\-]{1,16}\z/', trim($v)) !== 1))
                    ->thenInvalid('Each locales entry must be 1 to 16 alphanumeric, underscore, or hyphen characters.')
                ->end()
            ->end();
        $localesNode->defaultValue([]);
        $routeChildren = $children->arrayNode('routes_source')
            ->addDefaultsIfNotSet()
            ->children();
        $routeChildren->booleanNode('enabled')->defaultTrue()->end();
        $routeChildren->scalarNode('label')->defaultValue('Application Routes')->end();
        $routeChildren->scalarNode('badge_color')
            ->defaultValue('#0ea5e9')
            ->validate()
                ->ifTrue(static fn (mixed $v): bool => !is_string($v) || ($v !== '' && preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})\z/', trim($v)) !== 1))
                ->thenInvalid('routes_source.badge_color must be a valid hex color (e.g. #0ea5e9).')
            ->end()
        ->end();
        $includePatternsNode = $routeChildren->arrayNode('include_patterns');
        $includePatternsNode
            ->scalarPrototype()
                ->validate()
                    ->ifTrue(static fn (mixed $v): bool => !is_string($v) || ($v !== '' && @preg_match($v, '') === false))
                    ->thenInvalid('Invalid PCRE regex pattern in routes_source.include_patterns: %s')
                ->end()
            ->end();
        $includePatternsNode->defaultValue([]);
        $excludePatternsNode = $routeChildren->arrayNode('exclude_patterns');
        $excludePatternsNode
            ->scalarPrototype()
                ->validate()
                    ->ifTrue(static fn (mixed $v): bool => !is_string($v) || ($v !== '' && @preg_match($v, '') === false))
                    ->thenInvalid('Invalid PCRE regex pattern in routes_source.exclude_patterns: %s')
                ->end()
            ->end();
        $excludePatternsNode->defaultValue(['/^_/', '/^panel_/', '/^admin_/', '/^api_/', '/^liveux_/', '/^ux_/']);
        $cacheEntitiesNode = $children->arrayNode('cache_invalidation_entities');
        $cacheEntitiesNode->useAttributeAsKey('entity');
        $cacheEntitiesNode->arrayPrototype()->scalarPrototype()->end();

        $isInvalidTwigTemplateName = static fn (mixed $v): bool => !is_string($v)
            || trim($v) === ''
            || mb_strlen(trim($v), 'UTF-8') > 180
            || !str_ends_with(strtolower(trim($v)), '.twig')
            || str_contains($v, '..')
            || str_contains($v, '\\')
            || preg_match('//u', $v) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $v) === 1;

        $templatesNode = $children->arrayNode('templates');
        $templatesNode->normalizeKeys(false);
        $templatesNode->useAttributeAsKey('preset');
        $templatesNode
            ->validate()
                ->ifTrue(static function (mixed $v): bool {
                    if (!is_array($v)) {
                        return true;
                    }
                    foreach (array_keys($v) as $presetKey) {
                        if (preg_match('/^[a-zA-Z0-9_-]{1,64}\z/', (string) $presetKey) !== 1) {
                            return true;
                        }
                    }

                    return false;
                })
                ->thenInvalid('templates preset keys must be 1 to 64 alphanumeric, underscore, or hyphen characters.')
            ->end();
        $templatesNode
            ->scalarPrototype()
                ->validate()
                    ->ifTrue($isInvalidTwigTemplateName)
                    ->thenInvalid('Each templates entry must be a safe Twig template name ending with ".twig" (without "..", backslashes, or control characters).')
                ->end()
            ->end();
        $templatesNode->defaultValue([]);

        $allowedTemplatesNode = $children->arrayNode('allowed_templates');
        $allowedTemplatesNode
            ->scalarPrototype()
                ->validate()
                    ->ifTrue($isInvalidTwigTemplateName)
                    ->thenInvalid('Each allowed_templates entry must be a safe Twig template name ending with ".twig" (without "..", backslashes, or control characters).')
                ->end()
            ->end();
        $allowedTemplatesNode->defaultValue([]);

        return $treeBuilder;
    }
}
