<?php

namespace App\Support\ApacheReview;

use Anthropic\Client;
use Anthropic\Lib\Streaming\MessageAccumulator;
use GuzzleHttp\Client as GuzzleClient;
use Psr\Http\Client\ClientInterface;
use RuntimeException;

/**
 * Messages API (production), through the official SDK: structured output (`json_schema`), the configured effort,
 * streamed (a long answer would outlast a plain request's timeout), with server-side fallbacks so a request the model
 * declines on policy grounds is retried on the model's default substitute instead of failing outright.
 */
class AnthropicApiReviewer implements Reviewer
{
    private const MAX_TOKENS = 64000;

    private Client $client;

    public function __construct(#[\SensitiveParameter] ?string $apiKey, ?ClientInterface $http = null)
    {
        $this->client = new Client(
            apiKey: $apiKey ?: null,
            requestOptions: [
                'streamingTransporter' => $http ?? new GuzzleClient(['timeout' => (float) config('discover.ai.timeout'), 'stream' => true]),
                'maxRetries' => 2,
            ],
        );
    }

    public function review(string $system, array $schema, string $input): ReviewResult
    {
        $stream = $this->client->beta->messages->createStream(
            maxTokens: self::MAX_TOKENS,
            messages: [['role' => 'user', 'content' => $input]],
            model: (string) config('discover.ai.model'),
            fallbacks: 'default',
            outputConfig: ['effort' => (string) config('discover.ai.effort'), 'format' => ['type' => 'json_schema', 'schema' => $schema]],
            system: $system,
            betas: ['server-side-fallback-2026-07-01'],
        );
        $accumulator = MessageAccumulator::forBetaMessages();
        foreach ($stream as $event) {
            $accumulator->accumulate($event);
        }
        $message = $accumulator->message();

        if ($message->stopReason === 'refusal') {
            $category = $message->stopDetails->category ?? null;
            throw new RuntimeException('Le modèle a refusé l’analyse'.($category ? " ({$category})" : ''));
        }
        if ($message->stopReason === 'max_tokens') {
            throw new RuntimeException('Réponse trop longue pour être complète (max_tokens) : configuration trop volumineuse');
        }
        $text = '';
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }
        $data = json_decode($text, true);
        if (! is_array($data)) {
            throw new RuntimeException('Réponse du modèle illisible (JSON attendu)');
        }

        $usage = $message->usage;
        $inputTokens = $usage->inputTokens + ($usage->cacheCreationInputTokens ?? 0) + ($usage->cacheReadInputTokens ?? 0);

        return new ReviewResult($data, $message->model, [
            'input_tokens' => $inputTokens,
            'output_tokens' => $usage->outputTokens,
            'cost_usd' => self::cost($message->model, $inputTokens, $usage->outputTokens),
        ]);
    }

    /** List price from config('discover.ai.prices') (USD per million tokens), null for a model it does not know. */
    public static function cost(string $model, int $input, int $output): ?float
    {
        $price = config("discover.ai.prices.{$model}");

        return is_array($price) ? round(($input * $price[0] + $output * $price[1]) / 1_000_000, 6) : null;
    }
}
