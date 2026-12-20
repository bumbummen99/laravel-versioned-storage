<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelVersionedStorage;

use Carbon\CarbonImmutable;

/**
 * Read-only description of a published, non-retired version.
 */
final readonly class PublishedVersion
{
    public function __construct(
        public string $version,
        public CarbonImmutable $publishedAt,
    ) {}
}
