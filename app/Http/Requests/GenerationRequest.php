<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Mirrors Pixelforge's own validation exactly, so we never send a request it would
 * reject with 422. Used by both the estimate endpoint and the submit action.
 */
class GenerationRequest extends FormRequest
{
    public const SIZES = ['1024x1024', '1536x1024', '1024x1536'];

    public const QUALITIES = ['low', 'medium', 'high'];

    public const MAX_PROMPT_CHARS = 4000;

    public const MAX_REFERENCE_IMAGES = 4;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Laravel's max on strings counts characters (mb_strlen), not bytes — like Pixelforge.
            'prompt' => ['required', 'string', 'max:'.self::MAX_PROMPT_CHARS],
            'size' => ['required', Rule::in(self::SIZES)],
            'quality' => ['required', Rule::in(self::QUALITIES)],
            'reference_images' => ['present', 'array', 'max:'.self::MAX_REFERENCE_IMAGES],
            'reference_images.*' => ['required', 'string', 'url:http,https'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'reference_images.max' => 'You can add at most 4 reference images.',
            'reference_images.*.url' => 'Each reference image must be an http(s) URL.',
            'reference_images.*.required' => 'Remove empty reference image rows.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['reference_images' => $this->input('reference_images', [])]);
    }
}
