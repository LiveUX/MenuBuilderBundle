<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Form;

use LiveUX\MenuBuilderBundle\Exception\InvalidMenuTreeException;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class MenuBuilderType extends AbstractType
{
    private const int MAX_FORM_JSON_BYTES = 524288; // 512 KB

    public function __construct(
        private readonly TreeSerializer $serializer = new TreeSerializer(),
        private readonly TreeValidator $validator = new TreeValidator(),
        private readonly string $defaultSkin = 'modern',
        private readonly int $defaultMaxDepth = 4,
        private readonly ?MenuSecurityChecker $securityChecker = null,
    ) {
    }

    public function getParent(): string
    {
        return HiddenType::class;
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $rawDepth = is_int($options['max_depth'] ?? null) ? $options['max_depth'] : $this->defaultMaxDepth;
        $maxDepth = min(10, max(1, $rawDepth));
        $returnType = is_string($options['return_type'] ?? null) ? $options['return_type'] : 'json';

        $builder->addModelTransformer(new CallbackTransformer(
            fn (mixed $modelData): string => $this->transformModelToJson($modelData),
            fn (mixed $submittedValue): mixed => $this->transformSubmittedToModel($submittedValue, $maxDepth, $returnType),
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'menu_code' => 'main',
            'menu_locale' => null,
            'max_depth' => $this->defaultMaxDepth,
            'skin' => $this->defaultSkin,
            'return_type' => 'json',
        ]);
        $resolver->setAllowedTypes('menu_code', 'string');
        $resolver->setAllowedTypes('menu_locale', ['null', 'string']);
        $resolver->setAllowedTypes('max_depth', 'int');
        $resolver->setAllowedTypes('skin', 'string');
        $resolver->setAllowedValues('return_type', ['json', 'array', 'nodes']);
        $resolver->setNormalizer('disabled', function (Options $options, bool $value): bool {
            if ($value) {
                return true;
            }

            return $this->securityChecker !== null && !$this->securityChecker->canEdit();
        });
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $rawDepth = is_int($options['max_depth'] ?? null) ? $options['max_depth'] : $this->defaultMaxDepth;
        $view->vars['menu_code'] = $options['menu_code'];
        $view->vars['menu_locale'] = $options['menu_locale'];
        $view->vars['max_depth'] = min(10, max(1, $rawDepth));
        $view->vars['skin'] = $options['skin'];
    }

    public function getBlockPrefix(): string
    {
        return 'liveux_menu_builder';
    }

    private function transformModelToJson(mixed $modelData): string
    {
        if ($modelData === null || $modelData === '') {
            return '[]';
        }

        if (is_string($modelData)) {
            return $modelData;
        }

        if (is_array($modelData)) {
            $items = array_values($modelData);
            try {
                // Keep MenuItemNode instances intact so jsonSerialize() preserves empty/numeric-key maps as JSON objects.
                return json_encode($items, \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new TransformationFailedException('Unable to encode menu data to JSON.', 0, $e);
            }
        }

        throw new TransformationFailedException('Expected string, array, or null for MenuBuilderType.');
    }

    private function transformSubmittedToModel(mixed $submittedValue, int $maxDepth, string $returnType): mixed
    {
        if ($submittedValue === null || $submittedValue === '') {
            return $returnType === 'json' ? '[]' : [];
        }

        if (!is_string($submittedValue) || strlen($submittedValue) > self::MAX_FORM_JSON_BYTES) {
            throw new TransformationFailedException('Submitted menu JSON is invalid or exceeds maximum size.');
        }

        $decoded = json_decode($submittedValue, true, 32);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            throw new TransformationFailedException('Malformed menu JSON.');
        }

        try {
            $nodes = $this->serializer->denormalizeItems($decoded);
            $this->validator->validate($nodes, $maxDepth);
            $this->validateExpressionsRecursively($nodes);
        } catch (InvalidMenuTreeException $e) {
            throw new TransformationFailedException($e->getMessage(), 0, $e, '{{ reason }}', ['{{ reason }}' => $e->getMessage()]);
        }

        if ($returnType === 'nodes') {
            return $nodes;
        }

        if ($returnType === 'array') {
            return $this->serializer->normalizeItems($nodes);
        }

        try {
            return json_encode($nodes, \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new TransformationFailedException('Unable to serialize validated menu JSON.', 0, $e);
        }
    }

    /**
     * @param list<MenuItemNode> $nodes
     */
    private function validateExpressionsRecursively(array $nodes): void
    {
        if ($this->securityChecker === null || !$this->securityChecker->isExpressionLanguageAvailable()) {
            return;
        }

        foreach ($nodes as $node) {
            if ($node->visibilityExpression !== null && $node->visibilityExpression !== '') {
                $this->securityChecker->validateVisibilityExpression($node->visibilityExpression);
            }
            if ($node->children !== []) {
                $this->validateExpressionsRecursively($node->children);
            }
        }
    }
}
