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

use MusicBrainz\Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WpOrg\Requests\Exception as RequestsException;

class ThrottledHttpAdapterTest extends TestCase
{
    private const OPTIONS = ['user-agent' => 'Ampache/7.10.7 (https://example.com)'];

    private MusicBrainzStatus $status;

    protected function setUp(): void
    {
        $this->status = new MusicBrainzStatus();
    }

    /**
     * @return array<string, array{?string, string}>
     */
    public static function serverProvider(): array
    {
        return [
            'nothing' => [null, 'https://musicbrainz.org/ws/2'],
            'empty' => ['', 'https://musicbrainz.org/ws/2'],
            'not a url' => ['this is not a url', 'https://musicbrainz.org/ws/2'],
            'another scheme' => ['ftp://mb.example.com', 'https://musicbrainz.org/ws/2'],
            'only a host' => ['https://mb.example.com', 'https://mb.example.com/ws/2'],
            'a trailing slash' => ['https://mb.example.com/', 'https://mb.example.com/ws/2'],
            'the full path' => ['https://mb.example.com/ws/2', 'https://mb.example.com/ws/2'],
            'the full path and a slash' => [' https://mb.example.com/ws/2/ ', 'https://mb.example.com/ws/2'],
            'a subfolder and a port' => ['https://mb.example.com:5000/mb', 'https://mb.example.com:5000/mb/ws/2'],
            'no scheme' => ['mb.example.com:5000', 'http://mb.example.com:5000/ws/2'],
            'a container name' => ['http://musicbrainz_web:5000', 'http://musicbrainz_web:5000/ws/2'],
            'an upper case scheme' => ['HTTPS://mb.example.com', 'HTTPS://mb.example.com/ws/2'],
            'an ip address' => ['http://[::1]:5000', 'http://[::1]:5000/ws/2'],
            'a query' => ['https://mb.example.com/?fmt=json', 'https://musicbrainz.org/ws/2'],
            'a fragment' => ['https://mb.example.com/#top', 'https://musicbrainz.org/ws/2'],
            'no host' => ['https://', 'https://musicbrainz.org/ws/2'],
        ];
    }

    #[DataProvider('serverProvider')]
    public function testTheServerIsReadFromTheSetting(?string $server, string $expected): void
    {
        $subject = $this->adapter($server);
        $subject->call('artist/', ['query' => 'nirvana', 'fmt' => 'json'], self::OPTIONS);

        self::assertSame([$expected . '/artist/?query=nirvana&fmt=json'], $subject->requested);
    }

    /**
     * @return array<string, array{?string, int, list<float>}>
     */
    public static function throttleProvider(): array
    {
        return [
            'a mirror without a wait' => ['https://mb.example.com', 0, []],
            'a negative wait' => ['https://mb.example.com', -1, []],
            'too short' => ['https://mb.example.com', 25, [1.0]],
            'in range' => ['https://mb.example.com', 250, [2.5]],
            'too long' => ['https://mb.example.com', 5000, [10.0]],
            'the public server always waits' => [null, 0, [1.0]],
            'the public server by name' => ['https://MusicBrainz.org/ws/2', 0, [1.0]],
            'the public server with a dot' => ['https://musicbrainz.org.', 0, [1.0]],
            'another server with a similar name' => ['https://notmusicbrainz.org', 0, []],
            'the public beta server' => ['https://beta.musicbrainz.org', 0, [1.0]],
            'a bad url is the public server' => ['this is not a url', 0, [1.0]],
        ];
    }

