<?php

namespace Panneau\Tests\Unit\Forms;

use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Panneau\Contracts\EmbedResolver;
use Panneau\Fields\BlockType;
use Panneau\Fields\Boolean;
use Panneau\Fields\Color;
use Panneau\Fields\Country;
use Panneau\Fields\Credits;
use Panneau\Fields\Date;
use Panneau\Fields\DateRange;
use Panneau\Fields\DateTime;
use Panneau\Fields\Duration;
use Panneau\Fields\Email;
use Panneau\Fields\Embed;
use Panneau\Fields\Field;
use Panneau\Fields\Group;
use Panneau\Fields\Json;
use Panneau\Fields\Location;
use Panneau\Fields\Media;
use Panneau\Fields\Money;
use Panneau\Fields\Number;
use Panneau\Fields\Range;
use Panneau\Fields\Region;
use Panneau\Fields\Relation;
use Panneau\Fields\Repeater;
use Panneau\Fields\Select;
use Panneau\Fields\Sessions;
use Panneau\Fields\Slug;
use Panneau\Fields\Tags;
use Panneau\Fields\Tel;
use Panneau\Fields\Text;
use Panneau\Fields\Textarea;
use Panneau\Fields\Time;
use Panneau\Fields\Url;
use Panneau\Forms\Condition;
use Panneau\Forms\Form;
use Panneau\Forms\FormMode;
use Panneau\Forms\SaveContext;
use Panneau\Forms\ValidationContext;
use Panneau\Layout\Field as LayoutField;
use Panneau\Layout\Section;
use Panneau\Layout\Tab;
use Panneau\Layout\Tabs;
use Panneau\Tests\TestCase;
use TestApp\Models\PostStatus;

class FormTest extends TestCase
{
    /**
     * @param  list<Field>  $fields
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validate(array $fields, array $input, ?ValidationContext $context = null): array
    {
        return Form::validate($this->app['validator'], $fields, $input, $context ?? new ValidationContext(locales: ['fr', 'en']));
    }

    /**
     * @param  list<Field>  $fields
     * @param  array<string, mixed>  $input
     * @return array<string, list<string>>
     */
    private function errors(array $fields, array $input, ?ValidationContext $context = null): array
    {
        try {
            $this->validate($fields, $input, $context);
        } catch (ValidationException $exception) {
            return $exception->errors();
        }

        return [];
    }

    public function test_only_declared_values_are_kept(): void
    {
        $values = $this->validate(
            [Text::make('title'), Text::make('body')],
            ['title' => 'Title', 'is_admin' => true, 'id' => 4],
        );

        $this->assertSame(['title' => 'Title'], $values);
    }

    public function test_required_on_create(): void
    {
        $errors = $this->errors([Text::make('title')->required()], []);

        $this->assertArrayHasKey('title', $errors);
    }

    public function test_partial_updates_only_validate_present_values(): void
    {
        $fields = [Text::make('title')->required(), Text::make('body')->required()];
        $context = new ValidationContext(FormMode::Update, ['en'], partial: true);

        $this->assertSame(['body' => 'Body'], $this->validate($fields, ['body' => 'Body'], $context));
        $this->assertArrayHasKey('title', $this->errors($fields, ['title' => ''], $context));
    }

    public function test_fields_take_the_conditions_of_the_layout_nodes_that_contain_them(): void
    {
        $fields = [
            Select::make('type')->options(['article' => 'Article', 'event' => 'Event']),
            Boolean::make('featured'),
            Date::make('starts_at')->required(),
            Text::make('place')->required(),
        ];
        $layout = [
            Tabs::make([
                Tab::make('Content', [LayoutField::make('type'), LayoutField::make('featured')]),
                Tab::make('Event', [
                    LayoutField::make('starts_at'),
                    // Inside two nodes with conditions: both must be true
                    Section::make('Place', [LayoutField::make('place')])->visibleWhen(Condition::field('featured')->equals(true)),
                ])->visibleWhen(Condition::field('type')->equals('event')),
            ]),
        ];
        $validate = fn (array $input, ?ValidationContext $context = null): array => Form::validate(
            $this->app['validator'], $fields, $input, $context ?? new ValidationContext, $layout,
        );

        // Hidden: neither validated nor kept
        $this->assertSame(['type' => 'article'], $validate(['type' => 'article', 'starts_at' => 'not a date', 'place' => 'Montreal']));
        $this->assertSame(['type' => 'event', 'starts_at' => '2026-01-01'], $validate(['type' => 'event', 'starts_at' => '2026-01-01']));
        // Visible: validated
        try {
            $validate(['type' => 'event', 'featured' => true]);
            $this->fail('The fields of a visible node are validated.');
        } catch (ValidationException $exception) {
            $this->assertEqualsCanonicalizing(['starts_at', 'place'], array_keys($exception->errors()));
        }

        // A partial update reads the conditions with the item's values
        $article = new ValidationContext(FormMode::Update, partial: true, item: (object) ['type' => 'article', 'featured' => false]);
        $event = new ValidationContext(FormMode::Update, partial: true, item: (object) ['type' => 'event', 'featured' => false]);
        $this->assertSame([], $validate(['starts_at' => ''], $article));
        // The section of `place` is hidden while the item isn't featured
        $this->assertSame([], $validate(['place' => ''], $event));
        $this->expectException(ValidationException::class);
        $validate(['starts_at' => ''], $event);
    }

    public function test_a_field_in_several_layout_nodes_applies_when_one_of_them_is_visible(): void
    {
        $fields = [
            Select::make('type')->options(['article' => 'Article', 'event' => 'Event', 'page' => 'Page']),
            Text::make('summary')->required(),
        ];
        $hiddenTwice = [
            Tab::make('Article', [LayoutField::make('summary')])->visibleWhen(Condition::field('type')->equals('article')),
            Tab::make('Event', [LayoutField::make('summary')])->visibleWhen(Condition::field('type')->equals('event')),
        ];
        $alsoUnconditional = [...$hiddenTwice, Tab::make('Content', [LayoutField::make('summary')])];
        $validate = fn (array $layout, array $input): array => Form::validate($this->app['validator'], $fields, $input, new ValidationContext, $layout);

        $this->assertSame(['type' => 'page'], $validate($hiddenTwice, ['type' => 'page', 'summary' => 'Hi']));
        $this->assertSame(['type' => 'event', 'summary' => 'Hi'], $validate($hiddenTwice, ['type' => 'event', 'summary' => 'Hi']));
        $this->assertSame(['type' => 'page', 'summary' => 'Hi'], $validate($alsoUnconditional, ['type' => 'page', 'summary' => 'Hi']));
        // A field that no node places has no conditions of the layout
        $this->assertSame(['type' => 'page', 'summary' => 'Hi'], $validate([Tab::make('Content', [LayoutField::make('type')])], ['type' => 'page', 'summary' => 'Hi']));
    }

