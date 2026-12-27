<?php

namespace App\Providers;

use App\Faker\PlaceHoldImageFakerProvider;
use Faker\Factory as FakerFactory;
use Faker\Generator as FakerGenerator;
use Illuminate\Support\ServiceProvider;

class FakerServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->app->singleton(FakerGenerator::class, function () {
            $faker = FakerFactory::create();

            $faker->addProvider(new PlaceHoldImageFakerProvider($faker));

            return $faker;
        });
    }
}
