<?php

namespace Checkout\Previous;

use Checkout\AbstractStaticKeysCheckoutSdkBuilder;
use Checkout\ApiClient;
use Checkout\CheckoutArgumentException;
use Checkout\CheckoutConfiguration;
use Checkout\SdkCredentialsInterface;

class CheckoutStaticKeysPreviousSdkBuilder extends AbstractStaticKeysCheckoutSdkBuilder
{

    const PUBLIC_KEY_PATTERN = "/^pk_(test_)?([A-Za-z0-9_]{8})-([A-Za-z0-9_]{4})-"
        . "([A-Za-z0-9_]{4})-([A-Za-z0-9_]{4})-([A-Za-z0-9_]{12})$/D";
    const SECRET_KEY_PATTERN = "/^sk_(test_)?([A-Za-z0-9_]{8})-([A-Za-z0-9_]{4})-"
        . "([A-Za-z0-9_]{4})-([A-Za-z0-9_]{4})-([A-Za-z0-9_]{12})$/D";

    /**
     * The Previous (ABC) platform predates merchant-specific subdomains, so it is exempt from
     * the mandatory environmentSubdomain/useLegacyDomain configuration.
     *
     * @return bool
     */
    protected function requiresEnvironmentSubdomain()
    {
        return false;
    }

    /**
     * @param string|object|null $publicKey the public key, a string or an object with __toString; empty for
     *     none. Checked when the SDK is built, read once
     * @return $this
     */
    public function publicKey($publicKey)
    {
        $this->publicKey = $publicKey;
        return $this;
    }

    /**
     * @param string|object $secretKey the secret key, a string or an object with __toString. Checked when
     *     the SDK is built, read once
     * @return $this
     */
    public function secretKey(
        #[\SensitiveParameter]
        $secretKey
    ) {
        $this->secretKey = $secretKey;
        return $this;
    }

    /**
     * @return SdkCredentialsInterface
     */
    protected function getSdkCredentials()
    {
        return new PreviousStaticKeysSdkCredentials($this->secretKey, $this->publicKey);
    }

    /**
     * @return CheckoutApi
     * @throws CheckoutArgumentException|CheckoutArgumentException
     */
    public function build()
    {
        $this->validateEnvironmentSettings();
        // The checked text replaces the value given, so the credentials hold exactly what was checked.
        $this->publicKey = $this->validatePublicKey($this->publicKey, self::PUBLIC_KEY_PATTERN);
        $this->secretKey = $this->validateSecretKey($this->secretKey, self::SECRET_KEY_PATTERN);
        $configuration = new CheckoutConfiguration(
            $this->getSdkCredentials(),
            $this->environment,
            $this->httpClientBuilder,
            $this->logger
        );
        $environmentSubdomain = $this->getEnvironmentSubdomain();
        if ($environmentSubdomain !== null) {
            $configuration->setEnvironmentSubdomain($environmentSubdomain);
        }
        return new CheckoutApi($configuration);
    }
}
