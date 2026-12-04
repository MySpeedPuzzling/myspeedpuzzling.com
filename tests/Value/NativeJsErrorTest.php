<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\NativeJsError;

/**
 * Nothing of a page's text, query or tokens reaches a log from the apps' JS error beacon (NativeJsErrorController)
 */
final class NativeJsErrorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function messages(): iterable
    {
        yield 'a query and a fragment' => ['Failed at https://myspeedpuzzling.com/en/reset?token=abc#x now', 'Failed at https://myspeedpuzzling.com/en/reset now'];
        yield 'an e-mail' => ['Unknown player jan.novak+msp@example.com', 'Unknown player <email>'];
        yield 'a UUID' => ['No row 0191e3c4-6a1b-7c2d-8e3f-4a5b6c7d8e9f here', 'No row <uuid> here'];
        yield 'a token' => ['Bad token aB3dE5fG7hJ9kL1mN3pQ', 'Bad token <token>'];
        yield 'a long number' => ['Puzzle 123456 failed', 'Puzzle <n> failed'];
        yield 'whitespace' => ["Line\n  two\tthree", 'Line two three'];
        yield 'a plain message' => ["Cannot read properties of undefined (reading 'querySelector')", "Cannot read properties of undefined (reading 'querySelector')"];
    }

    #[DataProvider('messages')]
    public function testTheMessageIsCleaned(string $message, string $expected): void
    {
        self::assertSame($expected, NativeJsError::cleanMessage($message));
    }

    public function testTheMessageIsCappedAt200Characters(): void
    {
        self::assertSame(200, mb_strlen(NativeJsError::cleanMessage(str_repeat('ž', 5000))));
    }

    public function testOnlyTheFileNameAndThePathWithoutQueryAreKept(): void
    {
        $error = NativeJsError::fromPayload([
            'kind' => 'unhandledrejection',
            'message' => 'Boom',
            'file' => 'https://myspeedpuzzling.com/build/store_subscription_controller.abc12345.js?x=1#y',
            'line' => 3,
            'column' => -1,
            'path' => '/en/membership?plan=yearly',
        ]);

        self::assertNotNull($error);
        self::assertSame('store_subscription_controller.abc12345.js', $error->file);
        self::assertSame(3, $error->line);
        self::assertSame(0, $error->column);
        self::assertSame('/en/membership', $error->path);
        self::assertSame(['native-js-error', 'Boom', 'store_subscription_controller.js'], $error->fingerprint());
    }

    /**
     * An error of an inline script names the page's own URL as its file - whose last segment can be a token
     */
    public function testThePagesOwnUrlIsNoFile(): void
    {
        foreach (
            [
            'https://myspeedpuzzling.com/en/reset-password/aB3dE5fG7hJ9kL1mN3pQ',
            'https://myspeedpuzzling.com/display/0191e3c4-6a1b-7c2d-8e3f-4a5b6c7d8e9f',
            'https://myspeedpuzzling.com/en/faq',
            ] as $pageUrl
        ) {
            self::assertSame('', NativeJsError::fromPayload(['kind' => 'error', 'message' => 'x', 'file' => $pageUrl])?->file, $pageUrl);
        }

        self::assertSame('app.mjs', NativeJsError::fromPayload(['kind' => 'error', 'message' => 'x', 'file' => '/build/app.mjs'])?->file);
    }

    public function testWhatIsNoReport(): void
    {
        self::assertNull(NativeJsError::fromPayload(null));
        self::assertNull(NativeJsError::fromPayload(['kind' => 'error']));
        self::assertNull(NativeJsError::fromPayload(['kind' => 'log', 'message' => 'x']));
        self::assertNull(NativeJsError::fromPayload(['kind' => 'error', 'message' => ' ']));

        $odd = NativeJsError::fromPayload(['kind' => 'error', 'message' => 'x', 'file' => '<script>', 'path' => 'https://evil.example/']);
        self::assertNotNull($odd);
        self::assertSame('', $odd->file);
        self::assertSame('', $odd->path);
    }

    public function testTheNetworkOfThePhone(): void
    {
        foreach (['TypeError: Load failed', 'TypeError: Failed to fetch', 'AbortError: The operation was aborted.', 'TypeError: NetworkError when attempting to fetch resource.'] as $message) {
            self::assertTrue(NativeJsError::fromPayload(['kind' => 'unhandledrejection', 'message' => $message])?->isNetworkNoise(), $message);
        }

        self::assertFalse(NativeJsError::fromPayload(['kind' => 'error', 'message' => 'TypeError: x is undefined'])?->isNetworkNoise());
    }
}
