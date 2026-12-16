<?php
declare(strict_types=1);

namespace SmsApp\NetSapiens;

/** Optional provider capability for safely fetching an image URL from its own origin. */
interface ProviderMediaFetcherInterface
{
    /** @return array{mime_type: string, bytes: string}|null */
    public function fetchProviderMedia(string $fileAccessUrl): ?array;
}
