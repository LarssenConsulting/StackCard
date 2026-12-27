<?php

namespace App\Jobs;

use App\Models\ApacheConfigReview;
use App\Support\ApacheReview\Reviewer;
use App\Support\ApacheReview\ReviewInput;
use App\Support\ApacheReview\ReviewPrompt;
use App\Support\ApacheReview\ReviewValidator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/** Sends a server's Apache configuration to the configured model and stores the checked answer. One try: it costs. */
class RunApacheConfigReview implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Below the database queue's retry_after (config/queue.php), so a running review is never handed out twice. */
    public int $timeout = 840;

    public function __construct(public int $reviewId) {}

    public function handle(): void
    {
        $review = ApacheConfigReview::find($this->reviewId);
        if ($review === null || $review->status !== 'pending') {
            return;
        }
        $review->update(['status' => 'running', 'started_at' => now()]);
        try {
            $input = ReviewInput::for($review->server)
                ?? throw new RuntimeException('Aucun fichier de configuration connu pour ce serveur (agent 0.11 ou plus récent)');
            $result = app(Reviewer::class)->review(ReviewPrompt::SYSTEM, ReviewPrompt::schema(), $input->text);
            $clean = ReviewValidator::clean($result->data, $input->paths);
            $review->update([
                'status' => 'done', 'model' => $result->model, 'input_sha256' => $input->sha256,
                'summary' => $clean['summary'], 'findings' => $clean['findings'], 'proposed_files' => $clean['proposed_files'],
                'usage' => $result->usage, 'finished_at' => now(),
            ]);
        } catch (Throwable $e) {
            $this->fail($review, $e);
        }
    }

    /** Killed by its timeout, or failed outside handle(): the review says so instead of staying « en cours ». */
    public function failed(?Throwable $e): void
    {
        $review = ApacheConfigReview::find($this->reviewId);
        if ($review !== null && in_array($review->status, ['pending', 'running'], true)) {
            $this->fail($review, $e ?? new RuntimeException('Analyse interrompue'));
        }
    }

    private function fail(ApacheConfigReview $review, Throwable $e): void
    {
        Log::warning('discover.apache_review.failed', ['review' => $review->id, 'error' => $e->getMessage()]);
        $review->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000), 'finished_at' => now()]);
    }
}
