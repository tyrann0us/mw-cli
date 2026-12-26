<?php

declare(strict_types=1);

namespace MwCli;

use Closure;
use MediaWiki\Http\HttpRequestFactory;
use StatusValue;

/**
 * Downloads a URL into a file through MediaWiki's HTTP client, which follows the wiki's proxy
 * settings, or, for commands without a wiki, through PHP's own HTTP client.
 */
final class Download
{
    /**
     * @param HttpRequestFactory|null $http MediaWiki's client; null without a wiki, which uses
     *     PHP's client, https only.
     * @param Closure|null $statusText Command::statusText(), for MediaWiki's error messages. Not
     *     typed further: StatusValue is generic only after MediaWiki 1.43.
     * @param bool $httpsOnly Refuse a redirect to anything but https: anyone on the way could
     *     swap a plain http download.
     */
    public function __construct(
        private readonly ?HttpRequestFactory $http,
        private readonly ?Closure $statusText = null,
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
        return $this->http === null
            ? self::streamToFile($url, $path, (int) ($options['timeout'] ?? 30), $max)
            : $this->httpToFile($this->http, $url, $path, $options, $max);
    }

    /**
     * @param array<string,mixed> $options
     */
    private function httpToFile(
        HttpRequestFactory $http,
        string $url,
        string $path,
        array $options,
        int $max
    ): ?string {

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
            $request = $http->create($url, $options, __METHOD__);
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
            default => "Can't download it: " . rtrim(($this->statusText ?? 'strval')(
                StatusValue::newFatal($status->getMessages()[0])
            ), '.') . '.',
        };
    }

    /**
     * Without a wiki: PHP's HTTP client, with no proxy, since there are no wiki settings for one.
     * Only https, also after a redirect, as there's no wiki whose settings could allow more. The
     * body is streamed into the file.
     */
    private static function streamToFile(string $url, string $path, int $timeout, int $max): ?string
    {
        $context = stream_context_create(['http' => [
            'follow_location' => 0,
            // An error response opens too, so its status can be reported.
            'ignore_errors' => true,
            'timeout' => $timeout,
            'header' => "User-Agent: MW-CLI\r\n",
        ],
        ]);
        for ($hops = 0; $hops <= 5; $hops++) {
            if (!str_starts_with($url, 'https://')) {
                return "Can't download it: it redirects to '$url', which isn't secure.";
            }
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported below.
            $in = @fopen($url, 'rb', false, $context);
            if ($in === false) {
                $host = (string) parse_url($url, PHP_URL_HOST);
                return "Can't download it: can't connect to $host.";
            }
            $headers = stream_get_meta_data($in)['wrapper_data'] ?? [];
            $headers = is_array($headers) ? $headers : [];
            $code = (int) (explode(' ', (string) ($headers[0] ?? ''))[1] ?? 0);
            $fields = [];
            foreach ($headers as $header) {
                [$name, $value] = explode(':', (string) $header, 2) + [1 => ''];
                $fields[strtolower($name)] = trim($value);
            }
            $next = self::redirect($code, $fields['location'] ?? '', $url);
            if ($next === null) {
                $length = isset($fields['content-length']) ? (int) $fields['content-length'] : null;
                return self::copy($in, $path, $code, $max, $length);
            }
            fclose($in);
            $url = $next;
        }
        return "Can't download it: it redirects too often, or nowhere.";
    }

    /**
     * Copies a response that isn't a redirect into the file. A body shorter than its
     * Content-Length means the connection ended early.
     *
     * @param resource $in
     */
    // phpcs:ignore Syde.Functions.ArgumentTypeDeclaration -- PHP has no type for resources.
    private static function copy($in, string $path, int $code, int $max, ?int $length): ?string
    {
        $out = $code >= 200 && $code < 300 ? fopen($path, 'wb') : false;
        $copied = $out ? stream_copy_to_stream($in, $out, $max === PHP_INT_MAX ? null : $max + 1) : 0;
        fclose($in);
        $out && fclose($out);
        return match (true) {
            $out === false => "Can't download it: the server answered with HTTP status $code.",
            $copied === false => "Can't copy it to a temporary file.",
            $length !== null && $copied < $length
                => "Can't download it: the connection ended early.",
            default => $copied > $max ? "The file is larger than $max bytes." : null,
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