    public function test_partial_updates_read_conditions_with_the_values_of_the_item(): void
    {
        $fields = [
            Select::make('status')->options(['draft' => 'Draft', 'published' => 'Published']),
            Text::make('url')->required()->visibleWhen(Condition::field('status')->equals('published')),
        ];
        $published = new ValidationContext(FormMode::Update, ['en'], partial: true, item: (object) ['status' => 'published']);
        $draft = new ValidationContext(FormMode::Update, ['en'], partial: true, item: (object) ['status' => 'draft']);

        // Sent alone, the field applies to a published item, with its rules
        $this->assertSame(['url' => 'https://example.com'], $this->validate($fields, ['url' => 'https://example.com'], $published));
        $this->assertArrayHasKey('url', $this->errors($fields, ['url' => ''], $published));
        // Not to a draft, unless the values sent make it apply
        $this->assertSame([], $this->validate($fields, ['url' => 'https://example.com'], $draft));
        $this->assertSame(
            ['status' => 'published', 'url' => 'https://example.com'],
            $this->validate($fields, ['status' => 'published', 'url' => 'https://example.com'], $draft),
        );
        $this->assertSame(['status', 'url'], Condition::all([Condition::field('status'), Condition::any([Condition::field('url.en')])])->fields());
    }

    public function test_partial_updates_compare_dates_with_the_values_of_the_item(): void
    {
        $types = [
            Date::class => ['2026-10-15', '2026-10-20', '2026-10-01', '2026-10-25'],
            DateTime::class => ['2026-10-15T10:00:00Z', '2026-10-20T10:00:00Z', '2026-10-01T10:00:00Z', '2026-10-25T10:00:00Z'],
        ];
        foreach ($types as $type => [$start, $end, $earlier, $later]) {
            $fields = [
                $type::make('start')->before(field: 'end'),
                $type::make('end')->after(field: 'start'),
            ];
            $context = new ValidationContext(FormMode::Update, partial: true, item: (object) ['start' => $start, 'end' => $end]);

            // The date sent alone is compared with the other one, stored
            $this->assertArrayHasKey('end', $this->errors($fields, ['end' => $earlier], $context), $type);
            $this->assertArrayHasKey('start', $this->errors($fields, ['start' => $later], $context), $type);
            $this->assertSame(['end' => $later], $this->validate($fields, ['end' => $later], $context), $type);
            $this->assertSame(['start' => $earlier], $this->validate($fields, ['start' => $earlier], $context), $type);
            // The value sent wins over the stored one
            $this->assertSame(['start' => $start, 'end' => $later], $this->validate($fields, ['start' => $start, 'end' => $later], $context), $type);
            $this->assertArrayHasKey('end', $this->errors($fields, ['start' => $later, 'end' => $later], $context), $type);
        }
    }

    public function test_partial_updates_check_postal_codes_with_the_country_of_the_item(): void
    {
        $fields = [Country::make('country'), Text::make('zip')->postalCode(field: 'country')];
        $context = new ValidationContext(FormMode::Update, partial: true, item: (object) ['country' => 'CA', 'zip' => 'H2X 1Y4']);

        $this->assertArrayHasKey('zip', $this->errors($fields, ['zip' => '12345'], $context));
        $this->assertSame(['zip' => 'H3B 2Y5'], $this->validate($fields, ['zip' => 'H3B 2Y5'], $context));
    }

    public function test_optional_values_can_be_null(): void
    {
        $this->assertSame(['title' => null], $this->validate([Text::make('title')], ['title' => null]));
    }

    public function test_types(): void
    {
        $fields = [
            Text::make('text'),
            Number::make('number'),
            Number::make('integer')->integer(),
            Boolean::make('boolean'),
            Date::make('date'),
            Time::make('time'),
            Email::make('email'),
            Url::make('url'),
        ];

        $this->assertSame(
            ['text', 'number', 'integer', 'boolean', 'date', 'time', 'email', 'url'],
            array_keys($this->errors($fields, [
                'text' => ['array'],
                'number' => 'abc',
                'integer' => 1.5,
                'boolean' => 'maybe',
                'date' => '2026-13-45',
                'time' => '25:00',
                'email' => 'not an email',
                'url' => 'not a url',
            ])),
        );
        $this->assertSame(
            ['text' => 'a', 'number' => 1.5, 'integer' => 2, 'boolean' => false, 'date' => '2026-10-15', 'time' => '10:30', 'email' => 'a@example.com', 'url' => 'https://example.com'],
            $this->validate($fields, ['text' => 'a', 'number' => 1.5, 'integer' => 2, 'boolean' => '0', 'date' => '2026-10-15', 'time' => '10:30', 'email' => 'a@example.com', 'url' => 'https://example.com']),
        );
    }

    public function test_portable_rules(): void
    {
        $fields = [
            Text::make('code')->min(2)->max(4)->pattern('^[a-z/]+$'),
            Number::make('count')->min(1)->max(10),
            Text::make('choice')->in(['a', 'b']),
            Date::make('start'),
            Date::make('end')->after(field: 'start'),
            Date::make('deadline')->before('2030-01-01'),
        ];

        $this->assertSame(
            ['code', 'count', 'choice', 'end', 'deadline'],
            array_keys($this->errors($fields, [
                'code' => 'ABCDE',
                'count' => 11,
                'choice' => 'c',
                'start' => '2026-10-15',
                'end' => '2026-10-01',
                'deadline' => '2031-01-01',
            ])),
        );
        $this->assertSame(
            ['code' => 'a/b', 'count' => 5, 'choice' => 'a', 'start' => '2026-10-15', 'end' => '2026-10-20', 'deadline' => '2029-01-01'],
            $this->validate($fields, ['code' => 'a/b', 'count' => 5, 'choice' => 'a', 'start' => '2026-10-15', 'end' => '2026-10-20', 'deadline' => '2029-01-01']),
        );
    }

    public function test_inclusive_date_rules(): void
    {
        $fields = [
            Date::make('opens'),
            Date::make('closes')->afterOrEqual(field: 'opens', message: 'Close on or after the opening.'),
            Date::make('archived')->afterOrEqual(field: 'closes')->beforeOrEqual('2030-01-01'),
        ];

        $this->assertSame(
            ['opens' => '2026-10-15', 'closes' => '2026-10-15', 'archived' => '2030-01-01'],
            $this->validate($fields, ['opens' => '2026-10-15', 'closes' => '2026-10-15', 'archived' => '2030-01-01']),
        );
        $this->assertSame(
            ['closes' => ['Close on or after the opening.'], 'archived' => ['The archived field must be a date before or equal to 2030-01-01.']],
            $this->errors($fields, ['opens' => '2026-10-15', 'closes' => '2026-10-14', 'archived' => '2030-01-02']),
        );
        $this->assertArrayHasKey('archived', $this->errors($fields, ['opens' => '2026-10-15', 'closes' => '2026-10-20', 'archived' => '2026-10-19']));

        // Sent alone, compared with the stored date
        $context = new ValidationContext(FormMode::Update, partial: true, item: (object) ['opens' => '2026-10-15', 'closes' => '2026-10-20']);
        $this->assertSame(['archived' => '2026-10-20'], $this->validate($fields, ['archived' => '2026-10-20'], $context));
        $this->assertArrayHasKey('archived', $this->errors($fields, ['archived' => '2026-10-19'], $context));
        $this->assertArrayHasKey('closes', $this->errors($fields, ['closes' => '2026-10-14'], $context));
    }

    public function test_pattern_flags(): void
    {
        $fields = [Text::make('code')->pattern('^[a-z]+$', 'i')];

        $this->assertSame(['code' => 'ABC'], $this->validate($fields, ['code' => 'ABC']));
    }

