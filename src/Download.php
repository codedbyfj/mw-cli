<?php

declare(strict_types=1);

namespace MwCli;

use Closure;
use MediaWiki\Http\HttpRequestFactory;
use StatusValue;

/**
 * Downloads a URL into a file through MediaWiki's HTTP client, which follows the wiki's proxy
 * settings, for `mw media import` and `mw extension install`.
 */
final class Download
{
    /**
     * @param Closure $statusText Command::statusText(), for MediaWiki's error messages. Not
     *     typed further: StatusValue is generic only after MediaWiki 1.43.
     * @param bool $httpsOnly Refuse a redirect to anything but https: anyone on the way could
     *     swap a plain http download.
     */
    public function __construct(
        private readonly HttpRequestFactory $http,
        private readonly Closure $statusText,
        private readonly bool $httpsOnly = false
    ) {
    }

    /**
     * Downloads the URL into the file, if it isn't larger than $max bytes. Returns why the
     * download failed, if it did.
     *
     * @param array<string,mixed> $options For MediaWiki's client, such as timeout and proxy.
     */
    public function toFile(string $url, string $path, array $options = [], int $max = PHP_INT_MAX): ?string
    {
        $file = fopen($path, 'wb');
        $options = ['followRedirects' => false] + $options;
        $written = 0;
        $short = false;
        $request = null;
        $insecure = null;
        // MediaWiki's client would write the body of each redirect into the file too, and
        // follow one from https to http, so this follows redirects itself, as MediaWiki's own
        // URL uploads do, and starts the file over. Unlike them, it follows every 3xx response
        // with a Location, and up to five redirects rather than four.
        for ($hops = 0; $hops <= 5; $hops++) {
            $file && ftruncate($file, 0) && rewind($file);
            $written = 0;
            $short = false;
            $request = $this->http->create($url, $options, __METHOD__);
            // Streams the body into the file, so a large file doesn't have to fit into memory,
            // and stops once it is larger than $max.
            // Without curl, the client doesn't stop on a short write, so it is noted here.
            $request->setCallback(
                static function (mixed $handle, string $data) use ($file, $max, &$written, &$short): int {
                    $written += strlen($data);
                    $length = $file && $written <= $max ? (int) fwrite($file, $data) : 0;
                    $short = $short || $length < strlen($data);
                    return $length;
                }
            );
            $status = $request->execute();
            $location = (string) $request->getResponseHeader('location');
            $next = self::redirect($request->getStatus(), $location, $url);
            $secure = $next === null || !$this->httpsOnly || str_starts_with($next, 'https://');
            $insecure = $secure ? null : $next;
            if ($next === null || $insecure !== null) {
                break;
            }
            $url = $next;
        }
        $file && fclose($file);
        $code = (int) $request?->getStatus();
        // An HTTP error comes first: the body of an error page isn't the file.
        return match (true) {
            $insecure !== null
                => "Can't download it: it redirects to '$insecure', which isn't secure.",
            $code < 400 && $written > $max => "The file is larger than $max bytes.",
            $code < 400 && $short => "Can't copy it to a temporary file.",
            // MediaWiki counts a redirect as a success, but its body isn't the file.
            $code >= 300 && $code < 400 => "Can't download it: it redirects too often, or nowhere.",
            $status->isOK() => null,
            // A failed connection brings a second error, a meaningless "0 Error" status.
            default => "Can't download it: " . rtrim(($this->statusText)(
                StatusValue::newFatal($status->getMessages()[0])
            ), '.') . '.',
        };
    }

    /**
     * The URL a response with this status and Location header redirects to, or null if it
     * isn't a redirect.
     */
    private static function redirect(int $code, string $location, string $url): ?string
    {
        if ($code < 300 || $code >= 400 || $location === '') {
            return null;
        }
        // The Location may be relative to the URL that sent it.
        $parts = parse_url($url) ?: [];
        $scheme = $parts['scheme'] ?? 'http';
        $port = isset($parts['port']) ? ":{$parts['port']}" : '';
        $origin = "$scheme://" . ($parts['host'] ?? '') . $port;
        $path = $parts['path'] ?? '/';
        $directory = substr($path, 0, (int) strrpos($path, '/') + 1);
        // A Location with any scheme, which goes in lower case to MediaWiki's client; the
        // client refuses those it can't fetch.
        $absolute = preg_match('#^([a-z][a-z0-9+.-]*)(:.*)$#is', $location, $match)
            ? strtolower($match[1]) . $match[2]
            : null;
        return match (true) {
            $absolute !== null => $absolute,
            str_starts_with($location, '//') => "$scheme:$location",
            str_starts_with($location, '/') => $origin . $location,
            str_starts_with($location, '?') => $origin . $path . $location,
            default => $origin . $directory . $location,
        };
    }
}
