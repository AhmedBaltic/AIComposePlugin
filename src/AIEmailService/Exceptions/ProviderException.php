<?php

declare(strict_types=1);

namespace HercegDoo\AIComposePlugin\AIEmailService\Exceptions;

use Curl\Curl;

class ProviderException extends \Exception
{
    /** Short code for logs, such as timeout or http_429. It never holds request or response data. */
    private string $reason;

    public function __construct(string $message = '', string $reason = 'provider_error', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->reason = preg_match('/^[a-z0-9_]{1,40}$/D', $reason) === 1 ? $reason : 'provider_error';
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    /** The reason code of a failed request: timeout, http_<status>, curl_<code>, or provider_error. */
    public static function reasonFromCurl(Curl $curl): string
    {
        $curlCode = \is_int($curl->curlErrorCode) ? $curl->curlErrorCode : 0;
        if ($curlCode === \CURLE_OPERATION_TIMEDOUT) {
            return 'timeout';
        }
        $status = \is_int($curl->httpStatusCode) ? $curl->httpStatusCode : 0;
        if ($status >= 400 && $status <= 599) {
            return 'http_' . $status;
        }

        return $curlCode > 0 ? 'curl_' . $curlCode : 'provider_error';
    }
}