    public function test_rule_messages(): void
    {
        $errors = $this->errors([Text::make('title')->required('Give it a title.')->max(3, 'Too long.')], ['title' => '']);
        $this->assertSame(['title' => ['Give it a title.']], $errors);

        $errors = $this->errors([Text::make('title')->max(3, 'Too long.')], ['title' => 'abcd']);
        $this->assertSame(['title' => ['Too long.']], $errors);
    }

    public function test_server_rules(): void
    {
        $fields = [Text::make('slug')->rules([Rule::notIn(['admin'])])];
        $this->assertArrayHasKey('slug', $this->errors($fields, ['slug' => 'admin']));

        $item = (object) ['id' => 3];
        $fields = [Text::make('slug')->rules(fn (ValidationContext $context): array => [
            fn (string $attribute, mixed $value, \Closure $fail) => $context->item === $item ? null : $fail('No item.'),
        ])];
        $this->assertSame([], $this->errors($fields, ['slug' => 'a'], new ValidationContext(FormMode::Update, item: $item)));
        $this->assertArrayHasKey('slug', $this->errors($fields, ['slug' => 'a']));
    }

    public function test_select_only_accepts_its_options(): void
    {
        $fields = [
            Select::make('status')->options(PostStatus::class),
            Select::make('colors')->options(['red' => 'Red', 'blue' => 'Blue'])->multiple(),
        ];

        $this->assertSame(['status', 'colors.1'], array_keys($this->errors($fields, ['status' => 'deleted', 'colors' => ['red', 'green']])));
        $this->assertSame(['status' => 'draft', 'colors' => ['red']], $this->validate($fields, ['status' => 'draft', 'colors' => ['red']]));
    }

    public function test_localized_values(): void
    {
        $fields = [Text::make('title')->localized()->required()->max(5)];

        $this->assertSame(
            ['title.fr', 'title.en'],
            array_keys($this->errors($fields, ['title' => ['fr' => '', 'en' => 'Too long']])),
        );
        $this->assertSame(
            ['title' => ['fr' => 'Titre', 'en' => 'Title']],
            $this->validate($fields, ['title' => ['fr' => 'Titre', 'en' => 'Title', 'de' => 'Titel']]),
        );
    }

    public function test_read_only_create_only_and_update_only(): void
    {
        $fields = [
            Text::make('code')->readOnly(),
            Slug::make('slug')->createOnly(),
            Text::make('reason')->updateOnly(),
        ];
        $input = ['code' => 'A', 'slug' => 'a', 'reason' => 'Fix'];

        $this->assertSame(['slug' => 'a'], $this->validate($fields, $input));
        $this->assertSame(['reason' => 'Fix'], $this->validate($fields, $input, new ValidationContext(FormMode::Update)));
    }

    public function test_fields_out_of_forms_are_neither_validated_nor_kept(): void
    {
        $fields = [
            Text::make('title'),
            Text::make('url')->required()->max(3)->notInForm(),
        ];
        $input = ['title' => 'About', 'url' => 'https://example.com/about'];

        $this->assertSame(['title' => 'About'], $this->validate($fields, $input));
        $this->assertSame(['title' => 'About'], $this->validate($fields, $input, new ValidationContext(FormMode::Update)));
        $this->assertSame([], $this->validate($fields, ['url' => '/about'], new ValidationContext(FormMode::Update, partial: true)));
    }

    public function test_hidden_fields_are_neither_validated_nor_kept(): void
    {
        $fields = [
            Select::make('type')->options(['link' => 'Link', 'text' => 'Text']),
            Url::make('url')->required()->visibleWhen(Condition::field('type')->equals('link')),
            Textarea::make('text')->required()->visibleWhen(['field' => 'type', 'in' => ['text']]),
        ];

        $this->assertSame(['type' => 'text', 'text' => 'Hello'], $this->validate($fields, ['type' => 'text', 'url' => 'not a url', 'text' => 'Hello']));
        $this->assertSame(['url'], array_keys($this->errors($fields, ['type' => 'link'])));
    }

    public function test_groups(): void
    {
        $fields = [Group::make('seo')->fields([Text::make('title')->required(), Text::make('description')])];

        $this->assertSame(['seo.title'], array_keys($this->errors($fields, ['seo' => ['description' => 'D']])));
        $this->assertSame(
            ['seo' => ['title' => 'T']],
            $this->validate($fields, ['seo' => ['title' => 'T', 'secret' => 'x']]),
        );
        $this->assertSame(['seo'], array_keys($this->errors($fields, ['seo' => 'text'])));
    }

    public function test_required_fields_of_groups_and_blocks_are_checked_on_update(): void
    {
        // 1.x only checked the required fields at the top of a resource: Rector leaves a TODO
        // on those it converts in a group or a block (#358)
        $fields = [
            Group::make('contact')->fields([Text::make('email')->required()]),
            Repeater::make('links')->fields([Url::make('url')->required()]),
        ];

        $this->assertSame(
            ['contact.email', 'links.0.url'],
            array_keys($this->errors($fields, ['contact' => ['email' => null], 'links' => [['url' => '']]], new ValidationContext(FormMode::Update, ['fr'], partial: true))),
        );
    }

    public function test_repeaters(): void
    {
        $fields = [Repeater::make('links')->fields([Url::make('url')->required(), Text::make('label')])->max(2)];

        $this->assertSame(['links.1.url'], array_keys($this->errors($fields, ['links' => [['url' => 'https://a.test'], ['label' => 'B']]])));
        $this->assertSame(['links'], array_keys($this->errors($fields, ['links' => [['url' => 'https://a.test'], ['url' => 'https://b.test'], ['url' => 'https://c.test']]])));
        $this->assertSame(
            ['links' => [['url' => 'https://a.test']]],
            $this->validate($fields, ['links' => [['url' => 'https://a.test', 'extra' => true]]]),
        );
    }

    public function test_typed_repeaters(): void
    {
        $fields = [Repeater::make('blocks')->types([
            BlockType::make('quote', 'Quote', [Textarea::make('text')->required()]),
            BlockType::make('image', 'Image', [Media::make('image')->required()]),
        ])];

        $this->assertSame(
            ['blocks.0.text', 'blocks.1.image', 'blocks.2.type'],
            array_keys($this->errors($fields, ['blocks' => [['type' => 'quote'], ['type' => 'image'], ['type' => 'video']]])),
        );
        $this->assertSame(
            ['blocks' => [['type' => 'quote', 'text' => 'Hi'], ['type' => 'image', 'image' => ['id' => 'med_1']]]],
            $this->validate($fields, ['blocks' => [['type' => 'quote', 'text' => 'Hi', 'image' => 'x'], ['type' => 'image', 'image' => 'med_1']]]),
        );
    }

