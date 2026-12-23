<?php

namespace Checkout\Tokens;

use Checkout\ApiClient;
use Checkout\AuthorizationType;
use Checkout\CheckoutApiException;
use Checkout\CheckoutArgumentException;
use Checkout\CheckoutConfiguration;
use Checkout\Client;

class TokensClient extends Client
{
    const TOKENS_PATH = "tokens";

    public function __construct(ApiClient $apiClient, CheckoutConfiguration $configuration)
    {
        parent::__construct($apiClient, $configuration, AuthorizationType::$publicKey);
    }

    /**
     * @param CardTokenRequest $cardTokenRequest
     * @return array
     * @throws CheckoutApiException
     */
    public function requestCardToken(
        #[\SensitiveParameter]
        CardTokenRequest $cardTokenRequest
    ) {
        return $this->apiClient->post(self::TOKENS_PATH, $cardTokenRequest, $this->sdkAuthorization());
    }

    /**
     * @param WalletTokenRequest $walletTokenRequest
     * @return array
     * @throws CheckoutApiException
     */
    public function requestWalletToken(
        #[\SensitiveParameter]
        WalletTokenRequest $walletTokenRequest
    ) {
        return $this->apiClient->post(self::TOKENS_PATH, $walletTokenRequest, $this->sdkAuthorization());
    }

    /**
     * Get metadata for a specific token.
     *
     * @param string $tokenId
     * @return array
     * @throws CheckoutApiException
     * @throws CheckoutArgumentException
     */
    public function getTokenMetadata(
        #[\SensitiveParameter]
        $tokenId
    ) {
        return $this->apiClient->get(
            $this->buildPath(self::TOKENS_PATH, $this->encodePathSegment($tokenId), "metadata"),
            $this->sdkSpecificAuthorization(AuthorizationType::$secretKeyOrOAuth)
        );
    }

}
