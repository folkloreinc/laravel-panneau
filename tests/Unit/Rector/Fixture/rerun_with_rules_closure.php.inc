<?php

namespace App\Panneau\Resources;

use Panneau\Resources\Resource;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Panneau\Fields\Text;

class Items extends Resource
{
    public function fields(): array
    {
        return [
            // TODO(panneau-5): 'handle' gets its rules from a closure (withRules()): 5.x calls it with a Panneau\Forms\ValidationContext, not the request. Use $context->item for the item being updated, such as ->ignore($context->item?->id)
            Text::make('handle')->rules(fn ($request) => [
                Rule::unique('items', 'handle')->ignore($request->route('id')),
            ]),
            // TODO(panneau-5): 'code' gets its rules from a closure (withRules()): 5.x calls it with a Panneau\Forms\ValidationContext, not the request. Use $context->item for the item being updated, such as ->ignore($context->item?->id)
            Text::make('code')->rules(function (Request $request) {
                return [Rule::unique('items', 'code')->ignore($request->route('id'))];
            }),
            // TODO(panneau-5): 'slug' gets its rules from a closure (withRules()): 5.x calls it with a Panneau\Forms\ValidationContext, not the request. Use $context->item for the item being updated, such as ->ignore($context->item?->id)
            Text::make('slug')->rules($this->slugRules(...)),
            Text::make('name')->rules(['max:100']),
        ];
    }

    public function slugRules(Request $request): array
    {
        return [Rule::unique('items', 'slug')->ignore($request->route('id'))];
    }
}

?>
-----
<?php

namespace App\Panneau\Resources;

use Panneau\Resources\Resource;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Panneau\Fields\Text;

class Items extends Resource
{
    public function fields(): array
    {
        return [
            // TODO(panneau-5): 'handle' gets its rules from a closure (withRules()): 5.x calls it with a Panneau\Forms\ValidationContext, not the request. Use $context->item for the item being updated, such as ->ignore($context->item?->id)
            Text::make('handle')->rules(fn ($request) => [
                Rule::unique('items', 'handle')->ignore($request->route('id')),
            ]),
            // TODO(panneau-5): 'code' gets its rules from a closure (withRules()): 5.x calls it with a Panneau\Forms\ValidationContext, not the request. Use $context->item for the item being updated, such as ->ignore($context->item?->id)
            Text::make('code')->rules(function (Request $request) {
                return [Rule::unique('items', 'code')->ignore($request->route('id'))];
            }),
            // TODO(panneau-5): 'slug' gets its rules from a closure (withRules()): 5.x calls it with a Panneau\Forms\ValidationContext, not the request. Use $context->item for the item being updated, such as ->ignore($context->item?->id)
            Text::make('slug')->rules($this->slugRules(...)),
            Text::make('name')->rules(['max:100']),
        ];
    }

    public function slugRules(Request $request): array
    {
        return [Rule::unique('items', 'slug')->ignore($request->route('id'))];
    }
}

?>