    public function test_blocks_keep_their_order_when_a_nested_typed_repeater_starts_with_a_media(): void
    {
        $fields = [Repeater::make('blocks')->types([
            BlockType::make('text', 'Text', [Text::make('body')]),
            BlockType::make('cards', 'Cards', [Repeater::make('cards')->types([
                BlockType::make('card', 'Card', [Media::make('images')->multiple()]),
                BlockType::make('quote', 'Quote', [Text::make('body')]),
            ])]),
        ])];

        $blocks = [
            ['type' => 'text', 'body' => 'A'],
            ['type' => 'cards', 'cards' => [['type' => 'card', 'images' => [['id' => 'med_1']]]]],
            ['type' => 'text', 'body' => 'B'],
        ];
        $this->assertSame(['blocks' => $blocks], $this->validate($fields, ['blocks' => $blocks]));

        $blocks[1]['cards'][] = ['type' => 'quote', 'body' => 'Q'];
        $this->assertSame(['blocks' => $blocks], $this->validate($fields, ['blocks' => $blocks]));
    }

    public function test_media(): void
    {
        $fields = [
            Media::make('image')->accept('image/*')->maxSize(1000),
            Media::make('files')->multiple()->accept(['application/pdf']),
        ];
        $media = [
            'png' => ['type' => 'image', 'mime' => 'image/png', 'size' => 500],
            'large' => ['type' => 'image', 'mime' => 'image/png', 'size' => 2000],
            'pdf' => ['type' => 'document', 'mime' => 'application/pdf', 'size' => 100],
        ];
        $context = new ValidationContext(media: fn (?string $library, string $id): ?array => $media[$id] ?? null);

        // accept and maxSize are checked on the media found, never on what the client sends
        $this->assertSame(
            ['image', 'files.0'],
            array_keys($this->errors($fields, ['image' => ['id' => 'large', 'mime' => 'image/png', 'size' => 10], 'files' => [['id' => 'png', 'mime' => 'application/pdf']]], $context)),
        );
        $this->assertSame(['image', 'files.1'], array_keys($this->errors($fields, ['image' => 'missing', 'files' => ['pdf', ['name' => 'no id']]], $context)));
        $this->assertSame(['image'], array_keys($this->errors($fields, ['image' => ['id' => 'png', 'transform' => ['rotate' => 45]]], $context)));
        $this->assertSame(['files'], array_keys($this->errors($fields, ['files' => 'pdf'], $context)));
        $this->assertSame(
            [
                'image' => ['id' => 'png', 'transform' => ['crop' => ['x' => 0, 'y' => 10, 'width' => 100, 'height' => 50], 'rotate' => 90, 'focalPoint' => ['x' => 0.5, 'y' => 0.25], 'extra' => true]],
                'files' => [['id' => 'pdf']],
            ],
            $this->validate($fields, [
                'image' => [
                    'id' => 'png',
                    'label' => 'A reference sent back',
                    'media' => ['type' => 'image'],
                    'transform' => ['crop' => ['x' => 0, 'y' => 10, 'width' => 100, 'height' => 50], 'rotate' => 90, 'flipX' => false, 'focalPoint' => ['x' => 0.5, 'y' => 0.25], 'extra' => true],
                ],
                'files' => ['pdf'],
            ], $context),
        );

        // Without a library to look in, only the shape of the values is checked
        $this->assertSame(['image' => ['id' => 'med_1'], 'files' => [['id' => '2']]], $this->validate($fields, ['image' => 'med_1', 'files' => [['id' => 2]]]));
        $this->assertSame(['image'], array_keys($this->errors($fields, ['image' => ['name' => 'no id']])));
    }

    public function test_media_of_several_libraries(): void
    {
        $fields = [
            Media::make('cover')->resource('images', 'documents'),
            Media::make('gallery')->multiple(),
            Media::make('logo')->resource('images'),
        ];
        $media = ['images' => ['1' => ['type' => 'image', 'mime' => 'image/png']], 'documents' => ['1' => ['type' => 'document', 'mime' => 'application/pdf']]];
        $context = new ValidationContext(
            media: fn (?string $library, string $id): ?array => $media[$library][$id] ?? null,
            // Every library when the field names none
            libraries: fn (array $libraries): array => count($libraries) > 0 ? $libraries : ['images', 'documents'],
        );

        $this->assertSame(
            [
                'cover' => ['id' => '1', 'resource' => 'documents', 'transform' => ['rotate' => 90]],
                'gallery' => [['id' => '1', 'resource' => 'images'], ['id' => '1', 'resource' => 'documents']],
                'logo' => ['id' => '1'],
            ],
            $this->validate($fields, [
                'cover' => ['id' => '1', 'resource' => 'documents', 'label' => 'Sent back', 'transform' => ['rotate' => 90]],
                'gallery' => [['id' => '1', 'resource' => 'images'], ['id' => 1, 'resource' => 'documents']],
                'logo' => ['id' => '1', 'resource' => 'images'],
            ], $context),
        );
        $this->assertSame(
            ['cover', 'logo', 'gallery.0', 'gallery.1'],
            array_keys($this->errors($fields, [
                'cover' => '1',
                'gallery' => [['id' => '1'], ['id' => '1', 'resource' => 'videos']],
                'logo' => ['id' => '1', 'resource' => 'documents'],
            ], $context)),
        );
    }

    public function test_media_without_transforms_keep_ids(): void
    {
        $fields = [Media::make('cover')->transforms(false), Media::make('gallery')->transforms(false)->multiple()];

        $this->assertSame(
            ['cover' => 'med_1', 'gallery' => ['med_2', 'med_3']],
            $this->validate($fields, ['cover' => ['id' => 'med_1', 'transform' => ['rotate' => 45]], 'gallery' => ['med_2', ['id' => 'med_3']]]),
        );
    }

    public function test_localized_media_are_checked_per_locale(): void
    {
        $fields = [Media::make('poster')->localized()->accept('image/*')];
        $context = new ValidationContext(locales: ['fr', 'en'], media: fn (?string $library, string $id): ?array => $id === 'pdf'
            ? ['type' => 'document', 'mime' => 'application/pdf']
            : ['type' => 'image', 'mime' => 'image/png']);

        $this->assertSame(['poster.en'], array_keys($this->errors($fields, ['poster' => ['fr' => 'png', 'en' => 'pdf']], $context)));
        $this->assertSame(
            ['poster' => ['fr' => ['id' => 'png'], 'en' => null]],
            $this->validate($fields, ['poster' => ['fr' => 'png', 'en' => null]], $context),
        );
    }

    public function test_relations_keep_ids(): void
    {
        $fields = [
            Relation::make('author')->resource('authors'),
            Relation::make('tags')->resource('tags')->multiple(),
        ];
        $exists = fn (string $resource, string $id): bool => $id !== 'missing';
        $context = new ValidationContext(relationExists: $exists);

        $this->assertSame(
            ['author' => '12', 'tags' => ['a', 'b']],
            $this->validate($fields, ['author' => ['id' => '12', 'label' => 'Ada'], 'tags' => ['a', ['id' => 'b']]], $context),
        );
        $this->assertSame(
            ['author', 'tags.1'],
            array_keys($this->errors($fields, ['author' => 'missing', 'tags' => ['a', 'missing']], $context)),
        );
        $this->assertSame(['author'], array_keys($this->errors($fields, ['author' => ['label' => 'No id']], $context)));
    }

