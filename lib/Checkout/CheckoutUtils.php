<?php

namespace Checkout;

use DateTime;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class CheckoutUtils
{

    const PROJECT_NAME = "checkout-sdk-php";
    const PROJECT_VERSION = "4.3.2";

    /**
     * @param DateTime $date
     * @return string
     */
    public static function formatDate(DateTime $date): string
    {
        return $date->format("Y-m-d\TH:i:sO");
    }


    /**
     * Builds a query string from the given parameters, each value percent-encoded as defined in
     * RFC 3986. Null values are left out; false, 0 and empty strings are sent. Dates are formatted
     * with formatDate and booleans as "true" or "false".
     *
     * @param array $parameters query parameter names and their values
     * @return string the query string without the leading "?"
     * @throws CheckoutArgumentException if a value is not a string, a number, a boolean or a DateTime
     */
    public static function buildQuery(array $parameters): string
    {
        $rendered = array();
        foreach ($parameters as $name => $value) {
            if ($value === null) {
                continue;
            }
            $rendered[$name] = self::renderQueryValue($value);
        }
        return http_build_query($rendered, "", "&", PHP_QUERY_RFC3986);
    }

    /**
     * Renders a single query value before encoding.
     *
     * Booleans are emitted as "true"/"false": http_build_query would render them as "1"/"0".
     *
     * @param mixed $value
     * @return string|int|float
     * @throws CheckoutArgumentException if the value is not a string, a number, a boolean or a DateTime
     */
    private static function renderQueryValue($value)
    {
        if ($value instanceof DateTime) {
            return self::formatDate($value);
        }
        if (is_bool($value)) {
            return $value ? "true" : "false";
        }
        if (is_string($value) || is_int($value) || is_float($value)) {
            return $value;
        }
        throw new CheckoutArgumentException("invalid query parameter");
    }

    /**
     * @param Response|null $http_response
     * @return HttpMetadata
     */
    public static function getHttpMetadata(?Response $http_response = null): ?HttpMetadata
    {
        if (!$http_response) {
            return null;
        }
        return new HttpMetadata(
            $http_response->getReasonPhrase(),
            $http_response->getStatusCode(),
            $http_response->getHeaders(),
            $http_response->getProtocolVersion()
        );
    }

    /**
     * The response of an HTTP client failure. For internal use by the SDK.
     *
     * @internal
     * @param \Throwable $failure any failure; only HTTP client request failures have a response
     * @return ResponseInterface|null null when the failure has no response or it cannot be read
     */
    public static function responseOf(
        #[\SensitiveParameter]
        \Throwable $failure
    ): ?ResponseInterface {
        if (!$failure instanceof RequestException) {
            return null;
        }
        try {
            return $failure->getResponse();
        } catch (\Throwable $unreadable) {
            return null;
        }
    }

    /**
     * The status code of a response. For internal use by the SDK.
     *
     * @internal
     * @param ResponseInterface|null $response the response to read, if any
     * @return int|null null when there is no response or its status cannot be read
     */
    public static function statusOf(
        #[\SensitiveParameter]
        ?ResponseInterface $response
    ): ?int {
        if ($response === null) {
            return null;
        }
        try {
            $status = $response->getStatusCode();
        } catch (\Throwable $unreadable) {
            return null;
        }
        return is_int($status) ? $status : null;
    }

    /**
     * The body of a response: all of it when the stream is seekable, otherwise what remains
     * unread. For internal use by the SDK.
     *
     * @internal
     * @param ResponseInterface|null $response the response to read, if any
     * @return string|null null when there is no response or its body cannot be read
     */
    public static function bodyOf(
        #[\SensitiveParameter]
        ?ResponseInterface $response
    ): ?string {
        if ($response === null) {
            return null;
        }
        try {
            return self::contentsOf($response->getBody());
        } catch (\Throwable $unreadable) {
            return null;
        }
    }

    /**
     * The text of a stream: all of it when the stream is seekable, otherwise what remains
     * unread. For internal use by the SDK.
     *
     * Read with rewind() and getContents(), not __toString(): an exception thrown inside
     * __toString() cannot be caught before PHP 7.4, on the lines that share this code.
     *
     * @internal
     * @param StreamInterface $stream the stream to read
     * @return string|null the text; null when getContents() gives anything else, since converting
     *     another value could call a __toString() that throws
     * @throws \Throwable when the stream cannot be read; callers wrap the failure
     */
    public static function contentsOf(
        #[\SensitiveParameter]
        StreamInterface $stream
    ): ?string {
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $contents = $stream->getContents();
        return is_string($contents) ? $contents : null;
    }

    /**
     * Describes a failure for an SDK error message or log line without copying text the SDK does
     * not control. For internal use by the SDK.
     *
     * @internal
     * @param \Throwable $failure
     * @return string the class and message of an SDK exception created by code under lib/Checkout;
     *     for any other failure, its class with the HTTP status or the transport error number when
     *     there is one
     */
    public static function describeFailure(
        #[\SensitiveParameter]
        \Throwable $failure
    ): string {
        $class = get_class($failure);
        // An anonymous class name holds a NUL byte followed by the file that declares it.
        $nul = strpos($class, "\0");
        if ($nul !== false) {
            $class = substr($class, 0, $nul);
        }
        // Only messages the SDK wrote: an SDK exception created by code under lib/Checkout (PHP records
        // the file where the exception is created, not where it is thrown). __DIR__ is lib/Checkout,
        // so this helper stays in that directory. SDK factory methods repeat no caller text.
        if ($failure instanceof CheckoutException && strpos($failure->getFile(), __DIR__ . DIRECTORY_SEPARATOR) === 0) {
            return $class . ": " . $failure->getMessage();
        }
        $status = self::statusOf(self::responseOf($failure));
        if ($status !== null) {
            return $class . " (status " . $status . ")";
        }
        // Transfer errors of the HTTP client carry the transport error number in their context.
        if (method_exists($failure, "getHandlerContext")) {
            try {
                $context = $failure->getHandlerContext();
            } catch (\Throwable $unreadable) {
                $context = null;
            }
            $errno = is_array($context) ? ($context["errno"] ?? null) : null;
            if (is_int($errno)) {
                return $class . " (cURL error " . $errno . ")";
            }
        }
        return $class;
    }
}
