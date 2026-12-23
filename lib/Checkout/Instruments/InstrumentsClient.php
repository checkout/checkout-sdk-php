<?php

namespace Checkout\Instruments;

use Checkout\ApiClient;
use Checkout\AuthorizationType;
use Checkout\CheckoutApiException;
use Checkout\CheckoutArgumentException;
use Checkout\CheckoutConfiguration;
use Checkout\Client;
use Checkout\Instruments\Create\CreateInstrumentRequest;
use Checkout\Instruments\Get\BankAccountFieldQuery;
use Checkout\Instruments\Update\UpdateInstrumentRequest;

class InstrumentsClient extends Client
{
    const INSTRUMENTS_PATH = "instruments";
    const VALIDATION_PATH = "validation/bank-accounts";
    const REVOKE_PATH = "revoke";

    public function __construct(ApiClient $apiClient, CheckoutConfiguration $configuration)
    {
        parent::__construct($apiClient, $configuration, AuthorizationType::$secretKeyOrOAuth);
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
    public function update(
        $instrumentId,
        #[\SensitiveParameter]
        UpdateInstrumentRequest $updateInstrumentRequest
    ): array {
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

    /**
     * Revoke an instrument, preventing it from being used for future transactions.
     *
     * @param $instrumentId
     * @return array
     * @throws CheckoutApiException
     * @throws CheckoutArgumentException
     */
    public function revoke($instrumentId): array
    {
        return $this->apiClient->patch($this->buildPath(
            self::INSTRUMENTS_PATH,
            $this->encodePathSegment($instrumentId),
            self::REVOKE_PATH
        ), null, $this->sdkAuthorization());
    }

    /**
     * @param $country_code
     * @param $currency
     * @param BankAccountFieldQuery $query
     * @return array
     * @throws CheckoutApiException
     * @throws CheckoutArgumentException
     */
    public function getBankAccountFieldFormatting($country_code, $currency, BankAccountFieldQuery $query): array
    {
        return $this->apiClient->query(
            $this->buildPath(
                self::VALIDATION_PATH,
                $this->encodePathSegment($country_code),
                $this->encodePathSegment($currency)
            ),
            $query,
            $this->sdkSpecificAuthorization(AuthorizationType::$oAuth)
        );
    }
}
