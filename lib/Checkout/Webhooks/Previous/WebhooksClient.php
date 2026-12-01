<?php

namespace Checkout\Webhooks\Previous;

use Checkout\ApiClient;
use Checkout\AuthorizationType;
use Checkout\CheckoutApiException;
use Checkout\CheckoutArgumentException;
use Checkout\CheckoutConfiguration;
use Checkout\Client;

class WebhooksClient extends Client
{
    const WEBHOOKS_PATH = "webhooks";

    public function __construct(
        ApiClient $apiClient,
        CheckoutConfiguration $configuration
    ) {
        parent::__construct(
            $apiClient,
            $configuration,
            AuthorizationType::$secretKey
        );
    }

    /**
     * @return array
     * @throws CheckoutApiException
     */
    public function retrieveWebhooks(): array
    {
        return $this->apiClient->get(
            self::WEBHOOKS_PATH,
            $this->sdkAuthorization()
        );
    }

    /**
     * @param string $webhookId
     * @return array
     * @throws CheckoutApiException
     * @throws CheckoutArgumentException
     */
    public function retrieveWebhook(string $webhookId): array
    {
        return $this->apiClient->get(
            $this->buildPath(self::WEBHOOKS_PATH, $this->encodePathSegment($webhookId)),
            $this->sdkAuthorization()
        );
    }

    /**
     * @param WebhookRequest $webhookRequest
     * @param string|null $idempotencyKey
     * @return array
     * @throws CheckoutApiException
     */
    public function registerWebhook(
        #[\SensitiveParameter]
        WebhookRequest $webhookRequest,
        ?string $idempotencyKey = null
    ): array {
        return $this->apiClient->post(
            self::WEBHOOKS_PATH,
            $webhookRequest,
            $this->sdkAuthorization(),
            $idempotencyKey
        );
    }

    /**
     * @param string $webhookId
     * @param WebhookRequest $webhookRequest
     * @return array
     * @throws CheckoutApiException
     * @throws CheckoutArgumentException
     */
    public function updateWebhook(
        string $webhookId,
        #[\SensitiveParameter]
        WebhookRequest $webhookRequest
    ): array {
        return $this->apiClient->put(
            $this->buildPath(self::WEBHOOKS_PATH, $this->encodePathSegment($webhookId)),
            $webhookRequest,
            $this->sdkAuthorization()
        );
    }

    /**
     * @param string $webhookId
     * @param WebhookRequest $webhookRequest
     * @return array
     * @throws CheckoutApiException
     * @throws CheckoutArgumentException
     */
    public function patchWebhook(
        string $webhookId,
        #[\SensitiveParameter]
        WebhookRequest $webhookRequest
    ): array {
        return $this->apiClient->patch(
            $this->buildPath(self::WEBHOOKS_PATH, $this->encodePathSegment($webhookId)),
            $webhookRequest,
            $this->sdkAuthorization()
        );
    }

    /**
     * @param string $webhookId
     * @return array
     * @throws CheckoutApiException
     * @throws CheckoutArgumentException
     */
    public function removeWebhook(string $webhookId): array
    {
        return $this->apiClient->delete(
            $this->buildPath(self::WEBHOOKS_PATH, $this->encodePathSegment($webhookId)),
            $this->sdkAuthorization()
        );
    }
}
