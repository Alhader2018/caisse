<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<\App\Models\User>
 */
class UserFactory extends Factory
{
    public function definition(): array
    {
        return [
            'username' => 'u' . Str::lower(Str::random(8)),
            'nom' => fake()->name(),
            'password' => 'password123',
            'role' => 'admin',
            'tete_de_pont_id' => null,
            'actif' => true,
        ];
    }
}
