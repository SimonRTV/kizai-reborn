<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Layout guards for the issue cards of resources/js/pages/issues/Index.vue and their
 * resolution form (resources/js/components/issues/IssueResolutionForm.vue).
 *
 * Tailwind classes are re-sorted by the formatter, so assertions compare class sets
 * and parse attributes independently of their order.
 */
class IssueCardLayoutTest extends TestCase
{
    private const ISSUES_PAGE = 'pages/issues/Index.vue';

    private const RESOLUTION_FORM = 'components/issues/IssueResolutionForm.vue';

    private string $source = self::ISSUES_PAGE;

    public function test_issue_type_icons_keep_a_fixed_square_layout(): void
    {
        $icons = $this->elementsWithAttribute('div', 'data-test', 'issue-type-icon');

        $this->assertCount(1, $icons);
        $this->assertClassesContain($icons[0], ['flex', 'size-9', 'shrink-0', 'self-start', 'items-center', 'justify-center', 'rounded-lg']);
    }

    public function test_issue_resolution_selects_inset_their_chevrons_from_the_right_edge(): void
    {
        $this->source = self::RESOLUTION_FORM;
        $chevrons = $this->elementsWithAttribute('ChevronDown', 'data-test', 'issue-select-chevron');

        $this->assertCount(3, $chevrons);

        foreach ($chevrons as $chevron) {
            $this->assertClassesContain($chevron, ['pointer-events-none', 'absolute', 'right-3', 'top-1/2', '-translate-y-1/2']);
            $this->assertSame('true', $chevron['aria-hidden'] ?? null);
        }

        $selects = $this->elements('select');

        $this->assertCount(3, $selects);

        foreach ($selects as $select) {
            $this->assertClassesContain($select, ['block', 'w-full', 'appearance-none', 'rounded-md', 'pr-10', 'pl-3']);
        }

        $wrappers = array_values(array_filter(
            $this->elements('div'),
            fn (array $attributes): bool => $this->classes($attributes) === ['relative', 'self-start'],
        ));

        $this->assertCount(3, $wrappers);

        $forms = $this->elements('form');

        $this->assertCount(1, $forms);
        $this->assertClassesContain($forms[0], ['mt-5', 'grid', 'items-start', 'gap-4']);
    }

    public function test_the_resolution_form_keeps_its_state_instead_of_resetting_native_fields(): void
    {
        $this->assertStringContainsString('<IssueResolutionForm', $this->component());

        $this->source = self::RESOLUTION_FORM;

        foreach ($this->elements('select') as $select) {
            $this->assertArrayHasKey('v-model', $select);
            $this->assertArrayNotHasKey(':value', $select);
        }

        $this->assertSame('form.resolution_notes', $this->elements('textarea')[0]['v-model'] ?? null);
    }

    private function component(): string
    {
        $component = file_get_contents(dirname(__DIR__, 2).'/resources/js/'.$this->source);

        $this->assertIsString($component, 'The issues page component could not be read.');

        $template = strstr($component, '<template>');

        $this->assertIsString($template);

        return $template;
    }

    /**
     * @return list<array<string, string>>
     */
    private function elements(string $tag): array
    {
        preg_match_all('/<'.preg_quote($tag, '/').'\b((?:[^>"]|"[^"]*")*)>/u', $this->component(), $matches);

        return array_map(function (string $attributeSource): array {
            preg_match_all('/([:@#]?[\w.\-:\[\]]+)="([^"]*)"/', $attributeSource, $attributes, PREG_SET_ORDER);

            $attributesByName = [];

            foreach ($attributes as $attribute) {
                $attributesByName[$attribute[1]] = $attribute[2];
            }

            return $attributesByName;
        }, $matches[1]);
    }

    /**
     * @return list<array<string, string>>
     */
    private function elementsWithAttribute(string $tag, string $name, string $value): array
    {
        return array_values(array_filter(
            $this->elements($tag),
            fn (array $attributes): bool => ($attributes[$name] ?? null) === $value,
        ));
    }

    /**
     * @param  array<string, string>  $attributes
     * @return list<string>
     */
    private function classes(array $attributes): array
    {
        $classes = preg_split('/\s+/', trim($attributes['class'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        sort($classes);

        return $classes;
    }

    /**
     * @param  array<string, string>  $attributes
     * @param  list<string>  $expected
     */
    private function assertClassesContain(array $attributes, array $expected): void
    {
        $missing = array_values(array_diff($expected, $this->classes($attributes)));

        $this->assertSame([], $missing, 'Missing classes: '.implode(', ', $missing));
    }
}
