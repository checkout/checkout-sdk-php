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
                    ? array_map(array(self::class, "asText"), $this->credential)
                    : self::asText($this->credential);
                // A string or a non-empty list of strings; anything else is refused here rather
                // than handed to the HTTP client.
                $values = is_array($header) ? $header : array($header);
                if ($values === array() || count(array_filter($values, "is_string")) !== count($values)) {
                    throw new CheckoutAuthorizationException("Invalid authorization credential");
                }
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
