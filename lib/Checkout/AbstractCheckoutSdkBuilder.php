<?php

namespace Checkout;

use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;

abstract class AbstractCheckoutSdkBuilder
{
    /**
     * Seconds the HTTP client created by the SDK waits to connect to the server.
     * Guzzle's stream handler (no cURL extension) ignores it.
     */
    const DEFAULT_CONNECT_TIMEOUT_SECONDS = 10;

    /**
     * Seconds the HTTP client created by the SDK waits for a whole request, connection
     * included, before it fails.
     * With Guzzle's stream handler (no cURL extension) it bounds each read instead.
     */
    const DEFAULT_TIMEOUT_SECONDS = 60;

    protected $environment;
    protected $environmentSubdomain = null;
    protected $httpClientBuilder;
    protected $logger;

    public function __construct()
    {
        $this->environment = Environment::sandbox();
        $this->httpClientBuilder = new DefaultHttpClientBuilder([
            'connect_timeout' => self::DEFAULT_CONNECT_TIMEOUT_SECONDS,
            'timeout' => self::DEFAULT_TIMEOUT_SECONDS,
        ]);
        $this->setDefaultLogger();
    }

    /**
     * @param Environment $environment
     * @return $this
     */
    public function environment(Environment $environment)
    {
        $this->environment = $environment;
        return $this;
    }

    /**
     * Sets the merchant-specific subdomain, typically the first 8 characters of the client ID
     * excluding the cli_ prefix. A Private Link pl- prefix applies to the API host only; the
     * OAuth token request uses the subdomain without it.
     *
     * @param string $subdomain
     * @return $this
     */
    public function environmentSubdomain($subdomain)
    {
        $this->environmentSubdomain = new EnvironmentSubdomain($this->environment, $subdomain);
        return $this;
    }

    /**
     * Replaces the HTTP client the SDK creates. The client returned by the given builder is
     * used as is: the SDK default timeouts are not applied to it, so set connect_timeout and
     * timeout on it yourself.
     *
     * @param HttpClientBuilderInterface $httpClientBuilder
     * @return $this
     */
    public function httpClientBuilder(HttpClientBuilderInterface $httpClientBuilder)
    {
        $this->httpClientBuilder = $httpClientBuilder;
        return $this;
    }

    /**
     * @param LoggerInterface $logger
     * @return $this
     */
    public function logger(LoggerInterface $logger)
    {
        $this->logger = $logger;
        return $this;
    }

    /**
     * @return CheckoutConfiguration
     */
    protected function getCheckoutConfiguration()
    {
        return new CheckoutConfiguration(
            $this->getSdkCredentials(),
            $this->environment,
            $this->httpClientBuilder,
            $this->logger
        );
    }

    private function setDefaultLogger()
    {
        $this->logger = new Logger(CheckoutUtils::PROJECT_NAME);
        $this->logger->pushHandler(new StreamHandler("php://stderr"));
    }

    abstract protected function getSdkCredentials();

    /**
     * @return mixed
     */
    abstract protected function build();
}
