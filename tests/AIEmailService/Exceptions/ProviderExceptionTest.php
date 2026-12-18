<?php

declare(strict_types=1);

namespace HercegDoo\AIComposePlugin\Tests\AIEmailService\Exceptions;

use Curl\Curl;
use HercegDoo\AIComposePlugin\AIEmailService\Exceptions\ProviderException;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class ProviderExceptionTest extends TestCase
{
    public function testReasonDefaultsToProviderError(): void
    {
        self::assertSame('provider_error', (new ProviderException('Failed'))->getReason());
        self::assertSame('missing_key', (new ProviderException('Failed', 'missing_key'))->getReason());
    }

    public function testReasonThatIsNotAShortCodeIsReplaced(): void
    {
        // A reason must never carry text such as a provider message or mail content.
        self::assertSame('provider_error', (new ProviderException('Failed', 'Invalid key sk-123 for alice@example.com'))->getReason());
        self::assertSame('provider_error', (new ProviderException('Failed', ''))->getReason());
    }

    public function testReasonFromCurlTellsTimeoutHttpStatusAndCurlErrorApart(): void
    {
        self::assertSame('timeout', ProviderException::reasonFromCurl(self::curl(\CURLE_OPERATION_TIMEDOUT, 0)));
        self::assertSame('http_429', ProviderException::reasonFromCurl(self::curl(0, 429)));
        self::assertSame('http_500', ProviderException::reasonFromCurl(self::curl(0, 500)));
        self::assertSame('curl_7', ProviderException::reasonFromCurl(self::curl(\CURLE_COULDNT_CONNECT, 0)));
        self::assertSame('provider_error', ProviderException::reasonFromCurl(self::curl(0, 200)));
    }

    private static function curl(int $curlErrorCode, int $httpStatusCode): Curl
    {
        $curl = new Curl();
        $curl->curlError = $curlErrorCode !== 0;
        $curl->curlErrorCode = $curlErrorCode;
        $curl->httpStatusCode = $httpStatusCode;

        return $curl;
    }
}
