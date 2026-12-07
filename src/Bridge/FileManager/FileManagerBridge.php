<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Bridge\FileManager;

use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Optional runtime bridge between MenuBuilderBundle and liveux/file-manager-bundle.
 * Exposes the dialog route and resolves a viewable FileManager profile without hard coupling.
 */
final readonly class FileManagerBridge
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private string $defaultProfile = 'default',
        private ?ConfigProviderInterface $configProvider = null,
        private ?FileManagerAuthorizer $authorizer = null,
    ) {
    }

    public function getDefaultProfile(): string
    {
        return $this->defaultProfile !== '' ? $this->defaultProfile : 'default';
    }

    public function getDialogUrl(): string
    {
        try {
            return $this->urlGenerator->generate('liveux_file_manager_dialog');
        } catch (\Throwable) {
            return '';
        }
    }

    public function resolveAuthorizedProfile(?string $preferredProfile = null): ?string
    {
        if ($this->getDialogUrl() === '') {
            return null;
        }

        $candidate = ($preferredProfile !== null && trim($preferredProfile) !== '')
            ? trim($preferredProfile)
            : $this->getDefaultProfile();

        if ($this->configProvider === null) {
            return $candidate;
        }

        if ($this->configProvider->hasProfile($candidate)) {
            if ($this->canViewProfile($this->configProvider->getProfile($candidate))) {
                return $candidate;
            }
        }

        foreach ($this->configProvider->getProfileNames() as $name) {
            if ($name === $candidate || !$this->configProvider->hasProfile($name)) {
                continue;
            }
            if ($this->canViewProfile($this->configProvider->getProfile($name))) {
                return $name;
            }
        }

        return null;
    }

    public function isAvailable(?string $preferredProfile = null): bool
    {
        return $this->resolveAuthorizedProfile($preferredProfile) !== null;
    }

    private function canViewProfile(ProfileConfig $profile): bool
    {
        if ($this->authorizer === null) {
            return true;
        }

        $volumes = $profile->volumes !== [] ? $profile->volumes : [$profile->name];
        foreach ($volumes as $volumeName) {
            if ($this->authorizer->isGranted($profile, FileManagerPermissions::VIEW, '', $volumeName)) {
                return true;
            }
        }

        return false;
    }
}
