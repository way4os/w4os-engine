<?php

declare(strict_types=1);

namespace W4OS\Engine\Network;

/**
 * HTTP requests to the services of a grid: the body of the answer, null when there is none or its status is not 2xx.
 */
final class Http
{
    /**
     * Through curl, which stops at the end of the answer: the HTTP streams of PHP read until the server closes, two seconds more
     * with the servers of OpenSimulator, which keep the connection open.
     *
     * @param array<string,scalar>|string $body the fields of a form, or the body as it is
     * @param list<string> $headers
     * @param bool $verify whether the certificate of an https address is checked
     */
    public static function post(string $url, array|string $body, array $headers = [], int $timeout = 5, bool $verify = true): ?string
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return null;
        }
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => is_array($body) ? http_build_query($body) : $body,
            CURLOPT_HTTPHEADER => $headers ?: ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => $verify,
            CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
        ]);

        return self::answer($handle, curl_exec($handle));
    }

    /**
     * A POST and its answer, whatever its status: [the status, 0 when nothing answered; the body].
     *
     * @param array<string,scalar>|string $body the fields of a form, or the body as it is
     * @return array{0:int,1:string}
     */
    public static function exchange(string $url, array|string $body, int $timeout = 5): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return [0, ''];
        }
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => is_array($body) ? http_build_query($body) : $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
            CURLOPT_TIMEOUT => $timeout,
        ]);
        $answer = curl_exec($handle);

        return [is_string($answer) ? (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE) : 0, is_string($answer) ? $answer : ''];
    }

    /**
     * A request of any method and its answer, whatever its status: the transport of Client\Engine.
     *
     * @param array<string,string> $headers by name
     * @return array{0:int,1:string}
     * @throws \RuntimeException when nothing answers
     */
    public static function send(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 15): array
    {
        $handle = curl_init($url);
        $handle !== false || throw new \RuntimeException("not an address: $url");
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => array_map(static fn(string $name, string $value): string => "$name: $value", array_keys($headers), $headers),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_TIMEOUT => $timeout,
        ] + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : []));
        $answer = curl_exec($handle);
        is_string($answer) || throw new \RuntimeException(curl_error($handle) ?: 'no answer');

        return [(int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $answer];
    }

    public static function get(string $url, int $timeout = 5): ?string
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return null;
        }
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
            CURLOPT_TIMEOUT => $timeout,
        ]);

        return self::answer($handle, curl_exec($handle));
    }

    /**
     * The bodies of several addresses, asked at once: each null when it does not answer within the timeout, whatever its status.
     *
     * @param list<string> $urls
     * @return array<string,?string>
     */
    public static function many(array $urls, int $timeout = 2): array
    {
        $multi = curl_multi_init();
        $handles = [];
        foreach (array_unique($urls) as $url) {
            $handle = curl_init($url);
            if ($handle === false) {
                continue;
            }
            curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => $timeout, CURLOPT_TIMEOUT => $timeout]);
            curl_multi_add_handle($multi, $handle);
            $handles[$url] = $handle;
        }
        do {
            $status = curl_multi_exec($multi, $running);
            $running > 0 && curl_multi_select($multi, 0.5);
        } while ($running > 0 && $status === CURLM_OK);
        $bodies = array_fill_keys($urls, null);
        foreach ($handles as $url => $handle) {
            $body = curl_multi_getcontent($handle);
            $bodies[$url] = curl_errno($handle) === 0 && is_string($body) ? $body : null;
            curl_multi_remove_handle($multi, $handle);
        }
        curl_multi_close($multi);

        return $bodies;
    }

    /**
     * A text at an address: a text/* answer, or one that says no type (a plain file some servers send without one, the guide of
     * 2do.directory), of `$max` bytes at most (a longer one is cut off and refused); any other type is refused.
     */
    public static function text(string $url, int $max, int $timeout = 5): ?string
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return null;
        }
        $body = '';
        curl_setopt_array($handle, [
            CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            // Read until it is too long
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, $max): int {
                $body .= $chunk;

                return strlen($body) > $max ? 0 : strlen($chunk);
            },
        ]);
        $done = curl_exec($handle);
        $type = strtolower((string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE));

        return $done !== false && strlen($body) <= $max && ($type === '' || str_starts_with($type, 'text/')) ? self::answer($handle, $body) : null;
    }

    private static function answer(\CurlHandle $handle, string|bool $body): ?string
    {
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        return is_string($body) && $status >= 200 && $status < 300 ? $body : null;
    }
}
