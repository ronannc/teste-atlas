<?php

namespace Database\Factories;

use App\Enums\RoleName;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Atribui uma role (que precisa existir: rode o RolePermissionSeeder antes).
     */
    public function withRole(RoleName $role): static
    {
        return $this->afterCreating(fn (User $user) => $user->assignRole($role));
    }

    public function admin(): static
    {
        return $this->withRole(RoleName::Admin);
    }

    public function organizer(): static
    {
        return $this->withRole(RoleName::Organizer);
    }

    public function customer(): static
    {
        return $this->withRole(RoleName::Customer);
    }

    /**
     * CPF válido de teste (padrão do projeto), gravado protegido.
     */
    public function withCpf(string $cpf = '529.982.247-25'): static
    {
        return $this->afterMaking(fn (User $user) => $user->setCpf($cpf));
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
