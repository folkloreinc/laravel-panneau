<?php

namespace App\Providers;

use Acme\Widgets\Fields\Gallery;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot()
    {
        Gallery::setDisk('s3');
        Gallery::setThumbnails(true);
    }
}
