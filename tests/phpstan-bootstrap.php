<?php

declare(strict_types=1);

// Minimal interface/value-object stubs ONLY loaded in standalone CI when optional bridges are absent.

namespace LiveUX\FileManagerBundle\Config {
    if (!class_exists(ProfileConfig::class)) {
        final readonly class ProfileConfig
        {
            /**
             * @param list<string>         $volumes
             * @param list<string>         $excludePatterns
             * @param list<string>         $uploadAllow
             * @param list<string>         $uploadDeny
             * @param array<string, mixed> $driverOptions
             * @param array<string, mixed> $chunkUpload
             * @param array<string, mixed> $naming
             * @param array<string, mixed> $imageOptimization
             * @param array<string, mixed> $thumbnail
             * @param array<string, mixed> $trash
             * @param array<string, mixed> $zip
             * @param array<string, mixed> $ui
             * @param array<string, mixed> $permissions
             * @param array<string, mixed> $security
             * @param array<string, mixed> $cache
             * @param array<string, mixed> $metadata
             */
            public function __construct(
                public string $name = 'default',
                public string $basePath = '/uploads',
                public string $theme = 'light',
                public ?string $locale = null,
                public array $volumes = [],
                public string $driver = 'LocalFileSystem',
                public string $path = '/tmp',
                public ?string $urlPrefix = '/uploads',
                public bool $private = false,
                public array $driverOptions = [],
                public bool $ignoreDotFiles = true,
                public array $excludePatterns = [],
                public string $sortBy = 'name',
                public string $sortDirection = 'asc',
                public bool $foldersFirst = true,
                public ?string $uploadSubfolder = null,
                public array $uploadAllow = [],
                public array $uploadDeny = [],
                public string $uploadMaxSize = '10M',
                public string $overwritePolicy = 'rename',
                public array $chunkUpload = [],
                public array $naming = [],
                public array $imageOptimization = [],
                public array $thumbnail = [],
                public array $trash = [],
                public array $zip = [],
                public array $ui = [],
                public array $permissions = [],
                public array $security = [],
                public array $cache = [],
                public array $metadata = [],
            ) {
            }
        }
    }

    if (!class_exists(VolumeConfig::class)) {
        final readonly class VolumeConfig
        {
            /** @param array<string, mixed> $driverOptions */
            public function __construct(
                public string $name = 'default',
                public string $label = 'Default',
                public string $group = 'local',
                public string $driver = 'LocalFileSystem',
                public ?string $path = '/tmp',
                public ?string $urlPrefix = null,
                public bool $private = false,
                public array $driverOptions = [],
            ) {
            }
        }
    }

    if (!interface_exists(ConfigProviderInterface::class)) {
        interface ConfigProviderInterface
        {
            public function hasProfile(string $name): bool;

            public function getProfile(string $name): ProfileConfig;

            /** @return list<string> */
            public function getProfileNames(): array;

            public function hasVolume(string $name): bool;

            public function getVolume(string $name): VolumeConfig;

            /** @return array<string, VolumeConfig> */
            public function getVolumes(): array;
        }
    }
}

namespace LiveUX\FileManagerBundle\Security {
    if (!class_exists(FileManagerPermissions::class)) {
        final class FileManagerPermissions
        {
            public const string VIEW = 'FILE_MANAGER_VIEW';
        }
    }

    if (!class_exists(FileManagerAuthorizer::class)) {
        final class FileManagerAuthorizer
        {
            public function isGranted(
                \LiveUX\FileManagerBundle\Config\ProfileConfig $profile,
                string $attribute,
                string $path = '',
                ?string $volumeName = null,
                ?string $targetPath = null,
            ): bool {
                if (($profile->security['voter_enabled'] ?? true) === true) {
                    return false;
                }

                if ($attribute === FileManagerPermissions::VIEW) {
                    return ($profile->permissions['view'] ?? false) === true;
                }

                return false;
            }
        }
    }
}

namespace LiveUX\FileManagerBundle\Usage {
    if (!class_exists(AssetUsageReference::class)) {
        final readonly class AssetUsageReference
        {
            public function __construct(
                public string $label,
                public ?string $type = null,
                public ?string $editUrl = null,
                public ?string $entityId = null,
            ) {
            }
        }
    }

    if (!interface_exists(AssetUsageCheckerInterface::class)) {
        interface AssetUsageCheckerInterface
        {
            /**
             * @return list<AssetUsageReference>
             */
            public function findUsages(
                \LiveUX\FileManagerBundle\Config\ProfileConfig $profile,
                \LiveUX\FileManagerBundle\Config\VolumeConfig $volume,
                string $path,
                bool $isFolder = false,
            ): array;
        }
    }
}

namespace Symfony\UX\Icons {
    if (!interface_exists(IconFinderInterface::class)) {
        interface IconFinderInterface
        {
            /**
             * @return iterable<string>
             */
            public function icons(): iterable;
        }
    }
}
