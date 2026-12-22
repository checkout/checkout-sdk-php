# Checkout.com PHP SDK

[![build-status](https://github.com/checkout/checkout-sdk-php/workflows/build-master/badge.svg)](https://github.com/checkout/checkout-sdk-php/actions/workflows/build-master.yml)
[![Quality Gate Status](https://sonarcloud.io/api/project_badges/measure?project=checkout_checkout-sdk-php&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=checkout_checkout-sdk-php)

[![build-status](https://github.com/checkout/checkout-sdk-php/workflows/build-release/badge.svg)](https://github.com/checkout/checkout-sdk-php/actions/workflows/build-release.yml)
[![GitHub release](https://img.shields.io/github/release/checkout/checkout-sdk-php.svg)](https://GitHub.com/checkout/checkout-sdk-php/releases/)
[![Latest Stable Version](https://poser.pugx.org/checkout/checkout-sdk-php/v)](https://packagist.org/packages/checkout/checkout-sdk-php)

[![GitHub license](https://img.shields.io/github/license/checkout/checkout-sdk-php.svg)](https://github.com/checkout/checkout-sdk-php/blob/master/LICENSE.md)


## Getting started

> **Version 4.0.0 is here!**
>
> We improved the initialization of SDK making it easier to understand the available options.
> Now `NAS` accounts are the default instance for the SDK and `ABC` structure was moved to a `previous` prefixes.
> If you have been using this SDK before, you may find the following important changes:
> * Marketplace module was moved to Accounts module, same for classes and references.
> * In most cases, IDE can help you determine from where to import, but if you’re still having issues don't hesitate to open a [ticket](https://github.com/checkout/checkout-sdk-php/issues/new/choose).


### :rocket: Please check in [GitHub releases](https://github.com/checkout/checkout-sdk-php/releases) for all the versions available.

### :book: Checkout our official documentation.

* [Official Docs (Default)](https://docs.checkout.com/)
* [Official Docs (Previous)](https://docs.checkout.com/previous)

### :books: Check out our official API documentation guide, where you can also find more usage examples.

* [API Reference (Default)](https://api-reference.checkout.com/)
* [API Reference (Previous)](https://api-reference.checkout.com/previous)

### ⚠️ PHP version support

As of **v5.0.0**, this SDK requires **PHP 8.1 or newer**. Support for PHP 7.1 and 7.4 has been dropped.

This change is required because the SDK now depends on `guzzlehttp/guzzle:^7.4` (and `guzzlehttp/promises:^2.0`), which require PHP 8.0+. Older Guzzle and PHPUnit releases that supported PHP 7.x are affected by security advisories that make them unsuitable for a payment SDK.

As of **v6.10.0**, the minimum versions are `guzzlehttp/guzzle:^7.15.2` and `guzzlehttp/psr7:^2.12.3`.

If you are still on PHP 7.x, remain on the latest `4.x` release until you can upgrade your runtime to PHP 8.1+.

#### Composer

```json
{
  "require": {
    "php": ">=8.1",
    "checkout/checkout-sdk-php": "version"
  }
}
```

## How to use the SDK

This SDK can be used with two different pair of API keys provided by Checkout. However, using different API keys imply using specific API features. Please find in the table below the types of keys that can be used within this SDK.

| Account System | Public Key (example)                    | Secret Key (example)                    |
|----------------|-----------------------------------------|-----------------------------------------|
| Default        | pk_zyxwabcde123pqrstu876vwxyt           | sk_abcdef98765mnopqr4321ghijk           |
| Previous       | pk_f3456789-ab12-cd34-ef56-7890ghijklmn | sk_hijklmn0-1234-5678-abcd-efgh98765432 |

Note: sandbox keys have a `sbox_` or `test_` identifier, for Default and Previous accounts respectively. Keys are checked in full when the SDK is built: pass them without surrounding spaces or line breaks (trim a key read from a file or an environment variable), or `build()` throws a `CheckoutArgumentException`.

**PLEASE NEVER SHARE OR PUBLISH YOUR CHECKOUT CREDENTIALS.**

If you don't have your own API keys, you can sign up for a test account [here](https://www.checkout.com/get-test-account).

### Subdomain value

Requests must be made through your merchant-specific subdomain (MSSD): the first 8 characters of your client ID (excluding `cli_`). For example, if your client ID is `cli_vkuhvk4vjn2edkps7dfsq6emqm`, your subdomain is `vkuhvk4v`. When `environmentSubdomain` is set the SDK sends requests to `https://vkuhvk4v.api.checkout.com`. See [Base URLs](https://api-reference.checkout.com/#section/Base-URLs) and [API endpoints](https://www.checkout.com/docs/developer-resources/api/api-endpoints) for further details, and for where to find your unique client ID.

Private Link merchants use their `pl-` prefixed subdomain (for example `pl-vkuhvk4v`), which the SDK also accepts. The `pl-` prefix applies to the API host only: the OAuth token request goes to the subdomain without it (for example `https://vkuhvk4v.access.checkout.com/connect/token`).

### Default

Default keys client instantiation can be done as follows:

```php
$checkoutApi = CheckoutSdk::builder()->staticKeys()
                    ->publicKey("public_key") // optional, only required for operations related with tokens
                    ->secretKey("secret_key")
                    ->environment(Environment::sandbox()) // or production()
                    ->environmentSubdomain("subdomain") // required, Merchant-specific DNS name, the first 8 characters of your client ID
                    ->logger($logger) //optional, for a custom Logger
                    ->httpClientBuilder($client) // optional, for a custom HTTP client
                    ->build();

$paymentsClient = $checkoutApi->getPaymentsClient();
$paymentsClient->refundPayment("payment_id");
```

### Default OAuth

The SDK supports client credentials OAuth, when initialized as follows:

```php
$checkoutApi = CheckoutSdk::builder()->oAuth()
                    ->clientCredentials("client_id", "client_secret")
                    ->scopes([OAuthScope::$Gateway, OAuthScope::$Vault]) // array of scopes
                    ->environment(Environment::sandbox()) // or production()
                    ->environmentSubdomain("subdomain") // required, Merchant-specific DNS name, the first 8 characters of your client ID
                    ->logger($logger) //optional, for a custom Logger
                    ->httpClientBuilder($client) // optional, for a custom HTTP client
                    ->build();

$paymentsClient = $checkoutApi->getPaymentsClient();
$paymentsClient->refundPayment("payment_id");
```


### Previous

If your pair of keys matches the Previous type, this is how the SDK should be used:

```php
$checkoutApi = CheckoutSdk::builder()
                    ->previous()
                    ->staticKeys()
                    ->environment(Environment::sandbox()) // or production()
                    ->environmentSubdomain("subdomain") // optional, Merchant-specific DNS name
                    ->publicKey("public_key") // optional, only required for operations related with tokens
                    ->secretKey("secret_key")
                    ->logger($logger) //optional, for a custom Logger
                    ->httpClientBuilder($client) // optional, for a custom HTTP client
                    ->build();

$paymentsClient = $checkoutApi->getPaymentsClient();
$paymentsClient->refundPayment("payment_id");
```

### PHP Settings

For operations that require file upload (Disputes or Marketplace) the configuration `extension=fileinfo` must be enabled in the `php.ini`. File paths passed to the SDK must be controlled by your application (e.g. from validated uploads); do not use paths taken directly from untrusted user input. A file whose name is empty, is not UTF-8 text, or holds a double quote, a backslash, a control character, a line or paragraph separator or a bidirectional control character is not sent: the upload throws a `CheckoutApiException` before any request.

### TLS certificate verification

The SDK always verifies the TLS certificate of the Checkout.com API, using the CA bundle configured for PHP (`curl.cainfo` or `openssl.cafile` in `php.ini`). If your environment uses a custom CA bundle, for example behind a TLS-intercepting proxy, pass it through a custom HTTP client instead of disabling verification:

```php
use Checkout\HttpClientBuilderInterface;
use GuzzleHttp\Client;

class CustomCaHttpClientBuilder implements HttpClientBuilderInterface
{
    public function getClient()
    {
        // A client you pass gets no default timeouts, so set them too (see HTTP timeouts below).
        return new Client(['verify' => '/path/to/ca-bundle.pem', 'connect_timeout' => 10, 'timeout' => 60]);
    }
}

$checkoutApi = CheckoutSdk::builder()->staticKeys()
                    ->secretKey("secret_key")
                    ->environment(Environment::sandbox())
                    ->environmentSubdomain("subdomain")
                    ->httpClientBuilder(new CustomCaHttpClientBuilder())
                    ->build();
```

A `cURL error 60` means PHP cannot find a CA bundle that trusts the API certificate; fix the CA configuration rather than turning verification off.

### HTTP timeouts

The HTTP client the SDK creates waits up to 10 seconds to connect (`connect_timeout`) and up to 60 seconds for the whole request (`timeout`), sending and receiving the body included, so a large upload or report download on a slow connection needs a client with a longer `timeout`. These bounds hold with Guzzle's cURL handler, which Guzzle uses when the PHP cURL extension is installed; without it, Guzzle's stream handler ignores `connect_timeout` and applies `timeout` to each read instead of the whole request. An API request that exceeds either bound throws a `CheckoutApiException`. With OAuth, a token request that exceeds them throws a `CheckoutException`, both the first one, sent while the SDK is built, and a renewal requested before an API request.

A client passed with `httpClientBuilder()` is used as is and does not get these defaults, so set the bounds you need on it:

```php
use Checkout\DefaultHttpClientBuilder;

$checkoutApi = CheckoutSdk::builder()->staticKeys()
                    ->secretKey("secret_key")
                    ->environment(Environment::sandbox())
                    ->environmentSubdomain("subdomain")
                    ->httpClientBuilder(new DefaultHttpClientBuilder([
                        'connect_timeout' => 5,
                        'timeout' => 30,
                    ]))
                    ->build();
```

## Exception handling

All the API responses that do not fall in the 2** status codes, the SDK will throw a `CheckoutApiException`.

The exception encapsulates `http_metadata` (status, reason phrase and response headers, cookies excluded) and `$error_details`, if available.

A request argument that cannot be sent as given (for example an empty id, or a query filter value that is not a string, number, boolean or `DateTime`) throws a `CheckoutArgumentException` before any request is sent. Both exceptions extend `CheckoutException`: catch `CheckoutException` to handle the two.

## Building from source

Once you check out the code from GitHub, the project can be built using composer:

```
composer install
```

This installs the dependency versions pinned in `composer.lock`, the same ones CI uses. Run `composer update` only when you mean to move those pins, and commit the updated `composer.lock`.

The execution of integration tests require the following environment variables set in your system:

* For default account systems (NAS): `CHECKOUT_DEFAULT_PUBLIC_KEY` & `CHECKOUT_DEFAULT_SECRET_KEY`
* For default account systems (OAuth): `CHECKOUT_DEFAULT_OAUTH_CLIENT_ID` & `CHECKOUT_DEFAULT_OAUTH_CLIENT_SECRET`
* For Previous account systems (ABC): `CHECKOUT_PREVIOUS_PUBLIC_KEY` & `CHECKOUT_PREVIOUS_SECRET_KEY`

## Legacy domain (emergency use only)

> :warning: **Only use if merchant specific sub domains are causing issues.** Connecting through your merchant-specific subdomain (see [Subdomain value](#subdomain-value)) is the supported way of using the Checkout.com API, and non-subdomain usage will be deprecated.

If, in exceptional circumstances, you cannot use your merchant-specific subdomain, you can explicitly opt out by calling `useLegacyDomain()` instead of `environmentSubdomain(...)`:

```php
$checkoutApi = CheckoutSdk::builder()->staticKeys()
                    ->secretKey("secret_key")
                    ->environment(Environment::sandbox())
                    ->useLegacyDomain() // deprecated, emergency fallback only
                    ->build();
```

This routes requests to `api.checkout.com` (or `api.sandbox.checkout.com`) and `access.checkout.com` (or `access.sandbox.checkout.com`). The method is marked `@deprecated`. Exactly one of `environmentSubdomain(...)` or `useLegacyDomain()` must be set: the SDK throws a `CheckoutArgumentException` if both, or neither, are set. The Previous (ABC) platform predates merchant-specific subdomains and is exempt from this requirement.

## Code of Conduct

Please refer to [Code of Conduct](CODE_OF_CONDUCT.md)

## Licensing

[MIT](LICENSE.md)
