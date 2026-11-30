<?php

namespace Checkout;

use DateInterval;
use DateTime;

class OAuthSdkCredentials implements SdkCredentialsInterface
{

    /**
     * Upper bound accepted for expires_in (one year). Real tokens last about an hour; anything
     * larger is treated as an invalid response instead of overflowing DateInterval. A private
     * static property rather than a constant, because PHP 5.6 has no constant visibility.
     */
    private static $maxExpiresInSeconds = 31536000;

    /**
     * Error codes of a token error response (RFC 6749, section 5.2). A private static property
     * rather than a constant, because PHP 5.6 has no constant visibility.
     */
    private static $oauthErrorCodes = array(
        "invalid_request",
        "invalid_client",
        "invalid_grant",
        "unauthorized_client",
        "unsupported_grant_type",
        "invalid_scope",
    );

    private $client;
    private $clientId;
    private $clientSecret;
    private $authorizationUri;
    private $scopes;
    private $accessToken = null;

    /**
     * @param HttpClientBuilderInterface $httpClientBuilder
     * @param string $clientId
     * @param string $clientSecret
     * @param string $authorizationUri
     * @param array $scopes
     */
    public function __construct(
        #[\SensitiveParameter]
        HttpClientBuilderInterface $httpClientBuilder,
        $clientId,
        #[\SensitiveParameter]
        $clientSecret,
        $authorizationUri,
        array                      $scopes
    ) {
        $this->clientId = $clientId;
        $this->clientSecret = $clientSecret;
        $this->authorizationUri = $authorizationUri;
        $this->scopes = $scopes;
        $this->client = $httpClientBuilder->getClient();
    }

    /**
     * @param HttpClientBuilderInterface $httpClientBuilder
     * @param string $clientId
     * @param string $clientSecret
     * @param string $authorizationUri
     * @param array $scopes
     * @return OAuthSdkCredentials
     * @throws CheckoutAuthorizationException
     * @throws CheckoutException
     */
    public static function init(
        #[\SensitiveParameter]
        HttpClientBuilderInterface $httpClientBuilder,
        $clientId,
        #[\SensitiveParameter]
        $clientSecret,
        $authorizationUri,
        array                      $scopes
    ) {
        $credentials = new OAuthSdkCredentials(
            $httpClientBuilder,
            $clientId,
            $clientSecret,
            $authorizationUri,
            $scopes
        );
        $credentials->getAccessToken();
        return $credentials;
    }

    /**
     * @throws CheckoutAuthorizationException
     * @throws CheckoutException
     */
    public function getAuthorization($authorizationType)
    {
        switch ($authorizationType) {
            case AuthorizationType::$secretKeyOrOAuth:
            case AuthorizationType::$publicKeyOrOAuth:
            case AuthorizationType::$oAuth:
                return new SdkAuthorization(PlatformType::$default_oauth, $this->getAccessToken()->getToken());
            default:
                throw CheckoutAuthorizationException::invalidAuthorization($authorizationType);
        }
    }

    /**
     * @throws CheckoutAuthorizationException
     * @throws CheckoutException
     */
    private function getAccessToken()
    {
        if (!is_null($this->accessToken) && $this->accessToken->isValid()) {
            return $this->accessToken;
        }
        try {
            $response = $this->client->request("POST", $this->authorizationUri, [
                "headers" => [
                    "Content-Type" => "application/x-www-form-urlencoded"
                ],
                "form_params" => [
                    "client_id" => $this->clientId,
                    "client_secret" => $this->clientSecret,
                    "grant_type" => "client_credentials",
                    "scope" => implode(" ", $this->scopes)
                ]
            ]);
            // A body that is not text is treated as no body (CheckoutUtils::contentsOf).
            $contents = CheckoutUtils::contentsOf($response->getBody());
            $body = $contents === null ? null : json_decode($contents, true);
        } catch (\Exception $e) {
            throw new CheckoutException(self::tokenFailureMessage($e));
        } catch (\Throwable $e) {
            throw new CheckoutException(self::tokenFailureMessage($e));
        }
        // Read with the helper, which gives null instead of throwing: the status is not read inside
        // the try, and psr/http-message 1.0 does not type it.
        $statusCode = CheckoutUtils::statusOf($response);
        if ($statusCode !== 200) {
            throw CheckoutAuthorizationException::tokenRequestFailed($statusCode === null ? 0 : $statusCode);
        }
        if (!self::isValidTokenResponse($body)) {
            throw CheckoutAuthorizationException::invalidAccessTokenResponse();
        }
        $expirationDate = new DateTime();
        $expirationDate->add(new DateInterval("PT" . (int)$body["expires_in"] . "S"));
        $this->accessToken = new OAuthAccessToken($body["access_token"], $expirationDate);
        return $this->accessToken;
    }

    /**
     * @param \Throwable|\Exception $failure the failure (untyped: PHP 5.6 has no Throwable)
     * @return string the status and, when the server sent one, the standard OAuth error code of a
     *     failed token request; otherwise a description of the failure. No text of the response or
     *     of another library is copied.
     */
    private static function tokenFailureMessage(
        #[\SensitiveParameter]
        $failure
    ) {
        $response = CheckoutUtils::responseOf($failure);
        $status = CheckoutUtils::statusOf($response);
        if ($status === null) {
            return "OAuth token request failed: " . CheckoutUtils::describeFailure($failure);
        }
        $message = "OAuth token request failed with status " . $status;
        $body = json_decode((string)CheckoutUtils::bodyOf($response), true);
        $error = is_array($body) && isset($body["error"]) ? $body["error"] : null;
        if (is_string($error) && in_array($error, self::$oauthErrorCodes, true)) {
            $message .= " (" . $error . ")";
        }
        return $message;
    }

    /**
     * @param mixed $body decoded token response
     * @return bool true when it carries a non-empty access_token made of visible ASCII characters
     *     only (no whitespace or control characters, so it is safe in a header) and an expires_in
     *     JSON number between 0 and one year, compared as a float so huge values cannot overflow
     *     the int cast
     */
    private static function isValidTokenResponse($body)
    {
        return is_array($body)
            && isset($body["access_token"], $body["expires_in"])
            && is_string($body["access_token"])
            && preg_match('/^[\x21-\x7E]+$/D', $body["access_token"]) === 1
            && (is_int($body["expires_in"]) || is_float($body["expires_in"]))
            && (float)$body["expires_in"] >= 0
            && (float)$body["expires_in"] <= self::$maxExpiresInSeconds;
    }
}
