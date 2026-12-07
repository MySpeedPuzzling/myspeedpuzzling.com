<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Icecat;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Icecat\IcecatLookup;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class IcecatLookupTest extends TestCase
{
    private TestHandler $logs;

    protected function setUp(): void
    {
        $this->logs = new TestHandler();
    }

    public function testReadsWhatOpenIcecatKnows(): void
    {
        $requests = [];
        $client = new MockHttpClient(function (string $method, string $url) use (&$requests): MockResponse {
            $requests[] = $url;

            return self::json(self::trefl());
        });

        $product = $this->lookup($client)->byEan('5900511105568');

        self::assertNotNull($product);
        self::assertSame('Trefl', $product->brand);
        self::assertSame('Dogs in the garden', $product->name);
        self::assertSame(1000, $product->piecesCount);
        self::assertSame('10556', $product->brandCode);

        self::assertCount(1, $requests);
        self::assertStringStartsWith('https://live.icecat.biz/api', $requests[0]);
        self::assertStringContainsString('GTIN=5900511105568', $requests[0]);
        self::assertStringContainsString('UserName=openIcecat-live', $requests[0]);
    }

    public function testAnAnswerIsCachedSoTheNextScanDoesNotAsk(): void
    {
        $cache = new ArrayAdapter();
        // One response only: a second request would fail the test
        $client = new MockHttpClient([self::json(self::trefl())]);
        $lookup = $this->lookup($client, $cache);

        $first = $lookup->byEan('5900511105568');
        $second = $lookup->byEan('5900511105568');

        self::assertSame('Dogs in the garden', $first?->name);
        self::assertSame('Dogs in the garden', $second?->name);
        self::assertSame(1, $client->getRequestsCount());
    }

    public function testAUpcIsAskedForAsItsThirteenDigitGtin(): void
    {
        $requests = [];
        $client = new MockHttpClient(function (string $method, string $url) use (&$requests): MockResponse {
            $requests[] = $url;

            return new MockResponse('{}', ['http_code' => 404]);
        });

        self::assertNull($this->lookup($client)->byEan('625012801072'));
        self::assertStringContainsString('GTIN=0625012801072', $requests[0]);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function notKnown(): iterable
    {
        // What Open Icecat answers today for a code it does not know
        yield 'unknown code (400, StatusCode 16)' => [400, '{"StatusCode":16,"Code":400,"Error":"Bad Request","Message":"The GTIN can not be found"}'];
        yield 'unknown code (404)' => [404, '{"StatusCode":4,"Code":404,"Message":"The GTIN can not be found"}'];
        yield 'only in Full Icecat' => [403, '{"StatusCode":9,"Code":403,"Error":"Forbidden","Message":"To access Full Icecat content, an app_key is required."}'];
    }

    #[DataProvider('notKnown')]
    public function testNotKnownIsNothingAndCached(int $status, string $body): void
    {
        $cache = new ArrayAdapter();
        $client = new MockHttpClient([new MockResponse($body, ['http_code' => $status])]);
        $lookup = $this->lookup($client, $cache);

        self::assertNull($lookup->byEan('4005556144822'));
        self::assertNull($lookup->byEan('4005556144822'));
        self::assertSame(1, $client->getRequestsCount());
        self::assertFalse($this->logs->hasRecordThatPasses(static fn (): bool => true, Level::Warning));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function accountRefused(): iterable
    {
        yield 'unknown user name' => ['{"StatusCode":3,"Code":404,"Error":"Not Found","Message":"myspeedpuzzling the Icecat user is unknown"}'];
        yield 'unknown API token' => ['{"StatusCode":18,"Code":404,"Error":"Not Found","Message":"Not found user by API Token"}'];
    }

    #[DataProvider('accountRefused')]
    public function testARefusedAccountIsAWarningAndNeverCachedAsNotKnown(string $body): void
    {
        $cache = new ArrayAdapter();
        $client = new MockHttpClient([
            new MockResponse($body, ['http_code' => 404]),
            self::json(self::trefl()),
        ]);
        $lookup = $this->lookup($client, $cache);

        $refused = $lookup->byEan('5900511105568');
        // Not cached: once the token is fixed, the next scan gets the answer
        $next = $lookup->byEan('5900511105568');

        self::assertNull($refused);
        self::assertSame('Dogs in the garden', $next?->name);
        self::assertSame(2, $client->getRequestsCount());
        self::assertTrue($this->logs->hasWarningThatContains('Open Icecat refused our account'));
    }

    public function testATimeoutIsNothingNotCachedAndOnlyAnInfoLine(): void
    {
        $cache = new ArrayAdapter();
        $client = new MockHttpClient([
            new MockResponse('', ['error' => 'Idle timeout reached for "https://live.icecat.biz/api".']),
            self::json(self::trefl()),
        ]);
        $lookup = $this->lookup($client, $cache);

        $failed = $lookup->byEan('5900511105568');
        // Not cached: the next scan asks again and gets the answer
        $next = $lookup->byEan('5900511105568');

        self::assertNull($failed);
        self::assertSame('Dogs in the garden', $next?->name);
        self::assertSame(2, $client->getRequestsCount());

        self::assertTrue($this->logs->hasInfoThatContains('Open Icecat lookup failed'));
        self::assertFalse($this->logs->hasRecordThatPasses(static fn (): bool => true, Level::Warning));
    }

    public function testTheRequestCarriesTheHardTimeLimit(): void
    {
        $options = [];
        $client = new MockHttpClient(function (string $method, string $url, array $requestOptions) use (&$options): MockResponse {
            $options = $requestOptions;

            return new MockResponse('{}', ['http_code' => 404]);
        });

        $this->lookup($client)->byEan('5900511105568');

        self::assertSame(2.5, $options['timeout']);
        self::assertSame(2.5, $options['max_duration']);
        $headers = $options['normalized_headers'] ?? null;
        self::assertIsArray($headers);
        self::assertArrayNotHasKey('api-token', $headers);
    }

    public function testTheAccessTokenGoesAsAHeader(): void
    {
        $options = [];
        $client = new MockHttpClient(function (string $method, string $url, array $requestOptions) use (&$options): MockResponse {
            $options = $requestOptions;

            return new MockResponse('{}', ['http_code' => 404]);
        });

        $this->lookup($client, apiToken: 'secret-token')->byEan('5900511105568');

        $headers = $options['normalized_headers'] ?? null;
        self::assertIsArray($headers);
        self::assertSame(['api-token: secret-token'], $headers['api-token'] ?? null);
    }

    public function testANetworkErrorIsNothing(): void
    {
        $client = new MockHttpClient(static function (): never {
            throw new TransportException('Could not resolve host: live.icecat.biz');
        });

        self::assertNull($this->lookup($client)->byEan('5900511105568'));
        self::assertTrue($this->logs->hasInfoThatContains('Open Icecat lookup failed'));
    }

    public function testAServerErrorIsNothingAndNotCached(): void
    {
        $client = new MockHttpClient([
            new MockResponse('Bad gateway', ['http_code' => 502]),
            new MockResponse('{}', ['http_code' => 404]),
        ]);
        $lookup = $this->lookup($client, new ArrayAdapter());

        self::assertNull($lookup->byEan('5900511105568'));
        self::assertNull($lookup->byEan('5900511105568'));
        self::assertSame(2, $client->getRequestsCount());
    }

    public function testAnAnswerItCannotReadIsNothing(): void
    {
        $client = new MockHttpClient([new MockResponse('<html>maintenance</html>', ['http_code' => 200])]);

        self::assertNull($this->lookup($client)->byEan('5900511105568'));
    }

    public function testSwitchedOffItNeverAsks(): void
    {
        $client = new MockHttpClient([]);
        $lookup = $this->lookup($client, username: '');

        self::assertFalse($lookup->isEnabled());
        self::assertNull($lookup->byEan('5900511105568'));
        self::assertSame(0, $client->getRequestsCount());
    }

    public function testNoValidBarcodeIsNeverAsked(): void
    {
        $client = new MockHttpClient([]);

        self::assertNull($this->lookup($client)->byEan('5900511105569'));
        self::assertSame(0, $client->getRequestsCount());
    }

    public function testSomethingElseOfThePuzzleBrandIsNoPuzzle(): void
    {
        $data = self::trefl(title: 'Clementoni 39824 board/card game', features: []);

        self::assertNull(IcecatLookup::product($data));
    }

    public function testABarcodeListedAsTheBrandCodeIsNoBrandCode(): void
    {
        $data = self::trefl(brandPartCode: '5900511193961');

        self::assertNull(IcecatLookup::product($data)?->brandCode);
    }

    /**
     * Product names as Open Icecat lists them (cached answers, 2026-12-07).
     *
     * @return iterable<string, array{string, string, null|string, null|string}>
     */
    public static function names(): iterable
    {
        yield 'clean' => ['Dogs in the garden', 'Trefl', '10556', 'Dogs in the garden'];
        yield 'code first, pieces after' => ['58608 Zac Kinkade Kingdom of Heaven Puzzle, 1,000 Pieces', 'Schmidt', '58608', 'Zac Kinkade Kingdom of Heaven'];
        yield 'pieces in brackets' => ['Jan van Haasteren - The Pharmacy (1000 pieces)', 'Jumbo', '19199', 'Jan van Haasteren - The Pharmacy'];
        yield 'pcs glued' => ['Retro Mystery 6 1000pcs', 'Jumbo', '25016', 'Retro Mystery 6'];
        yield 'XL pieces' => ['Christmas 500XL pieces', 'Jumbo', '20020', 'Christmas'];
        yield 'several puzzles' => ["56212 Die Maus Children's Puzzle, 3×24 Pieces", 'Schmidt', '56212', "Die Maus Children's"];
        yield 'puzzle and pieces first' => ['Puzzle 1000 pezzi Maldive Islands. High Quality Collection', 'Clementoni', null, 'Maldive Islands. High Quality Collection'];
        yield 'only the code' => ['39774', 'Clementoni', '39774', null];
        yield 'a piece of the brand name' => ['ementoni 39349.7 - 1000 Teil High Quality Collection Panorama Frozen, Puzzle', 'Clementoni', null, null];
        yield 'numbers that are part of the name stay' => ['Retro Mystery 4 1000 pieces', 'Jumbo', '19177', 'Retro Mystery 4'];
    }

    #[DataProvider('names')]
    public function testTheProductNameAsAPuzzleName(string $productName, string $brand, null|string $brandCode, null|string $expected): void
    {
        self::assertSame($expected, IcecatLookup::cleanName($productName, $brand, $brandCode));
    }

    private function lookup(MockHttpClient $client, null|ArrayAdapter $cache = null, string $username = 'openIcecat-live', string $apiToken = ''): IcecatLookup
    {
        return new IcecatLookup($client, $cache ?? new ArrayAdapter(), $username, $apiToken, new Logger('barcode_scanner', [$this->logs]));
    }

    /**
     * @param array<mixed> $data
     */
    private static function json(array $data): MockResponse
    {
        return new MockResponse((string) json_encode($data), ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
    }

    /**
     * The essentials of Open Icecat's answer for 5900511105568 (2026-12-07).
     *
     * @param null|list<array<string, mixed>> $features
     *
     * @return array<string, mixed>
     */
    private static function trefl(
        string $title = 'Trefl Dogs in the garden Jigsaw puzzle 1000 pc(s) Animals',
        string $brandPartCode = '10556',
        null|array $features = null,
    ): array {
        return [
            'msg' => 'OK',
            'data' => [
                'GeneralInfo' => [
                    'Title' => $title,
                    'ProductName' => 'Dogs in the garden',
                    'Brand' => 'Trefl',
                    'BrandPartCode' => $brandPartCode,
                    'GTIN' => ['5900511105568'],
                ],
                'FeaturesGroups' => [
                    [
                        'Features' => $features ?? [
                            ['Feature' => ['Name' => ['Value' => 'Product type']], 'PresentationValue' => 'Jigsaw puzzle'],
                            ['Feature' => ['Name' => ['Value' => 'Quantity per pack']], 'PresentationValue' => '1 pc(s)'],
                            ['Feature' => ['Name' => ['Value' => 'Number of puzzle pieces']], 'PresentationValue' => '1000 pc(s)'],
                        ],
                    ],
                ],
            ],
        ];
    }
}
