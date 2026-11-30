<?php

namespace CryptoNoises\Bots\Helpers;

/**
 * Previews made by this instance are files under TEZOS_IPFS_LOCAL_BASE_PATH, served at TEZOS_IPFS_LOCAL_BASE_URL.
 * That URL is often not reachable from the internet, so the bots upload the file itself instead of passing the
 * URL to Telegram or Discord, the way the Matrix bot always has.
 */
final class LocalMedia
{
    const kMAX_BYTES = 10 * 1024 * 1024;     // Telegram's photo limit; previews are tens of kilobytes

    /** The local file behind one of our own preview URLs, or null for any other URL */
    public static function PathForUrl(?string $url): ?string
    {
        $localBase = rtrim(\CryptoNoisesTezos\Config::cfg()->ipfsLocalBaseUrl, '/');
        $localPath = rtrim(\CryptoNoisesTezos\Config::cfg()->ipfsLocalBasePath, '/');

        if ($url === null || $localBase === '' || $localPath === '' || !str_starts_with($url, $localBase.'/'))
            return null;

        $relative = rawurldecode(substr(parse_url($url, PHP_URL_PATH) ?? '', strlen((string) parse_url($localBase, PHP_URL_PATH))));
        $root     = realpath($localPath);
        $file     = realpath($localPath.'/'.ltrim($relative, '/'));

        if ($root === false || $file === false || !str_starts_with($file, $root.'/') || !is_file($file))
            return null;

        $size = @filesize($file);

        return ($size !== false && $size > 0 && $size <= self::kMAX_BYTES) ? $file : null;
    }
}
