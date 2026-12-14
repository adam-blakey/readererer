<?php

use App\Models\Ensemble;
use App\Models\User;
use Faker\Factory;
use Faker\Generator;
use Faker\Provider\Base;
use Illuminate\Database\Eloquent\Factories\HasFactory;

test('every factory creates its model', function (string $factory) {
    $model = $factory::new()->create();

    expect($model)->toBeInstanceOf($factory::new()->modelName());
    expect($model->exists)->toBeTrue();
})->with('factories');

test('every model with the HasFactory trait has a factory', function (string $model) {
    expect($model::factory()->create()->exists)->toBeTrue();
})->with('models with factories');

dataset('factories', function () {
    return collect(glob(dirname(__DIR__, 2).'/database/factories/*Factory.php'))
        ->map(fn (string $path) => 'Database\\Factories\\'.basename($path, '.php'))
        ->all();
});

dataset('models with factories', function () {
    return collect(glob(dirname(__DIR__, 2).'/app/Models/*.php'))
        ->map(fn (string $path) => 'App\\Models\\'.basename($path, '.php'))
        ->filter(fn (string $model) => in_array(HasFactory::class, class_uses_recursive($model), true))
        ->values()
        ->all();
});

test('a batch of ensembles never repeats a slug when Faker repeats a name', function () {
    $faker = Factory::create();
    $faker->addProvider(new class($faker) extends Base
    {
        private int $calls = 0;

        public function words($nb = 3, $asText = false): string
        {
            return ++$this->calls <= 2 ? 'ad sit' : 'other name '.$this->calls;
        }
    });
    app()->instance(Generator::class, $faker);

    $slugs = Ensemble::factory(2)->create()->pluck('slug');

    expect($slugs->unique())->toHaveCount(2);
});

test('a batch of users never repeats a username when Faker repeats one', function () {
    $faker = Factory::create();
    $faker->addProvider(new class($faker) extends Base
    {
        private int $calls = 0;

        public function userName(): string
        {
            return ++$this->calls <= 2 ? 'same.name' : 'other.name'.$this->calls;
        }
    });
    app()->instance(Generator::class, $faker);

    $usernames = User::factory(2)->create()->pluck('username');

    expect($usernames->unique())->toHaveCount(2);
});
