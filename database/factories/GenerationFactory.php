<?php

namespace Database\Factories;

use App\Enums\ErrorSource;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Estimates below are the real ones for a 20-character medium 1024x1024 prompt.
 *
 * @extends Factory<Generation>
 */
class GenerationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'user_id' => User::factory(),
            'status' => GenerationStatus::Submitting,
            'prompt' => 'a lighthouse at dawn',
            'size' => '1024x1024',
            'quality' => 'medium',
            'reference_images' => [],
            'estimated_cost_min_nano' => 46520000,
            'estimated_cost_max_nano' => 69030000,
            'estimated_charge_min_nano' => 58150000,
            'estimated_charge_max_nano' => 86287500,
        ];
    }

    public function queued(): static
    {
        return $this->state(fn () => [
            'status' => GenerationStatus::Queued,
            'pixelforge_id' => 'gen_'.Str::random(12),
            'submitted_at' => now(),
            'rates' => self::rates(),
        ]);
    }

    public function processing(): static
    {
        return $this->queued()->state(fn () => [
            'status' => GenerationStatus::Processing,
            'started_at' => now(),
        ]);
    }

    public function succeeded(): static
    {
        return $this->processing()->state(fn () => [
            'status' => GenerationStatus::Succeeded,
            'input_text_tokens' => 5,
            'input_image_tokens' => 0,
            'output_tokens' => 1100,
            'reasoning_tokens' => 1000,
            'provider_cost_nano' => 56525000,
            'charge_nano' => 70656250,
            'image_url' => 'https://images.example.test/image.png',
            'image_url_expires_at' => now()->addDay(),
            'completed_at' => now(),
        ]);
    }

    public function failed(): static
    {
        return $this->processing()->state(fn () => [
            'status' => GenerationStatus::Failed,
            'error_source' => ErrorSource::Provider,
            'error_code' => 'generation_failed',
            'error_message' => "Pixelforge couldn't generate this image. You were not charged.",
            'provider_cost_nano' => 0,
            'charge_nano' => 0,
            'completed_at' => now(),
        ]);
    }

    /** @return array<string, string> */
    public static function rates(): array
    {
        return [
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ];
    }
}
