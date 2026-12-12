<?php

namespace Database\Factories;

use App\Models\Ensemble;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Ensemble>
 */
class EnsembleFactory extends Factory
{
    /** @var array<string, true> */
    protected array $usedSlugs = [];

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => $this->uniqueName(),
            'slug' => fn (array $attributes) => Str::slug($attributes['name']),
            'image' => $this->faker->imageUrl(),
            'show' => true,
            'seating_plan_enabled' => $this->faker->boolean(),
        ];
    }

    public function hidden(): static
    {
        return $this->state(['show' => false]);
    }

    /**
     * Generate a name whose slug no existing ensemble, nor one made earlier in the same batch, has,
     * without relying on Faker's bounded unique pool.
     */
    protected function uniqueName(): string
    {
        do {
            $name = ucfirst($this->faker->words(2, true));
            $slug = Str::slug($name);
        } while (isset($this->usedSlugs[$slug]) || Ensemble::withTrashed()->where('slug', $slug)->exists());

        $this->usedSlugs[$slug] = true;

        return $name;
    }
}
