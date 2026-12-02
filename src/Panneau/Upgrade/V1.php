<?php

namespace Panneau\Upgrade;

/**
 * What the upgrade knows of laravel-panneau 1.3 and 1.4: their classes, and what each becomes in
 * 5.x. Those of laravel-folklore 1.1 are in `Legacy\LaravelFolklore`.
 *
 * @internal
 */
final class V1
{
    public const RESOURCE = 'Panneau\\Support\\Resource';

    public const RESOURCE_TYPE = 'Panneau\\Support\\ResourceType';

    public const RESOURCE_TYPE_CONTRACT = 'Panneau\\Contracts\\ResourceType';

    public const FIELD = 'Panneau\\Support\\Field';

    public const LOCALIZED_FIELD = 'Panneau\\Support\\LocalizedField';

    public const RESOURCE_CONTROLLER = 'Panneau\\Http\\Controllers\\ResourceController';

    public const CONTROLLER = 'Panneau\\Http\\Controllers\\Controller';

    public const DEFINITION = 'Panneau\\Definition';

    public const DEFINITION_CONTRACT = 'Panneau\\Contracts\\Definition';

    public const COMPOSERS = ['Panneau\\Composers\\AppComposer', 'Panneau\\Composers\\PanneauComposer'];

    /**
     * Words of the names of the date fields that start and end a range (`starts_at` and
     * `ends_at`, `date_start` and `date_end`): `--check` suggests a `DateRange` for such a pair.
     */
    public const RANGE_STARTS = ['start', 'starts', 'begin', 'begins', 'from'];

    public const RANGE_ENDS = ['end', 'ends', 'until', 'to'];

    public const DATE_RANGE_TARGET = 'DateRange (one value, { start, end }) with the AsDateRange cast on the same two columns: not automatic, the two fields become one (panneau-js decision 0053)';

    /**
     * A currency in the strings of a `Number` field (its suffix, prefix or label): `--check`
     * suggests a `Money`.
     */
    public const CURRENCY_MARKER = '/[$€£¥]|\b(CAD|USD|EUR|GBP|CHF|JPY|AUD)\b/u';

    public const MONEY_TARGET = 'Money with the AsMoney cast, in minor units: not automatic, convert the amounts with panneau:convert-money (panneau-js decision 0053)';

    public const GROUP_BUILT_IN = 'built-in';

    public const GROUP_ITEMS = 'Items';

    public const GROUP_FIELDS = 'Fields';

    public const GROUP_RELATION = 'ResourceItem and ResourceItems';

    public const GROUP_LOCALIZED = 'Localized';

    public const GROUP_FIELD = 'Field';

    /**
     * The groups of 1.x fields, in the order `--check` lists them.
     */
    public const FIELD_GROUPS = [self::GROUP_ITEMS, self::GROUP_FIELDS, self::GROUP_RELATION, self::GROUP_LOCALIZED, self::GROUP_FIELD, self::GROUP_BUILT_IN];

