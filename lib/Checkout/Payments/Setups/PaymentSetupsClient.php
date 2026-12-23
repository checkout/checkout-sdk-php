<?php

namespace Checkout\Payments\Setups;

use Checkout\ApiClient;
use Checkout\AuthorizationType;
use Checkout\CheckoutApiException;
use Checkout\CheckoutArgumentException;
use Checkout\CheckoutConfiguration;
use Checkout\Client;
use Checkout\Payments\Setups\Request\PaymentSetupRequest;

class PaymentSetupsClient extends Client
{

    const PAYMENT_SETUPS_PATH = "payments/setups";

    public function __construct(ApiClient $apiClient, CheckoutConfiguration $configuration)
    {
        parent::__construct($apiClient, $configuration, AuthorizationType::$secretKeyOrOAuth);
    }

    /**
     * @param PaymentSetupRequest $paymentSetupRequest
     * @return array
     * @throws CheckoutApiException
     */
    public function createPaymentSetup(
        #[\SensitiveParameter]
        PaymentSetupRequest $paymentSetupRequest
    ): array {
        return $this->apiClient->post(
            self::PAYMENT_SETUPS_PATH,
            $paymentSetupRequest,
            $this->sdkAuthorization()
        );
    }

    /**
     * @param string $paymentSetupId
     * @param PaymentSetupRequest $paymentSetupRequest
     * @return array
     * @throws CheckoutApiException
     * @throws CheckoutArgumentException
     */
    public function updatePaymentSetup(
        string $paymentSetupId,
        #[\SensitiveParameter]
        PaymentSetupRequest $paymentSetupRequest
    ): array {
        return $this->apiClient->put(
            $this->buildPath(self::PAYMENT_SETUPS_PATH, $this->encodePathSegment($paymentSetupId)),
            $paymentSetupRequest,
            $this->sdkAuthorization()
        );
    }

    /**
     * @param string $paymentSetupId
     * @return array
     * @throws CheckoutApiException
     * @throws CheckoutArgumentException
     */
    public function getPaymentSetup(string $paymentSetupId): array
    {
        return $this->apiClient->get(
            $this->buildPath(self::PAYMENT_SETUPS_PATH, $this->encodePathSegment($paymentSetupId)),
            $this->sdkAuthorization()
        );
    }

    /**
     * @param string $paymentSetupId
     * @param string $paymentMethodName
     * @return array
     * @throws CheckoutApiException
     * @throws CheckoutArgumentException
     */
    public function confirmPaymentSetup(
        string $paymentSetupId,
        string $paymentMethodName
    ): array {
        return $this->apiClient->post(
            $this->buildPath(
                self::PAYMENT_SETUPS_PATH,
                $this->encodePathSegment($paymentSetupId),
                "confirm",
                $this->encodePathSegment($paymentMethodName)
            ),
            null,
            $this->sdkAuthorization()
        );
    }
}
