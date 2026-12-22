<?php

declare(strict_types=1);

namespace LeonWbr\Inertia\Event;

/**
 * Dispatched when the SSR server could not render a page; the page is then
 * rendered on the client. `type` is the SSR server's classification
 * (`missing-component`, `browser-api`, `render`, …) or `connection` when it
 * could not be reached; `details` is its whole error response (`hint`,
 * `browserApi`, `stack`, `sourceLocation`).
 */
final readonly class SsrRenderFailedEvent
{
    /**
     * @param array<string, mixed> $page
     * @param array<string, mixed> $details
     */
    public function __construct(
        public array $page,
        public string $error,
        public string $type,
        public array $details = [],
    ) {}
}
