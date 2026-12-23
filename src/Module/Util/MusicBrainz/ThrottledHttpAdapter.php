<?php

declare(strict_types=1);

/**
 * vim:set softtabstop=4 shiftwidth=4 expandtab:
 *
 * LICENSE: GNU Affero General Public License, version 3 (AGPL-3.0-or-later)
 * Copyright Ampache.org, 2001-2026
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 */

namespace Ampache\Module\Util\MusicBrainz;

use DateTimeImmutable;
use DateTimeZone;
use MusicBrainz\Exception;
use MusicBrainz\HttpAdapters\AbstractHttpAdapter;
use WpOrg\Requests\Exception as RequestsException;
use WpOrg\Requests\Requests;
use WpOrg\Requests\Response;

/**
 * The library's adapter with a configurable server and wait, which also retries temporary errors
 */
class ThrottledHttpAdapter extends AbstractHttpAdapter
{
    private const RETRY_STATUS = [429, 502, 503, 504];

    /** Errors about the request itself, the callers read the json of these */
    private const REQUEST_ERRORS = [400, 404];

    /** Hundredths of a second */
    private readonly int $throttle;

    /**
     * @param int $maxRetryAfter longest wait in seconds that a server can ask for
     */
    public function __construct(
        private readonly MusicBrainzStatus $status,
        ?string $server = null,
        int $throttle = 100,
        private readonly int $retries = 0,
        private readonly int $maxRetryAfter = 60,
    ) {
        $server = rtrim(trim((string) $server), '/');
        if ($server !== '') {
            if (!str_contains($server, '://')) {
                $server = 'http://' . $server;
            }

            // filter_var refuses host names with a '_', which are common for containers
            if (preg_match('~^https?://[^\s/?#]*[^\s/?#:](/[^\s?#]*)?$~i', $server) === 1) {
                $this->endpoint = (str_ends_with($server, '/ws/2'))
                    ? $server
                    : $server . '/ws/2';
            } else {
                debug_event(self::class, 'musicbrainz_server is not a valid url, using ' . $this->endpoint, 1);
            }
        }

        // only a private mirror can turn the wait off, the public server allows one request per second
        $host     = rtrim(strtolower((string) parse_url($this->endpoint, PHP_URL_HOST)), '.');
        $isPublic = $host === 'musicbrainz.org' || str_ends_with($host, '.musicbrainz.org');

        $this->throttle = ($throttle <= 0 && !$isPublic)
            ? 0
            : max(100, min(1000, $throttle));
    }

    /**
     * Perform an HTTP request on MusicBrainz
     *
     * @param array<string, string> $params
     * @param array<string, string> $options
     * @param bool $returnArray force json_decode to return an array instead of an object
     * @return array<array-key, mixed>|object
     * @throws Exception
     */
    public function call(
        string $path,
        array $params = [],
        array $options = [],
        bool $isAuthRequired = false,
        bool $returnArray = false,
    ): array|object {
        if (($options['user-agent'] ?? '') === '') {
            throw new Exception('You must set a valid User Agent before accessing the MusicBrainz API');
        }

        $requestOptions = [];
        if ($isAuthRequired) {
            if (($options['user'] ?? '') === '' || ($options['password'] ?? '') === '') {
                throw new Exception('Authentication is required');
            }

            $requestOptions['auth'] = [$options['user'], $options['password']];
        }

        if ($this->status->isDown()) {
            $this->status->recordSkippedLookup();

            throw new Exception('MusicBrainz is not available, skipped ' . $path);
        }

        $query = [];
        foreach ($params as $name => $value) {
            // AbstractFilter already urlencodes the Lucene escaped Query parts, so don't do it twice
            $query[] = $name . '=' . $value;
        }

        $url = $this->endpoint . '/' . $path;
        if ($query !== []) {
            $url .= '?' . implode('&', $query);
        }

        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => $options['user-agent'],
        ];

        try {
            $response = $this->requestWithRetries($url, $headers, $requestOptions);
        } catch (RequestsException $error) {
            $this->status->recordFailure();

            throw new Exception('MusicBrainz request failed: ' . $error->getMessage(), 0, $error);
        }

        $code = (int) $response->status_code;
        if ($code >= 400 && !in_array($code, self::REQUEST_ERRORS, true)) {
            $this->status->recordFailure();

            throw new Exception(sprintf('MusicBrainz request for %s failed with HTTP status %d', $path, $code), $code);
        }

        $result = json_decode($response->body, $returnArray);
        if (!is_array($result) && !is_object($result)) {
            $this->status->recordFailure();

            throw new Exception(sprintf('MusicBrainz sent an invalid response for %s with HTTP status %d', $path, $code), $code);
        }

        $this->status->recordSuccess();

        return $result;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $options
     * @throws RequestsException
     */
    protected function request(string $url, array $headers, array $options): Response
    {
        return Requests::get($url, $headers, $options);
    }

    protected function wait(float $seconds): void
    {
        usleep((int) ($seconds * 1000000));
    }

    /**
     * Send the request again after 2, 4, 8... seconds while the error looks temporary
     *
     * @param array<string, string> $headers
     * @param array<string, mixed> $options
     * @throws RequestsException
     */
    private function requestWithRetries(string $url, array $headers, array $options): Response
    {
        for ($attempt = 1; ; $attempt++) {
            $response = null;
            $error    = null;
            try {
                $response = $this->request($url, $headers, $options);
                $reason   = 'HTTP status ' . (int) $response->status_code;
            } catch (RequestsException $error) {
                $reason = $error->getMessage();
            }

            $isTemporary = $response === null || in_array($response->status_code, self::RETRY_STATUS, true);
            if (!$isTemporary || $attempt > $this->retries) {
                break;
            }

            $seconds = max(2 ** $attempt, $this->throttle / 100, $this->getRetryAfter($response));
            debug_event(self::class, sprintf('MusicBrainz request failed (%s), trying again in %d seconds', $reason, $seconds), 3);
            $this->wait((float) $seconds);
        }

        if ($this->throttle > 0) {
            $this->wait($this->throttle / 100);
        }

        if ($response === null) {
            throw $error;
        }

        return $response;
    }

    /**
     * The header holds seconds or a date
     */
    private function getRetryAfter(?Response $response): int
    {
        $header = trim((string) ($response?->headers['retry-after'] ?? ''));
        if (ctype_digit($header)) {
            return min($this->maxRetryAfter, (int) $header);
        }

        $date = DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $header, new DateTimeZone('UTC'));

        return ($date === false)
            ? 0
            : max(0, min($this->maxRetryAfter, $date->getTimestamp() - time()));
    }
}