    public function test_prepare_hands_each_validated_value_to_its_field(): void
    {
        $make = fn (string $name): Text => new class($name) extends Text
        {
            /**
             * @var list<string>
             */
            public array $calls = [];

            protected function prepareValue(mixed $value, string $path, SaveContext $context): mixed
            {
                $this->calls[] = 'prepare '.$path;

                return is_string($value) ? strtoupper($value) : $value;
            }

            public function prepareAbsent(string $path, SaveContext $context): void
            {
                $this->calls[] = 'absent '.$path;
            }
        };
        $fields = [
            $code = $make('code'),
            Group::make('meta')->fields([$inGroup = $make('code')]),
            Repeater::make('rows')->fields([$inRows = $make('code')]),
        ];

        $this->assertSame(
            ['code' => 'X', 'meta' => [], 'rows' => [['code' => 'Y'], []]],
            Form::prepare($fields, ['code' => 'x', 'meta' => [], 'rows' => [['code' => 'y'], []]], new SaveContext),
        );
        $this->assertSame(['prepare code'], $code->calls);
        // A group and blocks are saved whole: their fields without a value are told.
        $this->assertSame(['absent meta.code'], $inGroup->calls);
        $this->assertSame(['prepare rows.0.code', 'absent rows.1.code', 'absent rows.*.code'], $inRows->calls);

        // A partial update leaves out the fields it doesn't send.
        $code->calls = [];
        $this->assertSame([], Form::prepare([$code], [], new SaveContext(FormMode::Update)));
        $this->assertSame([], $code->calls);
    }

    public function test_tel_range_and_duration(): void
    {
        $fields = [
            Tel::make('phone')->pattern('^\\+1'),
            Range::make('rating'),
            Range::make('score')->min(-5)->max(5),
            Duration::make('length'),
        ];

        $this->assertSame(
            ['phone', 'rating', 'score', 'length'],
            array_keys($this->errors($fields, ['phone' => 'call me', 'rating' => 101, 'score' => -6, 'length' => 90.5])),
        );
        $this->assertSame(['rating', 'length'], array_keys($this->errors($fields, ['rating' => -1, 'length' => -60])));
        $this->assertSame(
            ['phone' => '+15145550123', 'rating' => 0, 'score' => -5, 'length' => 3930],
            $this->validate($fields, ['phone' => '+15145550123', 'rating' => 0, 'score' => -5, 'length' => 3930]),
        );
        // The pattern applies with the tel rule
        $this->assertArrayHasKey('phone', $this->errors($fields, ['phone' => '+33612345678']));
    }

    public function test_durations_are_whole_numbers_whatever_their_unit(): void
    {
        $fields = [
            Duration::make('running_time')->unit('minutes')->min(1)->max(600),
            Duration::make('window')->unit('days')->largestUnit('days'),
        ];

        $this->assertSame(
            ['running_time', 'window'],
            array_keys($this->errors($fields, ['running_time' => 1.5, 'window' => -1])),
        );
        $this->assertSame(['running_time'], array_keys($this->errors($fields, ['running_time' => 601, 'window' => 30])));
        $this->assertSame(['running_time'], array_keys($this->errors($fields, ['running_time' => 'PT1H30M'])));
        // min and max are in the unit: 90 minutes
        $this->assertSame(
            ['running_time' => 90, 'window' => 30],
            $this->validate($fields, ['running_time' => 90, 'window' => 30]),
        );
        $this->assertSame(['window' => 0], $this->validate($fields, ['window' => 0]));
    }

    public function test_tel_values_are_e164(): void
    {
        $fields = [Tel::make('phone')];

        foreach (['+1 514 555-0123', '5145550123', '+0145550123', '+123456', '+1234567890123456', '514'] as $phone) {
            $this->assertArrayHasKey('phone', $this->errors($fields, ['phone' => $phone]), $phone);
        }
        $this->assertSame(['phone' => '+15145550123'], $this->validate($fields, ['phone' => '+15145550123']));
        $this->assertSame(['phone' => '+1234567'], $this->validate($fields, ['phone' => '+1234567']));
        $this->assertSame(['phone' => '+123456789012345'], $this->validate($fields, ['phone' => '+123456789012345']));
        $this->assertSame(['phone' => null], $this->validate($fields, ['phone' => null]));
        // Per locale too
        $this->assertSame(
            ['phone.en'],
            array_keys($this->errors([Tel::make('phone')->localized()], ['phone' => ['fr' => '+33612345678', 'en' => '555-0123']])),
        );
    }

    public function test_tel_values_have_an_extension_when_the_field_allows_one(): void
    {
        $value = ['phone' => '+15145550123;ext=123'];

        $this->assertArrayHasKey('phone', $this->errors([Tel::make('phone')], $value));
        $this->assertArrayHasKey('phone', $this->errors([Tel::make('phone')->extension(false)], $value));

        $fields = [Tel::make('phone')->extension()];
        $this->assertSame($value, $this->validate($fields, $value));
        $this->assertSame(['phone' => '+15145550123;ext=1234567890'], $this->validate($fields, ['phone' => '+15145550123;ext=1234567890']));
        $this->assertSame(['phone' => '+15145550123'], $this->validate($fields, ['phone' => '+15145550123']));
        foreach (['+15145550123;ext=', '+15145550123;ext=12345678901', '+15145550123;ext=12a', '+15145550123 ext. 123', '514 555;ext=12', ';ext=12'] as $phone) {
            $this->assertArrayHasKey('phone', $this->errors($fields, ['phone' => $phone]), $phone);
        }
    }

    public function test_a_tel_rule_of_the_field_replaces_the_one_its_type_implies(): void
    {
        $value = ['phone' => '+15145550123;ext=123'];
        $tel = fn (array $extra): Tel => new class('phone', $extra) extends Tel
        {
            /** @param  array<string, mixed>  $extra */
            public function __construct(string $name, array $extra)
            {
                parent::__construct($name);
                $this->rule('tel', extra: $extra);
            }
        };

        $this->assertSame($value, $this->validate([$tel(['extension' => true])], $value));
        $this->assertArrayHasKey('phone', $this->errors([$tel([])->extension()], $value));
    }

    public function test_countries_are_iso_codes(): void
    {
        $fields = [
            Country::make('country'),
            Country::make('shipping')->countries(['CA', 'US']),
        ];

        foreach (['ca', 'CAN', 'QC', 'XX', 12] as $code) {
            $this->assertSame(['country'], array_keys($this->errors($fields, ['country' => $code])), (string) $code);
        }
        $this->assertSame(['shipping'], array_keys($this->errors($fields, ['shipping' => 'FR'])));
        $this->assertSame(['country' => 'FR', 'shipping' => 'US'], $this->validate($fields, ['country' => 'FR', 'shipping' => 'US']));
        $this->assertSame(['country' => 'XK'], $this->validate($fields, ['country' => 'XK']));
        $this->assertSame(['country' => null, 'shipping' => null], $this->validate($fields, ['country' => null, 'shipping' => null]));
    }

