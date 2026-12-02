<?php

namespace App\Models;

use Acme\Widgets\Item;
use Illuminate\Database\Eloquent\Model;
use Panneau\Contracts\ResourceItem;

class Post extends Model implements ResourceItem, Item
{
}
