<?php

namespace Checkout;

use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;

class CheckoutApiException extends CheckoutException
{
    /**
     * @var array|string|int|float|bool|null the decoded JSON body of the response, usually an
     *     array (a JSON scalar decodes to its value); an empty array when there is no response or
     *     its body cannot be read, null when the body is not JSON
     */
    public $error_details;
    /**
     * @var HttpMetadata|null the reason phrase, status code, headers (cookies excluded) and
     *     protocol version of the response; null when there is none or it cannot be read
     */
    public $http_metadata;

    /**
     * @param RequestException $requestException a failed request of the HTTP client
     * @return CheckoutApiException with the response status in its message, or the failure's own
     *     code when there is no readable response (0 for the HTTP client's own errors), the
     *     response body in error_details and the response metadata in http_metadata
     */
    public static function from(
        #[\SensitiveParameter]
        RequestException $requestException
    ) {
        $response = CheckoutUtils::responseOf($requestException);
        $status = CheckoutUtils::statusOf($response);
        if ($status === null) {
            $code = $requestException->getCode();
            $status = is_int($code) ? $code : 0;
        }
        $ex = new CheckoutApiException(sprintf(
            "The API response status code (%d) does not indicate success.",
            $status
        ));
        $body = CheckoutUtils::bodyOf($response);
        $ex->error_details = $body === null ? [] : json_decode($body, true);
        $ex->http_metadata = self::metadataWithoutCookies($response);
        return $ex;
    }

    /**
     * Builds the metadata of a failed response, without its cookies.
     *
     * @param ResponseInterface|null $response the response of the failed request, if any
     * @return HttpMetadata|null the reason phrase, status code, headers without Set-Cookie and
     *     protocol version; null when there is no response or it cannot be read
     */
    private static function metadataWithoutCookies(
        #[\SensitiveParameter]
        $response
    ) {
        if (!$response instanceof ResponseInterface) {
            return null;
        }
        try {
            $headers = array_filter($response->getHeaders(), function ($name) {
                return !in_array(self::plainHeaderName($name), array("set-cookie", "set-cookie2"), true);
            }, ARRAY_FILTER_USE_KEY);
            $reason = $response->getReasonPhrase();
            $status = $response->getStatusCode();
            $protocol = $response->getProtocolVersion();
            // Implementations without return types (psr/http-message 1.0) may return anything.
            if (!is_string($reason) || !is_int($status) || !is_string($protocol)) {
                return null;
            }
            return new HttpMetadata($reason, $status, $headers, $protocol);
        } catch (\Exception $unreadable) {
            return null;
        } catch (\Throwable $unreadable) {
            return null;
        }
    }

    /**
     * @param mixed $name a header name
     * @return string the name in lower case with only its letters, digits and hyphens, so padding,
     *     control or format characters that a lenient PSR-7 implementation leaves in it do not hide
     *     which header it is
     */
    private static function plainHeaderName($name)
    {
        $plain = "";
        foreach (str_split(strtolower((string)$name)) as $character) {
            if (($character >= "a" && $character <= "z") || ($character >= "0" && $character <= "9")
                || $character === "-") {
                $plain .= $character;
            }
        }
        return $plain;
    }
}
