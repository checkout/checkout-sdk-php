<?php

namespace Checkout;

class CheckoutStaticKeysSdkBuilder extends AbstractStaticKeysCheckoutSdkBuilder
{
    const PUBLIC_KEY_PATTERN = "/^pk_(sbox_)?[a-z2-7]{26}[a-z2-7*#$=]$/D";
    const SECRET_KEY_PATTERN = "/^sk_(sbox_)?[a-z2-7]{26}[a-z2-7*#$=]$/D";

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
        return new StaticKeysSdkCredentials($this->secretKey, $this->publicKey);
    }

    /**
     * @return CheckoutApi
     * @throws CheckoutArgumentException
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
