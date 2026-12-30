<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Logging;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DatabaseException;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;
use Ramsey\Uuid\Uuid;
use Sentry\ClientBuilder;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\HttpClient\HttpClientInterface;
use Sentry\HttpClient\Request;
use Sentry\HttpClient\Response;
use Sentry\Options;
use SpeedPuzzling\Web\Message\SendMessage;
use SpeedPuzzling\Web\Services\Sentry\SentryBeforeSend;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;

/**
 * PostgreSQL really refuses a row here, and what leaves the application - a line of the log (Loki) and an event for
 * Sentry - holds nothing of what was typed, but still says what was refused. All data is made up.
 */
final class DatabaseErrorsWithoutRowValuesTest extends KernelTestCase
{
    private const string TYPED = 'Quokka';

    /** What was refused => [SQLSTATE, column, its value, what both reports must still say] */
    private const array REFUSALS = [
        'check' => ['23514', 'name', 'Quokka St 1', ['refusal_name_check']],
        'unique' => ['23505', 'email', 'Quokka@example.com', ['refusal_email', 'Key (email)=([left out]) already exists.']],
        'too long' => ['22001', 'phone', 'Quokka 012 345 678', ['character varying(10)']],
        'wrong type' => ['22P02', 'other_id', "Quokka\"\nDETAIL:  Quokka", ['invalid input syntax for type uuid', 'unnamed portal parameter $2']],
    ];

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
        $this->database->executeStatement("CREATE TEMPORARY TABLE refusal (id UUID NOT NULL, name TEXT CONSTRAINT refusal_name_check CHECK (name NOT LIKE '% St %'), email TEXT CONSTRAINT refusal_email UNIQUE, phone VARCHAR(10), other_id UUID) ON COMMIT DROP");
        $this->database->executeStatement('INSERT INTO refusal (id, email) VALUES (:id, :email)', ['id' => Uuid::uuid7()->toString(), 'email' => 'Quokka@example.com']);
    }

    public function testNothingTypedReachesTheLog(): void
    {
        $logger = self::getContainer()->get('monolog.logger');
        $formatter = new JsonFormatter();
        $formatter->includeStacktraces();
        $handler = new TestHandler();
        $logger->pushHandler($handler);

        foreach (self::REFUSALS as $refused => [$state, $column, $value, $kept]) {
            // Two handlers of one message, both refused: the second is not even among the wrapper's previous exceptions
            $wrapper = $this->wrapped($column, $value);
            $handler->clear();
            $logger->error('Not saved: {reason}', ['reason' => $wrapper->getMessage(), 'exception' => $wrapper]);
            $logger->error('Not saved: ' . $wrapper->getPrevious()?->getMessage(), ['nested' => ['exception' => $this->refusal($column, $value)]]);

            $logged = implode("\n", array_map($formatter->format(...), $handler->getRecords()));
            self::assertStringNotContainsString(self::TYPED, $logged, $refused);
            self::assertStringContainsString("SQLSTATE[$state]", $logged);
            self::assertStringContainsString('other_handler_failures', $logged);
            self::assertStringContainsString('ExceptionConverter.php:', $logged, 'The stack stays');

            foreach ($kept as $text) {
                self::assertStringContainsString($text, $logged, $refused);
            }
        }
    }

    public function testNothingTypedReachesSentry(): void
    {
        foreach (self::REFUSALS as $refused => [$state, $column, $value, $kept]) {
            foreach (['bare' => fn (): \Throwable => $this->refusal($column, $value), 'wrapped' => fn (): \Throwable => $this->wrapped($column, $value)] as $how => $refuse) {
                [$before, $after] = $this->sent($refuse, $value);

                self::assertGreaterThan(1, substr_count($before, self::TYPED), 'The event knows it, not only from the form - or this proves nothing');
                self::assertStringNotContainsString(self::TYPED, $after, "$refused, $how");
                self::assertStringContainsString("SQLSTATE[$state]", $after);
                self::assertStringContainsString("INSERT INTO refusal (id, $column) VALUES (", $after, 'The statement stays');
                self::assertStringContainsString('"function":"Doctrine\DBAL\Connection::convertExceptionDuringQuery"', $after, 'The stack stays');
                self::assertStringContainsString('"data":{"typed":"[withheld]"}', $after, 'The names of the form stay');

                foreach ($kept as $text) {
                    self::assertStringContainsString($text, $after, "$refused, $how");
                }
            }
        }
    }

    public function testAnotherErrorKeepsItsArgumentsAndItsForm(): void
    {
        [, $after] = $this->sent(static fn (): \Throwable => self::anotherError(new SendMessage('a', 'b', 'Quokka')), 'Quokka');

        self::assertStringContainsString('"content":"Quokka"', $after);
        self::assertStringContainsString('"data":{"typed":"Quokka"}', $after);
    }

    private static function anotherError(SendMessage $message): \RuntimeException
    {
        return new \RuntimeException('Not of the database: ' . $message->conversationId);
    }

    private function wrapped(string $column, string $value): HandlerFailedException
    {
        $message = new SendMessage(Uuid::uuid7()->toString(), Uuid::uuid7()->toString(), $value);

        return new HandlerFailedException(new Envelope($message), [
            $this->refusalOf($message, $column),
            $this->refusalOf($message, $column),
        ]);
    }

    private function refusalOf(SendMessage $message, string $column): DatabaseException
    {
        return $this->refusal($column, $message->content);
    }

    private function refusal(string $column, string $value): DatabaseException
    {
        $this->database->executeStatement('SAVEPOINT refused');

        try {
            $this->database->executeStatement("INSERT INTO refusal (id, $column) VALUES (:id, :value)", ['id' => Uuid::uuid7()->toString(), 'value' => $value]);
        } catch (DatabaseException $refusal) {
            return $refusal;
        } finally {
            $this->database->executeStatement('ROLLBACK TO SAVEPOINT refused');
        }

        self::fail('PostgreSQL took the row');
    }

    /**
     * @param \Closure(): \Throwable $exception a new one each time - the SDK sends the same one only once
     * @return array{string, string} what the SDK sends to Sentry, without and with what production does before sending
     */
    private function sent(\Closure $exception, string $typed): array
    {
        $beforeSend = self::getContainer()->get(SentryBeforeSend::class)->beforeSend();

        return [
            $this->sentThrough(static fn (Event $event): Event => $event, $exception(), $typed),
            $this->sentThrough($beforeSend, $exception(), $typed),
        ];
    }

    /**
     * @param \Closure(Event, null|EventHint): Event $beforeSend
     */
    private function sentThrough(\Closure $beforeSend, \Throwable $exception, string $typed): string
    {
        // Nothing leaves the process: this takes the bytes the SDK would post
        $http = new class () implements HttpClientInterface {
            public string $body = '';

            public function sendRequest(Request $request, Options $options): Response
            {
                $this->body .= $request->getStringBody();

                return new Response(200, [], '');
            }
        };

        ClientBuilder::create([
            'dsn' => 'https://public@sentry.example.com/1',
            'default_integrations' => false,
            'http_client' => $http,
            // Messages with their properties in the arguments of the stack, as on production
            'class_serializers' => self::getContainer()->get(ClientInterface::class)->getOptions()->getClassSerializers(),
            'before_send' => static function (Event $event, null|EventHint $hint) use ($beforeSend, $typed): Event {
                $event->setRequest(['url' => 'https://myspeedpuzzling.com/en/messages', 'method' => 'POST', 'data' => ['typed' => $typed]]);

                return $beforeSend($event, $hint);
            },
        ])->getClient()->captureException($exception);

        self::assertNotSame('', $http->body);

        return stripslashes($http->body);
    }
}
