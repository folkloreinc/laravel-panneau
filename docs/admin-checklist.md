# A complete admin: the checklist

Migrating a site to Panneau 5 gives a working admin quickly: resources, lists and forms. What
makes it feel finished is a handful of conventions that each site has to apply by hand, and that
migrations keep forgetting. This page lists them with the PHP that declares them. The frontend
side, with the definitions they produce and a Storybook example of a whole admin, is
[`panneau-js/docs/admin-checklist.md`](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/admin-checklist.md).

Every site is a bit different: each section says when the convention applies, and what to weigh
when it only half does. The examples come from a small film festival: films, screenings, pages and
a few taxonomies.

| Convention | In short |
|---|---|
| [Home](#home-a-dashboard) | A dashboard of what needs doing, each number a link to its list |
| [Theme and logo](#theme-and-logo) | The brand's accent and logo |
| [Icons](#an-icon-per-resource) | Every resource has one |
| [Menu](#secondary-resources-in-a-collapsed-group) | Secondary resources in a collapsed group |
| [Switches](#switches-for-onoff-settings) | On/off settings are switches, not checkboxes |
| [Publication aside](#the-publication-aside) | Status and settings in the aside of what gets published |
| [Tabs and rows](#tabs-for-long-forms-rows-for-short-fields) | Long forms in tabs, short related fields side by side |
| [Address](#the-items-address-on-the-site) | The item's URL, with a link to open it |
| [View action](#a-view-action) | Opens the item's page on the site in a new tab |
| [Filters and sorts](#filters-and-sorts) | The filters the dashboard links to, and a sort by date |
| [Thumbnails](#thumbnails-in-lists-and-search) | The item's image in its list, the search and the pickers |
| [Used in](#where-an-item-is-used) | What points to an item, in the aside of its form, collapsed |

## Home: a dashboard

The home page is a dashboard (`Panneau::dashboard()`), not the grid of resources the menu already
shows.

**When.** Always, as soon as the site has something to act on. Pick what someone opens the admin
for: orders to approve, comments to moderate, events coming up, drafts. Leave out vanity counts
(all the users ever) unless they answer a question someone asks.

- **Stats** of what needs doing, each linked to the list it counts, filtered: the number and the
  list never disagree, and the link is the next step.
- **Lists** of the next or latest items (upcoming screenings, latest orders).
- **A series** over time, and **a breakdown** by status, when there is enough data to read a
  trend. With a few dozen items a year, a stat is enough.

```php
use Panneau\Dashboard\Widget;
use Panneau\Support\Facade as Panneau;

Panneau::dashboard(fn () => [
    Widget::stat('orders-to-approve')->label(__('Orders to approve'))->width(3)
        ->resource(Orders::class, ['filter[approved]' => '0']),
    Widget::stat('upcoming-screenings')->label(__('Upcoming screenings'))->width(3)
        ->resource(Screenings::class, ['filter[upcoming]' => 'true']),
    Widget::list('next-screenings')->label(__('Next screenings'))->width(6)
        ->resource(Screenings::class, ['filter[upcoming]' => 'true', 'sort' => 'start_date']),
    Widget::series('orders-by-month')->label(__('Orders by month'))->width(8)
        ->using(OrdersByMonth::class),
    Widget::breakdown('orders-by-status')->label(__('Orders by status'))->width(4)
        ->using(OrdersByStatus::class),
]);
```

A widget on a resource counts with the resource's own filters: the list must accept the filter
the widget passes (see [Filters and sorts](#filters-and-sorts)). The data a list can't give,
such as counts by month or by status, comes from a `WidgetData` class (`using()`), next to the
resources (`app/Panneau/Dashboard`). Each part of a breakdown can link to its filtered list too.

For a switch filter, write `true` in the link, not `1`: the switch reads only `true`
([panneau-js#690](https://github.com/folkloreinc/panneau-js/issues/690)).

## Theme and logo

**When.** Always. The admin is the client's tool; it should look like theirs.

```php
// config/panneau.php
'logo' => '/images/logo-square.svg',

'theme' => [
    'palette' => [
        'brand' => '#0f8aff',
        'brand-hover' => '#0077e6',
        'brand-subtle' => '#e3f1ff',
        'brand-subtle-dark' => '#0c3d6c',
        'white' => '#ffffff',
    ],
    'tokens' => [
        'panneau-color-accent' => 'var(--panneau-palette-brand)',
        'panneau-color-accent-hover' => 'var(--panneau-palette-brand-hover)',
        'panneau-color-accent-subtle' => 'var(--panneau-palette-brand-subtle)',
        'panneau-color-accent-text' => 'var(--panneau-palette-white)',
    ],
    // The tokens that change in dark mode
    'dark' => [
        'panneau-color-accent-subtle' => 'var(--panneau-palette-brand-subtle-dark)',
    ],
],
```

A square logo fits best, such as the site's touch icon. Check the accent on both color schemes:
a subtle accent made for white backgrounds glares in dark mode.

## An icon per resource

**When.** Always: the icon shows in the menu, the search (⌘K) and the cards, and a menu where
some resources have one and others don't looks unfinished. Any [Lucide](https://lucide.dev/icons)
name works.

```php
public function icon(): ?string
{
    return 'clapperboard';
}
```

Pick icons that tell resources apart at a glance in the menu: two `tag` icons side by side don't.

## Secondary resources in a collapsed group

**When.** The menu has resources people edit every day and others they set up once: taxonomies,
roles, countries, sites, reference data. Put the second kind in a group, collapsed. With five
resources or fewer in all, a flat menu is fine.

```php
MenuItem::group(__('Classification'), [
    MenuItem::resource(Countries::class),
    MenuItem::resource(Themes::class),
])->collapsed(),
```

The user can open the group; the browser remembers it.

## Switches for on/off settings

**When.** A boolean that turns something on or off (published, available, free, featured, shown
in the newsletter) is a switch. A checkbox stays for a choice among others (a list of options), or
a statement the user agrees to ("Invite the director").

```php
Boolean::make('available')->label(__('Available'))->switch();
```

`switch()` writes `"settings": { "widget": "switch" }`. A `Boolean` without it stays a checkbox:
the default is the client's, and a consent keeps it. A site that wrote its own field for this
(`class Toggle extends Boolean`) can replace it with `Boolean::make()->switch()`. Blocks count too:
the on/off settings of a block (shuffle, numbered list) are switches.

## The publication aside

**When.** Anything that gets published: articles, pages, films, events. The form's aside starts
with the `publication` panel (its status, Publish or Unpublish, scheduling when there is a
`published_at`), then a settings panel with how the item shows on the site: its address, its
on/off switches, its sites, its theme. The main column keeps the content.

```php
public function layout(): array
{
    return [
        LayoutField::make('title'),
        LayoutField::make('description'),
        // …
        Sidebar::panel('publication', __('Publication'), [LayoutField::make('published')]),
        Sidebar::make([
            LayoutField::make('slug'),
            LayoutField::make('available'),
            LayoutField::make('free'),
        ])->label(__('Settings')),
    ];
}
```

Several resources share it: a trait that returns both panels from the names of their fields keeps
them alike. Items with a status that isn't a publication (an order approved, paid) put it in the
aside the same way, in a panel of its own, with switches. A resource with nothing to publish and
two settings doesn't need an aside.

What other items point to (taxonomies, people, media) has the `usages` panel in its aside instead:
see [Where an item is used](#where-an-item-is-used).

## Tabs for long forms, rows for short fields

**When.** A form whose fields don't fit in two screens, or that has clearly separate concerns,
goes in tabs: content, images, classification, credits, access. Name tabs after what the user
looks for, not after the database. A form of six fields stays one column: tabs would hide them.

```php
Tabs::make([
    Tab::make(__('Film'), [/* title, description, year, duration… */]),
    Tab::make(__('Images and trailer'), [/* poster, images, trailer */]),
    Tab::make(__('Classification'), [/* categories, themes, countries */]),
    Tab::make(__('Credits'), [/* credits, producers, prizes */]),
]),
```

Short related fields go side by side in a row, with widths on a 12-column grid: year and
duration, start and end dates, a place and its capacity.

```php
Row::make([LayoutField::make('year')->width(6), LayoutField::make('duration')->width(6)]),
```

A row without widths stacks its fields.

A year is a `Number` without a thousands separator, or it reads "2,026" in the form and the list:

```php
Number::make('year')->label(__('Year'))->integer()->withoutGrouping();
```

## The item's address on the site

**When.** Every item with a page on the site. The address goes in the settings of the aside, as
the whole URL with a link to open it.

```php
Slug::make('slug')->localized()->readOnly()->notUnique()
    ->label(__('Address'))
    ->url(fn (string $slug, ?string $locale): ?string => $slug !== ''
        ? route($locale.'.films.show', ['film' => $slug], true)
        : null);
```

Read only when the model makes the slug from the title at each save (a sluggable with
`onUpdate`): a slug edited by hand would be replaced. When the slug is the editor's to choose,
leave it editable, with `from('title')` and `unique()`.

A `Url` field with the item's path shows no link: the field only opens absolute URLs
([panneau-js#691](https://github.com/folkloreinc/panneau-js/issues/691)).

## A view action

**When.** Items with a page on the site get a "View" action, on the rows of the list and in the
form, which opens the page in a new tab. Items without a page (taxonomies, places shown only
inside other pages) don't.

A link template encodes its values, so it can't take the item's URL
([panneau-js#689](https://github.com/folkloreinc/panneau-js/issues/689)). Until the protocol has
it, a route of the site redirects to the page, declared before the admin's routes:

```php
// routes/panneau.php, loaded before Panneau::routes()
Route::get('/panneau/view/{resource}/{id}', ViewController::class)
    ->middleware([...config('panneau.middleware'), 'can:viewPanneau'])
    ->whereIn('resource', ['films', 'screenings', 'pages'])
    ->name('panneau.view');

// on each resource
public function actions(): array
{
    return [
        LinkAction::make('view-on-site')
            ->url('/panneau/view/'.$this->id().'/{id}')
            ->newTab()
            ->label(__('View'))
            ->icon('external-link')
            ->placement([ActionPlacement::Row, ActionPlacement::Form]),
    ];
}
```

The controller finds the item and redirects to its page, in the admin's language. On a site with
several domains, it redirects to the domain of the item's site.

The id is `view-on-site`, not `view`: `view` is the ability to see the item in the admin, which an
item without a page still has. The app hides the action on an item whose abilities say
`"view-on-site": false`, but the server computes abilities only for `Action` and `ClientAction`
classes, not for a `LinkAction`: until #689 is settled, the action shows on every item, and the
page of an unpublished item answers 404 on the site.

## Filters and sorts

**When.** Every list gets the filters people sort through it by, and at least the ones the
dashboard links to:

- **publication** on what gets published (a select: all, published, unpublished);
- **status** on what has one (approved, paid);
- **dates** on events: a switch for the upcoming ones, and a sort by date;
- **relations** people browse by (the selection of a film, the site of a page).

```php
$list
    ->columns(['title', 'start_date', 'published'])
    ->sorts(['title', 'start_date'])
    ->filters([
        ToggleFilter::make('upcoming')->label(__('Upcoming')),
        RelationFilter::make('selections')->resource('selections')->multiple(),
        SelectFilter::make('published')->label(__('Publication'))->options([
            ['value' => '1', 'label' => __('Published')],
            ['value' => '0', 'label' => __('Unpublished')],
        ]),
    ]);
```

The repository has to read each filter: a filter it ignores shows every item, and the dashboard's
count disagrees with its list. Test the counts of the dashboard against its filtered lists.

## Thumbnails in lists and search

**When.** The resource has an image field that is usually filled: most of its items have one
(films, people, events). `itemImage()` names that field, and its image shows next to each item: a
thumbnail in the table, the image of the cards layout, the results of the search (⌘K) and of the
relation pickers. When most items have no image, leave it out: a column of placeholders is worse
than none. Count before choosing, in the data rather than the schema: an empty localized value
(`{"en": null}`) is still empty.

```php
public function itemImage(): ?string
{
    return 'image';
}
```

The list loads the thumbnail of every row, so it has to be small. `MediathequeResource` gives a
`laravel-image` URL of 480 pixels, or of the preset of `thumbnailPreset()`, when `laravel-image`
resolves the media. When it doesn't, such as a library whose files are still at their 1.x paths,
the thumbnail is the original: override `thumbnailUrl()` to give a size of the site's images
(a few dozen KB rather than a few hundred).

```php
protected function thumbnailUrl(MediaContract $media): ?string
{
    $url = parent::thumbnailUrl($media);
    $original = $media->type() === 'image' ? $media->original() : null;
    if ($url === null || $original === null || $url !== $original->url()) {
        return $url;
    }
    $path = parse_url($url, PHP_URL_PATH);

    // The image size of the site, on the host of the original
    return substr($url, 0, (int) strrpos($url, $path)).image()->url($path, ['small']);
}
```

The search queries every resource at once, and one search that fails shows an error for all:
try it once with a common word. A repository of the site that searches a column the table no
longer has is the usual cause.

## Where an item is used

**When.** What other items point to, and that someone might change or delete: the media of the
library, taxonomies (themes, categories, roles), people, venues, sites, editions. The `usages`
panel in the aside of its form lists the items of the other resources that use it, with their
count, and links to each list filtered on the item. Items nothing points to (orders, screenings)
don't have one.

The panel's sources are the `relation` filters of the other lists whose `resource` is the item's
resource. Declare one per relation, on the list of the resource that does the pointing, with
`withoutControl()` when only the panel's links set it; `MediaFilter` does it for the library, on the
lists of resources whose models use `HasMedias`.

```php
// Films: what the films use
->filters([
    RelationFilter::make('themes')->resource(Themes::class)->multiple()->withoutControl()
        ->label(__('Themes')),
    RelationFilter::make('credits')->resource(People::class)->multiple()->withoutControl()
        ->label(__('Credits')),
    MediaFilter::make()->resource(Medias::class)->withoutControl()->label(__('Media')),
    // the filters of the toolbar
]),

// Themes, people, media: where they are used
public function layout(): array
{
    return [
        // the fields
        Sidebar::panel('usages', __('Used in'))->collapsed(),
    ];
}
```

A trait with the panel and the filters keeps the resources alike. `props(['sources' => [...]])`
keeps some sources and orders them.

**Keep it fast.**

- **Collapsed.** `collapsed()` starts the panel closed: nothing is read until the user opens it,
  and the browser remembers the choice.
- **One query per source.** Each source is a request of its list: a count and five titles. The
  filter must be a join on a pivot table or a foreign key, with an index: `EloquentRepository`
  applies it by the model's relation ([Filters by a relation](architecture.md#repositories)). A
  repository of the site reads it like its other params, by a `whereHas()` on the relation, never
  by a search in a JSON column. A source whose list is slow by itself makes the panel slow.
- **Measure each source once**, on a copy of the production data.

**Check each source.** A filter the repository ignores returns every item, and the panel then says
that everything uses the item. Give the filter an id that the repository doesn't already read with
another meaning, and test each one against the rows of its relation. The media filter takes one
value unless it is `multiple()`.

**A resource that narrows another** (the categories, which are the taxonomies of one type, for a
field's picker) has no filter pointing to it, and its panel would say that nothing uses its
items: leave the panel off there, and point the filters at the resource whose form people open.
