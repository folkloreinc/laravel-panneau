<?php

// The 1.x contracts that 5.x doesn't have (V1::CONTRACTS), empty, so that a 1.x project's
// classes that implement them load while the project is upgraded. Loaded by V1Shims only.

namespace Panneau\Contracts;

if (! interface_exists(ResourceItem::class, false)) {
    interface ResourceItem {}
}
if (! interface_exists(Repository::class, false)) {
    interface Repository {}
}
if (! interface_exists(Resource::class, false)) {
    interface Resource {}
}
if (! interface_exists(ResourceType::class, false)) {
    interface ResourceType {}
}
if (! interface_exists(Field::class, false)) {
    interface Field {}
}
if (! interface_exists(Form::class, false)) {
    interface Form {}
}
if (! interface_exists(HasResourceType::class, false)) {
    interface HasResourceType {}
}
if (! interface_exists(Definition::class, false)) {
    interface Definition {}
}
if (! interface_exists(Intl::class, false)) {
    interface Intl {}
}
if (! interface_exists(PanneauIntl::class, false)) {
    interface PanneauIntl {}
}
if (! interface_exists(Router::class, false)) {
    interface Router {}
}
