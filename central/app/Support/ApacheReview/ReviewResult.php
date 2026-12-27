<?php

namespace App\Support\ApacheReview;

/** The model's answer (decoded, not yet validated), the model that gave it, and what it cost. */
final class ReviewResult
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array{input_tokens: int, output_tokens: int, cost_usd: ?float}  $usage
     */
    public function __construct(public readonly array $data, public readonly string $model, public readonly array $usage) {}
}
