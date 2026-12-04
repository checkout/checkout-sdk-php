<?php

namespace Checkout;

abstract class AbstractStaticKeysCheckoutSdkBuilder extends AbstractCheckoutSdkBuilder
{

    protected $publicKey = null;
    protected $secretKey = null;

    /**
     * @param string|object $key the secret key, a string or an object with __toString
     * @param string $secretKeyPattern
     * @throws CheckoutArgumentException when the key is not text or does not match the pattern
     */
    protected function validateSecretKey(
        #[\SensitiveParameter]
        $key,
        $secretKeyPattern
    ) {
        $isText = is_string($key) || (is_object($key) && method_exists($key, "__toString"));
        if ($isText && $this->validKey($secretKeyPattern, (string)$key)) {
            return;
        }
        throw new CheckoutArgumentException("invalid secret key");
    }

    /**
     * @param string $key
     * @param string $publicKeyPattern
     * @throws CheckoutArgumentException
     */
    protected function validatePublicKey($key, $publicKeyPattern)
    {
        if (empty($key)) {
            return;
        }
        if ($this->validKey($publicKeyPattern, $key)) {
            return;
        }
        throw new CheckoutArgumentException("invalid public key");
    }

    /**
     * @param string $pattern
     * @param string $key
     * @return int|false 1 when the key matches the pattern
     */
    private function validKey(
        $pattern,
        #[\SensitiveParameter]
        $key
    ) {
        return preg_match($pattern, $key);
    }

    abstract protected function publicKey($publicKey);

    /**
     * @param string|object $secretKey the secret key, a string or an object with __toString
     * @return $this
     */
    abstract protected function secretKey(
        #[\SensitiveParameter]
        $secretKey
    );
}
