<?php

declare(strict_types=1);

namespace LeonWbr\Inertia\Tests\Functional\Fixtures\Extensions\InertiaTest\Classes;

use LeonWbr\Inertia\Service\InertiaService;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Attribute\AsAllowedCallable;
use TYPO3\CMS\Frontend\Response\ResponseData;

/**
 * Flashes an error and redirects the way Extbase plugins do: Extbase puts
 * the status and headers of their response in `frontend.response.data`.
 */
final class RedirectPlugin
{
    public function __construct(
        private readonly InertiaService $inertia,
    ) {}

    /**
     * @param array<mixed> $conf
     */
    #[AsAllowedCallable]
    public function render(string $content, array $conf, ServerRequestInterface $request): string
    {
        $this->inertia->withErrors(['name' => ['Enter your name.']]);

        $responseData = $request->getAttribute('frontend.response.data');
        if ($responseData instanceof ResponseData) {
            $responseData->setStatusCode(303);
            $responseData->setHeader('Location', ['/visible/child']);
        }

        return '';
    }
}
