<?php

declare(strict_types=1);

use LiveUX\MenuBuilderBundle\Controller\MenuBuilderApiController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routes): void {
    $routes->add('liveux_menu_builder_source_subtree', '/sources/{source}/subtree/{entityId}')
        ->controller([MenuBuilderApiController::class, 'resolveSubtree'])
        ->requirements([
            'source' => '[a-zA-Z0-9_-]{1,64}',
            'entityId' => '(?!\s*[.]{1,2}\s*\z)[^\x00-\x1F\x7F/\\\\]{1,128}',
        ])
        ->utf8()
        ->methods(['GET']);

    $routes->add('liveux_menu_builder_source_dynamic', '/sources/{source}/dynamic')
        ->controller([MenuBuilderApiController::class, 'resolveDynamic'])
        ->requirements(['source' => '[a-zA-Z0-9_-]{1,64}'])
        ->methods(['GET']);

    $routes->add('liveux_menu_builder_source_search', '/sources/{source}')
        ->controller([MenuBuilderApiController::class, 'searchSource'])
        ->requirements(['source' => '[a-zA-Z0-9_-]{1,64}'])
        ->methods(['GET']);

    $routes->add('liveux_menu_builder_save', '/save')
        ->controller([MenuBuilderApiController::class, 'save'])
        ->methods(['POST']);

    $routes->add('liveux_menu_builder_clone', '/clone')
        ->controller([MenuBuilderApiController::class, 'cloneMenu'])
        ->methods(['POST']);

    $routes->add('liveux_menu_builder_create', '/menu/create')
        ->controller([MenuBuilderApiController::class, 'createMenu'])
        ->methods(['POST']);

    $routes->add('liveux_menu_builder_update', '/menu/update')
        ->controller([MenuBuilderApiController::class, 'updateMenu'])
        ->methods(['POST']);

    $routes->add('liveux_menu_builder_delete', '/menu/delete')
        ->controller([MenuBuilderApiController::class, 'deleteMenu'])
        ->methods(['POST']);

    $routes->add('liveux_menu_builder_load', '/menu/{code}')
        ->controller([MenuBuilderApiController::class, 'loadMenu'])
        ->requirements(['code' => '[a-zA-Z0-9_-]{1,120}'])
        ->methods(['GET']);

    $routes->add('liveux_menu_builder_revisions', '/revisions/{code}')
        ->controller([MenuBuilderApiController::class, 'revisions'])
        ->requirements(['code' => '[a-zA-Z0-9_-]{1,120}'])
        ->methods(['GET']);

    $routes->add('liveux_menu_builder_icons_search', '/icons')
        ->controller([MenuBuilderApiController::class, 'searchIcons'])
        ->methods(['GET']);

    $routes->add('liveux_menu_builder_icons_preview', '/icons/preview')
        ->controller([MenuBuilderApiController::class, 'previewIcon'])
        ->methods(['GET']);

    $routes->add('liveux_menu_builder_icons_lock', '/icons/lock')
        ->controller([MenuBuilderApiController::class, 'lockIcon'])
        ->methods(['POST']);
};
