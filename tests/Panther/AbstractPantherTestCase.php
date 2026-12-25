<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Panther;

use Facebook\WebDriver\Chrome\ChromeOptions;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\WebDriverBy;
use Symfony\Component\Panther\Client;
use Symfony\Component\Panther\PantherTestCase;

abstract class AbstractPantherTestCase extends PantherTestCase
{
    protected static function createBrowserClient(): Client
    {
        // Check for explicit Selenium host configuration
        $seleniumHost = $_SERVER['PANTHER_SELENIUM_HOST'] ?? null;

        // Auto-detect Docker environment: if 'chrome' hostname resolves, we're in Docker
        if ($seleniumHost === null && gethostbyname('chrome') !== 'chrome') {
            $seleniumHost = 'http://chrome:4444';
        }

        // Use Selenium when available (Docker or CI)
        if ($seleniumHost !== null) {
            // app.scss enables `html { scroll-behavior: smooth }` unless the user prefers
            // reduced motion. WebDriver's scroll-element-into-view-before-click then
            // becomes an async animation, so the click fires mid-scroll and lands outside
            // the viewport ("element click intercepted"). Panther's own ChromeManager
            // forces reduced motion for exactly this reason, but only on the local
            // ChromeDriver path - mirror it for the Selenium capabilities we build here.
            $chromeOptions = new ChromeOptions();
            $chromeOptions->addArguments(['--force-prefers-reduced-motion']);

            $capabilities = DesiredCapabilities::chrome();
            $capabilities->setCapability(ChromeOptions::CAPABILITY_W3C, $chromeOptions);

            return self::createPantherClient(
                options: [
                    'browser' => self::SELENIUM,
                    // Use web-test container which runs in test environment with test database
                    'external_base_uri' => $_SERVER['PANTHER_EXTERNAL_BASE_URI'] ?? 'http://web-test:8080',
                ],
                managerOptions: [
                    'host' => $seleniumHost,
                    'capabilities' => $capabilities,
                ],
            );
        }

        // Default: Panther auto-starts PHP server and uses ChromeDriver (local machine).
        // No reduced-motion handling needed here - Panther's ChromeManager forces it by default.
        return self::createPantherClient();
    }

    /**
     * Opens a puzzle card's ⋯ menu the way a person does: with the card in the middle of the window. WebDriver's own
     * scroll-into-view stops as soon as the element touches the window's edge, which is where fixed things sit - the
     * sticky site header at the top, the comparison launcher pill at the bottom right - and the click then lands on
     * them ("element click intercepted"). Still a real WebDriver click, so a toggle covered in the middle of the
     * window fails the test.
     */
    protected static function openCardMenu(Client $client, string $cardSelector): void
    {
        $toggleSelector = $cardSelector . ' [data-bs-toggle="dropdown"]';

        $client->executeScript(
            'document.querySelector(arguments[0]).scrollIntoView({block: "center", inline: "nearest"});',
            [$toggleSelector],
        );

        $client->getCrawler()
            ->filter($toggleSelector)
            ->first()
            ->click();
    }

    /**
     * Clicks an item of an open card menu with the item in the middle of the window: a long menu opens over the card and
     * reaches under the sticky header or the player's tabs, where a person would scroll first.
     */
    protected static function clickMenuItem(Client $client, string $itemSelector): void
    {
        $client->executeScript(
            'document.querySelector(arguments[0]).scrollIntoView({block: "center", inline: "nearest"});',
            [$itemSelector],
        );

        $client->getCrawler()
            ->filter($itemSelector)
            ->first()
            ->click();
    }

    /**
     * Says yes to the site's own question ("Remove it from …?", assets/question.js) that a removal asks first.
     */
    protected static function acceptQuestion(Client $client): void
    {
        $client->waitForVisibility('#question [data-question-yes]');
        // A click in its first moment is taken for the second half of a double click (isJustOpened())
        usleep(600000);
        $client->getCrawler()->filter('#question [data-question-yes]')->click();
        $client->waitForInvisibility('#question');
    }

    /**
     * Waits until the answer to an action (a form sent, a removal) is on the page: the site's message that it is done is the
     * last part of every such answer (_toast_stream.html.twig), so what the answer changes is there too. How long it takes
     * depends on the machine - never sleep for it. A message is counted once: the next call waits for the next one.
     */
    protected static function waitForDoneMessage(Client $client): void
    {
        $client->wait()->until(
            static fn (): bool => $client->executeScript(<<<'JS'
                const message = document.querySelector('[data-toast-target="message"][data-kind="done"]:not([data-panther-seen])');
                message?.setAttribute('data-panther-seen', '');

                return message !== null;
                JS) === true,
            'The message that the action is done did not come.',
        );
    }

