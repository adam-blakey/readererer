<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Timebox;
use Laravel\Pennant\Feature;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Views reference the Vite manifest; tests should not require built assets.
        $this->withoutVite();

        config(['app.readererer_feature_flags' => array_fill_keys(Feature::defined(), ['enabled' => false])]);

        Http::preventStrayRequests();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response()]);

        $this->app->instance(Timebox::class, new class extends Timebox
        {
            /** @var list<int> */
            public array $durations = [];

            public function call(callable $callback, int $microseconds)
            {
                $this->durations[] = $microseconds;

                return $callback($this);
            }
        });
    }
}
