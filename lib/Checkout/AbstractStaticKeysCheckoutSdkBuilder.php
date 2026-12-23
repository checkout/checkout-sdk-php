<?php

namespace Checkout;

abstract class AbstractStaticKeysCheckoutSdkBuilder extends AbstractCheckoutSdkBuilder
{

    protected $publicKey = null;
    protected $secretKey = null;

    /**
     * Reads the key once and checks that text against the pattern. Callers keep the returned text, so
     * the key that is sent is the key that was checked, also for an object whose __toString changes.
     *
     * @param string|object $key the secret key, a string or an object with __toString
     * @param string $secretKeyPattern
     * @return string the checked key text
     * @throws CheckoutArgumentException when the key is not text or does not match the pattern
     */
    protected function validateSecretKey(
        #[\SensitiveParameter]
        $key,
        $secretKeyPattern
    ) {
        $text = $this->keyText($key);
        if ($text !== null && $this->validKey($secretKeyPattern, $text)) {
            return $text;
        }
        throw new CheckoutArgumentException("invalid secret key");
    }

    /**
     * Reads the key once and checks that text against the pattern, as validateSecretKey does. An empty
     * value (not set, null, false or "") means no public key.
     *
     * @param string|object|null $key the public key, a string or an object with __toString
     * @param string $publicKeyPattern
     * @return string|null the checked key text, or null when no public key is set
     * @throws CheckoutArgumentException when the key is set but is not text or does not match the pattern
     */
    protected function validatePublicKey($key, $publicKeyPattern)
    {
        if (empty($key)) {
            return null;
        }
        $text = $this->keyText($key);
        if ($text !== null && $this->validKey($publicKeyPattern, $text)) {
            return $text;
        }
        throw new CheckoutArgumentException("invalid public key");
    }

    /**
     * @param mixed $key
     * @return string|null the text of a string or of an object with __toString, read once; null otherwise
     */
    private function keyText(
        #[\SensitiveParameter]
        $key
    ) {
        return is_string($key) || (is_object($key) && method_exists($key, "__toString")) ? (string)$key : null;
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

    /**
     * @param string|object|null $publicKey the public key, a string or an object with __toString; empty for none
     * @return $this
     */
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