    public function test_several_countries_are_distinct_iso_codes_in_their_order(): void
    {
        $fields = [
            Country::make('countries')->multiple()->max(3),
            Country::make('shipping')->multiple()->countries(['CA', 'US'])->required(),
        ];

        $this->assertSame(
            ['countries' => ['FR', 'CA', 'BE'], 'shipping' => ['US']],
            $this->validate($fields, ['countries' => ['FR', 'CA', 'BE'], 'shipping' => ['US']]),
        );
        $this->assertSame(['countries.1'], array_keys($this->errors($fields, ['countries' => ['FR', 'fr'], 'shipping' => ['CA']])));
        // Twice the same code
        $this->assertSame(['countries.0', 'countries.1'], array_keys($this->errors($fields, ['countries' => ['FR', 'FR'], 'shipping' => ['CA']])));
        $this->assertSame(['countries'], array_keys($this->errors($fields, ['countries' => ['FR', 'CA', 'BE', 'DE'], 'shipping' => ['CA']])));
        $this->assertSame(['countries'], array_keys($this->errors($fields, ['countries' => 'FR', 'shipping' => ['CA']])));
        $this->assertSame(['countries'], array_keys($this->errors($fields, ['countries' => ['a' => 'FR'], 'shipping' => ['CA']])));
        $this->assertSame(['shipping.0'], array_keys($this->errors($fields, ['shipping' => ['FR']])));
        $this->assertSame(['shipping'], array_keys($this->errors($fields, ['shipping' => []])));
        $this->assertSame(['countries' => null, 'shipping' => ['CA']], $this->validate($fields, ['countries' => null, 'shipping' => ['CA']]));
    }

    public function test_colors_of_a_palette_are_its_values(): void
    {
        $fields = [
            Color::make('accent'),
            Color::make('background')->palette([
                ['value' => 'purple', 'label' => 'Purple', 'color' => '#6b21a8'],
                ['value' => '#ffffff', 'label' => 'White'],
            ]),
        ];

        $this->assertSame(
            ['accent' => '#1d4ed8', 'background' => 'purple'],
            $this->validate($fields, ['accent' => '#1d4ed8', 'background' => 'purple']),
        );
        $this->assertSame(['background' => '#ffffff'], $this->validate($fields, ['background' => '#ffffff']));
        $this->assertSame(['background'], array_keys($this->errors($fields, ['background' => '#6b21a8'])));
        $this->assertSame(['background'], array_keys($this->errors($fields, ['background' => 'Purple'])));
        $this->assertSame(['background' => null], $this->validate($fields, ['background' => null]));
    }

    public function test_regions_are_strings(): void
    {
        $fields = [Country::make('country'), Region::make('region')->from('country')];

        $this->assertSame(['region'], array_keys($this->errors($fields, ['region' => ['QC']])));
        $this->assertArrayHasKey('region', $this->errors($fields, ['region' => 12]));
        // A code of the country, or the text as typed for a country without known regions
        $this->assertSame(['country' => 'CA', 'region' => 'QC'], $this->validate($fields, ['country' => 'CA', 'region' => 'QC']));
        $this->assertSame(['country' => 'BE', 'region' => 'Wallonie'], $this->validate($fields, ['country' => 'BE', 'region' => 'Wallonie']));
        $this->assertSame(['region' => null], $this->validate($fields, ['region' => null]));
    }

    public function test_date_ranges_follow_the_daterange_rule(): void
    {
        $days = [DateRange::make('dates')];
        $error = fn (array $fields, mixed $value): ?string => $this->errors($fields, ['dates' => $value])['dates'][0] ?? null;

        // Days, both inclusive: a range of one day is valid
        $this->assertSame(['dates' => ['start' => '2026-11-04', 'end' => '2026-11-06']], $this->validate($days, ['dates' => ['start' => '2026-11-04', 'end' => '2026-11-06', 'extra' => 1]]));
        $this->assertSame(['dates' => ['start' => '2026-11-04', 'end' => '2026-11-04']], $this->validate($days, ['dates' => ['start' => '2026-11-04', 'end' => '2026-11-04']]));
        // Empty, and not required: null
        $this->assertSame(['dates' => null], $this->validate($days, ['dates' => null]));
        $this->assertSame(['dates' => null], $this->validate($days, ['dates' => ['start' => null, 'end' => '']]));
        $this->assertArrayHasKey('dates', $this->errors([DateRange::make('dates')->required()], ['dates' => ['start' => null, 'end' => null]]));
        $this->assertArrayHasKey('dates', $this->errors([DateRange::make('dates')->required()], ['dates' => null]));

        // A clear message for each failure
        $this->assertSame('Give the start of the dates.', $error($days, ['start' => null, 'end' => '2026-11-06']));
        $this->assertSame('Give the end of the dates.', $error($days, ['start' => '2026-11-04']));
        $this->assertSame('The end of the dates can’t be before its start.', $error($days, ['start' => '2026-11-06', 'end' => '2026-11-04']));
        $this->assertSame('The start of the dates must be a day (YYYY-MM-DD).', $error($days, ['start' => '2026-02-30', 'end' => '2026-03-01']));
        $this->assertSame('The end of the dates must be a day (YYYY-MM-DD).', $error($days, ['start' => '2026-11-04', 'end' => '2026-11-06T10:00:00Z']));
        $this->assertSame('The dates must be a date range.', $error($days, '2026-11-04'));
        $this->assertSame('The dates must be a date range.', $error($days, ['2026-11-04', '2026-11-06']));
        $this->assertSame('The dates can\'t be all day.', $error($days, ['start' => '2026-11-04', 'end' => '2026-11-04', 'allDay' => true]));
        $this->assertSame('The dates can\'t have a time zone.', $error($days, ['start' => '2026-11-04', 'end' => '2026-11-04', 'timeZone' => 'UTC']));

        // Open bounds
        $open = [DateRange::make('dates')->open('end')];
        $this->assertSame(['dates' => ['start' => '2026-11-04', 'end' => null]], $this->validate($open, ['dates' => ['start' => '2026-11-04', 'end' => null]]));
        $this->assertSame('Give the start of the dates.', $error($open, ['start' => null, 'end' => '2026-11-04']));
        $both = [DateRange::make('dates')->open('both')];
        $this->assertSame(['dates' => ['start' => null, 'end' => '2026-12-01']], $this->validate($both, ['dates' => ['end' => '2026-12-01']]));

        // Date-times with their offset, compared as instants
        $times = [DateRange::make('dates')->allDay()->chooseTimeZone()];
        $this->assertSame(
            ['dates' => ['start' => '2026-11-04T23:30:00+00:00', 'end' => '2026-11-04T20:00:00-05:00', 'timeZone' => 'America/Toronto']],
            $this->validate($times, ['dates' => ['start' => '2026-11-04T23:30:00.000Z', 'end' => '2026-11-04T20:00:00-05:00', 'timeZone' => 'America/Toronto', 'allDay' => false]]),
        );
        $this->assertSame('The end of the dates can’t be before its start.', $error($times, ['start' => '2026-11-05T00:30:00Z', 'end' => '2026-11-04T19:00:00-05:00']));
        $this->assertSame('The start of the dates must be a date and time with its offset.', $error($times, ['start' => '2026-11-04T23:30:00', 'end' => '2026-11-05T01:00:00Z']));
        $this->assertSame('The end of the dates must be a date and time with its offset.', $error($times, ['start' => '2026-11-04T23:30:00Z', 'end' => '2026-11-05']));
        $this->assertSame('The time zone of the dates is invalid.', $error($times, ['start' => '2026-11-04T23:30:00Z', 'end' => '2026-11-05T01:00:00Z', 'timeZone' => 'Mars/Olympus']));
        // All day: days as bounds
        $this->assertSame(
            ['dates' => ['start' => '2026-11-04', 'end' => '2026-11-04', 'allDay' => true]],
            $this->validate($times, ['dates' => ['start' => '2026-11-04', 'end' => '2026-11-04', 'allDay' => true]]),
        );
        $this->assertSame('The dates must be a date range.', $error($times, ['start' => '2026-11-04', 'end' => '2026-11-04', 'allDay' => 'yes']));

        // Per locale, and in each session
        $this->assertSame(['dates.en'], array_keys($this->errors([DateRange::make('dates')->localized()], ['dates' => ['fr' => ['start' => '2026-11-04', 'end' => '2026-11-04'], 'en' => ['start' => '2026-11-04']]])));
        $sessions = [Sessions::make('sessions')];
        $this->assertSame(['sessions.1.dates'], array_keys($this->errors($sessions, ['sessions' => [
            ['dates' => ['start' => '2026-11-04T19:30:00Z', 'end' => '2026-11-04T21:30:00Z']],
            ['dates' => ['start' => '2026-11-05T21:30:00Z', 'end' => '2026-11-05T19:30:00Z']],
        ]])));
    }

