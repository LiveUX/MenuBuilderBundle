<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Bridge\KnpMenu;

use Knp\Menu\ItemInterface;
use Knp\Menu\Provider\MenuProviderInterface;
use LiveUX\MenuBuilderBundle\Exception\InvalidMenuTreeException;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class LiveUXKnpMenuProvider implements MenuProviderInterface
{
    public function __construct(
        private KnpMenuFactoryBridge $bridge,
        private MenuManager $menuManager,
        private ?RequestStack $requestStack = null,
        private string $prefix = 'liveux:',
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function has(string $name, array $options = []): bool
    {
        $code = $this->extractCode($name);
        if ($code === null) {
            return false;
        }

        try {
            $locale = $this->resolveLocale($options);

            return $this->menuManager->hasMenu($code, $locale);
        } catch (InvalidMenuTreeException|\InvalidArgumentException) {
            return false;
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    public function get(string $name, array $options = []): ItemInterface
    {
        $code = $this->extractCode($name);
        if ($code === null) {
            throw new \InvalidArgumentException(sprintf('The menu "%s" is not defined in LiveUX MenuBuilderBundle.', $name));
        }

        $locale = $this->resolveLocale($options);
        if (!$this->safeHasMenu($code, $locale)) {
            throw new \InvalidArgumentException(sprintf('The menu "%s" is not defined in LiveUX MenuBuilderBundle.', $name));
        }

        $rootOptions = [];
        if (isset($options['root_options']) && is_array($options['root_options'])) {
            foreach ($options['root_options'] as $k => $v) {
                if (is_string($k)) {
                    $rootOptions[$k] = $v;
                }
            }
        }

        return $this->bridge->createMenu($code, $locale, $rootOptions, false);
    }

    private function safeHasMenu(string $code, ?string $locale): bool
    {
        try {
            return $this->menuManager->hasMenu($code, $locale);
        } catch (InvalidMenuTreeException|\InvalidArgumentException) {
            return false;
        }
    }

    private function extractCode(string $name): ?string
    {
        if ($this->prefix !== '') {
            if (!str_starts_with($name, $this->prefix)) {
                return null;
            }
            $code = substr($name, strlen($this->prefix));
        } else {
            $code = $name;
        }

        if (
            preg_match('/^[a-zA-Z0-9_\-]{1,120}\z/', $code) !== 1
            || preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])\z/i', $code) === 1
        ) {
            return null;
        }

        return $code;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolveLocale(array $options): ?string
    {
        if (array_key_exists('locale', $options)) {
            if ($options['locale'] === null) {
                return null;
            }
            if (!is_string($options['locale'])) {
                throw new \InvalidArgumentException('Menu locale option must be a string or null.');
            }
            $explicit = trim($options['locale']);
            if ($explicit === '') {
                return null;
            }
            if (preg_match('/^[a-zA-Z0-9_\-]{1,16}\z/', $explicit) !== 1) {
                throw new \InvalidArgumentException(sprintf('Invalid menu locale "%s".', $explicit));
            }

            return $explicit;
        }

        $raw = $this->requestStack?->getCurrentRequest()?->getLocale();
        if ($raw === null || $raw === '' || preg_match('/^[a-zA-Z0-9_\-]{1,16}\z/', $raw) !== 1) {
            return null;
        }

        return $raw;
    }
}
