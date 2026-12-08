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
            'type' => User::TYPE_ADMIN,
            'status' => User::STATUS_ACTIVE,
            'name' => $this->faker->name(),
            'email' => $this->faker->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            // Consented to the current notice, so tests reach the modules; see withoutPrivacyConsent().
            'privacy_consent_at' => now(),
            'privacy_consent_version' => (string) config('eoffering.privacy_notice_version'),
        ];
    }

    /** A user who has not yet accepted the Data Privacy Notice (e.g. at first sign-in). */
    public function withoutPrivacyConsent()
    {
        return $this->state(fn (array $attributes) => [
            'privacy_consent_at' => null,
            'privacy_consent_version' => null,
        ]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified()
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