    public function test_credits_are_validated_as_a_list_of_their_fields(): void
    {
        $credits = [Credits::make('credits')->append([Text::make('note')->rules(['max:5'])])];
        $this->assertSame(['credits.0.note'], array_keys($this->errors($credits, ['credits' => [
            ['name' => 'Ada', 'note' => 'Too long'],
        ]])));
    }

    public function test_amounts_follow_the_money_rule(): void
    {
        $fields = [
            Money::make('price'),
            Money::make('fee')->currency('CAD')->min(100)->max(10000),
            Money::make('donation')->currencies(['CAD', 'USD'])->min(500, message: 'Five dollars or more.'),
        ];
        $error = fn (string $name, mixed $value): ?string => $this->errors($fields, [$name => $value])[$name][0] ?? null;

        $this->assertSame(
            ['price' => ['amount' => 125000, 'currency' => 'JPY'], 'fee' => ['amount' => 100, 'currency' => 'CAD'], 'donation' => null],
            $this->validate($fields, ['price' => ['amount' => 125000, 'currency' => 'JPY', 'note' => 'x'], 'fee' => ['amount' => 100.0, 'currency' => 'CAD'], 'donation' => null]),
        );

        $this->assertSame('The amount of the price must be a whole number of the currency\'s minor unit.', $error('price', ['amount' => 12.5, 'currency' => 'CAD']));
        $this->assertSame('The amount of the price must be a whole number of the currency\'s minor unit.', $error('price', ['amount' => '1250', 'currency' => 'CAD']));
        $this->assertSame('The price needs a currency.', $error('price', ['amount' => 1250, 'currency' => null]));
        $this->assertSame('The currency of the price is invalid.', $error('price', ['amount' => 1250, 'currency' => 'cad']));
        $this->assertSame('The currency of the price is invalid.', $error('price', ['amount' => 1250, 'currency' => 'XXX']));
        $this->assertSame('The price must be an amount with its currency.', $error('price', 1250));
        $this->assertSame('The currency of the fee is invalid.', $error('fee', ['amount' => 1250, 'currency' => 'USD']));
        $this->assertSame('The currency of the donation is invalid.', $error('donation', ['amount' => 1250, 'currency' => 'EUR']));

        // min() and max() apply to the amount, in minor units
        $this->assertSame('The fee must be at least 1.00 CAD.', $error('fee', ['amount' => 99, 'currency' => 'CAD']));
        $this->assertSame('The fee must not be greater than 100.00 CAD.', $error('fee', ['amount' => 10001, 'currency' => 'CAD']));
        $this->assertSame('Five dollars or more.', $error('donation', ['amount' => 499, 'currency' => 'USD']));
        $this->assertSame([], $this->errors($fields, ['donation' => ['amount' => 500, 'currency' => 'USD']]));
    }

    public function test_json_values_are_objects_or_arrays(): void
    {
        $fields = [Json::make('metadata')];

        // The text of JSON that doesn't parse, as the field sends it
        $this->assertArrayHasKey('metadata', $this->errors($fields, ['metadata' => '{ "a": 1, }']));
        $this->assertArrayHasKey('metadata', $this->errors($fields, ['metadata' => 12]));
        $this->assertSame(['metadata' => ['a' => ['b' => 1]]], $this->validate($fields, ['metadata' => ['a' => ['b' => 1]]]));
        $this->assertSame(['metadata' => [1, 2]], $this->validate($fields, ['metadata' => [1, 2]]));
        $this->assertSame(['metadata' => null], $this->validate($fields, ['metadata' => null]));
    }

    public function test_tags(): void
    {
        $fields = [
            Tags::make('tags')->max(3),
            Tags::make('sections')->options(['food' => 'Food', 'music' => 'Music'])->allowCustom(false),
        ];

        $this->assertSame(
            ['tags', 'tags.1', 'sections.1'],
            array_keys($this->errors($fields, ['tags' => ['a', ['b'], 'c', 'd'], 'sections' => ['food', 'travel']])),
        );
        $values = $this->validate($fields, ['tags' => [' summer ', 'montreal', 'summer'], 'sections' => ['music']]);
        $this->assertSame(['tags' => [' summer ', 'montreal', 'summer'], 'sections' => ['music']], $values);
        // Saving trims the tags and drops empty and repeated ones
        $this->assertSame(
            ['tags' => ['summer', 'montreal'], 'sections' => ['music']],
            Form::prepare($fields, $values, new SaveContext),
        );
    }

    public function test_locations(): void
    {
        $fields = [Location::make('place')];

        $this->assertSame(
            ['place.lat', 'place.lng'],
            array_keys($this->errors($fields, ['place' => ['lat' => 91, 'lng' => 'east']])),
        );
        $this->assertArrayHasKey('place.lng', $this->errors($fields, ['place' => ['lat' => 45.5]]));
        $this->assertSame(
            ['place' => ['lat' => 45.509595, 'lng' => -73.565912, 'address' => 'Place des Arts, Montréal']],
            $this->validate($fields, ['place' => ['lat' => 45.509595, 'lng' => -73.565912, 'address' => ' Place des Arts, Montréal ', 'zoom' => 3]]),
        );
        $this->assertSame(['place' => ['lat' => 0.0, 'lng' => 0.0]], $this->validate($fields, ['place' => ['lat' => 0, 'lng' => 0, 'address' => '']]));
        $this->assertSame(['place' => null], $this->validate($fields, ['place' => null]));
    }