    /**
     * @param list<float> $expected
     */
    #[DataProvider('throttleProvider')]
    public function testTheWaitIsReadFromTheSetting(?string $server, int $throttle, array $expected): void
    {
        $subject = $this->adapter($server, $throttle);
        $subject->call('artist/', [], self::OPTIONS);

        self::assertSame($expected, $subject->waits);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function requestErrorProvider(): array
    {
        return ['400' => [400], '404' => [404]];
    }

    #[DataProvider('requestErrorProvider')]
    public function testAJsonErrorAboutTheRequestIsStillReturned(int $status): void
    {
        $subject          = $this->adapter();
        $subject->answers = [$subject::answer($status, '{"error":"Not Found"}')];

        $result = $subject->call('artist/', [], self::OPTIONS);

        self::assertSame('Not Found', $result->error ?? null);
        self::assertSame(0, $this->status->getFailures());
    }

    public function testAnArrayIsReturnedWhenAskedFor(): void
    {
        $subject          = $this->adapter();
        $subject->answers = [$subject::answer(200, '{"id":"1"}')];

        self::assertSame(['id' => '1'], $subject->call('artist/', [], self::OPTIONS, false, true));
    }

    /**
     * @return array<string, array{int}>
     */
    public static function temporaryStatusProvider(): array
    {
        return ['429' => [429], '502' => [502], '503' => [503], '504' => [504]];
    }

    #[DataProvider('temporaryStatusProvider')]
    public function testATemporaryErrorIsTriedAgain(int $status): void
    {
        $subject          = $this->adapter(retries: 3);
        $subject->answers = [
            $subject::answer($status, '<html>'),
            new RequestsException('timed out', 'curlerror'),
            $subject::answer(200, '{"id":"1"}'),
        ];

        $result = $subject->call('artist/', [], self::OPTIONS);

        self::assertSame('1', $result->id ?? null);
        self::assertSame([2.0, 4.0], $subject->waits);
        self::assertSame(0, $this->status->getFailures());
    }

    public function testItGivesUpAfterTheLastRetry(): void
    {
        $subject          = $this->adapter(retries: 3);
        $subject->answers = [$subject::answer(503, '<html>')];

        try {
            $subject->call('artist/', [], self::OPTIONS);
            self::fail('no exception');
        } catch (Exception $error) {
            self::assertSame(503, $error->getCode());
        }

        self::assertCount(4, $subject->requested);
        self::assertSame([2.0, 4.0, 8.0], $subject->waits);
        self::assertSame(1, $this->status->getFailures());
    }

    public function testAConnectionFailureIsACatchableException(): void
    {
        $previous         = new RequestsException('timed out', 'curlerror');
        $subject          = $this->adapter();
        $subject->answers = [$previous];

        try {
            $subject->call('artist/', [], self::OPTIONS);
            self::fail('no exception');
        } catch (Exception $error) {
            self::assertSame($previous, $error->getPrevious());
        }

        self::assertCount(1, $subject->requested);
        self::assertSame(1, $this->status->getFailures());
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function brokenAnswerProvider(): array
    {
        return [
            'unauthorized with json' => [401, '{"error":"Unauthorized"}'],
            'forbidden with json' => [403, '{"error":"Forbidden"}'],
            'a server error with json' => [500, '{"error":"Internal server error"}'],
            'a page instead of json' => [200, '<html>login</html>'],
            'an empty body' => [200, ''],
            'a json string' => [200, '"text"'],
            'forbidden' => [403, 'Forbidden'],
        ];
    }

    #[DataProvider('brokenAnswerProvider')]
    public function testABrokenAnswerFailsWithoutARetry(int $status, string $body): void
    {
        $subject          = $this->adapter(retries: 3);
        $subject->answers = [$subject::answer($status, $body)];

        try {
            $subject->call('artist/', [], self::OPTIONS);
            self::fail('no exception');
        } catch (Exception $error) {
            self::assertSame($status, $error->getCode());
        }

        self::assertCount(1, $subject->requested);
        self::assertSame(1, $this->status->getFailures());
    }

    /**
     * @return array<string, array{string, float}>
     */
    public static function retryAfterProvider(): array
    {
        return [
            'longer than our own wait' => ['30', 30.0],
            'shorter than our own wait' => ['1', 2.0],
            'capped' => ['3600', 60.0],
            'not a number' => ['soon', 2.0],
            'negative' => ['-5', 2.0],
            'a relative date' => ['tomorrow', 2.0],
            'a date in the past' => ['Wed, 21 Oct 2015 07:28:00 GMT', 2.0],
        ];
    }

    #[DataProvider('retryAfterProvider')]
    public function testRetryAfterIsFollowed(string $header, float $expected): void
    {
        $subject          = $this->adapter(retries: 1);
        $subject->answers = [$subject::answer(503, '', $header), $subject::answer(200)];

        $subject->call('artist/', [], self::OPTIONS);

        self::assertSame([$expected], $subject->waits);
    }

    public function testRetryAfterCanBeADate(): void
    {
        $subject          = $this->adapter(retries: 1);
        $subject->answers = [
            $subject::answer(503, '', gmdate('D, d M Y H:i:s', time() + 30) . ' GMT'),
            $subject::answer(200),
        ];

        $subject->call('artist/', [], self::OPTIONS);

        self::assertEqualsWithDelta(30.0, $subject->waits[0], 2.0);
    }

    public function testARetryWaitsAtLeastAsLongAsTheThrottle(): void
    {
        $subject          = $this->adapter(throttle: 500, retries: 3);
        $subject->answers = [$subject::answer(503)];
        try {
            $subject->call('artist/', [], self::OPTIONS);
            self::fail('no exception');
        } catch (Exception) {
            // the last wait is the one before the next lookup
            self::assertSame([5.0, 5.0, 8.0, 5.0], $subject->waits);
        }
    }

    public function testTheLongestRetryAfterCanBeSet(): void
    {
        $subject          = new RecordingThrottledHttpAdapter($this->status, 'https://mb.example.com', 0, 1, 15);
        $subject->answers = [$subject::answer(503, '', '30'), $subject::answer(200)];

        $subject->call('artist/', [], self::OPTIONS);

        self::assertSame([15.0], $subject->waits);
    }

    public function testA429WithJsonFails(): void
    {
        $subject          = $this->adapter();
        $subject->answers = [$subject::answer(429, '{"error":"slow down"}')];

        $this->expectException(Exception::class);
        $this->expectExceptionCode(429);

        $subject->call('artist/', [], self::OPTIONS);
    }

    public function testASuccessStartsTheRowOfFailuresAgain(): void
    {
        $subject          = $this->adapter();
        $failure          = $subject::answer(503);
        $subject->answers = [$failure, $failure, $failure, $failure, $subject::answer(200), $failure];
        for ($count = 0; $count < 6; $count++) {
            try {
                $subject->call('artist/', [], self::OPTIONS);
            } catch (Exception) {
                // only the fifth call works
            }
        }

        self::assertSame(5, $this->status->getFailures());
        self::assertFalse($this->status->isDown());
    }

    public function testHeadersAndEncodedValuesAreSentAsTheyAre(): void
    {
        $subject = $this->adapter();
        $subject->call('artist/', ['query' => 'artist:AC%5C%2FDC'], self::OPTIONS);

        self::assertSame(['https://mb.example.com/ws/2/artist/?query=artist:AC%5C%2FDC'], $subject->requested);
        self::assertSame([['Accept' => 'application/json', 'User-Agent' => self::OPTIONS['user-agent']]], $subject->sentHeaders);
        self::assertSame([[]], $subject->sentOptions);
    }

    public function testCredentialsAreSentWhenNeeded(): void
    {
        $subject = $this->adapter();
        $subject->call('artist/', [], self::OPTIONS + ['user' => 'name', 'password' => 'secret'], true);

        self::assertSame([['auth' => ['name', 'secret']]], $subject->sentOptions);
    }

    public function testNothingIsSentOnceTheServerIsDown(): void
    {
        $subject          = $this->adapter();
        $subject->answers = [$subject::answer(503)];
        for ($count = 0; $count < 7; $count++) {
            try {
                $subject->call('artist/', [], self::OPTIONS);
                self::fail('no exception');
            } catch (Exception) {
                // every call fails
            }
        }

        self::assertCount(5, $subject->requested);
        self::assertSame(7, $this->status->getFailures());
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function missingCredentialsProvider(): array
    {
        return [
            'both' => [[]],
            'the password' => [['user' => 'name']],
            'the user' => [['password' => 'secret']],
        ];
    }

    /**
     * @param array<string, string> $credentials
     */
    #[DataProvider('missingCredentialsProvider')]
    public function testCredentialsAreNeededForAuthentication(array $credentials): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Authentication is required');

        $this->adapter()->call('artist/', [], self::OPTIONS + $credentials, true);
    }

    public function testAUserAgentIsNeeded(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('User Agent');

        $this->adapter()->call('artist/');
    }

    private function adapter(
        ?string $server = 'https://mb.example.com',
        int $throttle = 0,
        int $retries = 0,
    ): RecordingThrottledHttpAdapter {
        return new RecordingThrottledHttpAdapter($this->status, $server, $throttle, $retries);
    }
}
