<?php

use App\Services\Pricing\CostCalculator;
use App\Services\Pricing\Pricing;
use Brick\Math\Exception\RoundingNecessaryException;

beforeEach(function () {
    $this->calc = new CostCalculator;
    $this->pricing = Pricing::fromArray(pixelforgePricing());
});

it('reproduces the docs worked example exactly', function () {
    // high, 1536x1024, 400 characters, 2 reference images, maximum tokens
    $estimate = $this->calc->estimate(str_repeat('a', 400), '1536x1024', 'high', 2, $this->pricing);

    expect($estimate->tokensMax)->toBe([
        'input_text_tokens' => 115,
        'input_image_tokens' => 1530,
        'output_tokens' => 6450,
        'reasoning_tokens' => 8000,
    ])
        ->and($estimate->chargeByType['input_text_tokens']['max'])->toBe(718750) // 575000 × 1.25
        ->and($estimate->providerCostMaxNano)->toBe(373875000)
        ->and($estimate->chargeMaxNano)->toBe(467343750);
});

it('computes the minimum of the worked example', function () {
    $estimate = $this->calc->estimate(str_repeat('a', 400), '1536x1024', 'high', 2, $this->pricing);

    // text 85 × 5 + image 1530 × 10 + output 6450 × 40 + reasoning 1000 × 12.5, all × 1000
    expect($estimate->tokensMin['input_text_tokens'])->toBe(85)
        ->and($estimate->providerCostMinNano)->toBe(425000 + 15300000 + 258000000 + 12500000)
        ->and($estimate->chargeMinNano)->toBe(357781250);
});

it('computes the docs usage example exactly', function () {
    $usage = ['input_text_tokens' => 41, 'input_image_tokens' => 0, 'output_tokens' => 3300, 'reasoning_tokens' => 2950];

    expect($this->calc->actualCost($usage, pixelforgePricing()['rates']))->toBe(169080000);
});

it('counts unicode characters, not bytes', function () {
    $prompt = str_repeat('🎨', 8); // 32 bytes, 8 characters

    // e = ceil(8 / 4) = 2 → floor(1.7) = 1, ceil(2.3) = 3
    expect($this->calc->textTokenRange($prompt, $this->pricing))->toBe([1, 3]);
});

it('applies floor and ceil to the text token bounds', function (int $chars, int $min, int $max) {
    expect($this->calc->textTokenRange(str_repeat('x', $chars), $this->pricing))->toBe([$min, $max]);
})->with([
    'e = 100' => [400, 85, 115],
    'e = 3' => [12, 2, 4],
    'e = 1 (partial token)' => [1, 0, 2],
    'empty' => [0, 0, 0],
]);

it('allows zero reasoning tokens for low quality', function () {
    $estimate = $this->calc->estimate('test', '1024x1024', 'low', 0, $this->pricing);

    expect($estimate->tokensMin['reasoning_tokens'])->toBe(0)
        ->and($estimate->tokensMax['reasoning_tokens'])->toBe(500)
        // text 0..2 tokens, output 280 × 40 = 11200 per million → 11,200,000 nano
        ->and($estimate->providerCostMinNano)->toBe(11200000);
});

it('marks up by exactly 25% when exact', function () {
    expect($this->calc->withMarkup(373875000))->toBe(467343750)
        ->and($this->calc->withMarkup(0))->toBe(0);
});

it('rounds the markup up by at most one nanodollar', function () {
    // 3 × 1.25 = 3.75 → 4; 5 × 1.25 = 6.25 → 7
    expect($this->calc->withMarkup(3))->toBe(4)
        ->and($this->calc->withMarkup(5))->toBe(7)
        ->and($this->calc->withMarkup(1))->toBe(2);
});

it('uses the rates it is given, not current pricing', function () {
    $usage = ['input_text_tokens' => 41, 'input_image_tokens' => 0, 'output_tokens' => 3300, 'reasoning_tokens' => 2950];
    $doubled = ['input_text_tokens' => '10.00', 'input_image_tokens' => '20.00', 'output_tokens' => '80.00', 'reasoning_tokens' => '25.00'];

    expect($this->calc->actualCost($usage, $doubled))->toBe(338160000);
});

it('refuses to round a provider cost below one nanodollar', function () {
    $this->calc->actualCost(['input_text_tokens' => 1], ['input_text_tokens' => '0.0001']);
})->throws(RoundingNecessaryException::class);
