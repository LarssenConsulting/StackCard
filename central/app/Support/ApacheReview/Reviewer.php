<?php

namespace App\Support\ApacheReview;

/** Asks a model to review a configuration: `cli` (claude -p) or `api` (Messages API), per config('discover.ai.driver'). */
interface Reviewer
{
    /** @param  array<string, mixed>  $schema  JSON Schema the answer must follow */
    public function review(string $system, array $schema, string $input): ReviewResult;
}
