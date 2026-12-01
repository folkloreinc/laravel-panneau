<?php

namespace App\Boot;

use Panneau\Contracts\Repository;
use Panneau\Contracts\ResourceItem;

// A model of a 1.x project that a package resolves at boot (#192)
interface MediaContract extends ResourceItem {}

class Media implements MediaContract, Repository {}
