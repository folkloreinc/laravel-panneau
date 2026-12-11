<?php

namespace Panneau\Tests\Unit\Layout;

use Panneau\Layout\Column;
use Panneau\Layout\Component;
use Panneau\Layout\Field;
use Panneau\Layout\Publication;
use Panneau\Layout\Row;
use Panneau\Layout\Section;
use Panneau\Layout\Sidebar;
use Panneau\Layout\Tab;
use Panneau\Layout\Tabs;
use Panneau\Layout\Text;
use PHPUnit\Framework\TestCase;

class LayoutTest extends TestCase
{
    public function test_nodes(): void
    {
        $node = Tabs::make([
            Tab::make('Content', [
                Row::make([Field::make('title')->width(8), Column::make([Field::make('status')])->width(4)]),
                Text::make('Help text')->visibleWhen(['field' => 'status', 'equals' => 'draft']),
                Component::make('preview', ['size' => 'small']),
            ]),
            Tab::make('Empty'),
        ]);

        $this->assertSame([
            'type' => 'tabs',
            'children' => [
                ['type' => 'tab', 'label' => 'Content', 'children' => [
                    ['type' => 'row', 'children' => [
                        ['type' => 'field', 'name' => 'title', 'width' => 8],
                        ['type' => 'column', 'width' => 4, 'children' => [['type' => 'field', 'name' => 'status']]],
                    ]],
                    ['type' => 'text', 'text' => 'Help text', 'visibleWhen' => ['field' => 'status', 'equals' => 'draft']],
                    ['type' => 'component', 'component' => 'preview', 'props' => ['size' => 'small']],
                ]],
                ['type' => 'tab', 'label' => 'Empty', 'children' => []],
            ],
        ], $node->toDefinition());
        $this->assertSame(['title', 'status'], $node->fieldNames());
    }

    public function test_sections_and_sidebars(): void
    {
        $this->assertSame(
            ['type' => 'section', 'label' => 'SEO', 'description' => 'Sharing', 'collapsible' => true, 'collapsed' => true, 'children' => []],
            Section::make('SEO')->description('Sharing')->collapsible(collapsed: true)->toDefinition(),
        );
        $this->assertSame(['type' => 'sidebar', 'children' => [['type' => 'field', 'name' => 'a']]], Sidebar::make([Field::make('a')])->toDefinition());
        $this->assertSame(['type' => 'sidebar', 'label' => 'Files', 'children' => []], Sidebar::make()->label('Files')->toDefinition());
        $this->assertSame(12, Field::make('a')->width(20)->toDefinition()['width']);
    }

    public function test_named_sidebar_panels(): void
    {
        $this->assertSame(['type' => 'sidebar', 'panel' => 'save', 'children' => []], Sidebar::panel('save')->toDefinition());

        $publication = Sidebar::panel('publication', 'Publication', [Field::make('published'), Field::make('publishedAt')])
            ->props(['publishedAt' => 'publishedAt'])
            ->visibleWhen(['field' => 'type', 'equals' => 'page']);
        $this->assertSame([
            'type' => 'sidebar',
            'panel' => 'publication',
            'label' => 'Publication',
            'props' => ['publishedAt' => 'publishedAt'],
            'visibleWhen' => ['field' => 'type', 'equals' => 'page'],
            'children' => [['type' => 'field', 'name' => 'published'], ['type' => 'field', 'name' => 'publishedAt']],
        ], $publication->toDefinition());
        $this->assertSame(['published', 'publishedAt'], $publication->fieldNames());
    }

    public function test_collapsed_and_collapsible_sidebar_panels(): void
    {
        // Collapsible and expanded by default: neither is sent.
        $this->assertSame(
            ['type' => 'sidebar', 'panel' => 'usages', 'label' => 'Used in', 'children' => []],
            Sidebar::panel('usages', 'Used in')->collapsible()->collapsed(false)->toDefinition(),
        );
        $this->assertSame(
            ['type' => 'sidebar', 'panel' => 'usages', 'label' => 'Used in', 'collapsed' => true, 'children' => []],
            Sidebar::panel('usages', 'Used in')->collapsed()->toDefinition(),
        );
        $this->assertSame(
            ['type' => 'sidebar', 'label' => 'Files', 'collapsible' => false, 'children' => []],
            Sidebar::make()->label('Files')->collapsible(false)->toDefinition(),
        );

        // The last call wins: a collapsed panel is collapsible, and one that isn't starts expanded.
        $this->assertSame(
            ['type' => 'sidebar', 'label' => 'Files', 'collapsed' => true, 'children' => []],
            Sidebar::make()->label('Files')->collapsible(false)->collapsed()->toDefinition(),
        );
        $this->assertSame(
            ['type' => 'sidebar', 'label' => 'Files', 'collapsible' => false, 'children' => []],
            Sidebar::make()->label('Files')->collapsed()->collapsible(false)->toDefinition(),
        );
    }

    public function test_components_with_children_and_the_publication(): void
    {
        $this->assertSame(
            ['type' => 'component', 'component' => 'card', 'children' => [['type' => 'field', 'name' => 'credit']]],
            Component::make('card', [], [Field::make('credit')])->toDefinition(),
        );
        $this->assertSame(['credit'], Component::make('card', [], [Field::make('credit')])->fieldNames());
        $this->assertSame(
            [
                'type' => 'component',
                'component' => 'publication',
                'children' => [['type' => 'field', 'name' => 'published'], ['type' => 'field', 'name' => 'published_at']],
            ],
            Publication::make([Field::make('published'), Field::make('published_at')])->toDefinition(),
        );
        $this->assertSame(
            ['type' => 'component', 'component' => 'publication', 'props' => ['publishedAt' => 'date', 'status' => 'state'], 'children' => [['type' => 'field', 'name' => 'state']]],
            Publication::make([Field::make('state')])->fields(publishedAt: 'date', status: 'state')->toDefinition(),
        );
    }
}
