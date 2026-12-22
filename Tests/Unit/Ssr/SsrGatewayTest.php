<?php

declare(strict_types=1);

namespace LeonWbr\Inertia\Tests\Unit\Ssr;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use LeonWbr\Inertia\Event\SsrRenderFailedEvent;
use LeonWbr\Inertia\Ssr\SsrGateway;
use LeonWbr\Inertia\Ssr\SsrResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class SsrGatewayTest extends UnitTestCase
{
    private const PAGE = ['component' => 'Page', 'props' => ['title' => 'Home'], 'url' => '/', 'version' => ''];

    /** @var \ArrayObject<int, array{request: RequestInterface, response: ResponseInterface|null, error: mixed, options: array<mixed>}> */
    private \ArrayObject $sent;

    /** @var list<object> */
    private array $events = [];

    /**
     * @param list<Response|\Throwable> $responses
     * @param array<string, mixed> $settings
     */
    private function gateway(array $responses = [], array $settings = ['ssrEnabled' => '1']): SsrGateway
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $sent = new \ArrayObject();
        $this->sent = $sent;
        $stack->push(Middleware::history($sent));
        $clientFactory = $this->createStub(GuzzleClientFactory::class);
        $clientFactory->method('getClient')->willReturn(new Client(['handler' => $stack, 'proxy' => 'http://proxy.example:3128']));

        $extensionConfiguration = $this->createStub(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn($settings);

        $eventDispatcher = $this->createStub(EventDispatcherInterface::class);
        $eventDispatcher->method('dispatch')->willReturnCallback(function (object $event): object {
            $this->events[] = $event;

            return $event;
        });

        return new SsrGateway(new RequestFactory($clientFactory), $extensionConfiguration, $eventDispatcher);
    }

    /**
     * @return array{request: RequestInterface, response: ResponseInterface|null, error: mixed, options: array<mixed>}
     */
    private function firstSent(): array
    {
        return $this->sent[0] ?? self::fail('No request was sent to the SSR server.');
    }

    private function request(string $uri = 'https://example.org/'): ServerRequestInterface
    {
        return new ServerRequest($uri, 'GET');
    }

    private static function rendered(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'head' => ['<title inertia>Home</title>', '<meta name="description" content="Hi">'],
            'body' => '<script data-page="app" type="application/json">{}</script><div data-server-rendered="true" id="app"><h1>Home</h1></div>',
        ], JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function postsThePageToTheRenderEndpoint(): void
    {
        $ssr = $this->gateway([self::rendered()], ['ssrEnabled' => '1', 'ssrUrl' => 'http://ssr:13714/', 'ssrTimeout' => '2'])
            ->dispatch(self::PAGE, $this->request());

        self::assertEquals(new SsrResponse(
            "<title inertia>Home</title>\n<meta name=\"description\" content=\"Hi\">",
            '<script data-page="app" type="application/json">{}</script><div data-server-rendered="true" id="app"><h1>Home</h1></div>',
        ), $ssr);
        self::assertCount(1, $this->sent);
        self::assertSame('POST', $this->firstSent()['request']->getMethod());
        self::assertSame('http://ssr:13714/render', (string)$this->firstSent()['request']->getUri());
        self::assertSame(self::PAGE, json_decode((string)$this->firstSent()['request']->getBody(), true));
        self::assertSame(2.0, $this->firstSent()['options']['timeout']);
        self::assertSame('', $this->firstSent()['options']['proxy']);
        self::assertSame([], $this->events);
    }

    #[Test]
    public function usesTheDefaultUrlAndTimeout(): void
    {
        $this->gateway([self::rendered()])->dispatch(self::PAGE, $this->request());

        self::assertSame(SsrGateway::DEFAULT_URL . '/render', (string)$this->firstSent()['request']->getUri());
        self::assertSame(5.0, $this->firstSent()['options']['timeout']);
    }

    #[Test]
    public function isOffUnlessEnabled(): void
    {
        self::assertNull($this->gateway([self::rendered()], [])->dispatch(self::PAGE, $this->request()));
        self::assertCount(0, $this->sent);
    }

    #[Test]
    public function aRenderErrorFallsBackToTheClientAndIsReported(): void
    {
        $error = ['error' => 'window is not defined', 'type' => 'browser-api', 'browserApi' => 'window', 'hint' => 'Use useEffect'];
        $ssr = $this->gateway([new Response(500, [], json_encode($error, JSON_THROW_ON_ERROR))])->dispatch(self::PAGE, $this->request());

        self::assertNull($ssr);
        self::assertEquals([new SsrRenderFailedEvent(self::PAGE, 'window is not defined', 'browser-api', $error)], $this->events);
    }

    #[Test]
    public function anUnreachableServerFallsBackToTheClientAndIsReported(): void
    {
        $ssr = $this->gateway([new ConnectException('Connection refused', new Request('POST', '/render'))])->dispatch(self::PAGE, $this->request());

        self::assertNull($ssr);
        self::assertCount(1, $this->events);
        self::assertInstanceOf(SsrRenderFailedEvent::class, $this->events[0]);
        self::assertSame('connection', $this->events[0]->type);
        self::assertSame('Connection refused', $this->events[0]->error);
    }

    #[Test]
    public function aMalformedServerUrlFallsBackToTheClientAndIsReported(): void
    {
        $ssr = $this->gateway([], ['ssrEnabled' => '1', 'ssrUrl' => 'http://:13714'])->dispatch(self::PAGE, $this->request());

        self::assertNull($ssr);
        self::assertCount(1, $this->events);
        self::assertInstanceOf(SsrRenderFailedEvent::class, $this->events[0]);
    }

    #[Test]
    public function anErrorWithoutABodyIsStillReported(): void
    {
        $this->gateway([new Response(502, [], 'Bad Gateway')])->dispatch(self::PAGE, $this->request());

        self::assertInstanceOf(SsrRenderFailedEvent::class, $this->events[0]);
        self::assertSame('HTTP 502 without a rendered page', $this->events[0]->error);
        self::assertSame('unknown', $this->events[0]->type);
    }

    #[Test]
    public function anAnswerWithoutARenderedPageIsReported(): void
    {
        self::assertNull($this->gateway([new Response(200, [], '{"status":"NOT_FOUND"}')])->dispatch(self::PAGE, $this->request()));
        self::assertInstanceOf(SsrRenderFailedEvent::class, $this->events[0]);
        self::assertSame('HTTP 200 without a rendered page', $this->events[0]->error);
    }

    #[Test]
    public function canBeDisabledPerRequest(): void
    {
        $gateway = $this->gateway([self::rendered(), self::rendered()]);
        $gateway->disable(static fn(ServerRequestInterface $request): bool => $request->getUri()->getPath() === '/off');

        self::assertNull($gateway->dispatch(self::PAGE, $this->request('https://example.org/off')));
        self::assertNotNull($gateway->dispatch(self::PAGE, $this->request('https://example.org/on')));

        $gateway->disable();
        self::assertNull($gateway->dispatch(self::PAGE, $this->request('https://example.org/on')));
        self::assertCount(1, $this->sent);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function excludedPaths(): array
    {
        return [
            'exact path' => ['https://example.org/account', false],
            'below a wildcard' => ['https://example.org/admin/users/', false],
            'other path' => ['https://example.org/accounts', true],
            'root' => ['https://example.org/', true],
            'percent-encoded path' => ['https://example.org/%D0%BE-%D0%BD%D0%B0%D1%81', false],
        ];
    }

    #[Test]
    #[DataProvider('excludedPaths')]
    public function excludedPathsAreRenderedOnTheClient(string $uri, bool $rendered): void
    {
        $gateway = $this->gateway([self::rendered()]);
        $gateway->except('/account');
        $gateway->except(['admin/*', 'о-нас']);

        self::assertSame($rendered, $gateway->dispatch(self::PAGE, $this->request($uri)) !== null);
    }

    #[Test]
    public function onlyRendersWhileTheBundleExists(): void
    {
        $file = Environment::getVarPath() . '/ssr-' . uniqid() . '.js';
        $this->testFilesToDelete[] = $file;
        $bundle = substr($file, \strlen(Environment::getProjectPath()));
        $gateway = $this->gateway([self::rendered()], ['ssrEnabled' => '1', 'ssrBundle' => $bundle]);

        self::assertNull($gateway->dispatch(self::PAGE, $this->request()));

        touch($file);
        self::assertNotNull($gateway->dispatch(self::PAGE, $this->request()));
    }
}
