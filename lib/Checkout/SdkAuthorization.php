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
     * @return string|string[] the Authorization header value: the credential's text, after the
     *     Bearer prefix on the default and OAuth platforms
     * @throws CheckoutAuthorizationException when the platform type is unknown or the credential is
     *     not text; the message names no value
     */
    public function getAuthorizationHeader()
    {
        // Each value is read once; ApiClient::getHeaders checks the text built here.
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
                if (!is_string($text)) {
                    throw new CheckoutAuthorizationException("Invalid authorization credential");
                }
                $header = self::BEARER . $text;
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
            if (!is_string($value)) {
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
