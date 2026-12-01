<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** A verified, located adult in Lahore who wants to meet women. */
    protected function man(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'gender' => 'male',
            'interested_in' => 'female',
            'birthdate' => now()->subYears(28)->toDateString(),
            'latitude' => 31.520,
            'longitude' => 74.358,
        ], $attributes));
    }

    /** A verified woman in Lahore who wants to meet men. */
    protected function woman(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'gender' => 'female',
            'interested_in' => 'male',
            'birthdate' => now()->subYears(26)->toDateString(),
            'latitude' => 31.530,
            'longitude' => 74.370,
        ], $attributes));
    }
}
