<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tests\Unit\Form;

use LiveUX\MenuBuilderBundle\Form\MenuBuilderType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Forms;

final class MenuBuilderTypeTest extends TestCase
{
    public function testArrayModelRoundTripAndValidSubmission(): void
    {
        $factory = Forms::createFormFactoryBuilder()->getFormFactory();
        $initial = [
            ['id' => 'h1', 'type' => 'custom', 'label' => 'Home', 'url' => '/'],
        ];

        $form = $factory->create(MenuBuilderType::class, $initial, [
            'return_type' => 'array',
            'max_depth' => 3,
        ]);

        self::assertStringContainsString('"label":"Home"', (string) $form->createView()->vars['value']);

        $form->submit(json_encode([
            ['id' => 'h1', 'type' => 'custom', 'label' => 'Updated Home', 'url' => '/home'],
        ], \JSON_THROW_ON_ERROR));

        self::assertTrue($form->isSynchronized());
        self::assertTrue($form->isValid());

        $data = $form->getData();
        self::assertIsArray($data);
        self::assertCount(1, $data);
        self::assertIsArray($data[0]);
        self::assertSame('Updated Home', $data[0]['label']);
    }

    public function testFormRejectsJavascriptXssAndDepthViolation(): void
    {
        $factory = Forms::createFormFactoryBuilder()->getFormFactory();
        $form = $factory->create(MenuBuilderType::class, null, [
            'return_type' => 'array',
            'max_depth' => 1,
        ]);

        $form->submit(json_encode([
            ['id' => 'xss', 'type' => 'custom', 'label' => 'Evil', 'url' => 'javascript:alert(1)'],
        ], \JSON_THROW_ON_ERROR));

        self::assertFalse($form->isSynchronized());
        self::assertFalse($form->isValid());
    }
}
