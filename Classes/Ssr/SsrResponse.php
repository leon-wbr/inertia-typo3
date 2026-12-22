<?php

declare(strict_types=1);

namespace LeonWbr\Inertia\Ssr;

/**
 * What the Inertia SSR server rendered: tags for the document head, and the
 * body that replaces the page script and mount point.
 */
final readonly class SsrResponse
{
    public function __construct(
        public string $head,
        public string $body,
    ) {}
}
