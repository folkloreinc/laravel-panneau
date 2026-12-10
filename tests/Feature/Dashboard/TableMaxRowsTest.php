<?php

namespace Panneau\Tests\Feature\Dashboard;

use InvalidArgumentException;
use Panneau\Dashboard\Dashboard;
use Panneau\Dashboard\Row;
use Panneau\Dashboard\Widget;
use Panneau\Definition\DefinitionBuilder;
use Panneau\Exceptions\WidgetDataException;
use Panneau\Navigation\Page;
use Panneau\Support\Facade as Panneau;
use Panneau\Tests\TestCase;
use TestApp\Panneau\Resources\RunsResource;

/**
 * The most rows of a `table` (`maxRows()`, panneau-js decision 0128), in its data and on
 * resources, through `Dashboard` itself. `DashboardEndpointTest` and `CombinedWidgetsTest` check
 * them through the API and in the definition.
 */
class TableMaxRowsTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function data(int $rows): array
    {
        return [
            'columns' => [['key' => 'count', 'label' => 'Count', 'align' => 'end', 'type' => 'number']],
            'rows' => array_map(fn (int $index): array => ['label' => "Account {$index}", 'cells' => ['count' => $index]], range(1, $rows)),
        ];
    }

    public function test_the_data_of_a_table_has_at_most_8_rows_by_default(): void
    {
        $dashboard = $this->app->make(Dashboard::class);

        $this->assertCount(8, $dashboard->data(Widget::table('accounts')->using(fn (): array => self::data(8)), null)['rows']);

        $this->expectException(WidgetDataException::class);
        $dashboard->data(Widget::table('accounts')->using(fn (): array => self::data(9)), null);
    }

    public function test_the_data_of_a_table_follows_its_limit(): void
    {
        $dashboard = $this->app->make(Dashboard::class);

        $this->assertCount(10, $dashboard->data(Widget::table('accounts')->maxRows(10)->using(fn (): array => self::data(10)), null)['rows']);
        $this->assertCount(10, $dashboard->data(Widget::table('accounts')->using(fn (): array => self::data(10))->maxRows(10), null)['rows']);
        $this->assertCount(40, $dashboard->data(Widget::table('accounts')->maxRows(null)->using(fn (): array => self::data(40)), null)['rows']);

        $this->expectException(WidgetDataException::class);
        $dashboard->data(Widget::table('accounts')->maxRows(10)->using(fn (): array => self::data(11)), null);
    }

    public function test_a_lower_limit_refuses_the_data_over_it(): void
    {
        $this->expectException(WidgetDataException::class);
        $this->app->make(Dashboard::class)->data(Widget::table('accounts')->maxRows(3)->using(fn (): array => self::data(4)), null);
    }

    public function test_the_definition_refuses_a_table_of_too_many_rows(): void
    {
        Panneau::resources([RunsResource::class]);
        Panneau::pages([Page::dashboard('activity')->widgets([
            Widget::table('logs')->rows(array_map(fn (int $index): Row => Row::make('runs', "Runs {$index}"), range(1, 9))),
        ])]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The table "logs" has 9 rows: give it from 1 to 8, or raise maxRows().');
        $this->app->make(DefinitionBuilder::class)->build(null);
    }
}