    /**
     * Opens the Tom Select picker inside $scope the way a person does: a tap on the field's empty end. WebDriver's own
     * click lands in the very middle of the field - and a collection picker opens with the member's default chosen
     * ("Puzzle Collection [Default] ×", docs/features/collections/default-collection.md), whose × remove button sits
     * right there: the click cleared the choice instead of opening the list. Still a real pointer click.
     */
    protected static function openTomSelect(Client $client, string $scope): void
    {
        $controlSelector = $scope . ' .ts-control';
        $client->waitForVisibility($controlSelector);

        $client->executeScript(
            'document.querySelector(arguments[0]).scrollIntoView({block: "center", inline: "nearest"});',
            [$controlSelector],
        );

        $control = $client->findElement(WebDriverBy::cssSelector($controlSelector));

        // W3C pointer offsets count from the element's centre: 12 px in from its right edge
        $client->getWebDriver()->action()
            ->moveToElement($control, intdiv($control->getSize()->getWidth(), 2) - 12, 0)
            ->click()
            ->perform();

        $client->waitForVisibility($scope . ' .ts-dropdown .option');
    }

    /**
     * Chooses the option with this value in the Tom Select picker inside $scope - by value, not by position: the
     * member's default collection is listed first (assets/tom_select_default_option.js).
     */
    protected static function chooseInTomSelect(Client $client, string $scope, string $value): void
    {
        self::openTomSelect($client, $scope);

        $optionSelector = sprintf('%s .ts-dropdown .option[data-value="%s"]', $scope, $value);
        $client->waitForVisibility($optionSelector);
        $client->getCrawler()->filter($optionSelector)->first()->click();
    }

    /**
     * Log in a user for E2E testing.
     *
     * Uses a test-only endpoint that bypasses the login form and creates
     * a native UserAccount session. Only available in dev/test environments.
     *
     * @param Client $client The Panther client
     * @param string $userId The identity string (e.g., 'auth0|regular001' or 'msp|...')
     * @param string $email User's email
     * @param string $name User's name
     */
    protected static function loginUser(
        Client $client,
        string $userId,
        string $email,
        string $name,
    ): void {
        $params = http_build_query([
            'userId' => $userId,
            'email' => $email,
            'name' => $name,
        ]);

        // The Panther browser is reused across tests while each test gets a FRESH
        // database (PantherDatabaseManager) - but cookies and mock-session files
        // survive. Since native login (2d), the session token resolves through the
        // user_account table, so a stale session pointing into a dropped per-test
        // database must never leak into the next test: start every login clean.
        // WebDriver can only delete cookies for the CURRENT page's origin, and
        // Panther's tearDown leaves the browser on about:blank - land on the app
        // origin first or the deletion is a silent no-op (bit us in CI, 2026-07-30).
        $client->request('GET', '/_test/whoami');
        $client->getWebDriver()->manage()->deleteAllCookies();

        $client->request('GET', '/_test/login?' . $params);

        // Fail loudly, with the server's actual response: a silent login failure
        // otherwise surfaces tests later as baffling "element not found" errors on
        // pages that quietly rendered anonymous (bit us in CI, 2026-07-30)
        $loginResponse = $client->getPageSource();

        if (!str_contains($loginResponse, 'Logged in as')) {
            throw new \RuntimeException(sprintf(
                "Test login for %s did not succeed. Response was:\n%s",
                $userId,
                mb_substr(strip_tags($loginResponse), 0, 3000),
            ));
        }

        // ... and verify the session actually STUCK: the login response proves the
        // endpoint ran, not that the next request is authenticated. The whoami
        // probe reports the resolved user and the database the follow-up request
        // talks to, which pins cross-database session bugs immediately.
        $client->request('GET', '/_test/whoami');
        $whoami = strip_tags($client->getPageSource());

        if (!str_contains($whoami, 'whoami=' . $userId)) {
            $cookies = array_map(
                static fn ($cookie): string => sprintf(
                    '%s(domain=%s path=%s secure=%s)',
                    $cookie->getName(),
                    $cookie->getDomain(),
                    $cookie->getPath(),
                    var_export($cookie->isSecure(), true),
                ),
                $client->getWebDriver()->manage()->getCookies(),
            );

            throw new \RuntimeException(sprintf(
                "Test login for %s did not stick.\nLogin response: %s\nWhoami probe: %s\nBrowser cookies: %s",
                $userId,
                mb_substr(strip_tags($loginResponse), 0, 500),
                mb_substr($whoami, 0, 500),
                implode(' | ', $cookies) ?: '(none)',
            ));
        }

        // Fixture players are registered "now", and since 2026-12-02 a brand-new account gets the one-time free trial
        // offer modal (FreeTrial::MINIMUM_ACCOUNT_AGE_DAYS = 0) - it would cover the page and intercept the test's
        // clicks. Asked for once here, it is used up (docs/features/announcement-modals.md, "Panther note").
        $status = $client->executeAsyncScript(
            "const done = arguments[arguments.length - 1]; fetch('/-/announcement-modal/en/free_trial_offer', {method: 'POST'}).then((response) => done(response.status), () => done(0));",
        );

        if (!in_array($status, [200, 204], true)) {
            throw new \RuntimeException(sprintf('The free trial offer could not be used up before the test: HTTP %s', var_export($status, true)));
        }
    }
}
