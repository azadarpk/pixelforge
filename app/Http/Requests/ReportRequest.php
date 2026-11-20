<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

class ReportRequest extends FormRequest
{
    /** Pixelforge's /v1/usage accepts at most 92 days. */
    public const MAX_DAYS = 92;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'start' => ['nullable', 'date_format:Y-m-d'],
            'end' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start'],
        ];
    }

    public function start(): CarbonImmutable
    {
        $start = $this->validated('start');

        return $start === null
            ? $this->end()->subDays(29)
            : CarbonImmutable::createFromFormat('Y-m-d', $start, 'UTC')->startOfDay();
    }

    public function end(): CarbonImmutable
    {
        $end = $this->validated('end');

        return $end === null
            ? CarbonImmutable::now('UTC')->startOfDay()
            : CarbonImmutable::createFromFormat('Y-m-d', $end, 'UTC')->startOfDay();
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [
            function ($validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if ($this->start()->gt($this->end())) {
                    $validator->errors()->add('start', 'The start date must be on or before the end date.');
                } elseif ((int) $this->start()->diffInDays($this->end()) + 1 > self::MAX_DAYS) {
                    $validator->errors()->add('start', 'The range can be at most '.self::MAX_DAYS.' days.');
                }
            },
        ];
    }
}