    /**
     * Field classes: their component, what they become, and their group.
     *
     * @var array<string, array{string, string, string}>
     */
    public const FIELDS = [
        'Panneau\\Fields\\Text' => ['text', 'Text (Textarea with isTextarea())', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Html' => ['html', 'RichText', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Email' => ['email', 'Email', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Url' => ['url', 'Url', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Telephone' => ['telephone', 'Tel (values in E.164, +15145550199: list the columns of the numbers kept as typed in panneau.phones.columns, then run panneau:convert-phones; for an extension kept in its own column, add extension() and list the number as \'table.phone\' => [\'extension\' => \'its_column\'] to merge it)', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Password' => ['password', 'Password->hashed(false) when the repository hashes, as in 1.x (the Rector rules write it)', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Number' => ['number', 'Number', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Color' => ['color', 'Color', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Date' => ['date', 'Date', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\DateTime' => ['date-time', 'DateTime', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Select' => ['select', 'Select', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Radios' => ['radios', 'Select', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Toggle' => ['toggle', 'Boolean', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Embed' => ['embed', 'Embed', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Upload' => ['upload', 'Media', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Uploads' => ['items', 'Media->multiple()', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Media' => ['media', 'Media', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Medias' => ['items', 'Media->multiple()', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Image' => ['image', 'Image', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\ImageUpload' => ['image_upload', 'Image', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Images' => ['items', 'Image->multiple()', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Video' => ['video', "Media->accept(['video/*'])", self::GROUP_BUILT_IN],
        'Panneau\\Fields\\VideoUpload' => ['video_upload', "Media->accept(['video/*'])", self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Videos' => ['items', "Media->accept(['video/*'])->multiple()", self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Audio' => ['audio', "Media->accept(['audio/*'])", self::GROUP_BUILT_IN],
        'Panneau\\Fields\\AudioUpload' => ['audio_upload', "Media->accept(['audio/*'])", self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Audios' => ['items', "Media->accept(['audio/*'])->multiple()", self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Document' => ['document', 'Media, on a library of documents', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\DocumentUpload' => ['document_upload', 'Media, on a library of documents', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Documents' => ['items', 'Media->multiple(), on a library of documents', self::GROUP_BUILT_IN],
        'Panneau\\Fields\\Items' => ['items', 'Repeater', self::GROUP_ITEMS],
        'Panneau\\Fields\\Fields' => ['fields', 'Group', self::GROUP_FIELDS],
        'Panneau\\Fields\\Item' => ['item', 'Relation', self::GROUP_RELATION],
        'Panneau\\Fields\\ResourceItem' => ['resource-item', 'Relation', self::GROUP_RELATION],
        'Panneau\\Fields\\ResourceItems' => ['items', 'Relation->multiple()', self::GROUP_RELATION],
        'Panneau\\Fields\\TextLocalized' => ['localized', 'Text->localized() (Textarea with isTextarea())', self::GROUP_LOCALIZED],
        'Panneau\\Fields\\HtmlLocalized' => ['localized', 'RichText->localized()', self::GROUP_LOCALIZED],
        'Panneau\\Fields\\UrlLocalized' => ['localized', 'Url->localized()', self::GROUP_LOCALIZED],
        'Panneau\\Fields\\EmbedLocalized' => ['localized', 'Embed->localized()', self::GROUP_LOCALIZED],
        'Panneau\\Fields\\UploadLocalized' => ['localized', 'Media->localized()', self::GROUP_LOCALIZED],
        'Panneau\\Fields\\MediaLocalized' => ['localized', 'Media->localized()', self::GROUP_LOCALIZED],
        'Panneau\\Fields\\ImageLocalized' => ['localized', 'Image->localized()', self::GROUP_LOCALIZED],
        'Panneau\\Fields\\VideoLocalized' => ['localized', "Media->accept(['video/*'])->localized()", self::GROUP_LOCALIZED],
        'Panneau\\Fields\\AudioLocalized' => ['localized', "Media->accept(['audio/*'])->localized()", self::GROUP_LOCALIZED],
        'Panneau\\Fields\\DocumentLocalized' => ['localized', 'Media->localized(), on a library of documents', self::GROUP_LOCALIZED],
        self::LOCALIZED_FIELD => ['localized', 'the 5.x field of field(), ->localized()', self::GROUP_LOCALIZED],
        self::FIELD => ['', 'manual: a built-in type, or a field type with a JS plugin', self::GROUP_FIELD],
    ];

    /**
     * Static properties of 1.x resources, and what they become.
     *
     * @var array<string, string>
     */
    public const RESOURCE_PROPERTIES = [
        'repository' => 'repository()',
        'jsonResource' => 'toItem(), which resolves the JsonResource',
        'jsonCollection' => 'nothing: lists serialize each item like a single item',
        'controller' => 'hooks (creating(), updating(), saved()…) and actions: see the controllers',
        'types' => 'types(), whose ResourceTypes the Rector rules convert',
        'settings' => 'see the settings',
        'index' => 'list()',
        'components' => 'manual: a JS plugin',
        'forms' => 'layout()',
        'attributes' => 'manual: settings() or a JS plugin',
        'onlyDeclaredFields' => 'nothing: 5.x only saves declared fields',
    ];

    /**
     * Settings of 1.x resources, and what they become.
     *
     * @var array<string, string>
     */
    public const RESOURCE_SETTINGS = [
        'hideInNavbar' => 'manual: the navigation is not configurable yet in 5.x',
        'indexIsPaginated' => 'manual: 5.x lists are paginated',
        'canCreate' => 'the create ability of the policy',
    ];

    /**
     * The defaults of the settings of 1.x resources.
     *
     * @var array<string, bool>
     */
    public const RESOURCE_DEFAULT_SETTINGS = [
        'hideInNavbar' => false,
        'indexIsPaginated' => true,
        'canCreate' => true,
    ];

    /**
     * Methods of 1.x ResourceController that subclasses override, and what they become.
     *
     * @var array<string, string>
     */
    public const CONTROLLER_METHODS = [
        'getResourceFromRequest' => 'nothing: the resource comes from the route',
        'getIndexQueryFromRequest' => 'scope(), or the filters of list()',
        'getStoreDataFromRequest' => 'creating()',
        'getUpdateDataFromRequest' => 'updating()',
        'getDeclaredFieldsData' => 'nothing: 5.x only saves declared fields',
        'getPageFromRequest' => 'nothing: the protocol\'s page',
        'getPageCountFromRequest' => 'nothing: the protocol\'s perPage',
        'isPaginated' => 'nothing: lists are paginated',
        'getCloneJsonResourceFromItem' => 'duplicated(), once the resource opts in with duplication()',
        'authorizeResourceAction' => 'the policy',
        'authorizeItemAction' => 'the policy',
        'index' => 'list() and scope()',
        'show' => 'toItem()',
        'store' => 'creating() and created()',
        'update' => 'updating() and updated()',
        'destroy' => 'deleting() and deleted()',
        'delete' => 'deleting() and deleted(), or a DeleteAction subclass to change the confirmation',
        'duplicate' => 'duplicating() and duplicated(), once the resource opts in with duplication()',
        'clone' => 'duplicating() and duplicated(), once the resource opts in with duplication()',
        'create' => 'nothing: the app renders forms',
        'edit' => 'nothing: the app renders forms',
    ];

    /**
     * Static methods that configure 1.x classes at boot, and what replaces them.
     *
     * @var array<string, string>
     */
    public const RESOLVERS = [
        'Panneau\\Support\\LocalizedField::setLocalesResolver' => "'locales' in config/panneau.php",
        'Panneau\\Fields\\Upload::setEndpoint' => "nothing: uploads are 'uploads' in config/panneau.php",
        'Panneau\\Fields\\Upload::setEndpointResolver' => "nothing: uploads are 'uploads' in config/panneau.php",
        'Panneau\\Fields\\Item::setRequestUrlResolver' => 'nothing: relations read their resource',
    ];

    /**
     * A name of 5.x code: a class of `Panneau\\Resources`, `Lists`, `Forms` or `Layout`, which 1.x
     * doesn't have, imported or fully qualified, but not `Folklore\\Panneau\\…`. See isFiveXCode().
     */
    public const FIVE_X_NAME_PATTERN = '/(?<![\\w\\\\])\\\\?Panneau\\\\(Resources|Lists|Forms|Layout)\\\\/';

    /**
     * Builder methods of 1.x fields: the 5.x method (null: removed), and what's left to do, with
     * the field's name for `%s`. `FieldCallsRector` converts them, and `--check` lists those it
     * didn't, called on a 5.x field class.
     *
     * @var array<string, array{0: string|null, 1?: string}>
     */
    public const FIELD_METHODS = [
        'withTransLabel' => ['label'],
        'withLabel' => ['label'],
        'withTransHelpText' => ['help'],
        'withHelpText' => ['help'],
        'isRequired' => ['required'],
        'isNotRequired' => [null],
        'isDisabled' => ['readOnly'],
        'isEnabled' => [null],
        'isText' => [null],
        'isNullable' => [null],
        'isNotNullable' => [null],
        'showInForm' => [null],
        // A TODO in a group or a block, where notInForm() doesn't apply (#357)
        'hideInForm' => ['notInForm'],
        'withFields' => ['fields'],
        // onlyForTypes() and exceptForTypes() are 5.x methods, with the same ids
        'onlyTypes' => [null, '%s was only for some types (onlyTypes()): onlyForTypes()'],
        'exceptTypes' => [null, '%s was not for some types (exceptTypes()): exceptForTypes()'],
        'withDefaultValue' => ['default'],
        'withOptions' => ['options'],
        'withRules' => ['rules'],
        'withSettings' => ['settings'],
        'withResource' => ['resource'],
        'withButton' => [null],
        'withoutReset' => [null],
        'uploadOnly' => [null],
        'withEndpoint' => [null],
        'withAttributes' => [null, '%s had attributes for the JS (withAttributes()): settings(), or a JS plugin'],
        'withComponents' => [null, '%s had its own components (withComponents()): a JS plugin'],
        'withComponent' => [null, '%s had its own component (withComponent()): a JS plugin'],
        'withSiblingFields' => [null, '%s had sibling fields (withSiblingFields()): the layout()'],
        'withQuery' => [null, '%s had a query (withQuery()): the scope() of the related resource'],
        'withTypes' => [null, '%s had types (withTypes()): a resource whose scope() has the types'],
        'withoutType' => [null, "%s left out a type (withoutType()): exceptTypes('id'), by id"],
    ];

    /**
     * Public methods of 1.x fields that 5.x fields have under the same name: getters in 1.x
     * (`label(): string`, `required(): bool`), setters in 5.x. A chain that calls them may be
     * either.
     */
    public const FIELD_GETTERS = ['label', 'required', 'fields', 'options', 'resource', 'rules', 'settings'];

    /**
     * The macros of the URL generator, of routes and of requests that 1.x registers besides
     * `REQUEST_MACROS` (`resource()` takes no arguments), and what replaces them.
     *
     * @var array<string, string>
     */
    public const ROUTE_MACROS = [
        'resourceRoute' => "route('panneau.api.resources.…', ['resource' => …]): the routes are panneau.app and panneau.api.*",
        'resource' => "\$request->route('resource'), the id of the resource, and ResourceRegistry::find() for the resource",
    ];

    /**
     * Request macros of 1.x, and what replaces them.
     *
     * @var array<string, string>
     */
    public const REQUEST_MACROS = [
        'isPanneau' => "\$request->routeIs('panneau.*')",
        'isPanneauIndex' => "\$request->routeIs('panneau.api.resources.index')",
        'isPanneauStore' => "\$request->routeIs('panneau.api.resources.store')",
        'isPanneauDelete' => "\$request->routeIs('panneau.api.resources.destroy')",
        'isInPanneau' => "\$request->routeIs('panneau.*') && \$request->user()?->can('viewPanneau')",
    ];

    /**
     * Helpers of 1.x, and what replaces them.
     *
     * @var array<string, string>
     */
    public const HELPERS = [
        'panneau_route' => "route('panneau.…'): the routes are panneau.app and panneau.api.*",
        'panneau_resource_route' => "route('panneau.api.resources.…', ['resource' => …])",
    ];

    /**
     * Contracts of 1.x that 5.x doesn't have, and what replaces them. Loading a class of the
     * project that extends or implements one is a fatal error once 5.x is installed, in the site
     * as in the admin. `Panneau\Contracts\Panneau` is left out: 5.x has a contract of that name.
     *
     * @var array<string, string>
     */
    public const CONTRACTS = [
        'Panneau\\Contracts\\ResourceItem' => 'nothing: 5.x items are any object',
        'Panneau\\Contracts\\Repository' => 'a resource reads a Panneau\\Contracts\\ResourceRepository',
        'Panneau\\Contracts\\Resource' => 'Panneau\\Resources\\Resource',
        self::RESOURCE_TYPE_CONTRACT => 'Panneau\\Resources\\ResourceType',
        'Panneau\\Contracts\\Field' => 'Panneau\\Fields\\Field',
        'Panneau\\Contracts\\Form' => 'nothing: forms are the layout() of a resource',
        'Panneau\\Contracts\\HasResourceType' => 'nothing: the resource reads the type of an item with typeOf(), its type attribute by default',
        self::DEFINITION_CONTRACT => "nothing: the name goes to 'name' in config/panneau.php",
        'Panneau\\Contracts\\Intl' => 'nothing: labels are set with __()',
        'Panneau\\Contracts\\PanneauIntl' => 'nothing: labels are set with __()',
        'Panneau\\Contracts\\Router' => 'Panneau::routes()',
    ];

    /**
     * The short name of a 1.x block type (`TextBlock`, `QuoteBlockType`, `BlockImage`): a type
     * named so becomes a `BlockType` of a repeater rather than a resource type. `Block` has to be
     * a word at the start or the end of the name, so `BlockedUserType` or a type of an
     * `App\\Blocks` namespace stays a resource type (#363).
     */
    public const BLOCK_TYPE_PATTERN = '/^Block(?=[A-Z])|Block(ResourceType|Type)?$/';

    /**
     * Files that projects generated, now provided by the package, by class name.
     *
     * @var array<string, string>
     */
    public const GENERATED_CLASSES = [
        'HomeController' => 'the page of the app (panneau.app)',
        'AccountController' => 'the account of the app (not built yet)',
        'UploadController' => "direct uploads ('uploads' in config/panneau.php)",
        'UploadRequest' => "direct uploads ('uploads' in config/panneau.php)",
        'AccountUpdateRequest' => 'the account of the app (not built yet)',
        'PanneauPolicy' => 'the viewPanneau gate, and a policy per item class',
        'AppComposer' => 'manual: what it adds to the page (the user, props) goes to the boot config or a JS plugin, then delete it',
        'PanneauComposer' => 'manual: what it adds to the page (the user, props) goes to the boot config or a JS plugin, then delete it',
        'PanneauDefinition' => "manual: its name goes to 'name' in config/panneau.php; its pages, menus and home wait for the pages of 5.x",
    ];

    /**
     * Keys of 1.x configs that 5.x configs don't have, to tell them apart.
     */
    public const CONFIG_KEYS = ['routes', 'intl', 'only_declared_fields'];

    /**
     * Whether a file is 5.x code: its code, not its comments, names a class of 5.x
     * (`FIVE_X_NAME_PATTERN`). `FieldCallsRector` and `--check` leave its fields alone.
     */
    public static function isFiveXCode(string $content): bool
    {
        $code = '';
        foreach (token_get_all($content) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        return preg_match(self::FIVE_X_NAME_PATTERN, $code) === 1;
    }
}
