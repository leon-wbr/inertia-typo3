<?php

declare(strict_types=1);

namespace LeonWbr\Inertia\Ssr;

use GuzzleHttp\Exception\GuzzleException;
use LeonWbr\Inertia\Event\SsrRenderFailedEvent;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Configuration\Exception\ExtensionConfigurationExtensionNotConfiguredException;
use TYPO3\CMS\Core\Configuration\Exception\ExtensionConfigurationPathDoesNotExistException;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\RequestFactory;

/**
 * Sends page objects to the Inertia SSR server (`POST {ssrUrl}/render`),
 * after Inertia\Ssr\HttpGateway in inertia-laravel 3.x. Any failure
 * returns null, so the page is rendered on the client instead.
 */
class SsrGateway implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public const DEFAULT_URL = 'http://127.0.0.1:13714';

    protected bool|\Closure $disabled = false;

    /** @var list<string> */
    protected array $except = [];

    public function __construct(
        protected readonly RequestFactory $requestFactory,
        protected readonly ExtensionConfiguration $extensionConfiguration,
        protected readonly EventDispatcherInterface $eventDispatcher,
    ) {}

    /**
     * @param array<string, mixed> $page
     */
    public function dispatch(array $page, ServerRequestInterface $request): ?SsrResponse
    {
        $settings = $this->settings();
        if (!$this->isEnabled($request, $settings)) {
            return null;
        }

        try {
            $response = $this->requestFactory->request(rtrim($settings['ssrUrl'], '/') . '/render', 'POST', [
                'json' => $page,
                'timeout' => $settings['ssrTimeout'],
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            $this->fail($page, ['error' => $e->getMessage(), 'type' => 'connection']);

            return null;
        }

        $data = json_decode((string)$response->getBody(), true);
        if ($response->getStatusCode() >= 400) {
            $this->fail($page, \is_array($data) ? $data : ['error' => 'HTTP ' . $response->getStatusCode()]);

            return null;
        }
        if (!\is_array($data) || !\is_string($data['body'] ?? null)) {
            return null;
        }

        return new SsrResponse(implode("\n", array_filter((array)($data['head'] ?? []), 'is_string')), $data['body']);
    }

    /**
     * Turns SSR off, for this request or while the closure returns true.
     *
     * @param bool|\Closure(ServerRequestInterface): bool $condition
     */
    public function disable(bool|\Closure $condition = true): void
    {
        $this->disabled = $condition;
    }

    /**
     * Never renders these paths on the server: `account` or `account/*`.
     *
     * @param string|list<string> $paths
     */
    public function except(string|array $paths): void
    {
        $this->except = [...$this->except, ...(array)$paths];
    }

    /**
     * @param array{ssrEnabled: bool, ssrUrl: string, ssrBundle: string, ssrTimeout: float} $settings
     */
    protected function isEnabled(ServerRequestInterface $request, array $settings): bool
    {
        $disabled = $this->disabled instanceof \Closure ? (bool)($this->disabled)($request) : $this->disabled;
        if ($disabled || !$settings['ssrEnabled']) {
            return false;
        }
        if ($settings['ssrBundle'] !== '' && !is_file(Environment::getProjectPath() . '/' . ltrim($settings['ssrBundle'], '/'))) {
            return false;
        }

        $path = trim($request->getUri()->getPath(), '/');
        foreach ($this->except as $pattern) {
            if (fnmatch(trim($pattern, '/'), $path)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $page
     * @param array<string, mixed> $details
     */
    protected function fail(array $page, array $details): void
    {
        $error = \is_string($details['error'] ?? null) ? $details['error'] : 'Unknown SSR error';
        $type = \is_string($details['type'] ?? null) ? $details['type'] : 'unknown';

        $this->logger?->warning('Inertia SSR failed ({type}), rendering on the client: {error}', ['type' => $type, 'error' => $error]);
        $this->eventDispatcher->dispatch(new SsrRenderFailedEvent($page, $error, $type, $details));
    }

    /**
     * @return array{ssrEnabled: bool, ssrUrl: string, ssrBundle: string, ssrTimeout: float}
     */
    protected function settings(): array
    {
        try {
            $configuration = $this->extensionConfiguration->get('inertia');
        } catch (ExtensionConfigurationExtensionNotConfiguredException|ExtensionConfigurationPathDoesNotExistException) {
            $configuration = [];
        }
        $configuration = \is_array($configuration) ? $configuration : [];

        return [
            'ssrEnabled' => (bool)($configuration['ssrEnabled'] ?? false),
            'ssrUrl' => \is_string($configuration['ssrUrl'] ?? null) && $configuration['ssrUrl'] !== '' ? $configuration['ssrUrl'] : self::DEFAULT_URL,
            'ssrBundle' => \is_string($configuration['ssrBundle'] ?? null) ? $configuration['ssrBundle'] : '',
            'ssrTimeout' => is_numeric($configuration['ssrTimeout'] ?? null) ? (float)$configuration['ssrTimeout'] : 5.0,
        ];
    }
}
