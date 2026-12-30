<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use LiveUX\MenuBuilderBundle\Contract\IconProviderInterface;
use LiveUX\MenuBuilderBundle\Controller\MenuBuilderApiController;
use LiveUX\MenuBuilderBundle\Form\MenuBuilderType;
use LiveUX\MenuBuilderBundle\Security\MenuExpressionEvaluator;
use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Source\MenuSourceRegistry;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use LiveUX\MenuBuilderBundle\Twig\Components\MenuBuilderComponent;
use LiveUX\MenuBuilderBundle\Twig\MenuBuilderExtension;
use LiveUX\MenuBuilderBundle\Url\ChainUrlResolver;
use LiveUX\MenuBuilderBundle\Url\RouteUrlResolver;
use LiveUX\MenuBuilderBundle\Url\SourceEntityUrlResolver;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()
        ->defaults()
            ->autowire()
            ->autoconfigure();

    $services->set(TreeValidator::class)
        ->arg('$extraFields', '%liveux_menu_builder.extra_fields%');
    $services->set(TreeSerializer::class);

    $services->set(MenuSourceRegistry::class)
        ->arg('$sources', tagged_iterator('liveux_menu_builder.source'));

    $services->set(SourceEntityUrlResolver::class)
        ->tag('liveux_menu_builder.url_resolver', ['priority' => 30])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(RouteUrlResolver::class)
        ->arg('$router', service('router')->nullOnInvalid())
        ->tag('liveux_menu_builder.url_resolver', ['priority' => 10])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(ChainUrlResolver::class)
        ->arg('$resolvers', tagged_iterator('liveux_menu_builder.url_resolver'));

    $services->set(MenuExpressionEvaluator::class)
        ->arg('$authorizationChecker', service('security.authorization_checker')->nullOnInvalid())
        ->arg('$tokenStorage', service('security.token_storage')->nullOnInvalid())
        ->arg('$requestStack', service('request_stack')->nullOnInvalid())
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(MenuSecurityChecker::class)
        ->arg('$authorizationChecker', service('security.authorization_checker')->nullOnInvalid())
        ->arg('$editorRole', '%liveux_menu_builder.security.editor_role%')
        ->arg('$tokenStorage', service('security.token_storage')->nullOnInvalid())
        ->arg('$expressionEvaluator', service(MenuExpressionEvaluator::class));

    $services->set(MenuManager::class)
        ->arg('$eventDispatcher', service('event_dispatcher')->nullOnInvalid())
        ->arg('$profilerRecorder', null)
        ->arg('$sourceRegistry', service(MenuSourceRegistry::class))
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(MenuBuilderApiController::class)
        ->arg('$csrfTokenManager', service('security.csrf.token_manager')->nullOnInvalid())
        ->arg('$configuredMaxDepth', '%liveux_menu_builder.max_depth%')
        ->arg('$iconProvider', service(IconProviderInterface::class)->nullOnInvalid())
        ->arg('$allowMenuManagement', '%liveux_menu_builder.allow_menu_management%')
        ->tag('controller.service_arguments');

    $services->set(MenuBuilderExtension::class)
        ->arg('$iconProvider', service(IconProviderInterface::class)->nullOnInvalid())
        ->arg('$customTemplates', '%liveux_menu_builder.templates%')
        ->arg('$allowedTemplates', '%liveux_menu_builder.allowed_templates%')
        ->tag('twig.extension')
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(MenuBuilderComponent::class)
        ->arg('$csrfTokenManager', service('security.csrf.token_manager')->nullOnInvalid())
        ->arg('$defaultSkin', '%liveux_menu_builder.skin%')
        ->arg('$defaultMaxDepth', '%liveux_menu_builder.max_depth%')
        ->arg('$extraFields', '%liveux_menu_builder.extra_fields%')
        ->arg('$customIcons', '%liveux_menu_builder.icons%')
        ->arg('$iconProvider', service(IconProviderInterface::class)->nullOnInvalid())
        ->arg('$configuredLocales', '%liveux_menu_builder.locales%')
        ->arg('$securityChecker', service(MenuSecurityChecker::class))
        ->arg('$defaultAllowMenuManagement', '%liveux_menu_builder.allow_menu_management%');

    $services->set(MenuBuilderType::class)
        ->arg('$defaultSkin', '%liveux_menu_builder.skin%')
        ->arg('$defaultMaxDepth', '%liveux_menu_builder.max_depth%')
        ->arg('$securityChecker', service(MenuSecurityChecker::class))
        ->tag('form.type');
};
