<?php

namespace Checkout\Instruments\Previous;

use Checkout\ApiClient;
use Checkout\AuthorizationType;
use Checkout\CheckoutApiException;
use Checkout\CheckoutArgumentException;
use Checkout\CheckoutConfiguration;
use Checkout\Client;

class InstrumentsClient extends Client
{
    const INSTRUMENTS_PATH = "instruments";

    public function __construct(ApiClient $apiClient, CheckoutConfiguration $configuration)
    {
        parent::__construct($apiClient, $configuration, AuthorizationType::$secretKey);
    }

    /**
     * @param CreateInstrumentRequest $createInstrumentRequest
     * @return array
     * @throws CheckoutApiException
     */
    public function create(
        #[\SensitiveParameter]
        CreateInstrumentRequest $createInstrumentRequest
    ): array {
        return $this->apiClient->post(self::INSTRUMENTS_PATH, $createInstrumentRequest, $this->sdkAuthorization());
    }

    /**
     * @param $instrumentId
     * @return array
     * @throws CheckoutApiException
     * @throws CheckoutArgumentException
     */
    public function get($instrumentId): array
    {
        return $this->apiClient->get($this->buildPath(
            self::INSTRUMENTS_PATH,
            $this->encodePathSegment($instrumentId)
        ), $this->sdkAuthorization());
    }

    /**
     * @param $instrumentId
     * @param UpdateInstrumentRequest $updateInstrumentRequest
     * @return array
     * @throws CheckoutApiException
     * @throws CheckoutArgumentException
     */
    public function update($instrumentId, UpdateInstrumentRequest $updateInstrumentRequest): array
    {
        return $this->apiClient->patch($this->buildPath(
            self::INSTRUMENTS_PATH,
            $this->encodePathSegment($instrumentId)
        ), $updateInstrumentRequest, $this->sdkAuthorization());
    }

    /**
     * @param $instrumentId
     * @return array
     * @throws CheckoutApiException
     * @throws CheckoutArgumentException
     */
    public function delete($instrumentId): array
    {
        return $this->apiClient->delete($this->buildPath(
            self::INSTRUMENTS_PATH,
            $this->encodePathSegment($instrumentId)
        ), $this->sdkAuthorization());
    }

}
