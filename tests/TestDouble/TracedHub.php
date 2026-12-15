<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use Sentry\ClientBuilder;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\State\Hub;
use Sentry\Tracing\Span;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

/**
 * A Sentry hub with a sampled transaction running, as production has for a traced request. Nothing leaves the process:
 * finishedSpans() and serialized() are the spans that would have been sent.
 */
final class TracedHub implements TransportInterface
{
    public readonly Hub $hub;

    public readonly Transaction $transaction;

    /** @var list<Event> */
    public array $sent = [];

    public function __construct(float $sampleRate = 1.0)
    {
        $this->hub = new Hub(self::client($this, $sampleRate));
        $this->transaction = $this->hub->startTransaction(TransactionContext::make()->setName('test'));
        $this->hub->setSpan($this->transaction);
    }

    public static function client(TransportInterface $transport, float $sampleRate = 1.0): ClientInterface
    {
        return ClientBuilder::create([
            'dsn' => 'https://public@sentry.example.com/1',
            // They install global PHP error handlers
            'default_integrations' => false,
            'traces_sample_rate' => $sampleRate,
        ])->setTransport($transport)->getClient();
    }

    /**
     * @return list<Span>
     */
    public function finishedSpans(): array
    {
        $this->finish();

        return array_values($this->sent[0]->getSpans());
    }

    public function serialized(): string
    {
        $this->finish();

        return json_encode([
            $this->transaction->getTraceContext(),
            ...array_map(static fn (Span $span): array => $span->getTraceContext(), $this->sent[0]->getSpans()),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public function send(Event $event): Result
    {
        $this->sent[] = $event;

        return new Result(ResultStatus::success(), $event);
    }

    public function close(null|int $timeout = null): Result
    {
        return new Result(ResultStatus::success());
    }

    private function finish(): void
    {
        if ($this->sent === []) {
            $this->transaction->finish();
        }
    }
}
