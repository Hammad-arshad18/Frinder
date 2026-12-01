<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    public const INTERESTS = [
        'Coffee', 'Hiking', 'Travel', 'Cooking', 'Photography', 'Gaming', 'Yoga', 'Music',
        'Books', 'Movies', 'Art', 'Running', 'Cricket', 'Football', 'Dogs', 'Cats',
        'Foodie', 'Dancing', 'Tech', 'Fashion', 'Gym', 'Poetry', 'Board games', 'Road trips',
    ];

    public const PROMPTS = [
        'My ideal Sunday' => ['Chai, a long walk and zero plans.', 'Farmers market then a nap.', 'Cooking something new for friends.'],
        'Two truths and a lie' => ['I\'ve climbed a volcano, I hate pizza, I speak 3 languages.', 'I can juggle, I\'ve met a president, I\'m scared of ducks.'],
        'I\'m looking for' => ['Someone who laughs at their own jokes.', 'A partner in crime for spontaneous road trips.', 'Good conversation and better food.'],
        'Green flags I look for' => ['Kind to waiters.', 'Texts back. Simple as that.', 'Has a hobby they\'d talk about for hours.'],
    ];

    public function definition(): array
    {
        // Pick question keys first: random() on the keyed array would re-index and lose the questions.
        $prompts = collect(array_keys(self::PROMPTS))
            ->random(2)
            ->map(fn (string $question) => ['question' => $question, 'answer' => fake()->randomElement(self::PROMPTS[$question])])
            ->values()
            ->all();

        return [
            'name' => fake()->firstName(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'birthdate' => fake()->dateTimeBetween('-40 years', '-19 years')->format('Y-m-d'),
            'gender' => fake()->randomElement(['male', 'female']),
            'interested_in' => fake()->randomElement(['male', 'female', 'everyone']),
            'bio' => fake()->sentence(12),
            'city' => fake()->city(),
            'job_title' => fake()->optional(0.7)->jobTitle(),
            'interests' => fake()->randomElements(self::INTERESTS, fake()->numberBetween(3, 6)),
            'prompts' => $prompts,
            'relationship_goal' => fake()->randomElement(User::RELATIONSHIP_GOALS),
            'height_cm' => fake()->numberBetween(150, 195),
            'last_active_at' => now()->subMinutes(fake()->numberBetween(0, 60 * 24 * 7)),
        ];
    }

    public function unverified(): static
    {
        return $this->state(fn () => ['email_verified_at' => null]);
    }

    /** Place the user near a point (rounded like real device locations). */
    public function near(float $lat, float $lng, float $radiusKm = 20): static
    {
        return $this->state(function () use ($lat, $lng, $radiusKm) {
            $distance = $radiusKm * sqrt(fake()->randomFloat(4, 0, 1));
            $bearing = deg2rad(fake()->randomFloat(2, 0, 360));

            return [
                'latitude' => round($lat + ($distance / 111) * cos($bearing), 3),
                'longitude' => round($lng + ($distance / (111 * cos(deg2rad($lat)))) * sin($bearing), 3),
                'location_updated_at' => now(),
            ];
        });
    }
}