    public function test_embeds_keep_the_url_and_are_resolved_when_saved(): void
    {
        $resolved = [];
        $this->app->instance(EmbedResolver::class, new class($resolved) implements EmbedResolver
        {
            /**
             * @param  list<string>  $resolved
             */
            public function __construct(private array &$resolved) {}

            public function resolve(string $url): ?array
            {
                $this->resolved[] = $url;

                return str_contains($url, 'youtube')
                    ? ['url' => $url, 'type' => 'video', 'title' => 'A video', 'html' => '<iframe></iframe>']
                    : null;
            }
        });
        $fields = [Embed::make('video')];

        $this->assertArrayHasKey('video.url', $this->errors($fields, ['video' => ['url' => 'javascript:alert(1)']]));
        $this->assertArrayHasKey('video.url', $this->errors($fields, ['video' => ['title' => 'No URL']]));

        // Only the URL comes from the request: the rest is the provider's
        $values = $this->validate($fields, ['video' => ['url' => 'https://www.youtube.com/watch?v=1', 'html' => '<script></script>']]);
        $this->assertSame(['video' => ['url' => 'https://www.youtube.com/watch?v=1']], $values);
        $this->assertSame(
            ['video' => ['url' => 'https://www.youtube.com/watch?v=1', 'type' => 'video', 'title' => 'A video', 'html' => '<iframe></iframe>']],
            Form::prepare($fields, $values, new SaveContext),
        );

        // A URL that can't be resolved is saved alone
        $this->assertSame(
            ['video' => ['url' => 'https://example.com/post']],
            Form::prepare($fields, ['video' => ['url' => 'https://example.com/post']], new SaveContext),
        );

        // An unchanged URL keeps the item's value
        $item = (object) ['video' => ['url' => 'https://example.com/post', 'title' => 'Kept']];
        $this->assertSame(
            ['video' => ['url' => 'https://example.com/post', 'title' => 'Kept']],
            Form::prepare($fields, ['video' => ['url' => 'https://example.com/post']], new SaveContext(FormMode::Update, $item)),
        );
        $this->assertSame(['https://www.youtube.com/watch?v=1', 'https://example.com/post'], $resolved);
        $this->assertSame(['video' => null], Form::prepare($fields, ['video' => null], new SaveContext));
    }

    public function test_an_unchanged_embed_keeps_the_stored_value_of_an_entity_wherever_it_is(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $youtube = ['url' => 'https://www.youtube.com/watch?v=1', 'type' => 'video', 'title' => 'Stored', 'html' => '<iframe></iframe>'];
        // A provider outside `panneau.embeds.providers`: its extra keys can't be resolved again
        $facebook = ['url' => 'https://www.facebook.com/watch/?v=2', 'title' => 'Kept', 'thumbnail_url' => 'https://example.com/2.jpg'];
        $entity = new class($youtube, $facebook)
        {
            /**
             * @param  array<string, string>  $youtube
             * @param  array<string, string>  $facebook
             */
            public function __construct(private array $youtube, private array $facebook) {}

            /** @return array<string, string> */
            public function video(): array
            {
                return $this->youtube;
            }

            /** @return array<string, array<string, string>> */
            public function localizedVideo(): array
            {
                return ['fr' => $this->youtube, 'en' => $this->facebook];
            }

            /** @return array<string, mixed> */
            public function details(): array
            {
                return ['credits' => 'Someone', 'video' => $this->facebook];
            }

            /** @return list<array<string, mixed>> */
            public function blocks(): array
            {
                return [
                    ['type' => 'text', 'body' => 'Hi'],
                    ['type' => 'video', 'video' => ['embed' => $this->youtube]],
                    ['type' => 'video', 'video' => ['embed' => $this->facebook]],
                ];
            }
        };
        $fields = [
            Embed::make('video')->resolveUsing(fn (object $item): mixed => $item->video()),
            Embed::make('localized_video')->localized()->resolveUsing(fn (object $item): mixed => $item->localizedVideo()),
            Group::make('details')->fields([Text::make('credits'), Embed::make('video')])->resolveUsing(fn (object $item): mixed => $item->details()),
            Repeater::make('blocks')->types([
                BlockType::make('text', 'Text', [Text::make('body')]),
                BlockType::make('video', 'Video', [Group::make('video')->fields([Embed::make('embed')])]),
            ])->resolveUsing(fn (object $item): mixed => $item->blocks()),
        ];

        $values = $this->validate($fields, [
            'video' => ['url' => $youtube['url']],
            'localized_video' => ['fr' => ['url' => $youtube['url']], 'en' => ['url' => $facebook['url']]],
            'details' => ['credits' => 'Someone else', 'video' => ['url' => $facebook['url']]],
            'blocks' => [
                ['type' => 'text', 'body' => 'Hi'],
                ['type' => 'video', 'video' => ['embed' => ['url' => $youtube['url']]]],
                ['type' => 'video', 'video' => ['embed' => ['url' => $facebook['url']]]],
            ],
        ]);

        $this->assertSame([
            'video' => $youtube,
            'localized_video' => ['fr' => $youtube, 'en' => $facebook],
            'details' => ['credits' => 'Someone else', 'video' => $facebook],
            'blocks' => [
                ['type' => 'text', 'body' => 'Hi'],
                ['type' => 'video', 'video' => ['embed' => $youtube]],
                ['type' => 'video', 'video' => ['embed' => $facebook]],
            ],
        ], Form::prepare($fields, $values, new SaveContext(FormMode::Update, $entity)));
        Http::assertNothingSent();
    }

    public function test_the_providers_of_an_embed_are_checked_with_its_resolved_url(): void
    {
        $resolved = [];
        $this->app->instance(EmbedResolver::class, new class($resolved) implements EmbedResolver
        {
            /**
             * @param  list<string>  $resolved
             */
            public function __construct(private array &$resolved) {}

            public function resolve(string $url): ?array
            {
                $this->resolved[] = $url;

                return match (true) {
                    str_contains($url, 'youtube') => ['url' => $url, 'type' => 'video', 'provider' => 'YouTube'],
                    str_contains($url, 'vimeo') => ['url' => $url, 'type' => 'video', 'provider' => 'Vimeo'],
                    str_contains($url, 'spotify') => ['url' => $url, 'type' => 'audio', 'provider' => 'Spotify'],
                    default => null,
                };
            }
        });
        $fields = [
            Embed::make('trailer')->providers(['youtube', 'Vimeo']),
            Embed::make('playlist')->providers(['Spotify'], 'A Spotify playlist, please.'),
            Embed::make('video'),
        ];

        $this->assertSame(
            ['trailer' => ['url' => 'https://www.youtube.com/watch?v=1']],
            $this->validate($fields, ['trailer' => ['url' => 'https://www.youtube.com/watch?v=1', 'provider' => 'Spotify']]),
        );
        $this->assertSame(['trailer' => ['url' => 'https://vimeo.com/1']], $this->validate($fields, ['trailer' => ['url' => 'https://vimeo.com/1']]));
        // The provider comes from the resolver, never from the request
        $this->assertSame(
            ['trailer' => ['The trailer must come from youtube or Vimeo.']],
            $this->errors($fields, ['trailer' => ['url' => 'https://open.spotify.com/1', 'provider' => 'YouTube']]),
        );
        $this->assertSame(
            ['trailer' => ["The trailer can't be embedded."]],
            $this->errors($fields, ['trailer' => ['url' => 'https://example.com/post']]),
        );
        $this->assertSame(
            ['playlist' => ['A Spotify playlist, please.']],
            $this->errors($fields, ['playlist' => ['url' => 'https://www.youtube.com/watch?v=1']]),
        );
        // A field without the rule accepts any URL, without resolving it
        $resolved = [];
        $this->assertSame(['video' => ['url' => 'https://example.com/post']], $this->validate($fields, ['video' => ['url' => 'https://example.com/post']]));
        $this->assertSame(['trailer' => null], $this->validate($fields, ['trailer' => null]));
        $this->assertSame([], $resolved);
    }
}
