<?php

namespace Checkout;

use DateInterval;
use DateTime;
use Psr\Http\Message\ResponseInterface;

class OAuthSdkCredentials implements SdkCredentialsInterface
{

    /**
     * Upper bound accepted for expires_in (one year). Real tokens last about an hour; anything
     * larger is treated as an invalid response instead of overflowing DateInterval.
     */
    private const MAX_EXPIRES_IN_SECONDS = 31536000;

    /**
     * Error codes of a token error response (RFC 6749, section 5.2).
     */
    private const OAUTH_ERROR_CODES = [
        "invalid_request",
        "invalid_client",
        "invalid_grant",
        "unauthorized_client",
        "unsupported_grant_type",
        "invalid_scope",
    ];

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
                    "grant_type" => "client_credentials",
                    "client_id" => $this->clientId,
                    "client_secret" => $this->clientSecret,
                    "scope" => implode(" ", $this->scopes)
                ]
            ]);
            $body = json_decode((string)$response->getBody(), true);
        } catch (\Throwable $e) {
            throw new CheckoutException(self::tokenFailureMessage($e));
        }
        $status = CheckoutUtils::statusOf($response);
        if ($status !== 200) {
            throw new CheckoutAuthorizationException(self::tokenStatusMessage($status ?? 0, $response));
        }
        if (!self::isValidTokenResponse($body)) {
            throw CheckoutAuthorizationException::invalidAccessTokenResponse();
        }
        $expirationDate = new DateTime();
        $expirationDate->add(new DateInterval("PT" . (int)$body["expires_in"] . "S"));
        $tokenType = $body["token_type"] ?? null;
        $this->accessToken = new OAuthAccessToken($body["access_token"], $tokenType, $expirationDate);
        return $this->accessToken;
    }

    /**
     * @param \Throwable $failure
     * @return string the status and, when the server sent one, the standard OAuth error code of a
     *     failed token request; otherwise a description of the failure. No text of the response or
     *     of another library is copied.
     */
    private static function tokenFailureMessage(
        #[\SensitiveParameter]
        \Throwable $failure
    ) {
        $response = CheckoutUtils::responseOf($failure);
        $status = CheckoutUtils::statusOf($response);
        if ($status === null) {
            return "OAuth token request failed: " . CheckoutUtils::describeFailure($failure);
        }
        return self::tokenStatusMessage($status, $response);
    }

    /**
     * @param int $status the status of a token response other than 200 (0 when it cannot be read)
     * @param ResponseInterface|null $response the token response, read with the CheckoutUtils
     *     helpers, which return null instead of throwing
     * @return string the status and, when the server sent one, the standard OAuth error code of
     *     the response. No other text of the response is copied.
     */
    private static function tokenStatusMessage(
        int $status,
        #[\SensitiveParameter]
        ?ResponseInterface $response
    ): string {
        $message = "OAuth token request failed with status " . $status;
        $body = json_decode((string)CheckoutUtils::bodyOf($response), true);
        $error = is_array($body) ? ($body["error"] ?? null) : null;
        if (is_string($error) && in_array($error, self::OAUTH_ERROR_CODES, true)) {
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
            && (float)$body["expires_in"] <= self::MAX_EXPIRES_IN_SECONDS;
    }
}
