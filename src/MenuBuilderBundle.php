<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle;

use Doctrine\DBAL\Connection;
use Knp\Menu\FactoryInterface;
use Knp\Menu\Provider\MenuProviderInterface;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Usage\AssetUsageCheckerInterface;
use LiveUX\MenuBuilderBundle\Attribute\AsMenuSource;
use LiveUX\MenuBuilderBundle\Bridge\FileManager\FileManagerBridge;
use LiveUX\MenuBuilderBundle\Bridge\FileManager\MenuBuilderAssetUsageChecker;
use LiveUX\MenuBuilderBundle\Bridge\KnpMenu\KnpMenuFactoryBridge;
use LiveUX\MenuBuilderBundle\Bridge\KnpMenu\LiveUXKnpMenuProvider;
use LiveUX\MenuBuilderBundle\Bridge\UxIcons\MenuIconFinder;
use LiveUX\MenuBuilderBundle\Bridge\UxIcons\UxIconProvider;
use LiveUX\MenuBuilderBundle\Command\CheckBrokenLinksCommand;
use LiveUX\MenuBuilderBundle\Command\ClearMenuCacheCommand;
use LiveUX\MenuBuilderBundle\Command\DoctorCommand;
use LiveUX\MenuBuilderBundle\Command\ExportMenuCommand;
use LiveUX\MenuBuilderBundle\Command\ImportMenuCommand;
use LiveUX\MenuBuilderBundle\Contract\IconProviderInterface;
use LiveUX\MenuBuilderBundle\Contract\MenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\MenuStorageInterface;
use LiveUX\MenuBuilderBundle\Contract\UrlResolverInterface;
use LiveUX\MenuBuilderBundle\DataCollector\MenuDataCollector;
use LiveUX\MenuBuilderBundle\DependencyInjection\Compiler\LiveUXProfilerHubPass;
use LiveUX\MenuBuilderBundle\DependencyInjection\Compiler\MenuSourcePass;
use LiveUX\MenuBuilderBundle\DependencyInjection\Configuration;
use LiveUX\MenuBuilderBundle\EventListener\MenuCacheDoctrineListener;
use LiveUX\MenuBuilderBundle\Profiler\MenuProfilerRecorder;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Source\RouteMenuSource;
use LiveUX\MenuBuilderBundle\Storage\DoctrineDbalMenuStorage;
use LiveUX\MenuBuilderBundle\Storage\InMemoryMenuStorage;
use LiveUX\MenuBuilderBundle\Storage\JsonFileMenuStorage;
use LiveUX\MenuBuilderBundle\Url\RouteUrlResolver;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class MenuBuilderBundle extends AbstractBundle
{
    public const string VERSION = '0.1.6';

    protected string $extensionAlias = Configuration::ALIAS;

    public function getPath(): string
    {
        return \dirname(__DIR__);
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new MenuSourcePass());
        $container->addCompilerPass(new LiveUXProfilerHubPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $configuration = new Configuration();
        /** @var ArrayNodeDefinition $rootNode */
        $rootNode = $configuration->getConfigTreeBuilder()->getRootNode();
        /** @var ArrayNodeDefinition $targetRoot */
        $targetRoot = $definition->rootNode();

        foreach ($rootNode->getChildNodeDefinitions() as $childNode) {
            $targetRoot->append($childNode);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $skin = is_string($config['skin'] ?? null) ? $config['skin'] : 'modern';
        $maxDepth = $this->resolveIntOrPlaceholder($config['max_depth'] ?? null, 4);
        $cacheTtl = $this->resolveIntOrPlaceholder($config['cache_ttl'] ?? null, 3600);
        $securityCfg = is_array($config['security'] ?? null) ? $config['security'] : [];
        $editorRole = is_string($securityCfg['editor_role'] ?? null) ? $securityCfg['editor_role'] : 'ROLE_ADMIN';
        $extraFields = is_array($config['extra_fields'] ?? null) ? $config['extra_fields'] : [];
        $rawIcons = is_array($config['icons'] ?? null) ? $config['icons'] : [];
        $icons = $this->normalizeStringList($rawIcons);
        $rawLocales = is_array($config['locales'] ?? null) ? $config['locales'] : [];
        $locales = $this->normalizeStringList($rawLocales);
        $rawInvalidation = is_array($config['cache_invalidation_entities'] ?? null) ? $config['cache_invalidation_entities'] : [];
        $cacheInvalidationEntities = $this->normalizeInvalidationMap($rawInvalidation);
        $allowMenuManagement = $this->resolveBoolOrPlaceholder($config['allow_menu_management'] ?? null, true);
        $rawTemplates = is_array($config['templates'] ?? null) ? $config['templates'] : [];
        $templates = $this->normalizeTemplateMap($rawTemplates);
        $rawAllowedTemplates = is_array($config['allowed_templates'] ?? null) ? $config['allowed_templates'] : [];
        $allowedTemplates = $this->normalizeStringList($rawAllowedTemplates);

        $container->parameters()->set('liveux_menu_builder.skin', $skin);
        $container->parameters()->set('liveux_menu_builder.max_depth', $maxDepth);
        $container->parameters()->set('liveux_menu_builder.security.editor_role', $editorRole);
        $container->parameters()->set('liveux_menu_builder.extra_fields', $extraFields);
        $container->parameters()->set('liveux_menu_builder.icons', $icons);
        $container->parameters()->set('liveux_menu_builder.locales', $locales);
        $container->parameters()->set('liveux_menu_builder.allow_menu_management', $allowMenuManagement);
        $container->parameters()->set('liveux_menu_builder.templates', $templates);
        $container->parameters()->set('liveux_menu_builder.allowed_templates', $allowedTemplates);

        $container->import('../config/services.php');

        $cachePool = is_string($config['cache_pool'] ?? null) && trim($config['cache_pool']) !== ''
            ? trim($config['cache_pool'])
            : 'cache.app';
        $hasProfiler = class_exists(\Symfony\Component\HttpKernel\DataCollector\DataCollector::class)
            && $this->isBundleActive($builder, 'WebProfilerBundle');
        $container->services()
            ->get(MenuManager::class)
            ->arg('$cache', service($cachePool)->nullOnInvalid())
            ->arg('$cacheTtl', $cacheTtl)
            ->arg('$profilerRecorder', $hasProfiler ? service(MenuProfilerRecorder::class) : null);

        $builder->registerAttributeForAutoconfiguration(
            AsMenuSource::class,
            static function (ChildDefinition $definition, AsMenuSource $attribute): void {
                $definition->addTag('liveux_menu_builder.source', ['priority' => $attribute->priority]);
            },
        );

        $builder->registerForAutoconfiguration(MenuSourceInterface::class)
            ->addTag('liveux_menu_builder.source');

        $builder->registerForAutoconfiguration(UrlResolverInterface::class)
            ->addTag('liveux_menu_builder.url_resolver');

        $storageCfg = is_array($config['storage'] ?? null) ? $config['storage'] : [];
        $this->configureStorage($storageCfg, $container, $builder);
        $this->registerOptionalConsoleCommands($container);
        $this->registerOptionalProfilerCollector($container, $builder);
        $this->registerOptionalDoctrineCacheListener($cacheInvalidationEntities, $container, $builder);
        $knpCfg = is_array($config['knp_menu'] ?? null) ? $config['knp_menu'] : [];
        $this->registerOptionalKnpMenuBridge($knpCfg, $container, $builder);
        $uxIconsCfg = is_array($config['ux_icons'] ?? null) ? $config['ux_icons'] : [];
        $this->registerOptionalUxIconsBridge($uxIconsCfg, $cachePool, $container, $builder);
        $routesSourceCfg = is_array($config['routes_source'] ?? null) ? $config['routes_source'] : [];
        $this->registerOptionalRoutesSource($routesSourceCfg, $container);
        $fileManagerCfg = is_array($config['file_manager'] ?? null) ? $config['file_manager'] : [];
        $this->registerOptionalFileManagerBridge($fileManagerCfg, $container, $builder);
    }

    private function isBundleActive(ContainerBuilder $builder, string $bundleName): bool
    {
        $bundles = $builder->hasParameter('kernel.bundles') ? $builder->getParameter('kernel.bundles') : [];

        return is_array($bundles) && isset($bundles[$bundleName]);
    }

    /**
     * @param array<mixed, mixed> $raw
     *
     * @return list<string>
     */
    private function normalizeStringList(array $raw): array
    {
        $list = [];
        foreach ($raw as $item) {
            if (is_string($item) && trim($item) !== '') {
                $list[] = trim($item);
            }
        }

        return array_values(array_unique($list));
    }

    /**
     * @param array<mixed, mixed> $routesSourceConfig
     */
    private function registerOptionalRoutesSource(array $routesSourceConfig, ContainerConfigurator $container): void
    {
        $enabled = $this->resolveStaticBool($routesSourceConfig['enabled'] ?? null, 'routes_source.enabled', true);
        $includePatterns = is_array($routesSourceConfig['include_patterns'] ?? null)
            ? $this->normalizeStringList($routesSourceConfig['include_patterns'])
            : [];
        $excludePatterns = is_array($routesSourceConfig['exclude_patterns'] ?? null)
            ? $this->normalizeStringList($routesSourceConfig['exclude_patterns'])
            : RouteUrlResolver::DEFAULT_EXCLUDE_PATTERNS;

        $container->services()
            ->get(RouteUrlResolver::class)
            ->arg('$includePatterns', $enabled ? $includePatterns : [])
            ->arg('$excludePatterns', $excludePatterns);

        if (!$enabled) {
            return;
        }

        $label = is_string($routesSourceConfig['label'] ?? null) && trim($routesSourceConfig['label']) !== ''
            ? trim($routesSourceConfig['label'])
            : 'Application Routes';
        $badgeColor = is_string($routesSourceConfig['badge_color'] ?? null) && trim($routesSourceConfig['badge_color']) !== ''
            ? trim($routesSourceConfig['badge_color'])
            : '#0ea5e9';

        $container->services()
            ->set(RouteMenuSource::class)
                ->autowire()
                ->args([
                    '$label' => $label,
                    '$badgeColor' => $badgeColor,
                    '$includePatterns' => $includePatterns,
                    '$excludePatterns' => $excludePatterns,
                ])
                ->tag('liveux_menu_builder.source', ['priority' => -20])
                ->tag('kernel.reset', ['method' => 'reset']);
    }

    /**
     * @param array<mixed, mixed> $raw
     *
     * @return array<string, list<string>>
     */
    private function normalizeInvalidationMap(array $raw): array
    {
        $map = [];
        foreach ($raw as $entityClass => $menuCodes) {
            if (!is_string($entityClass) || trim($entityClass) === '') {
                continue;
            }
            $codes = [];
            if (is_array($menuCodes)) {
                foreach ($menuCodes as $code) {
                    if (is_string($code) && trim($code) !== '') {
                        $codes[] = trim($code);
                    }
                }
            }
            $cleanClass = ltrim(trim($entityClass), '\\');
            if ($cleanClass !== '') {
                $map[$cleanClass] = $codes;
            }
        }

        return $map;
    }

    /**
     * @param array<mixed, mixed> $raw
     *
     * @return array<string, string>
     */
    private function normalizeTemplateMap(array $raw): array
    {
        $map = [];
        foreach ($raw as $presetKey => $templateName) {
            $cleanPreset = trim((string) $presetKey);
            if ($cleanPreset === '' || !is_string($templateName) || trim($templateName) === '') {
                continue;
            }
            if (preg_match('/^[a-zA-Z0-9_-]{1,64}\z/', $cleanPreset) === 1) {
                $map[$cleanPreset] = trim($templateName);
            }
        }

        return $map;
    }

    /**
     * @param array<string, list<string>> $configuredEntities
     */
    private function registerOptionalDoctrineCacheListener(
        array $configuredEntities,
        ContainerConfigurator $container,
        ContainerBuilder $builder,
    ): void {
        if (!class_exists(\Doctrine\ORM\Event\PostUpdateEventArgs::class) || !$this->isBundleActive($builder, 'DoctrineBundle')) {
            return;
        }

        $listenerDef = $container->services()
            ->set(MenuCacheDoctrineListener::class)
                ->autowire()
                ->arg('$configuredEntities', $configuredEntities)
                ->arg('$logger', service('logger')->nullOnInvalid())
                ->tag('doctrine.event_listener', ['event' => 'postPersist'])
                ->tag('doctrine.event_listener', ['event' => 'postUpdate'])
                ->tag('doctrine.event_listener', ['event' => 'postRemove'])
                ->tag('doctrine.event_listener', ['event' => 'postFlush'])
                ->tag('kernel.event_listener', ['event' => 'kernel.response', 'method' => 'flushCommittedInvalidations'])
                ->tag('kernel.event_listener', ['event' => 'kernel.terminate', 'method' => 'flushCommittedInvalidations'])
                ->tag('kernel.reset', ['method' => 'reset']);

        if (class_exists(\Symfony\Component\Console\ConsoleEvents::class)) {
            $listenerDef->tag('kernel.event_listener', ['event' => 'console.terminate', 'method' => 'flushCommittedInvalidations']);
        }
    }

    private function registerOptionalProfilerCollector(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if (!class_exists(\Symfony\Component\HttpKernel\DataCollector\DataCollector::class) || !$this->isBundleActive($builder, 'WebProfilerBundle')) {
            return;
        }

        $container->services()
            ->set(MenuProfilerRecorder::class)
                ->arg('$requestStack', service('request_stack')->nullOnInvalid())
                ->tag('kernel.reset', ['method' => 'reset']);

        $container->services()
            ->set(MenuDataCollector::class)
                ->autowire()
                ->tag('data_collector', [
                    'template' => '@LiveUXMenuBuilder/profiler/menu_builder.html.twig',
                    'id' => 'liveux_menu_builder',
                ])
                ->tag('liveux.profiler_panel', [
                    'id' => 'liveux_menu_builder',
                    'label' => 'MenuBuilder',
                    'template' => '@LiveUXMenuBuilder/profiler/menu_builder.html.twig',
                    'priority' => 20,
                ]);
    }

    /**
     * @param array<mixed, mixed> $knpConfig
     */
    private function registerOptionalKnpMenuBridge(
        array $knpConfig,
        ContainerConfigurator $container,
        ContainerBuilder $builder,
    ): void {
        if (!$this->resolveStaticBool($knpConfig['enabled'] ?? null, 'knp_menu.enabled', true)) {
            return;
        }

        if (!interface_exists(FactoryInterface::class) || !interface_exists(MenuProviderInterface::class)) {
            return;
        }

        if (!$this->isBundleActive($builder, 'KnpMenuBundle')) {
            return;
        }

        $prefix = is_string($knpConfig['prefix'] ?? null) ? $knpConfig['prefix'] : 'liveux:';

        $container->services()
            ->set(KnpMenuFactoryBridge::class)
                ->autowire();

        $container->services()
            ->set(LiveUXKnpMenuProvider::class)
                ->autowire()
                ->arg('$prefix', $prefix)
                ->tag('knp_menu.provider');
    }

    /**
     * @param array<mixed, mixed> $uxIconsConfig
     */
    private function registerOptionalUxIconsBridge(
        array $uxIconsConfig,
        string $cachePool,
        ContainerConfigurator $container,
        ContainerBuilder $builder,
    ): void {
        if (!$this->resolveStaticBool($uxIconsConfig['enabled'] ?? null, 'ux_icons.enabled', true)) {
            return;
        }

        if (!interface_exists(\Symfony\UX\Icons\IconRendererInterface::class)) {
            return;
        }

        if (!$this->isBundleActive($builder, 'UXIconsBundle')) {
            return;
        }

        $iconDir = is_string($uxIconsConfig['icon_dir'] ?? null) && trim($uxIconsConfig['icon_dir']) !== ''
            ? trim($uxIconsConfig['icon_dir'])
            : '%kernel.project_dir%/assets/icons';
        $iconifySearch = $this->resolveBoolOrPlaceholder($uxIconsConfig['iconify_search'] ?? null, true);
        // When allow_lock is omitted (null), enable automatically in dev (%kernel.debug%) and disable in prod.
        // Preserve bool values and container/env placeholders (e.g. %env(bool:...)%).
        $rawAllowLock = $uxIconsConfig['allow_lock'] ?? null;
        $allowLock = is_bool($rawAllowLock) || (is_string($rawAllowLock) && trim($rawAllowLock) !== '')
            ? $rawAllowLock
            : '%kernel.debug%';
        $rawPrefixes = is_array($uxIconsConfig['iconify_prefixes'] ?? null) ? $uxIconsConfig['iconify_prefixes'] : ['lucide', 'tabler', 'heroicons', 'bi'];
        // Preserve raw case so %env(...)% / %parameter% placeholders survive compile-time resolution; UxIconProvider lowercases at runtime.
        $prefixes = $this->normalizeStringList($rawPrefixes);

        $container->services()
            ->set(UxIconProvider::class)
                ->autowire()
                ->args([
                    '$iconDir' => $iconDir,
                    '$httpClient' => service('http_client')->nullOnInvalid(),
                    '$cache' => service($cachePool)->nullOnInvalid(),
                    '$remoteSearchEnabled' => $iconifySearch,
                    '$remotePrefixes' => $prefixes,
                    '$allowLock' => $allowLock,
                ])
                ->tag('kernel.reset', ['method' => 'reset'])
            ->alias(IconProviderInterface::class, UxIconProvider::class);

        if (interface_exists(\Symfony\UX\Icons\IconFinderInterface::class)) {
            $container->services()
                ->set(MenuIconFinder::class)
                    ->autowire()
                    ->arg('$iconDir', $iconDir)
                    ->tag('ux_icons.finder');
        }
    }

    private function registerOptionalConsoleCommands(ContainerConfigurator $container): void
    {
        if (!class_exists(\Symfony\Component\Console\Command\Command::class)) {
            return;
        }

        $container->services()
            ->set(DoctorCommand::class)
                ->autowire()
                ->args([
                    '$skin' => '%liveux_menu_builder.skin%',
                    '$maxDepth' => '%liveux_menu_builder.max_depth%',
                    '$editorRole' => '%liveux_menu_builder.security.editor_role%',
                    '$iconProvider' => service(IconProviderInterface::class)->nullOnInvalid(),
                    '$fileManagerBridge' => service(FileManagerBridge::class)->nullOnInvalid(),
                ])
                ->tag('console.command');

        $container->services()
            ->set(ExportMenuCommand::class)
                ->autowire()
                ->tag('console.command');

        $container->services()
            ->set(ImportMenuCommand::class)
                ->autowire()
                ->arg('$configuredMaxDepth', '%liveux_menu_builder.max_depth%')
                ->tag('console.command');

        $container->services()
            ->set(ClearMenuCacheCommand::class)
                ->autowire()
                ->tag('console.command');

        $container->services()
            ->set(CheckBrokenLinksCommand::class)
                ->autowire()
                ->tag('console.command');
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $this->prependAssetMapper($builder);
        $this->prependTwig($builder);
    }

    /**
     * @param array<mixed, mixed> $storageConfig
     */
    private function configureStorage(
        array $storageConfig,
        ContainerConfigurator $container,
        ContainerBuilder $builder,
    ): void {
        $driver = is_string($storageConfig['driver'] ?? null) ? $storageConfig['driver'] : 'doctrine_dbal';

        if ($driver === 'memory') {
            $container->services()
                ->set(InMemoryMenuStorage::class)->autowire()
                ->alias(MenuStorageInterface::class, InMemoryMenuStorage::class);

            return;
        }

        $jsonDir = is_string($storageConfig['json_dir'] ?? null) && trim($storageConfig['json_dir']) !== ''
            ? trim($storageConfig['json_dir'])
            : '%kernel.project_dir%/var/menu-builder';

        if ($driver === 'json' || !class_exists(Connection::class) || !$this->isBundleActive($builder, 'DoctrineBundle')) {
            $container->services()
                ->set(JsonFileMenuStorage::class)
                    ->autowire()
                    ->arg('$storageDir', $jsonDir)
                ->alias(MenuStorageInterface::class, JsonFileMenuStorage::class);

            return;
        }

        $connectionName = is_string($storageConfig['connection'] ?? null) && trim($storageConfig['connection']) !== ''
            ? trim($storageConfig['connection'])
            : 'default';
        $connectionService = $connectionName === 'default'
            ? Connection::class
            : 'doctrine.dbal.' . $connectionName . '_connection';
        $tablePrefix = is_string($storageConfig['table_prefix'] ?? null) ? $storageConfig['table_prefix'] : 'liveux_mb_';

        $container->services()
            ->set(DoctrineDbalMenuStorage::class)
                ->autowire()
                ->args([
                    '$connection' => service($connectionService),
                    '$tablePrefix' => $tablePrefix,
                    '$autoCreateTables' => $this->resolveBoolOrPlaceholder($storageConfig['auto_create_tables'] ?? null, true),
                ])
                ->tag('kernel.reset', ['method' => 'reset'])
            ->alias(MenuStorageInterface::class, DoctrineDbalMenuStorage::class);
    }

    private function prependAssetMapper(ContainerBuilder $builder): void
    {
        if (!interface_exists(AssetMapperInterface::class)) {
            return;
        }

        $hasAssetMapperExtension = $builder->hasExtension('asset_mapper');
        $hasLegacyFrameworkAssetMapper = false;
        if (!$hasAssetMapperExtension && $builder->hasExtension('framework')) {
            $bundlesMetadata = $builder->hasParameter('kernel.bundles_metadata')
                ? $builder->getParameter('kernel.bundles_metadata')
                : [];
            $frameworkPath = is_array($bundlesMetadata) && is_array($bundlesMetadata['FrameworkBundle'] ?? null)
                ? ($bundlesMetadata['FrameworkBundle']['path'] ?? null)
                : null;
            $hasLegacyFrameworkAssetMapper = is_string($frameworkPath)
                && is_file($frameworkPath . '/Resources/config/asset_mapper.php');
        }

        if (!$hasAssetMapperExtension && !$hasLegacyFrameworkAssetMapper) {
            return;
        }

        $assetsPath = $this->getPath() . '/assets';
        if (!is_dir($assetsPath)) {
            return;
        }

        $paths = [];
        foreach (['controllers', 'styles', 'images'] as $subDir) {
            $candidate = $assetsPath . '/' . $subDir;
            if (is_dir($candidate)) {
                $paths[$candidate] = '@liveux/menu-builder-bundle/' . $subDir;
            }
        }

        if ($paths !== []) {
            if ($hasAssetMapperExtension) {
                $builder->prependExtensionConfig('asset_mapper', [
                    'paths' => $paths,
                ]);
            } else {
                $builder->prependExtensionConfig('framework', [
                    'asset_mapper' => [
                        'paths' => $paths,
                    ],
                ]);
            }
        }
    }

    private function prependTwig(ContainerBuilder $builder): void
    {
        if (!$builder->hasExtension('twig')) {
            return;
        }

        $templatesPath = $this->getPath() . '/templates';
        if (!is_dir($templatesPath)) {
            return;
        }

        $builder->prependExtensionConfig('twig', [
            'paths' => [
                $templatesPath => 'LiveUXMenuBuilder',
            ],
            'form_themes' => [
                '@LiveUXMenuBuilder/form/menu_builder_widget.html.twig',
            ],
        ]);
    }

    /**
     * @param array<mixed, mixed> $fileManagerConfig
     */
    private function registerOptionalFileManagerBridge(
        array $fileManagerConfig,
        ContainerConfigurator $container,
        ContainerBuilder $builder,
    ): void {
        if (!$this->resolveStaticBool($fileManagerConfig['enabled'] ?? null, 'file_manager.enabled', true)) {
            return;
        }

        if (!$this->isBundleActive($builder, 'FileManagerBundle')) {
            return;
        }

        if (!interface_exists(ConfigProviderInterface::class) && !class_exists(FileManagerAuthorizer::class)) {
            return;
        }

        $profile = is_string($fileManagerConfig['profile'] ?? null) && trim($fileManagerConfig['profile']) !== ''
            ? trim($fileManagerConfig['profile'])
            : 'default';

        $services = $container->services();
        $services->set(FileManagerBridge::class)
            ->autowire()
            ->args([
                '$defaultProfile' => $profile,
                '$configProvider' => service(ConfigProviderInterface::class)->nullOnInvalid(),
                '$authorizer' => service(FileManagerAuthorizer::class)->nullOnInvalid(),
            ]);

        $services->get(Twig\Components\MenuBuilderComponent::class)
            ->arg('$fileManagerBridge', service(FileManagerBridge::class));

        if (interface_exists(AssetUsageCheckerInterface::class)) {
            $services->set(MenuBuilderAssetUsageChecker::class)
                ->autowire()
                ->arg('$extraFields', '%liveux_menu_builder.extra_fields%')
                ->arg('$menuManager', service(MenuManager::class))
                ->tag('liveux_file_manager.usage_checker')
                ->tag('kernel.reset', ['method' => 'reset']);
        }
    }

    private function resolveIntOrPlaceholder(mixed $raw, int $default): int|string
    {
        if (is_int($raw)) {
            return $raw;
        }

        if (is_string($raw) && trim($raw) !== '') {
            return $raw;
        }

        return $default;
    }

    private function resolveBoolOrPlaceholder(mixed $raw, bool $default): bool|string
    {
        if (is_bool($raw)) {
            return $raw;
        }

        if (is_string($raw) && trim($raw) !== '') {
            return $raw;
        }

        return $default;
    }

    private function resolveStaticBool(mixed $raw, string $optionPath, bool $default): bool
    {
        if ($raw === null) {
            return $default;
        }
        if (!is_bool($raw)) {
            throw new InvalidConfigurationException(sprintf('Option "liveux_menu_builder.%s" must be a static boolean; runtime %%env(...)%% placeholders are not supported for compile-time service registration.', $optionPath));
        }

        return $raw;
    }
}
