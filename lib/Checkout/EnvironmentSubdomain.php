<?php

namespace Checkout;

/**
 * The merchant-specific API and OAuth token URLs built from a subdomain, typically the
 * first 8 characters of the client ID excluding the cli_ prefix. A Private Link
 * subdomain keeps its pl- prefix on the API host only: AWS PrivateLink covers the API
 * domain, so the OAuth token URL uses the subdomain without pl-.
 * See https://api-reference.checkout.com/#section/Base-URLs
 */
final class EnvironmentSubdomain
{
    /**
     * The Private Link prefix, which applies to the API host only.
     */
    private const PRIVATE_LINK_PREFIX = 'pl-';

    /**
     * An optional Private Link prefix followed by lowercase letters and digits. The D modifier
     * anchors $ to the very end of the subject, so a value with a trailing newline is not
     * accepted as a subdomain.
     */
    private const SUBDOMAIN_PATTERN = '/^(?:' . self::PRIVATE_LINK_PREFIX . ')?[0-9a-z]+$/D';

    private $baseUri;
    private $authorizationUri;

    /**
     * A subdomain that does not match the pattern is not used: both URLs keep the
     * environment hosts.
     *
     * @param Environment $environment the environment whose API and OAuth token URLs get the subdomain
     * @param string $subdomain the merchant-specific subdomain, optionally with the Private Link pl- prefix
     */
    public function __construct(Environment $environment, $subdomain)
    {
        if (!preg_match(self::SUBDOMAIN_PATTERN, $subdomain)) {
            $this->baseUri = $environment->getBaseUri();
            $this->authorizationUri = $environment->getAuthorizationUri();
            return;
        }

        $this->baseUri = $this->createUrlWithSubdomain($environment->getBaseUri(), $subdomain);
        $this->authorizationUri = $this->createUrlWithSubdomain(
            $environment->getAuthorizationUri(),
            $this->withoutPrivateLinkPrefix($subdomain)
        );
    }

    /**
     * Private Link covers the API host only, so the OAuth token host never takes the pl- prefix.
     *
     * @param string $subdomain a validated subdomain
     * @return string the subdomain without a leading pl-
     */
    private function withoutPrivateLinkPrefix($subdomain)
    {
        return strpos($subdomain, self::PRIVATE_LINK_PREFIX) === 0
            ? substr($subdomain, strlen(self::PRIVATE_LINK_PREFIX))
            : $subdomain;
    }

    /**
     * Prepends the subdomain to the host of the given URL.
     *
     * @param string $originalUrl the original URL to transform
     * @param string $subdomain the validated subdomain to prepend
     * @return string the transformed URL with subdomain
     */
    private function createUrlWithSubdomain($originalUrl, $subdomain)
    {
        $urlParts = parse_url($originalUrl);
        $newHost = $subdomain . '.' . $urlParts['host'];

        $newUrl = $urlParts['scheme'] . '://' . $newHost;
        if (isset($urlParts['port'])) {
            $newUrl .= ':' . $urlParts['port'];
        }
        if (isset($urlParts['path'])) {
            $newUrl .= $urlParts['path'];
        }

        return $newUrl;
    }

    /**
     * @return string the API base URL with the subdomain as given, including a Private Link pl- prefix
     */
    public function getBaseUri()
    {
        return $this->baseUri;
    }

    /**
     * @return string the OAuth token URL; a Private Link pl- prefix applies to the API host only, so
     *     this URL uses the subdomain without it
     */
    public function getAuthorizationUri()
    {
        return $this->authorizationUri;
    }
}
