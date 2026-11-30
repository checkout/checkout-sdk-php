<?php

namespace Checkout;

final class SdkAuthorization
{
    const BEARER = "Bearer ";

    private $platformType;

    private $credential;

    /**
     * @param mixed $platformType
     * @param mixed $credential
     */
    public function __construct(
        $platformType,
        #[\SensitiveParameter]
        $credential
    ) {
        $this->platformType = $platformType;
        $this->credential = $credential;
    }

    /**
     * @return string|string[] the Authorization header value: the credential's text, after the Bearer prefix
     *     on the default and OAuth platforms
     * @throws CheckoutAuthorizationException when the platform type is unknown or the credential
     *     cannot be sent as a header value; the message names no value
     */
    public function getAuthorizationHeader()
    {
        // Each value is read once, and the header is built from the text that is checked.
        switch ($this->platformType) {
            case PlatformType::$previous:
            case PlatformType::$custom:
                $header = is_array($this->credential)
                    ? array_map([self::class, "asText"], $this->credential)
                    : self::asText($this->credential);
                break;
            case PlatformType::$default:
            case PlatformType::$default_oauth:
                $text = self::asText($this->credential);
                $header = is_string($text) ? self::BEARER . $text : $text;
                break;
            default:
                throw new CheckoutAuthorizationException("Invalid platform type");
        }
        // A header value is a string or a non-empty list of strings; anything else is refused
        // here rather than handed to the HTTP client.
        if ($header === []) {
            throw new CheckoutAuthorizationException("Invalid authorization credential");
        }
        foreach (is_array($header) ? $header : [$header] as $value) {
            // Anything but a clean "no match" (a PCRE error returns false) is refused.
            if (!is_string($value) || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) !== 0) {
                throw new CheckoutAuthorizationException("Invalid authorization credential");
            }
        }
        return $header;
    }

    /**
     * @param mixed $value
     * @return mixed the text of a scalar or of an object with __toString; any other value unchanged
     */
    private static function asText(
        #[\SensitiveParameter]
        $value
    ) {
        return is_scalar($value) || (is_object($value) && method_exists($value, "__toString"))
            ? (string)$value
            : $value;
    }
}
