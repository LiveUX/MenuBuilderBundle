<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tests\Unit\Tree;

use LiveUX\MenuBuilderBundle\Exception\InvalidMenuTreeException;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use PHPUnit\Framework\TestCase;

final class TreeValidatorTest extends TestCase
{
    private TreeValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new TreeValidator();
    }

    public function testValidNestedTreePasses(): void
    {
        $tree = [
            new MenuItemNode(
                id: 'a',
                type: 'custom',
                label: 'Home',
                url: '/',
                children: [
                    new MenuItemNode(id: 'b', type: 'custom', label: 'Sub', url: '/sub'),
                ],
            ),
        ];

        $this->validator->validate($tree, 3);
        $this->addToAssertionCount(1);
    }

    public function testRejectsExceedingMaxDepth(): void
    {
        $tree = [
            new MenuItemNode(
                id: '1',
                type: 'custom',
                label: 'L1',
                url: '/',
                children: [
                    new MenuItemNode(
                        id: '2',
                        type: 'custom',
                        label: 'L2',
                        url: '/l2',
                        children: [
                            new MenuItemNode(id: '3', type: 'custom', label: 'L3', url: '/l3'),
                        ],
                    ),
                ],
            ),
        ];

        $this->expectException(InvalidMenuTreeException::class);
        $this->validator->validate($tree, 2);
    }

    public function testRejectsDuplicateIds(): void
    {
        $tree = [
            new MenuItemNode(id: 'dup', type: 'custom', label: 'One', url: '/one'),
            new MenuItemNode(id: 'dup', type: 'custom', label: 'Two', url: '/two'),
        ];

        $this->expectException(InvalidMenuTreeException::class);
        $this->validator->validate($tree, 4);
    }

    public function testRejectsUnsafeJavascriptScheme(): void
    {
        $tree = [
            new MenuItemNode(id: 'xss', type: 'custom', label: 'Evil', url: '  JaVaScRiPt:alert(1)'),
        ];

        $this->expectException(InvalidMenuTreeException::class);
        $this->validator->validate($tree, 4);
    }

    public function testRejectsHtmlEntityEncodedJavascriptScheme(): void
    {
        $tree = [
            new MenuItemNode(id: 'xss2', type: 'custom', label: 'Evil', url: '&#106;avascript:alert(1)'),
        ];

        $this->expectException(InvalidMenuTreeException::class);
        $this->validator->validate($tree, 4);
    }

    public function testRejectsDisallowedHtmlEventAttribute(): void
    {
        $tree = [
            new MenuItemNode(
                id: 'attr_xss',
                type: 'custom',
                label: 'Click',
                url: '/',
                attributes: ['onclick' => 'alert(1)'],
            ),
        ];

        $this->expectException(InvalidMenuTreeException::class);
        $this->validator->validate($tree, 4);
    }

    public function testAllowsSafeDataAndAriaAttributes(): void
    {
        $tree = [
            new MenuItemNode(
                id: 'attr_ok',
                type: 'custom',
                label: 'Safe',
                url: '/safe',
                attributes: ['data-track' => 'nav-home', 'aria-label' => 'Go home', 'title' => 'Home'],
            ),
        ];

        $this->validator->validate($tree, 4);
        $this->addToAssertionCount(1);
    }

    public function testRejectsOutOfRangeScheduleTimeAndTimezoneComponents(): void
    {
        foreach (['2026-06-01T12:00:60', '2026-06-01T24:00', '2026-06-01T12:00+24:00', '2026-06-01T12:00+01:60'] as $index => $date) {
            $exception = null;
            try {
                $this->validator->validate([
                    new MenuItemNode(id: 'scheduled' . $index, type: 'custom', label: 'Scheduled', url: '/', visibleFrom: $date),
                ]);
            } catch (InvalidMenuTreeException $caught) {
                $exception = $caught;
            }

            self::assertInstanceOf(InvalidMenuTreeException::class, $exception, sprintf('Expected invalid schedule value "%s" to fail validation.', $date));
        }
    }

    public function testRejectsExceedingMaxNodeCount(): void
    {
        $strictValidator = new TreeValidator(maxNodes: 2);
        $tree = [
            new MenuItemNode(id: 'n1', type: 'custom', label: '1', url: '/1'),
            new MenuItemNode(id: 'n2', type: 'custom', label: '2', url: '/2'),
            new MenuItemNode(id: 'n3', type: 'custom', label: '3', url: '/3'),
        ];

        $this->expectException(InvalidMenuTreeException::class);
        $strictValidator->validate($tree, 4);
    }

    public function testRejectsInvalidCssClassInjection(): void
    {
        $tree = [
            new MenuItemNode(id: 'css1', type: 'custom', label: 'Bad', url: '/', cssClass: '" onmouseover="alert(1)'),
        ];

        $this->expectException(InvalidMenuTreeException::class);
        $this->validator->validate($tree, 4);
    }

    public function testRejectsProtocolRelativeUrl(): void
    {
        $tree = [
            new MenuItemNode(id: 'pr1', type: 'custom', label: 'Phish', url: '//evil.example.com/login'),
        ];

        $this->expectException(InvalidMenuTreeException::class);
        $this->validator->validate($tree, 4);
    }

    public function testRejectsExoticNonAllowlistedScheme(): void
    {
        $tree = [
            new MenuItemNode(id: 'ex1', type: 'custom', label: 'Exotic', url: 'view-source:https://example.com'),
        ];

        $this->expectException(InvalidMenuTreeException::class);
        $this->validator->validate($tree, 4);
    }

    public function testAllowsRelativeQueryColonAndMailtoAndTel(): void
    {
        $tree = [
            new MenuItemNode(id: 'q1', type: 'custom', label: 'Filter', url: 'urunler?filtre=renk:siyah'),
            new MenuItemNode(id: 'm1', type: 'custom', label: 'Email', url: 'mailto:info@example.com'),
            new MenuItemNode(id: 't1', type: 'custom', label: 'Phone', url: 'tel:+902120000000'),
        ];

        $this->validator->validate($tree, 4);
        $this->addToAssertionCount(1);
    }

    public function testRejectsMalformedRoleName(): void
    {
        $tree = [
            new MenuItemNode(id: 'r1', type: 'custom', label: 'Admin', url: '/admin', roles: ['invalid role!']),
        ];

        $this->expectException(InvalidMenuTreeException::class);
        $this->validator->validate($tree, 4);
    }

    public function testAllowsValidIconsAndRejectsUnsafeIconInjection(): void
    {
        $valid = [
            new MenuItemNode(id: 'ic1', type: 'custom', label: 'Home', url: '/', icon: 'lucide:home'),
            new MenuItemNode(id: 'ic2', type: 'custom', label: 'Shop', url: '/shop', icon: 'bi bi-bag'),
        ];

        $this->validator->validate($valid, 4);
        $this->addToAssertionCount(1);

        $invalid = [
            new MenuItemNode(id: 'ic_bad', type: 'custom', label: 'Evil', url: '/', icon: 'lucide:home" onclick="alert(1)'),
        ];

        $this->expectException(InvalidMenuTreeException::class);
        $this->validator->validate($invalid, 4);
    }
}
