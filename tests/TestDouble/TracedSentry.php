<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use Sentry\ClientBuilder;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\SentryBundle\Sentry;
use Sentry\SentrySdk;
use Sentry\Tracing\Span;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

use function Sentry\startTransaction;

/**
 * Sentry with a sampled transaction running, as production has for a traced request. Nothing leaves the process:
 * finishedSpans() and serialized() are the spans that would have been sent.
 *
 * Since sentry/sentry 5 there are no hubs: the SDK keeps its scopes in one place for the whole process, and
 * Sentry\SentryBundle\Sentry ($this->sentry, what the services get) works on them. So this pushes an isolation scope
 * of its own, as a request does, and binds a recording client (the scopes of tests have none, the SDK falls back to
 * the global one); endAll() - call it in tearDown() - takes every scope off again and gives back the client, also
 * after a failed assertion, so the next test starts without this test's transaction.
 */
final class TracedSentry implements TransportInterface
{
    /** @var list<ClientInterface> the global clients to restore, one per instance */
    private static array $replacedClients = [];

    public readonly Sentry $sentry;

    public readonly Transaction $transaction;

    /** @var list<Event> */
    public array $sent = [];

    public function __construct(float $sampleRate = 1.0)
    {
        $this->sentry = new Sentry();
        self::$replacedClients[] = SentrySdk::getGlobalScope()->getClient();
        $scope = SentrySdk::pushIsolationScope();
        $this->sentry->bindClient(self::client($this, $sampleRate));

        $this->transaction = startTransaction(TransactionContext::make()->setName('test'));
        $scope->setSpan($this->transaction);
    }

    public static function endAll(): void
    {
        while (($client = array_pop(self::$replacedClients)) !== null) {
            SentrySdk::popIsolationScope();
            (new Sentry())->bindClient($client);
        }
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
