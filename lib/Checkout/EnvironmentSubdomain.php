<?php

namespace Checkout;

/**
 * The merchant-specific API URL built from a subdomain, typically the first 8 characters of
 * the client ID excluding the cli_ prefix. A Private Link subdomain keeps its pl- prefix on
 * the API host. The OAuth token URL does not use the subdomain on this line.
 * See https://api-reference.checkout.com/#section/Base-URLs
 */
final class EnvironmentSubdomain
{
    private $baseUri;

    /**
     * A subdomain that does not match the pattern is not used: the API URL keeps the
     * environment host.
     *
     * @param Environment $environment the environment whose API URL gets the subdomain
     * @param string $subdomain the merchant-specific subdomain, optionally with the Private Link pl- prefix
     */
    public function __construct(Environment $environment, $subdomain)
    {
        $this->baseUri = $this->addSubdomainToApiUrlEnvironment($environment, $subdomain);
    }

    /**
     * @param $environment
     * @param $subdomain
     * @return string
     */
    private function addSubdomainToApiUrlEnvironment($environment, $subdomain)
    {
        $apiUrl = $environment->getBaseUri();
        $newEnvironment = $apiUrl;

        // An optional Private Link pl- prefix followed by lowercase letters and digits. The D
        // modifier anchors $ to the very end of the subject, so a value with a trailing newline
        // is not accepted as a subdomain.
        $regex = '/^(?:pl-)?[0-9a-z]+$/D';
        if (preg_match($regex, $subdomain)) {
            $urlParts = parse_url($apiUrl);
            $newHost = $subdomain . '.' . $urlParts['host'];

            $newUrl = $urlParts['scheme'] . '://' . $newHost;
            if (isset($urlParts['port'])) {
                $newUrl .= ':' . $urlParts['port'];
            }
            if (isset($urlParts['path'])) {
                $newUrl .= $urlParts['path'];
            }

            $newEnvironment = $newUrl;
        }

        return $newEnvironment;
    }

    /**
     * @return string the API base URL with the subdomain as given, including a Private Link pl- prefix
     */
    public function getBaseUri()
    {
        return $this->baseUri;
    }
}
