<?php

namespace Checkout\Tests;

use Checkout\ApiClient;
use Checkout\CheckoutApiException;
use Checkout\CheckoutArgumentException;
use Checkout\CheckoutAuthorizationException;
use Checkout\AuthorizationType;
use Checkout\CheckoutConfiguration;
use Checkout\CheckoutException;
use Checkout\CheckoutSdk;
use Checkout\Environment;
use Checkout\Forward\Entities\Headers;
use Checkout\Forward\Requests\CreateSecretRequest;
use Checkout\Forward\Requests\DestinationRequest;
use Checkout\Forward\Requests\ForwardRequest;
use Checkout\Forward\Requests\UpdateSecretRequest;
use Checkout\HttpClientBuilderInterface;
use Checkout\Issuing\CardholderAccessTokens\CardholderAccessTokenRequest;
use Checkout\Issuing\Cards\Enrollment\PasswordThreeDSEnrollmentRequest;
use Checkout\Issuing\Cards\Enrollment\SecurityPair;
use Checkout\Issuing\Cards\Enrollment\UpdateThreeDSEnrollmentRequest;
use Checkout\Issuing\Cards\Update\CardUpdateHeaders;
use Checkout\Issuing\Cards\Update\UpdateCardRequest;
use Checkout\PlatformType;
use Checkout\SdkAuthorization;
use Checkout\SdkCredentialsInterface;
use Checkout\Tokens\TokensClient;
use Checkout\Sessions\Channel\BrowserSession;
use Checkout\Sessions\ThreeDsMethodCompletionRequest;
use Checkout\Webhooks\Previous\WebhookRequest;
use Checkout\Workflows\Actions\WebhookSignature;
use Checkout\Workflows\Actions\WebhookWorkflowActionRequest;
use Checkout\Workflows\CreateWorkflowRequest;
use Checkout\Workflows\UpdateWorkflowRequest;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use Mockery\Adapter\Phpunit\MockeryTestCase;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\RequestInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;
use Throwable;

/**
 * Errors and log lines of the SDK stay clean.
 */
class ErrorHandlingTest extends MockeryTestCase
{
    const CLIENT_ID = "ack_zqclientidzqclientidzqcl";
    const CLIENT_SECRET = "zqcsecret-0123456789abcdef";
    const ACCESS_TOKEN = "zqtoken.0123456789abcdef";
    const SECRET_KEY = "sk_sbox_zqskeyzqskeyzqskeyzqskeyzqz";
    const PREVIOUS_SECRET_KEY = "sk_test_zqprev00-0000-0000-0000-000000000000";
    const SESSION_SECRET = "sek_zqsess0123456789abcdef";
    const CARDHOLDER_SECRET = "zqcard-0123456789abcdef";
    const FORWARD_SECRET = "zqfwd-0123456789abcdef";
    const RESPONSE_COOKIE = "zqcookie-0123456789abcdef";
    const FAILURE_CODE = "zqcode-0123456789abcdef";
    const UPLOAD_NAME = "zqupload-0123456789abcdef";
    const ENROLLMENT_SECRET = "zqpw-0123456789abcdef";
    const SIGNING_KEY = "zqsig-0123456789abcdef";
    const ENCRYPTION_KEY = "zqenc-0123456789abcdef";
    const INVALID_DEFAULT_KEY = "sk_sbox_zqbadzqbadzqbadzqbadzqbadzq";
    const INVALID_PREVIOUS_KEY = "sk_test_zqbad000-0000-0000-0000-000000000000";
    const PAYMENT_DATA = "zqpay-4242424242424242";
    const PAYMENT_TOKEN = "tok_zqpayaaaaaaaaaaaaaaaaaaaaa";
    const REFUSED = "refused before the request";

    /**
     * Markers searched for in every rendering of an error, one per value above.
     */
    const TAGS = [
        "zqcsecret", "zqtoken", "zqskey", "zqprev", "zqsess", "zqcard", "zqfwd", "zqpw", "zqsig", "zqenc",
        "zqcookie", "zqcode", "zqupload", "zqbad", "zqpay",
    ];

    /**
     * Public client parameters without the attribute that are not identifiers and that neither a
     * class type nor a documented class names: currency and country codes, idempotency keys,
     * schema versions, an ETag, an API version, secret names, an expand option and a payment method
     * name. Compared both ways, so a new one or a stale one fails.
     */
    const UNTYPED_PARAMETERS = [
        'Checkout\Accounts\AccountsClient::createEntity $schemaVersion',
        'Checkout\Accounts\AccountsClient::getEntity $schemaVersion',
        'Checkout\Accounts\AccountsClient::getEntityRequirements $schemaVersion',
        'Checkout\Accounts\AccountsClient::updateEntity $schemaVersion',
        'Checkout\Accounts\AccountsClient::updatePayoutSchedule $currency',
        'Checkout\Accounts\AccountsClient::updateReserveRule $etag',
        'Checkout\AgenticCommerce\AgenticCommerceClient::createDelegatedPaymentToken $idempotencyKey',
        'Checkout\Events\Previous\EventsClient::retrieveAllEventTypes $version',
        'Checkout\Forward\ForwardClient::deleteSecret $name',
        'Checkout\Forward\ForwardClient::updateSecret $name',
        'Checkout\Instruments\InstrumentsClient::getBankAccountFieldFormatting $country_code',
        'Checkout\Instruments\InstrumentsClient::getBankAccountFieldFormatting $currency',
        'Checkout\Inventory\InventoryClient::adjustInventory $idempotencyKey',
        'Checkout\Inventory\InventoryClient::createInventoryReservation $idempotencyKey',
        'Checkout\Inventory\InventoryClient::getInventoryLevels $expand',
        'Checkout\Issuing\IssuingClient::amendDispute $idempotencyKey',
        'Checkout\Issuing\IssuingClient::createDispute $idempotencyKey',
        'Checkout\Issuing\IssuingClient::escalateDispute $idempotencyKey',
        'Checkout\Issuing\IssuingClient::submitDispute $idempotencyKey',
        'Checkout\Payments\PaymentsClient::cancelAScheduledRetry $idempotencyKey',
        'Checkout\Payments\PaymentsClient::capturePayment $idempotencyKey',
        'Checkout\Payments\PaymentsClient::incrementPaymentAuthorization $idempotencyKey',
        'Checkout\Payments\PaymentsClient::refundPayment $idempotencyKey',
        'Checkout\Payments\PaymentsClient::requestPayment $idempotencyKey',
        'Checkout\Payments\PaymentsClient::requestPayout $idempotencyKey',
        'Checkout\Payments\PaymentsClient::requestUnreferencedRefund $idempotencyKey',
        'Checkout\Payments\PaymentsClient::reversePayment $idempotencyKey',
        'Checkout\Payments\PaymentsClient::voidPayment $idempotencyKey',
        'Checkout\Payments\Previous\PaymentsClient::capturePayment $idempotencyKey',
        'Checkout\Payments\Previous\PaymentsClient::refundPayment $idempotencyKey',
        'Checkout\Payments\Previous\PaymentsClient::requestPayment $idempotencyKey',
        'Checkout\Payments\Previous\PaymentsClient::requestPayout $idempotencyKey',
        'Checkout\Payments\Previous\PaymentsClient::voidPayment $idempotencyKey',
        'Checkout\Payments\Setups\PaymentSetupsClient::confirmPaymentSetup $paymentMethodName',
        'Checkout\Transfers\TransfersClient::initiateTransferOfFunds $idempotencyKey',
        'Checkout\Webhooks\Previous\WebhooksClient::registerWebhook $idempotencyKey',
    ];

    /**
     * Parameters named after a token that hold no payment data: network token ids and a token type.
     */
    const NOT_TOKEN_PARAMETERS = ["networkTokenId", "tokenType"];

    /**
     * ApiClient parameters that never hold a request path or body: the HTTP method, the multipart
     * part name, a property name, the environment's base URI, the content type and the decoded
     * response.
     */
    const API_CLIENT_FIXED_PARAMETERS = [
        'Checkout\ApiClient::__construct $baseUri',
        'Checkout\ApiClient::getHeaders $contentType',
        'Checkout\ApiClient::createResponse $data',
        'Checkout\ApiClient::invoke $method',
        'Checkout\ApiClient::submit $multipart',
        'Checkout\ApiClient::convertPropertyToHeader $propertyName',
    ];

    /**
     * Methods and parameters the ticket names; each must be found by the payment data checks.
     */
    const NAMED_PAYMENT_PARAMETERS = [
        "Checkout\\Tokens\\TokensClient::requestCardToken" => "cardTokenRequest",
        "Checkout\\Tokens\\TokensClient::requestWalletToken" => "walletTokenRequest",
        "Checkout\\Instruments\\InstrumentsClient::create" => "createInstrumentRequest",
        "Checkout\\Payments\\Sessions\\PaymentSessionsClient::submitPaymentSession" => "paymentSessionSubmitRequest",
        "Checkout\\Payments\\Sessions\\PaymentSessionsClient::completePaymentSession" =>
            "paymentSessionCompleteRequest",
        "Checkout\\NetworkTokens\\NetworkTokensClient::provisionNetworkToken" => "provisionNetworkTokenRequest",
        "Checkout\\Payments\\PaymentsClient::requestPayment" => "paymentRequest",
    ];

    /**
     * @var TestHandler
     */
    private $logs;

    /**
     * @before
     */
    public function init()
    {
        $this->logs = new TestHandler();
    }

    /**
     * @test
     * @dataProvider tokenFailures
     */
    public function oauthTokenFailuresLeaveErrorsClean($response)
    {
        $builder = CheckoutSdk::builder()->oAuth()
            ->useLegacyDomain()
            ->clientCredentials(self::CLIENT_ID, self::CLIENT_SECRET)
            ->environment(Environment::sandbox())
            ->httpClientBuilder($this->httpClient([$response]))
            ->logger($this->logger());

        $this->assertErrorsClean(function () use ($builder) {
            $builder->build();
        }, CheckoutException::class);
    }

    public static function tokenFailures()
    {
        $token = self::ACCESS_TOKEN;
        return [
            "status 401" => [new Response(401, [], '{"error":"invalid_client"}')],
            "status 400 non-JSON body" => [self::errorPage(400)],
            "status 403 error page" => [self::errorPage(403, "<html>", "</html>")],
            "status 200 body that cannot be read" => [self::unreadableBody(200)],
            "unreachable" => [new ConnectException("Connection refused", new Request("POST", "https://x"))],
            "failure with a long message" => [self::failingHandler("plain")],
            "SDK exception type from the HTTP stack" => [self::failingHandler("sdk")],
            "SDK exception factory from the HTTP stack" => [self::failingHandler("sdk factory")],
            "failure whose response cannot be read" => [self::failingHandler("unreadable response")],
            "failure whose body cannot be read" => [self::failingHandler("unreadable body")],
            "failure with a text code" => [self::failingHandler("text code")],
            "failure with an unusual context" => [self::failingHandler("object context")],
            "failure whose context cannot be read" => [self::failingHandler("failing context")],
            "error in the HTTP client" => [self::errorInTheHttpClient()],
            "JSON null" => [new Response(200, [], "null")],
            "not JSON" => [new Response(200, [], "<html>" . $token . "</html>")],
            "truncated" => [new Response(200, [], '{"access_token":"' . $token . '","expires')],
            "expires_in as text" => [new Response(200, [], '{"access_token":"' . $token . '","expires_in":"1"}')],
            "token with a line break" => [
                new Response(200, [], '{"access_token":"' . $token . '\r\nX: y","expires_in":3600}')
            ],
        ];
    }

    /**
     * @test
     * @dataProvider apiFailures
     */
    public function requestFailuresWithOAuthLeaveErrorsClean($response)
    {
        $api = CheckoutSdk::builder()->oAuth()
            ->useLegacyDomain()
            ->clientCredentials(self::CLIENT_ID, self::CLIENT_SECRET)
            ->environment(Environment::sandbox())
            ->httpClientBuilder($this->httpClient([
                new Response(200, [], '{"access_token":"' . self::ACCESS_TOKEN . '","expires_in":3600}'),
                $response
            ]))
            ->logger($this->logger())
            ->build();

        $this->assertErrorsClean(function () use ($api) {
            $api->getCustomersClient()->get("cus_123");
        }, CheckoutApiException::class);
    }

    /**
     * @test
     * @dataProvider apiFailures
     */
    public function requestFailuresWithStaticKeysLeaveErrorsClean($response)
    {
        $api = $this->staticKeysApi([$response]);

        $this->assertErrorsClean(function () use ($api) {
            $api->getCustomersClient()->get("cus_123");
        }, CheckoutApiException::class);
    }

    /**
     * @test
     * @dataProvider apiFailures
     */
    public function requestFailuresWithPreviousKeysLeaveErrorsClean($response)
    {
        $api = CheckoutSdk::builder()->previous()->staticKeys()
            ->secretKey(self::PREVIOUS_SECRET_KEY)
            ->environment(Environment::sandbox())
            ->httpClientBuilder($this->httpClient([$response]))
            ->logger($this->logger())
            ->build();

        $this->assertErrorsClean(function () use ($api) {
            $api->getCustomersClient()->get("cus_123");
        }, CheckoutApiException::class);
    }

    /**
     * @test
     * @dataProvider sessionRequestFailures
     */
    public function sessionRequestFailuresLeaveErrorsClean(string $method, $response)
    {
        $sessions = $this->staticKeysApi([$response])->getSessionsClient();

        $this->assertErrorsClean(function () use ($sessions, $method) {
            self::callSessions($sessions, $method);
        }, CheckoutApiException::class);
    }

    public static function sessionRequestFailures()
    {
        $cases = [];
        $methods = ["getSessionDetails", "updateSession", "completeSession", "updateThreeDsMethodCompletionIndicator"];
        foreach ($methods as $method) {
            foreach (self::apiFailures() as $name => $response) {
                $cases[$method . ", " . $name] = [$method, $response[0]];
            }
        }
        return $cases;
    }

    /**
     * Each session value shape ends in an error (refused before sending, or the API answers 401)
     * that carries no part of it.
     *
     * @test
     * @dataProvider sessionValueShapes
     */
    public function sessionValuesOfAnyShapeLeaveErrorsClean(string $case)
    {
        $secret = self::sessionValues()[$case];
        $sessions = $this->staticKeysApi([new Response(401, [], "")])->getSessionsClient();

        $this->assertErrorsClean(function () use ($sessions, $secret) {
            $sessions->getSessionDetails("sid_123", $secret);
        }, CheckoutApiException::class);
    }

    public static function sessionValueShapes()
    {
        return self::caseNames(self::sessionValues());
    }

    private static function sessionValues()
    {
        $value = self::SESSION_SECRET;
        return [
            "carriage return" => $value . "\r",
            "line feed" => $value . "\n",
            "line break and space" => $value . "\r\n X: y",
            "NUL" => $value . "\0",
            "DEL" => $value . "\x7F",
            "unit separator" => $value . "\x1F",
            "tab" => $value . "\tx",
            "next line" => $value . "\u{0085}",
            "right-to-left override" => $value . "\u{202E}",
            "full-width" => "ｓｅｋ_" . $value,
            "invalid UTF-8" => $value . "\xC0\xAE",
            "prefixed two-line value" => "Bearer " . $value . "\r\nX: y",
            "one character more" => "z" . $value,
            "very long" => $value . str_repeat("a", 100000),
        ];
    }

    /**
     * @test
     * @dataProvider apiFailures
     */
    public function cardholderTokenRequestFailuresLeaveErrorsClean($response)
    {
        $issuing = $this->staticKeysApi([$response])->getIssuingClient();
        $request = new CardholderAccessTokenRequest();
        $request->grant_type = "client_credentials";
        $request->client_id = self::CLIENT_ID;
        $request->client_secret = self::CARDHOLDER_SECRET;
        $request->cardholder_id = "crh_123";

        $this->assertErrorsClean(function () use ($issuing, $request) {
            $issuing->requestCardholderAccessToken($request);
        }, CheckoutApiException::class);
    }

    /**
     * @test
     */
    public function cardholderTokenRequestThatCannotBeEncodedLeavesErrorsClean()
    {
        $issuing = $this->staticKeysApi([new Response(200, [], "{}")])->getIssuingClient();
        $request = new CardholderAccessTokenRequest();
        $request->client_secret = self::CARDHOLDER_SECRET;
        $request->single_use = new \stdClass();

        $this->assertErrorsClean(function () use ($issuing, $request) {
            $issuing->requestCardholderAccessToken($request);
        }, \Error::class);
    }

    /**
     * @test
     * @dataProvider forwardRequestFailures
     */
    public function forwardRequestFailuresLeaveErrorsClean(string $method, $response)
    {
        $forward = $this->staticKeysApi([$response])->getForwardClient();

        $this->assertErrorsClean(function () use ($forward, $method) {
            self::callForward($forward, $method);
        }, CheckoutApiException::class);
    }

    public static function forwardRequestFailures()
    {
        $cases = [];
        foreach (["createSecret", "updateSecret", "forwardAnApiRequest"] as $method) {
            foreach (self::apiFailures() as $name => $response) {
                $cases[$method . ", " . $name] = [$method, $response[0]];
            }
        }
        return $cases;
    }

    /**
     * @test
     */
    public function forwardRequestThatCannotBeSerializedLeavesErrorsClean()
    {
        $forward = $this->staticKeysApi([new Response(200, [], "{}")])->getForwardClient();
        $request = new CreateSecretRequest();
        $request->name = "api_key";
        $request->value = self::FORWARD_SECRET;
        $request->entity_id = new class implements \IteratorAggregate {
            public function getIterator(): \Iterator
            {
                throw new \Error("cannot iterate");
            }
        };

        $this->assertErrorsClean(function () use ($forward, $request) {
            $forward->createSecret($request);
        }, CheckoutApiException::class);
    }

    /**
     * @test
     * @dataProvider invalidDefaultKeys
     */
    public function invalidKeysLeaveErrorsClean(string $case)
    {
        $key = self::invalidKeys(self::INVALID_DEFAULT_KEY, self::INVALID_PREVIOUS_KEY)[$case];
        $builder = CheckoutSdk::builder()->staticKeys()
            ->useLegacyDomain()
            ->secretKey($key)
            ->environment(Environment::sandbox())
            ->logger($this->logger());

        $this->assertErrorsClean(function () use ($builder) {
            $builder->build();
        }, CheckoutArgumentException::class);
    }

    /**
     * @test
     * @dataProvider invalidPreviousKeys
     */
    public function invalidPreviousKeysLeaveErrorsClean(string $case)
    {
        $key = self::invalidKeys(self::INVALID_PREVIOUS_KEY, self::INVALID_DEFAULT_KEY)[$case];
        $builder = CheckoutSdk::builder()->previous()->staticKeys()
            ->secretKey($key)
            ->environment(Environment::sandbox())
            ->logger($this->logger());

        $this->assertErrorsClean(function () use ($builder) {
            $builder->build();
        }, CheckoutArgumentException::class);
    }

    public static function invalidDefaultKeys()
    {
        return self::caseNames(self::invalidKeys(self::INVALID_DEFAULT_KEY, self::INVALID_PREVIOUS_KEY));
    }

    public static function invalidPreviousKeys()
    {
        return self::caseNames(self::invalidKeys(self::INVALID_PREVIOUS_KEY, self::INVALID_DEFAULT_KEY));
    }

    /**
     * @param string $key a key the builder accepts, made invalid by each case
     * @param string $otherPlatform a valid key of the other platform
     */
    private static function invalidKeys($key, $otherPlatform)
    {
        return [
            "leading space" => " " . $key,
            "line break" => $key . "\r\n",
            "line feed" => $key . "\n",
            "line feed then more" => $key . "\nX",
            "carriage return" => $key . "\r",
            "trailing space" => $key . " ",
            "tab inside" => substr($key, 0, 12) . "\t" . substr($key, 13),
            "NUL" => $key . "\0",
            "DEL" => $key . "\x7F",
            "NEL" => $key . "\u{0085}",
            "line separator" => $key . "\u{2028}",
            "right-to-left override" => "\u{202E}" . $key,
            "non-ASCII letter inside" => substr($key, 0, 12) . "é" . substr($key, 14),
            "full-width letter inside" => substr($key, 0, 12) . "\u{FF41}" . substr($key, 15),
            "Latin-1 byte inside" => substr($key, 0, 12) . "\xE9" . substr($key, 13),
            "other platform" => $otherPlatform,
            "one character too long" => $key . "a",
            "array" => [$key],
        ];
    }

    /**
     * A valid key followed by a line feed (a key read from a file) is refused when the SDK is built.
     *
     * @test
     */
    public function keyWithALineFeedIsRefusedWhenTheSdkIsBuilt()
    {
        // Built here, not through staticKeysApi(): that helper's frame takes the key as a string argument,
        // which the exception's string form prints (assertErrorsClean skips test frames only when it
        // reads trace arguments). The stringable case below passes an object, printed as Object(...).
        $builder = CheckoutSdk::builder()->staticKeys()
            ->useLegacyDomain()
            ->secretKey(self::SECRET_KEY . "\n")
            ->environment(Environment::sandbox())
            ->httpClientBuilder($this->httpClient([new Response(200, [], "{}")]))
            ->logger($this->logger());

        $this->assertErrorsClean(function () use ($builder) {
            $builder->build();
        }, CheckoutArgumentException::class);
    }

    /**
     * @test
     */
    public function stringableKeyWithALineFeedIsRefusedWhenTheSdkIsBuilt()
    {
        $key = new class {
            public function __toString()
            {
                return ErrorHandlingTest::SECRET_KEY . "\n";
            }
        };

        $this->assertErrorsClean(function () use ($key) {
            $this->staticKeysApi([new Response(200, [], "{}")], $key);
        }, CheckoutArgumentException::class);
    }

    /**
     * A key object is read once: the key sent is the text that was checked, even when the object
     * returns another text later.
     *
     * @test
     * @dataProvider keysThatChangeAfterTheCheck
     */
    public function keyIsSentAsTheTextThatWasChecked(bool $previous, bool $public, string $key, string $suffix)
    {
        $object = new class ($key, $suffix) {
            private $key;
            private $suffix;
            private $reads = 0;

            public function __construct($key, $suffix)
            {
                $this->key = $key;
                $this->suffix = $suffix;
            }

            public function __toString()
            {
                return $this->key . ($this->reads++ === 0 ? "" : $this->suffix);
            }
        };
        $sent = [];
        $client = $this->httpClient([function (RequestInterface $request) use (&$sent) {
            $sent[] = $request;
            return new Response(200, [], "{}");
        }]);
        $builder = $previous
            ? CheckoutSdk::builder()->previous()->staticKeys()
            : CheckoutSdk::builder()->staticKeys()->useLegacyDomain();
        if ($public) {
            $builder->secretKey($previous ? self::PREVIOUS_SECRET_KEY : self::SECRET_KEY)->publicKey($object);
        } else {
            $builder->secretKey($object);
        }
        $api = $builder->environment(Environment::sandbox())->httpClientBuilder($client)->build();

        if ($public) {
            $api->getTokensClient()->requestCardToken(new \Checkout\Tokens\CardTokenRequest());
        } else {
            $api->getCustomersClient()->get("cus_123");
        }

        $this->assertCount(1, $sent);
        $this->assertSame(($previous ? "" : "Bearer ") . $key, $sent[0]->getHeaderLine("Authorization"));
    }

    public static function keysThatChangeAfterTheCheck()
    {
        $cases = [];
        $keys = [
            "default secret" => [false, false, self::SECRET_KEY],
            "default public" => [false, true, "pk_sbox_zqpubzqpubzqpubzqpubzqpubzq"],
            "previous secret" => [true, false, self::PREVIOUS_SECRET_KEY],
            "previous public" => [true, true, "pk_test_00000000-0000-0000-0000-000000000000"],
        ];
        $suffixes = ["right-to-left override" => "\u{202E}", "no-break space" => "\u{00A0}", "extra letter" => "x"];
        foreach ($keys as $name => $key) {
            foreach ($suffixes as $suffixName => $suffix) {
                $cases[$name . ", " . $suffixName] = array_merge($key, [$suffix]);
            }
        }
        return $cases;
    }

    /**
     * @test
     * @dataProvider publicKeysThatAreNotText
     */
    public function publicKeyThatIsNotTextIsRefusedWhenTheSdkIsBuilt(bool $previous, $publicKey)
    {
        $builder = $previous
            ? CheckoutSdk::builder()->previous()->staticKeys()->secretKey(self::PREVIOUS_SECRET_KEY)
            : CheckoutSdk::builder()->staticKeys()->useLegacyDomain()->secretKey(self::SECRET_KEY);

        try {
            $builder->publicKey($publicKey)->environment(Environment::sandbox())->build();
            $this->fail("expected " . CheckoutArgumentException::class);
        } catch (CheckoutArgumentException $e) {
            $this->assertSame("invalid public key", $e->getMessage());
        }
    }

    public static function publicKeysThatAreNotText()
    {
        return [
            "default, array" => [false, ["pk_sbox_zqpubzqpubzqpubzqpubzqpubzq"]],
            "default, number" => [false, 5],
            "previous, array" => [true, ["pk_test_00000000-0000-0000-0000-000000000000"]],
            "previous, object without __toString" => [true, new \stdClass()],
        ];
    }

    /**
     * No public key (not set, null, false as getenv returns for an unset variable, or "") still builds.
     *
     * @test
     * @dataProvider publicKeysThatMeanNone
     */
    public function emptyPublicKeyMeansNoPublicKey($publicKey)
    {
        $api = CheckoutSdk::builder()->staticKeys()->useLegacyDomain()
            ->secretKey(self::SECRET_KEY)
            ->publicKey($publicKey)
            ->environment(Environment::sandbox())
            ->build();

        $this->assertNotNull($api);
    }

    public static function publicKeysThatMeanNone()
    {
        return ["null" => [null], "false" => [false], "empty" => [""]];
    }

    /**
     * The header check still refuses a credential that did not go through a builder.
     *
     * @test
     */
    public function credentialWithALineFeedIsRefusedWhenTheRequestIsBuilt()
    {
        $sent = [];
        $apiClient = new ApiClient(new CheckoutConfiguration(
            $this->createMock(SdkCredentialsInterface::class),
            Environment::sandbox(),
            $this->httpClient([function (RequestInterface $request) use (&$sent) {
                $sent[] = $request;
                return new Response(200, [], "{}");
            }]),
            $this->logger()
        ));

        $this->assertErrorsClean(function () use ($apiClient) {
            $apiClient->get(
                "/customers/cus_123",
                new SdkAuthorization(PlatformType::$default, ErrorHandlingTest::SECRET_KEY . "\n")
            );
        }, CheckoutApiException::class);
        $this->assertSame([], $sent);
    }

    /**
     * @test
     * @dataProvider publicKeysWithALineFeed
     */
    public function publicKeyWithALineFeedIsRefusedWhenTheSdkIsBuilt(bool $previous, string $publicKey)
    {
        $builder = $previous
            ? CheckoutSdk::builder()->previous()->staticKeys()->secretKey(self::PREVIOUS_SECRET_KEY)
            : CheckoutSdk::builder()->staticKeys()->useLegacyDomain()->secretKey(self::SECRET_KEY);

        try {
            $builder->publicKey($publicKey)->environment(Environment::sandbox())->build();
            $this->fail("expected " . CheckoutArgumentException::class);
        } catch (CheckoutArgumentException $e) {
            $this->assertSame("invalid public key", $e->getMessage());
        }
    }

    public static function publicKeysWithALineFeed()
    {
        return [
            "default" => [false, "pk_sbox_zqpubzqpubzqpubzqpubzqpubzq\n"],
            "previous" => [true, "pk_test_00000000-0000-0000-0000-000000000000\n"],
        ];
    }

    /**
     * @test
     * @dataProvider validPublicKeys
     */
    public function validPublicKeyIsAccepted(bool $previous, string $publicKey)
    {
        $builder = $previous
            ? CheckoutSdk::builder()->previous()->staticKeys()->secretKey(self::PREVIOUS_SECRET_KEY)
            : CheckoutSdk::builder()->staticKeys()->useLegacyDomain()->secretKey(self::SECRET_KEY);

        $this->assertNotNull($builder->publicKey($publicKey)->environment(Environment::sandbox())->build());
    }

    public static function validPublicKeys()
    {
        return [
            "default" => [false, "pk_sbox_zqpubzqpubzqpubzqpubzqpubzq"],
            "default with a symbol" => [false, "pk_sbox_zqpubzqpubzqpubzqpubzqpub2#"],
            "previous" => [true, "pk_test_00000000-0000-0000-0000-000000000000"],
            "previous with letters and underscore" => [true, "pk_test_aB_45678-aB_4-aB_4-aB_4-aB_456789012"],
        ];
    }

    /**
     * The header is built from the same text that was checked.
     *
     * @test
     */
    public function headerIsBuiltFromTheCheckedText()
    {
        $key = new class {
            private $reads = 0;

            public function __toString()
            {
                return ErrorHandlingTest::SECRET_KEY . ($this->reads++ < 2 ? "" : "\r\nX: y");
            }
        };
        $api = $this->staticKeysApi([new Response(401, [], "")], $key);

        $this->assertErrorsClean(function () use ($api) {
            $api->getCustomersClient()->get("cus_123");
        }, CheckoutApiException::class);
    }

    /**
     * @test
     * @dataProvider valuesThatCannotBeSent
     */
    public function valuesThatCannotBeSentLeaveErrorsClean(string $platform, string $case)
    {
        $configuration = new CheckoutConfiguration(
            $this->createMock(SdkCredentialsInterface::class),
            Environment::sandbox(),
            $this->httpClient([new Response(200, [], "{}")]),
            $this->logger()
        );
        $apiClient = new ApiClient($configuration);

        $this->assertErrorsClean(function () use ($apiClient, $platform, $case) {
            $apiClient->get(
                "/customers/cus_123",
                new SdkAuthorization(
                    PlatformType::$$platform,
                    ErrorHandlingTest::unsendableValues()[$case]
                )
            );
        }, CheckoutApiException::class);
    }

    public static function valuesThatCannotBeSent()
    {
        $cases = [];
        foreach (["default", "default_oauth", "previous", "custom"] as $platform) {
            foreach (array_keys(self::unsendableValues()) as $name) {
                $cases[$platform . ", " . $name] = [$platform, $name];
            }
        }
        return $cases;
    }

    public static function unsendableValues()
    {
        return [
            "array with a line break" => [self::SESSION_SECRET . "\r\nX: y"],
            "array of two" => [self::SESSION_SECRET, self::SESSION_SECRET . "\n"],
            "object" => (object)["secret" => self::SESSION_SECRET],
        ];
    }

    /**
     * @test
     * @dataProvider requestsWithSensitiveFields
     */
    public function requestsWithSensitiveFieldsLeaveErrorsClean(string $method, $response)
    {
        $this->assertErrorsClean(function () use ($method, $response) {
            self::callWithSensitiveFields($this, $method, [$response]);
        }, CheckoutApiException::class);
    }

    public static function requestsWithSensitiveFields()
    {
        $methods = [
            "enrollThreeDS", "updateThreeDSEnrollment", "createWorkflow", "updateWorkflow", "addWorkflowAction",
            "updateWorkflowAction", "registerWebhook", "updateWebhook", "patchWebhook",
        ];
        $cases = [];
        foreach ($methods as $method) {
            foreach (self::apiFailures() as $name => $response) {
                $cases[$method . ", " . $name] = [$method, $response[0]];
            }
        }
        return $cases;
    }

    /**
     * @test
     * @dataProvider customHeaderValues
     */
    public function customHeaderValuesThatCannotBeSentLeaveErrorsClean(string $case)
    {
        $value = self::customHeaders()[$case];
        $issuing = $this->staticKeysApi([new Response(200, [], "{}")])->getIssuingClient();
        $headers = new CardUpdateHeaders();
        $headers->encryption_key = $value;

        $this->assertErrorsClean(function () use ($issuing, $headers) {
            $issuing->updateCardDetails("crd_123", new UpdateCardRequest(), $headers);
        }, CheckoutApiException::class);
    }

    public static function customHeaderValues()
    {
        return self::caseNames(self::customHeaders());
    }

    private static function customHeaders()
    {
        return [
            "line feed" => self::ENCRYPTION_KEY . "\n",
            "line break and space" => self::ENCRYPTION_KEY . "\r\n X: y",
            "NUL" => self::ENCRYPTION_KEY . "\0",
        ];
    }

    /**
     * @test
     * @dataProvider valuesThatAreNotText
     */
    public function valuesThatAreNotTextAreRefusedBeforeTheRequest(string $platform, string $case)
    {
        $sent = [];
        $configuration = new CheckoutConfiguration(
            $this->createMock(SdkCredentialsInterface::class),
            Environment::sandbox(),
            $this->httpClient([function (RequestInterface $request) use (&$sent) {
                $sent[] = $request;
                return new Response(200, [], "{}");
            }]),
            $this->logger()
        );
        $apiClient = new ApiClient($configuration);
        $credential = $case === "null" ? null : [self::SESSION_SECRET];

        $this->assertErrorsClean(function () use ($apiClient, $platform, $credential) {
            $apiClient->get("/customers/cus_123", new SdkAuthorization(PlatformType::$$platform, $credential));
        }, CheckoutApiException::class);
        $this->assertSame([], $sent, "a request was sent");
    }

    public static function valuesThatAreNotText()
    {
        return [
            "default, clean array" => ["default", "clean array"],
            "default, null" => ["default", "null"],
            "default_oauth, clean array" => ["default_oauth", "clean array"],
            "default_oauth, null" => ["default_oauth", "null"],
            "previous, null" => ["previous", "null"],
            "custom, null" => ["custom", "null"],
        ];
    }

    /**
     * @test
     */
    public function buildFailureLeavesErrorsClean()
    {
        $sdk = CheckoutSdk::builder()->staticKeys()
            ->useLegacyDomain()
            ->secretKey(self::SECRET_KEY)
            ->environment(Environment::sandbox())
            ->httpClientBuilder($this->failingHttpClientBuilder(0))
            ->logger($this->logger());

        $this->assertErrorsClean(function () use ($sdk) {
            $sdk->build();
        }, \RuntimeException::class);
    }

    /**
     * @test
     */
    public function previousBuildFailureLeavesErrorsClean()
    {
        $sdk = CheckoutSdk::builder()->previous()->staticKeys()
            ->secretKey(self::PREVIOUS_SECRET_KEY)
            ->environment(Environment::sandbox())
            ->httpClientBuilder($this->failingHttpClientBuilder(0))
            ->logger($this->logger());

        $this->assertErrorsClean(function () use ($sdk) {
            $sdk->build();
        }, \RuntimeException::class);
    }

    /**
     * @test
     */
    public function oauthBuildFailureAfterTheTokenLeavesErrorsClean()
    {
        $sdk = CheckoutSdk::builder()->oAuth()
            ->useLegacyDomain()
            ->clientCredentials(self::CLIENT_ID, self::CLIENT_SECRET)
            ->environment(Environment::sandbox())
            ->httpClientBuilder($this->failingHttpClientBuilder(1, [
                new Response(200, [], '{"access_token":"' . self::ACCESS_TOKEN . '","expires_in":3600}')
            ]))
            ->logger($this->logger());

        $this->assertErrorsClean(function () use ($sdk) {
            $sdk->build();
        }, \RuntimeException::class);
    }

    /**
     * @test
     */
    public function transportFailureMessageNamesTheFailureOnly()
    {
        $sessions = $this->staticKeysApi([
            function (RequestInterface $request) {
                // Created while the SDK frames are on the stack, as the HTTP client does.
                throw new ConnectException("Connection refused", $request);
            }
        ])->getSessionsClient();

        try {
            $sessions->getSessionDetails("sid_123", self::SESSION_SECRET);
            $this->fail("expected an exception");
        } catch (CheckoutApiException $e) {
            $this->assertSame("GuzzleHttp\\Exception\\ConnectException", $e->getMessage());
        }
    }

    /**
     * @test
     */
    public function transportFailureMessageKeepsTheTransportErrorNumber()
    {
        $sessions = $this->staticKeysApi([
            function (RequestInterface $request) {
                throw new ConnectException("Could not resolve host", $request, null, ["errno" => 6]);
            }
        ])->getSessionsClient();

        try {
            $sessions->getSessionDetails("sid_123", self::SESSION_SECRET);
            $this->fail("expected an exception");
        } catch (CheckoutApiException $e) {
            $this->assertSame("GuzzleHttp\\Exception\\ConnectException (cURL error 6)", $e->getMessage());
        }
    }

    /**
     * @test
     */
    public function successfulResponseHeadersAreKeptAsTheyAre()
    {
        $result = $this->staticKeysApi([new Response(200, [
            "Cko-Request-Id" => "req_123",
            "Set-Cookie" => "session=abc",
        ], '{"id":"cus_123"}')])->getCustomersClient()->get("cus_123");

        $this->assertSame(["session=abc"], $result["http_metadata"]->getHeaders()["Set-Cookie"]);
    }

    /**
     * @test
     */
    public function errorMetadataOfAnotherPsr7ResponseIsKeptWithoutCookies()
    {
        $response = \Mockery::mock(ResponseInterface::class);
        $response->shouldReceive("getStatusCode")->andReturn(401);
        $response->shouldReceive("getReasonPhrase")->andReturn("Unauthorized");
        $response->shouldReceive("getProtocolVersion")->andReturn("1.1");
        $response->shouldReceive("getBody")->andReturn(Utils::streamFor('{"error_type":"request_unauthorized"}'));
        $cookie = ["session=" . self::RESPONSE_COOKIE];
        $response->shouldReceive("getHeaders")->andReturn([
            "Cko-Request-Id" => ["req_123"],
            "Set-Cookie" => $cookie,
            "Set-Cookie " => $cookie,
            "\tSet-Cookie" => $cookie,
            "Set-Cookie\0" => $cookie,
            "Set-Cookie\r\n" => $cookie,
            "Set\u{200B}-Cookie2" => $cookie,
        ]);

        $e = $this->failedCustomersCall(function (RequestInterface $request) use ($response) {
            throw new RequestException("failed", $request, $response);
        });

        $this->assertSame("The API response status code (401) does not indicate success.", $e->getMessage());
        $this->assertSame(["Cko-Request-Id" => ["req_123"]], $e->http_metadata->getHeaders());
        $this->assertSame(["error_type" => "request_unauthorized"], $e->error_details);
    }

    /**
     * @test
     */
    public function errorMetadataIsLeftEmptyWhenItsHeadersCannotBeRead()
    {
        $response = new class (401, [], '{"error_type":"request_unauthorized"}') extends Response {
            public function getHeaders(): array
            {
                throw new \RuntimeException("no headers");
            }
        };

        $e = $this->failedCustomersCall(function (RequestInterface $request) use ($response) {
            throw new RequestException("failed", $request, $response);
        });

        $this->assertNull($e->http_metadata);
        $this->assertSame(["error_type" => "request_unauthorized"], $e->error_details);
    }

    /**
     * @test
     */
    public function errorMessageTakesTheStatusFromTheResponse()
    {
        $e = $this->failedCustomersCall(function (RequestInterface $request) {
            throw new class ("failed", $request, new Response(401)) extends RequestException {
                public function __construct($message, RequestInterface $request, ResponseInterface $response)
                {
                    parent::__construct($message, $request, $response);
                    $this->code = 500;
                }
            };
        });

        $this->assertSame("The API response status code (401) does not indicate success.", $e->getMessage());
    }

    /**
     * @param callable $handler
     * @return CheckoutApiException the error of a customers call answered by the handler
     */
    private function failedCustomersCall(callable $handler)
    {
        try {
            $this->staticKeysApi([$handler])->getCustomersClient()->get("cus_123");
        } catch (CheckoutApiException $e) {
            return $e;
        }
        $this->fail("expected an exception");
    }

    /**
     * @test
     */
    public function uploadLogLineNamesOnlyThePath()
    {
        // No directory of its own: the mocked client keeps the file open until the test ends, and
        // Windows cannot remove a directory that still holds an open file.
        $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "evidence-" . uniqid() . "-" . self::UPLOAD_NAME . ".pdf";
        file_put_contents($file, "%PDF-1.4");
        $apiClient = new ApiClient(new CheckoutConfiguration(
            $this->createMock(SdkCredentialsInterface::class),
            Environment::sandbox(),
            $this->httpClient([new Response(200, [], '{"id":"file_123"}')]),
            $this->logger()
        ));
        $request = new \Checkout\Files\FileRequest();
        $request->file = $file;
        $request->purpose = "dispute_evidence";

        try {
            $apiClient->submitFile("files", $request, new SdkAuthorization(PlatformType::$default, self::SECRET_KEY));
        } finally {
            unlink($file);
        }

        $messages = array_map(function ($record) {
            return $record["message"];
        }, $this->logs->getRecords());
        $this->assertSame(["POST files"], $messages);
    }

    /**
     * @test
     */
    public function responseHeadersAreKeptWithoutCookies()
    {
        $e = $this->failedCustomersCall(function () {
            return new Response(422, [
                "Cko-Request-Id" => "req_123",
                "Set-Cookie" => "session=" . self::RESPONSE_COOKIE,
                "set-cookie2" => "legacy=" . self::RESPONSE_COOKIE,
            ], '{"error_type":"request_invalid"}');
        });

        $headers = array_change_key_case($e->http_metadata->getHeaders(), CASE_LOWER);
        $this->assertSame(["req_123"], $headers["cko-request-id"]);
        $this->assertArrayNotHasKey("set-cookie", $headers);
        $this->assertArrayNotHasKey("set-cookie2", $headers);
        $this->assertSame(["error_type" => "request_invalid"], $e->error_details);
    }

    /**
     * @test
     */
    public function failureOfAnAnonymousClassIsNamedWithoutItsFile()
    {
        $sessions = $this->staticKeysApi([
            function () {
                throw new class ("failed") extends \RuntimeException {
                };
            }
        ])->getSessionsClient();

        try {
            $sessions->getSessionDetails("sid_123", self::SESSION_SECRET);
            $this->fail("expected an exception");
        } catch (CheckoutApiException $e) {
            $this->assertSame("RuntimeException@anonymous", $e->getMessage());
        }
    }

    /**
     * @test
     */
    public function authorizationTypeErrorNamesOnlyKnownTypes()
    {
        $this->assertSame(
            "Operation requires oauth authorization type",
            CheckoutAuthorizationException::invalidAuthorization(AuthorizationType::$oAuth)->getMessage()
        );
        $this->assertSame(
            "Operation requires a supported authorization type",
            CheckoutAuthorizationException::invalidAuthorization("Bearer " . self::SECRET_KEY)->getMessage()
        );
    }

    /**
     * @test
     * @dataProvider tokenFailureMessages
     */
    public function oauthTokenFailureMessageNamesTheStatusAndTheStandardErrorCode($response, string $expected)
    {
        $builder = CheckoutSdk::builder()->oAuth()
            ->useLegacyDomain()
            ->clientCredentials(self::CLIENT_ID, self::CLIENT_SECRET)
            ->environment(Environment::sandbox())
            ->httpClientBuilder($this->httpClient([$response]))
            ->logger($this->logger());

        try {
            $builder->build();
            $this->fail("expected an exception");
        } catch (CheckoutException $e) {
            $this->assertSame($expected, $e->getMessage());
        }
    }

    public static function tokenFailureMessages()
    {
        return [
            "standard error code" => [
                new Response(400, [], '{"error":"invalid_client"}'),
                "OAuth token request failed with status 400 (invalid_client)",
            ],
            "other error value" => [
                new Response(400, [], '{"error":"zqcsecret-0123456789abcdef"}'),
                "OAuth token request failed with status 400",
            ],
            "no JSON" => [new Response(503, [], "unavailable"), "OAuth token request failed with status 503"],
            "unreachable" => [
                new ConnectException("Connection refused", new Request("POST", "https://x"), null, ["errno" => 7]),
                "OAuth token request failed: GuzzleHttp\\Exception\\ConnectException (cURL error 7)",
            ],
        ];
    }

    /**
     * Every parameter of the kinds listed below carries the attribute. Reads the attribute by
     * name, so it runs on every supported PHP version.
     *
     * @test
     */
    public function everySensitiveParameterIsMarked()
    {
        $carrierTypes = [
            "Checkout\\SdkAuthorization",
            "Checkout\\SdkCredentialsInterface",
            "Checkout\\OAuthAccessToken",
            "Checkout\\Issuing\\CardholderAccessTokens\\CardholderAccessTokenRequest",
            "GuzzleHttp\\Exception\\RequestException",
            "Throwable",
            "Checkout\\Forward\\Requests\\CreateSecretRequest",
            "Checkout\\Forward\\Requests\\UpdateSecretRequest",
            "Checkout\\Forward\\Requests\\ForwardRequest",
            "Checkout\\Issuing\\Cards\\Enrollment\\ThreeDSEnrollmentRequest",
            "Checkout\\Issuing\\Cards\\Enrollment\\UpdateThreeDSEnrollmentRequest",
            "Checkout\\Issuing\\Cards\\Update\\CardUpdateHeaders",
            "Checkout\\AgenticCommerce\\Entities\\DelegatedPaymentHeaders",
            "Checkout\\Workflows\\CreateWorkflowRequest",
            "Checkout\\Workflows\\UpdateWorkflowRequest",
            "Checkout\\Workflows\\Actions\\WorkflowActionRequest",
            "Checkout\\Webhooks\\Previous\\WebhookRequest",
        ];
        // Classes that only travel inside one of the carriers above.
        $nested = [
            "Checkout\\Issuing\\Cards\\Enrollment\\SecurityPair",
            "Checkout\\Workflows\\Actions\\WebhookSignature",
            "Checkout\\Forward\\Requests\\DestinationRequest",
            "Checkout\\Forward\\Entities\\Headers",
            "Checkout\\Forward\\Entities\\Signatures\\DlocalParameters",
        ];
        // Classes whose field of the same name is not a credential: payment data (wallet token
        // signatures), risk data key/value pairs and the If-Match header.
        $notCredentials = [
            "Checkout\\Tokens\\ApplePayTokenData",
            "Checkout\\Tokens\\GooglePayTokenData",
            "Checkout\\Payments\\Setups\\Common\\PaymentMethods\\ApplePay\\ApplePayTokenData",
            "Checkout\\Payments\\Setups\\Common\\PaymentMethods\\GooglePay\\GooglePayTokenData",
            "Checkout\\Payments\\PartnerCustomerRiskData",
            "Checkout\\Payments\\Contexts\\PaymentContextsPartnerCustomerRiskData",
            "Checkout\\Accounts\\UpdatePaymentInstrumentRequest",
            "Checkout\\Issuing\\Cards\\Create\\CardLifetime",
            "Checkout\\Accounts\\EntityRequirementUpdateRequest",
            "Checkout\\ComplianceRequests\\Entities\\ComplianceRespondedField",
        ];
        // Configuration objects, in the methods that build the HTTP client.
        $configurationTypes = ["Checkout\\CheckoutConfiguration", "Checkout\\HttpClientBuilderInterface"];
        // Parameters whose name does not say what they carry.
        $byPosition = [
            "Checkout\\AbstractStaticKeysCheckoutSdkBuilder::validateSecretKey" => ["key"],
            "Checkout\\AbstractStaticKeysCheckoutSdkBuilder::validKey" => ["key"],
            "Checkout\\SdkAuthorization::__construct" => ["credential"],
            "Checkout\\SdkAuthorization::asText" => ["value"],
            "Checkout\\ApiClient::isFormUrlEncodedContent" => ["requestBody"],
            "Checkout\\ApiClient::isMultipartFormData" => ["requestBody"],
            "Checkout\\Client::createFormUrlEncodedContent" => ["request"],
            "Checkout\\CheckoutAuthorizationException::invalidAuthorization" => ["authorizationType"],
            "Checkout\\ApiClient::get" => ["headers"],
            "Checkout\\ApiClient::post" => ["requestBody", "headers"],
            "Checkout\\ApiClient::put" => ["requestBody", "headers"],
            "Checkout\\ApiClient::patch" => ["requestBody", "headers"],
            "Checkout\\ApiClient::query" => ["headers"],
            "Checkout\\ApiClient::invoke" => ["requestBody", "headers"],
            "Checkout\\ApiClient::getHeaders" => ["customHeaders"],
            "Checkout\\JsonSerializer::serialize" => ["body"],
            "Checkout\\JsonSerializer::normalize" => ["props", "owner"],
            "Checkout\\JsonSerializer::normalizeObject" => ["value"],
            "Checkout\\JsonSerializer::iterableToArray" => ["value"],
            "Checkout\\JsonSerializer::isEmptyAsObject" => ["value"],
            "Checkout\\JsonSerializer::isDateOnly" => ["owner"],
            "Checkout\\JsonSerializer::applyKeysTransformations" => ["arr"],
        ];
        // The ticket names these; each one is checked even if the rules above change.
        $named = [
            "Checkout\\OAuthSdkCredentials::__construct" => ["clientSecret"],
            "Checkout\\OAuthSdkCredentials::init" => ["clientSecret"],
            "Checkout\\CheckoutOAuthSdkBuilder::clientCredentials" => ["clientSecret"],
            "Checkout\\AbstractStaticKeysSdkCredentials::__construct" => ["secretKey"],
            "Checkout\\StaticKeysSdkCredentials::__construct" => ["secretKey"],
            "Checkout\\Previous\\PreviousStaticKeysSdkCredentials::__construct" => ["secretKey"],
            "Checkout\\CheckoutStaticKeysSdkBuilder::secretKey" => ["secretKey"],
            "Checkout\\Previous\\CheckoutStaticKeysPreviousSdkBuilder::secretKey" => ["secretKey"],
            "Checkout\\Sessions\\SessionsClient::getSessionDetails" => ["sessionSecret"],
            "Checkout\\Sessions\\SessionsClient::updateSession" => ["sessionSecret"],
            "Checkout\\Sessions\\SessionsClient::completeSession" => ["sessionSecret"],
            "Checkout\\Sessions\\SessionsClient::updateThreeDsMethodCompletionIndicator" => ["sessionSecret"],
            "Checkout\\Sessions\\SessionSecretSdkCredentials::__construct" => ["secret"],
            "Checkout\\OAuthSdkCredentials::tokenFailureMessage" => ["failure"],
            "Checkout\\Tokens\\TokensClient::getTokenMetadata" => ["tokenId"],
            "Checkout\\Client::encodePathSegment" => ["segment"],
            "Checkout\\Client::buildPath" => ["parts"],
        ];
        foreach (self::NAMED_PAYMENT_PARAMETERS as $id => $name) {
            $named[$id][] = $name;
        }
        // Parameters whose type holds payment data at any depth (see PaymentDataTypes).
        $paymentParameters = PaymentDataTypes::parameters();
        $paymentCarriers = array_keys(PaymentDataTypes::carriers());

        $unmarked = [];
        $untypedParameters = [];
        $checked = [];
        $buildsHttpClient = [];
        foreach ($this->libraryMethods() as $method) {
            $id = $method->getDeclaringClass()->getName() . "::" . $method->getName();
            $httpClientBuilt = preg_match(
                '/ApiClient\(|->getClient\(\)|new OAuthSdkCredentials\(/',
                $this->sourceOf($method)
            ) === 1;
            if ($httpClientBuilt) {
                $buildsHttpClient[] = $id;
            }
            foreach ($method->getParameters() as $parameter) {
                $parameterId = $id . " $" . $parameter->getName();
                $classTypes = array_diff(
                    PaymentDataTypes::namedTypes($parameter),
                    ["object", "mixed", "iterable", "array", "null", "string", "int", "float", "bool"]
                );
                if ($method->isPublic() && $method->getDeclaringClass()->isSubclassOf("Checkout\\Client")
                    && empty($classTypes)
                    && PaymentDataTypes::documentedTypes($method, $parameter) === []
                    && preg_match('/(Id|^id)$/', $parameter->getName()) !== 1
                    && empty($parameter->getAttributes("SensitiveParameter"))) {
                    // Neither a class type nor a name says what it carries.
                    $untypedParameters[] = $parameterId;
                }
                $isApiClient = $method->getDeclaringClass()->getName() === ApiClient::class;
                $required = $this->carriesCredentialByName($parameter)
                    || $this->hasType($parameter, $carrierTypes)
                    || isset($paymentParameters[$parameterId])
                    || self::carriesPaymentDataByName($parameter)
                    // A token id can be the token itself.
                    || (preg_match('/token/i', $parameter->getName()) === 1
                        && preg_match('/Request$/', $parameter->getName()) !== 1
                        && !in_array($parameter->getName(), self::NOT_TOKEN_PARAMETERS, true))
                    // ApiClient receives caller values in the path.
                    || ($isApiClient && (!PaymentDataTypes::namedTypes($parameter)
                        || PaymentDataTypes::namedTypes($parameter) === ["string"])
                        && $parameter->getName() !== "idempotencyKey"
                        && !in_array($parameterId, self::API_CLIENT_FIXED_PARAMETERS, true))
                    || ($httpClientBuilt && $this->hasType($parameter, $configurationTypes))
                    || in_array($parameter->getName(), $byPosition[$id] ?? [], true)
                    || in_array($parameter->getName(), $named[$id] ?? [], true);
                if (!$required) {
                    continue;
                }
                $checked[$parameterId] = true;
                if (empty($parameter->getAttributes("SensitiveParameter"))) {
                    $unmarked[] = $parameterId;
                }
            }
        }

        foreach (array_merge_recursive($byPosition, $named) as $id => $names) {
            foreach ($names as $name) {
                $this->assertArrayHasKey($id . " $" . $name, $checked, "no such parameter: $id $$name");
            }
        }
        foreach (["Checkout\\ApiClient::__construct", "Checkout\\CheckoutApi::__construct"] as $id) {
            $this->assertContains($id, $buildsHttpClient, "not seen as building the HTTP client: $id");
        }
        $uncovered = [];
        foreach (PaymentDataTypes::libraryClasses() as $class) {
            $secretFields = array_filter($class->getProperties(\ReflectionProperty::IS_PUBLIC), function ($property) {
                return !$property->isStatic() && preg_match(
                    '/^(password|security_pair|client_secret|secret|secret_key|encryption_key|signature|key|headers|raw'
                    . '|value|pin|cvv)$/',
                    $property->getName()
                ) === 1;
            });
            $listed = array_merge($nested, $notCredentials, $paymentCarriers);
            if (empty($secretFields) || in_array($class->getName(), $listed, true)) {
                continue;
            }
            $covered = false;
            foreach ($carrierTypes as $carrier) {
                $covered = $covered || $class->getName() === $carrier || is_subclass_of($class->getName(), $carrier);
            }
            if (!$covered) {
                $uncovered[] = $class->getName();
            }
        }
        $this->assertSame([], $uncovered, "classes with sensitive fields that are not listed");
        sort($untypedParameters);
        $this->assertSame(
            self::UNTYPED_PARAMETERS,
            $untypedParameters,
            "client parameters without a class type or the attribute"
        );
        foreach (self::API_CLIENT_FIXED_PARAMETERS as $parameterId) {
            list($apiMethod, $name) = explode(" $", substr($parameterId, strlen(ApiClient::class . "::")));
            $names = array_map(function ($parameter) {
                return $parameter->getName();
            }, (new ReflectionMethod(ApiClient::class, $apiMethod))->getParameters());
            $this->assertContains($name, $names, "API_CLIENT_FIXED_PARAMETERS: no such parameter $parameterId");
        }
        $this->assertSame([], $unmarked, "parameters without the attribute");
    }

    /**
     * No lib/ parameter has such a name today; this catches one added later without a type.
     *
     * @return bool true for a parameter named after payment data (cvv, pin, iban, cardNumber, ...)
     */
    private static function carriesPaymentDataByName(ReflectionParameter $parameter)
    {
        return preg_match(
            '/^(cvv|cvc|pin|pan|fpan|dpan|iban|bban|otp|cryptogram|track[12]?|emv)$|(card|account)_?number$'
            . '|(Cvv|Cvc|Pin|Pan|Iban|Bban|Otp|Cryptogram)$/i',
            $parameter->getName()
        ) === 1;
    }

    /**
     * @param ReflectionParameter $parameter
     * @return bool true for a name that says the value is a secret or a token, and not an id, a
     *     type, a pattern, a URI or a request object named after one
     */
    private function carriesCredentialByName(ReflectionParameter $parameter)
    {
        $name = $parameter->getName();
        return preg_match('/secret|token|credential|password|^authorization$/i', $name) === 1
            && preg_match('/(Id|Type|Pattern|Uri|Request)$/', $name) !== 1;
    }

    private function hasType(ReflectionParameter $parameter, array $types)
    {
        foreach (PaymentDataTypes::namedTypes($parameter) as $name) {
            foreach ($types as $carrier) {
                if ($name === $carrier || is_subclass_of($name, $carrier)) {
                    return true;
                }
            }
        }
        return false;
    }


    private function sourceOf(ReflectionMethod $method)
    {
        return implode("", array_slice(
            file($method->getFileName()),
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1
        ));
    }

    /**
     * The type graph the payment data checks read: every property type names a class that exists,
     * and every public property has a type, so no class that holds payment data is missed.
     *
     * @test
     */
    public function paymentDataChecksReadEveryPropertyType()
    {
        $graph = PaymentDataTypes::propertyTypeGraph();
        $this->assertSame([], $graph["unresolved"], "property types that name no class");
        $this->assertSame([], $graph["untyped"], "public properties without a type");
        $this->assertSame([], $graph["loose"], "public properties typed only as object or mixed");
        $this->assertSame([], $graph["unclassified"], "field names that look like payment data");
        $this->assertSame([], PaymentDataTypes::documentedTypeProblems(), "@param types that name no class");
        foreach (["NOT_PAYMENT_DATA", "UNTYPED_PROPERTIES", "LOOSE_PROPERTIES", "UNRESOLVED_TYPES"] as $list) {
            foreach (constant(PaymentDataTypes::class . "::" . $list) as $entry) {
                list($class, $name) = explode("::", $entry);
                $this->assertArrayHasKey($name, $graph["properties"][$class] ?? [], "$list: no such property $entry");
            }
        }
        foreach (PaymentDataTypes::NOT_PAYMENT_DATA as $entry) {
            $this->assertMatchesRegularExpression(PaymentDataTypes::PAYMENT_FIELDS, explode("::", $entry)[1], $entry);
        }
        foreach (PaymentDataTypes::NOT_PAYMENT_FIELDS as $name) {
            $this->assertContains($name, $graph["names"], "NOT_PAYMENT_FIELDS: no field $name");
        }
        foreach (self::NAMED_PAYMENT_PARAMETERS as $id => $name) {
            $this->assertArrayHasKey($id . " $" . $name, PaymentDataTypes::parameters(), "not found: $id");
        }
        $this->assertArrayNotHasKey("Checkout\\Common\\Phone", PaymentDataTypes::carriers());
    }

    /**
     * A failed call that takes payment data leaves it out of the error and the log: one case per
     * parameter the type graph finds, on a refusal before any request and on two API failures
     * (every API failure for requestCardToken).
     *
     * @test
     * @dataProvider paymentDataCalls
     */
    public function paymentDataLeavesErrorsClean(string $method, string $parameter, string $failure)
    {
        $bodies = [];
        $queue = [];
        if ($failure !== self::REFUSED) {
            $response = self::apiFailures()[$failure][0];
            $queue = [function (RequestInterface $request, array $options) use (&$bodies, $response) {
                $bodies[] = (string)$request->getBody();
                if ($response instanceof Throwable) {
                    throw $response;
                }
                return is_callable($response) ? $response($request, $options) : $response;
            }];
        }
        $credentials = $this->credentialsFor($failure);

        $this->assertErrorsClean(function () use ($method, $parameter, $credentials, $queue) {
            $this->callWithPaymentData($method, $parameter, $credentials, $queue);
        }, $failure === self::REFUSED ? CheckoutAuthorizationException::class : CheckoutApiException::class);
        if ($queue !== []) {
            $this->assertStringContainsString(self::PAYMENT_DATA, implode("", $bodies), "not sent: $method");
        }
    }

    /**
     * @test
     */
    public function bodyThatCannotBeSerializedLeavesPaymentDataOutOfTheError()
    {
        $card = new \Checkout\Tokens\CardTokenRequest();
        $card->number = self::PAYMENT_DATA;
        $card->billing_address = new class implements \IteratorAggregate {
            public $number = ErrorHandlingTest::PAYMENT_DATA;

            public function getIterator(): \Iterator
            {
                throw new \RuntimeException("cannot be read");
            }
        };

        $this->assertErrorsClean(function () use ($card) {
            (new \Checkout\JsonSerializer())->serialize($card);
        }, \RuntimeException::class);
    }

    /**
     * @test
     * @dataProvider tokenMetadataFailures
     */
    public function tokenMetadataFailuresLeaveTheTokenOut(string $failure)
    {
        $token = self::PAYMENT_TOKEN;
        $queue = [];
        $expected = CheckoutApiException::class;
        if ($failure === self::REFUSED) {
            $expected = CheckoutAuthorizationException::class;
        } elseif ($failure === "value that is not a path segment") {
            $token .= "\r\n";
            $expected = CheckoutArgumentException::class;
        } else {
            $queue = [self::apiFailures()[$failure][0]];
        }
        $tokens = $this->client(TokensClient::class, $this->credentialsFor($failure), $queue);

        $this->assertErrorsClean(function () use ($tokens, $token) {
            $tokens->getTokenMetadata($token);
        }, $expected);
    }

    public static function tokenMetadataFailures()
    {
        $failures = array_merge([self::REFUSED, "value that is not a path segment"], array_keys(self::apiFailures()));
        return array_combine($failures, array_map(function ($failure) {
            return [$failure];
        }, $failures));
    }

    /**
     * @test
     */
    public function tokenMetadataLogLineNamesThePathWithoutTheToken()
    {
        $sent = [];
        $tokens = $this->client(TokensClient::class, $this->credentialsFor("none"), [
            function (RequestInterface $request) use (&$sent) {
                $sent[] = (string)$request->getUri();
                return new Response(200, [], "{}");
            }
        ]);

        $tokens->getTokenMetadata(self::PAYMENT_TOKEN);

        $this->assertStringContainsString(self::PAYMENT_TOKEN, implode("", $sent), "the token is sent");
        $messages = array_map(function ($record) {
            return $record["message"];
        }, $this->logs->getRecords());
        $this->assertSame(["GET tokens/tok_***/metadata"], $messages);
    }

    /**
     * Every ApiClient entry point writes its log lines without a payment token, however the path
     * segment that holds it is written, on success and on failure.
     *
     * @test
     * @dataProvider pathsWithAToken
     */
    public function logLinesLeaveThePaymentTokenOut(string $entry, string $path, int $status)
    {
        $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "upload-" . uniqid() . ".pdf";
        file_put_contents($file, "%PDF-1.4");
        $fileRequest = new \Checkout\Files\FileRequest();
        $fileRequest->file = $file;
        $fileRequest->purpose = "dispute_evidence";
        $apiClient = new ApiClient(new CheckoutConfiguration(
            $this->createMock(SdkCredentialsInterface::class),
            Environment::sandbox(),
            $this->httpClient([new Response($status, [], "{}")]),
            $this->logger()
        ));
        $authorization = new SdkAuthorization(PlatformType::$default, self::SECRET_KEY);
        $calls = [
            "get" => function () use ($apiClient, $path, $authorization) {
                $apiClient->get($path, $authorization);
            },
            "post" => function () use ($apiClient, $path, $authorization) {
                $apiClient->post($path, null, $authorization);
            },
            "put" => function () use ($apiClient, $path, $authorization) {
                $apiClient->put($path, null, $authorization);
            },
            "patch" => function () use ($apiClient, $path, $authorization) {
                $apiClient->patch($path, null, $authorization);
            },
            "delete" => function () use ($apiClient, $path, $authorization) {
                $apiClient->delete($path, $authorization);
            },
            "query" => function () use ($apiClient, $path, $authorization) {
                $apiClient->query($path, null, $authorization);
            },
            "submitFile" => function () use ($apiClient, $path, $fileRequest, $authorization) {
                $apiClient->submitFile($path, $fileRequest, $authorization);
            },
            "submitFileFilesApi" => function () use ($apiClient, $path, $fileRequest, $authorization) {
                $apiClient->submitFileFilesApi($path, $fileRequest, $authorization);
            },
        ];

        try {
            $calls[$entry]();
        } catch (CheckoutException $e) {
            // The failure itself is checked elsewhere; this test reads the log lines.
        } finally {
            unlink($file);
        }

        $messages = array_map(function ($record) {
            return $record["message"];
        }, $this->logs->getRecords());
        $this->assertNotEmpty($messages);
        $this->assertStringNotContainsStringIgnoringCase(substr(self::PAYMENT_TOKEN, 4), implode("\n", $messages));
    }

    /**
     * A query writes one log line, with the path only: the query string is never logged, on
     * success and on failure.
     *
     * @test
     * @dataProvider responseStatuses
     */
    public function queryLogLineNamesThePathOnly(int $status)
    {
        $apiClient = new ApiClient(new CheckoutConfiguration(
            $this->createMock(SdkCredentialsInterface::class),
            Environment::sandbox(),
            $this->httpClient([new Response($status, [], "{}")]),
            $this->logger()
        ));
        $filter = new class extends \Checkout\Common\AbstractQueryFilter {
            public $reference = "zqpay-ref";
        };

        try {
            $apiClient->query("payments", $filter, new SdkAuthorization(PlatformType::$default, self::SECRET_KEY));
        } catch (CheckoutApiException $e) {
            // The failure itself is checked elsewhere; this test reads the log lines.
        }

        $records = $this->logs->getRecords();
        $this->assertSame("GET payments", $records[0]["message"]);
        $this->assertCount($status === 200 ? 1 : 2, $records);
        foreach ($records as $record) {
            $this->assertStringNotContainsString("zqpay", $record["message"]);
        }
    }

    public static function responseStatuses()
    {
        return ["success" => [200], "failure" => [401]];
    }

    public static function pathsWithAToken()
    {
        $token = self::PAYMENT_TOKEN;
        $paths = [
            "plain" => "tokens/$token/metadata",
            "upper case" => "tokens/" . strtoupper($token) . "/metadata",
            "encoded space before" => "tokens/%20$token",
            "format character before" => "tokens/\u{202E}$token",
            "encoded format character before" => "tokens/%E2%80%AE$token",
            "encoded first letter" => "tokens/%74" . substr($token, 1),
            "double encoded first letter" => "tokens/%2574" . substr($token, 1),
            "prefix" => "tokens/x-$token",
            "backslash" => "tokens\\$token",
            "query" => "tokens?token=$token",
            "full-width prefix" => "tokens/\u{FF54}\u{FF4F}\u{FF4B}_" . substr($token, 4),
        ];
        $cases = [];
        foreach (["get", "post", "put", "patch", "delete", "query", "submitFile", "submitFileFilesApi"] as $entry) {
            foreach ($paths as $name => $path) {
                foreach ([200, 401] as $status) {
                    $cases["$entry, $name, $status"] = [$entry, $path, $status];
                }
            }
        }
        return $cases;
    }

    public static function paymentDataCalls()
    {
        $cases = [];
        foreach (PaymentDataTypes::parameters() as $id => list($method, $parameter)) {
            if (!is_subclass_of(explode("::", $method)[0], "Checkout\\Client")) {
                continue;
            }
            $failures = $method === TokensClient::class . "::requestCardToken"
                ? array_merge([self::REFUSED], array_keys(self::apiFailures()))
                : [self::REFUSED, "status 401", "unreachable"];
            foreach ($failures as $failure) {
                $cases[$id . ", " . $failure] = [$method, $parameter, $failure];
            }
        }
        return $cases;
    }

    /**
     * @param string $failure REFUSED for credentials that refuse inside the call, as the SDK
     *     credentials do, so the client's frames are in the trace; anything else for credentials
     *     that give a secret key
     */
    private function credentialsFor(string $failure)
    {
        $credentials = $this->createMock(SdkCredentialsInterface::class);
        if ($failure === self::REFUSED) {
            $credentials->method("getAuthorization")->willReturnCallback(function ($authorizationType) {
                throw CheckoutAuthorizationException::invalidAuthorization($authorizationType);
            });
        } else {
            $credentials->method("getAuthorization")
                ->willReturn(new SdkAuthorization(PlatformType::$default, self::SECRET_KEY));
        }
        return $credentials;
    }

    /**
     * @param string $class a Client subclass
     * @return object an instance of $class on a sandbox configuration that answers from $queue
     */
    private function client(string $class, $credentials, array $queue)
    {
        $configuration = new CheckoutConfiguration(
            $credentials,
            Environment::sandbox(),
            $this->httpClient($queue),
            $this->logger()
        );
        $apiClient = new ApiClient($configuration);
        $constructorArguments = [];
        foreach ((new ReflectionMethod($class, "__construct"))->getParameters() as $constructorParameter) {
            $isApiClient = $constructorParameter->getType()->getName() === ApiClient::class;
            $constructorArguments[] = $isApiClient ? $apiClient : $configuration;
        }
        return new $class(...$constructorArguments);
    }

    private function callWithPaymentData(string $method, string $parameter, $credentials, array $queue)
    {
        list($class, $name) = explode("::", $method);
        $client = $this->client($class, $credentials, $queue);
        $arguments = [];
        foreach ((new ReflectionMethod($class, $name))->getParameters() as $argument) {
            $type = $argument->getType();
            if ($argument->getName() === $parameter) {
                $arguments[] = PaymentDataTypes::sample($type->getName(), self::PAYMENT_DATA);
            } elseif ($argument->isDefaultValueAvailable()) {
                $arguments[] = $argument->getDefaultValue();
            } elseif ($type !== null && !$type->isBuiltin()) {
                $arguments[] = (new ReflectionClass($type->getName()))->newInstance();
            } else {
                $arguments[] = "id_123";
            }
        }
        $client->$name(...$arguments);
    }











    /**
     * @return ReflectionMethod[] every method declared in lib/
     */
    private function libraryMethods()
    {
        $methods = [];
        foreach (PaymentDataTypes::libraryClasses() as $reflection) {
            foreach ($reflection->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() === $reflection->getName()) {
                    $methods[] = $method;
                }
            }
        }
        $this->assertNotEmpty($methods, "lib/ scan found no methods");
        return $methods;
    }


    public static function apiFailures()
    {
        return [
            "status 401" => [new Response(401, [], "")],
            "status 400 error page" => [self::errorPage(400, "<html>", "</html>")],
            "status 401 setting a cookie" => [
                new Response(401, ["Set-Cookie" => "session=" . self::RESPONSE_COOKIE . "; Secure"], "")
            ],
            "failure with a long message" => [self::failingHandler("plain")],
            "SDK exception type from the HTTP stack" => [self::failingHandler("sdk")],
            "SDK exception factory from the HTTP stack" => [self::failingHandler("sdk factory")],
            "failure whose response cannot be read" => [self::failingHandler("unreadable response")],
            "failure whose body cannot be read" => [self::failingHandler("unreadable body")],
            "failure with a text code" => [self::failingHandler("text code")],
            "failure with an unusual context" => [self::failingHandler("object context")],
            "failure whose context cannot be read" => [self::failingHandler("failing context")],
            "unreachable" => [new ConnectException("Connection refused", new Request("GET", "https://x"))],
            "error in the HTTP client" => [self::errorInTheHttpClient()],
        ];
    }

    /**
     * @return callable a handler that answers with a non-JSON page made of the request headers and
     *     body
     */
    private static function errorPage(int $status, string $before = "", string $after = "")
    {
        return function (RequestInterface $request) use ($status, $before, $after) {
            $page = $before . (string)$request->getBody() . " " . json_encode($request->getHeaders()) . $after;
            return new Response($status, ["Content-Type" => "text/html"], $page);
        };
    }

    /**
     * @return callable a handler that answers with a response whose body fails when read, with a
     *     message made of the request headers and body
     */
    private static function unreadableBody(int $status)
    {
        return function (RequestInterface $request) use ($status) {
            $message = "failed " . json_encode($request->getHeaders()) . " " . (string)$request->getBody();
            $fail = function () use ($message) {
                throw new \RuntimeException($message);
            };
            $body = FnStream::decorate(Utils::streamFor("{}"), [
                "__toString" => $fail, "getContents" => $fail, "read" => $fail,
            ]);
            return new Response($status, ["Content-Type" => "application/json"], $body);
        };
    }

    /**
     * @param string $kind "plain" (a RuntimeException), "sdk" (a CheckoutException subclass), "sdk
     *     factory" (an SDK exception built by an SDK factory method), "unreadable response" or
     *     "unreadable body" (a RequestException whose response or body cannot be read),
     *     "object context" or "failing context" (a failure whose handler context is not an array or
     *     cannot be read)
     * @return callable a handler that fails with a message made of the request headers and body
     */
    private static function failingHandler(string $kind)
    {
        return function (RequestInterface $request) use ($kind) {
            $message = "failed " . json_encode($request->getHeaders()) . " " . (string)$request->getBody();
            switch ($kind) {
                case "sdk":
                    throw new class ($message) extends CheckoutException {
                    };
                case "sdk factory":
                    throw CheckoutAuthorizationException::invalidAuthorization($message);
                case "unreadable response":
                    throw new class ($message, $request) extends RequestException {
                        public function getResponse(): ?ResponseInterface
                        {
                            throw new \RuntimeException("no response");
                        }
                    };
                case "text code":
                    throw new class ($message, $request) extends RequestException {
                        public function __construct($message, RequestInterface $request)
                        {
                            parent::__construct($message, $request);
                            $this->code = ErrorHandlingTest::FAILURE_CODE;
                        }
                    };
                case "unreadable body":
                    throw new RequestException($message, $request, self::unreadableBody(500)($request));
                case "object context":
                    throw new class ($message) extends \RuntimeException {
                        public function getHandlerContext()
                        {
                            return new \stdClass();
                        }
                    };
                case "failing context":
                    throw new class ($message) extends \RuntimeException {
                        public function getHandlerContext()
                        {
                            throw new \LogicException("no context");
                        }
                    };
                default:
                    throw new \RuntimeException($message);
            }
        };
    }

    /**
     * @return callable a handler that raises an Error while the HTTP client frames are on the stack
     */
    private static function errorInTheHttpClient()
    {
        return function () {
            throw new \TypeError("Unsupported operand types");
        };
    }

    private static function caseNames(array $cases)
    {
        $names = [];
        foreach (array_keys($cases) as $name) {
            $names[$name] = [$name];
        }
        return $names;
    }

    /**
     * Reads the value itself, so the arguments of the test methods hold none.
     */
    private static function callSessions($sessions, string $method)
    {
        $secret = self::SESSION_SECRET;
        switch ($method) {
            case "updateSession":
                $sessions->updateSession("sid_123", new BrowserSession(), $secret);
                break;
            case "updateThreeDsMethodCompletionIndicator":
                $sessions->updateThreeDsMethodCompletionIndicator(
                    "sid_123",
                    new ThreeDsMethodCompletionRequest(),
                    $secret
                );
                break;
            default:
                $sessions->$method("sid_123", $secret);
        }
    }

    /**
     * Builds each request with its sensitive fields set, so the arguments of the test methods hold
     * none.
     */
    private static function callWithSensitiveFields(self $test, string $method, array $responses)
    {
        $signature = new WebhookSignature();
        $signature->method = "HMACSHA256";
        $signature->key = self::SIGNING_KEY;
        $action = new WebhookWorkflowActionRequest();
        $action->url = "https://example.com/webhooks";
        $action->headers = ["Authorization" => self::SIGNING_KEY];
        $action->signature = $signature;
        $pair = new SecurityPair();
        $pair->question = "Who?";
        $pair->answer = self::ENROLLMENT_SECRET;
        $webhook = new WebhookRequest();
        $webhook->url = "https://example.com/webhooks";
        $webhook->headers = ["Authorization" => self::SIGNING_KEY];
        switch ($method) {
            case "enrollThreeDS":
                $request = new PasswordThreeDSEnrollmentRequest();
                $request->password = self::ENROLLMENT_SECRET;
                $test->staticKeysApi($responses)->getIssuingClient()->enrollThreeDS("crd_123", $request);
                break;
            case "updateThreeDSEnrollment":
                $request = new UpdateThreeDSEnrollmentRequest();
                $request->password = self::ENROLLMENT_SECRET;
                $request->security_pair = $pair;
                $test->staticKeysApi($responses)->getIssuingClient()->updateThreeDSEnrollment("crd_123", $request);
                break;
            case "createWorkflow":
                $request = new CreateWorkflowRequest();
                $request->actions = [$action];
                $test->staticKeysApi($responses)->getWorkflowsClient()->createWorkflow($request);
                break;
            case "updateWorkflow":
                $request = new UpdateWorkflowRequest();
                $request->actions = [$action];
                $test->staticKeysApi($responses)->getWorkflowsClient()->updateWorkflow("wf_123", $request);
                break;
            case "addWorkflowAction":
                $test->staticKeysApi($responses)->getWorkflowsClient()->addWorkflowAction("wf_123", $action);
                break;
            case "updateWorkflowAction":
                $test->staticKeysApi($responses)->getWorkflowsClient()
                    ->updateWorkflowAction("wf_123", "wfa_123", $action);
                break;
            default:
                $webhooks = $test->previousApi($responses)->getWebhooksClient();
                if ($method === "registerWebhook") {
                    $webhooks->registerWebhook($webhook);
                } else {
                    $webhooks->$method("wh_123", $webhook);
                }
        }
    }

    private static function callForward($forward, string $method)
    {
        switch ($method) {
            case "createSecret":
                $request = new CreateSecretRequest();
                $request->name = "api_key";
                $request->value = self::FORWARD_SECRET;
                $forward->createSecret($request);
                break;
            case "updateSecret":
                $request = new UpdateSecretRequest();
                $request->value = self::FORWARD_SECRET;
                $forward->updateSecret("api_key", $request);
                break;
            default:
                $headers = new Headers();
                $headers->raw = ["Authorization" => self::FORWARD_SECRET];
                $destination = new DestinationRequest();
                $destination->url = "https://example.com/payments";
                $destination->headers = $headers;
                $request = new ForwardRequest();
                $request->destination_request = $destination;
                $forward->forwardAnApiRequest($request);
        }
    }

    /**
     * @param array $responses
     * @param mixed $secretKey
     */
    private function staticKeysApi(array $responses, $secretKey = self::SECRET_KEY)
    {
        return CheckoutSdk::builder()->staticKeys()
            ->useLegacyDomain()
            ->secretKey($secretKey)
            ->environment(Environment::sandbox())
            ->httpClientBuilder($this->httpClient($responses))
            ->logger($this->logger())
            ->build();
    }

    private function previousApi(array $responses)
    {
        return CheckoutSdk::builder()->previous()->staticKeys()
            ->secretKey(self::PREVIOUS_SECRET_KEY)
            ->environment(Environment::sandbox())
            ->httpClientBuilder($this->httpClient($responses))
            ->logger($this->logger())
            ->build();
    }

    private function logger()
    {
        $logger = new Logger("checkout-sdk-test-php");
        $logger->pushHandler($this->logs);
        return $logger;
    }

    private function httpClient(array $queue)
    {
        $builder = $this->createMock(HttpClientBuilderInterface::class);
        $builder->method("getClient")->willReturn(new Client([
            "handler" => HandlerStack::create(new MockHandler($queue)),
            "allow_redirects" => false,
        ]));
        return $builder;
    }

    /**
     * @param int $working calls of getClient() that succeed before it throws
     * @param array $queue responses of the client those calls return
     */
    private function failingHttpClientBuilder(int $working, array $queue = [])
    {
        $client = new Client(["handler" => HandlerStack::create(new MockHandler($queue))]);
        $calls = 0;
        $builder = $this->createMock(HttpClientBuilderInterface::class);
        $builder->method("getClient")->willReturnCallback(function () use ($client, $working, &$calls) {
            if ($calls++ >= $working) {
                // Created inside the SDK call, as a real client builder would.
                throw new \RuntimeException("no client");
            }
            return $client;
        });
        return $builder;
    }

    /**
     * Runs $call, expects it to throw $expected, and checks the error and the log. The message,
     * the previous exceptions, the public properties and the log are checked on every PHP version;
     * the string form and the trace from PHP 8.2.
     */
    private function assertErrorsClean(callable $call, string $expected)
    {
        try {
            $call();
        } catch (Throwable $e) {
            $this->assertInstanceOf($expected, $e, get_class($e) . ": " . $e->getMessage());
            $renderings = [];
            $seen = [];
            for ($current = $e; $current !== null; $current = $current->getPrevious()) {
                $class = get_class($current);
                $renderings[$class . " message"] = $current->getMessage();
                $strings = [];
                $this->collectStrings(get_object_vars($current), $seen, $strings, 0);
                $renderings[$class . " public properties"] = implode("\n", $strings);
                if (PHP_VERSION_ID < 80200) {
                    continue;
                }
                $renderings[$class . " string"] = (string)$current;
                $renderings[$class . " trace as string"] = $current->getTraceAsString();
                $strings = [];
                foreach ($current->getTrace() as $frame) {
                    $frameClass = $frame["class"] ?? "";
                    if (strpos($frameClass, "PHPUnit\\") === 0 || $frameClass === self::class) {
                        continue;
                    }
                    $this->collectStrings($frame["args"] ?? [], $seen, $strings, 0);
                }
                $renderings[$class . " trace arguments"] = implode("\n", $strings);
            }
            foreach ($this->logs->getRecords() as $i => $record) {
                $renderings["log " . $i] = print_r($record, true);
            }
            foreach ($renderings as $where => $text) {
                foreach (self::TAGS as $tag) {
                    $this->assertStringNotContainsString($tag, $text, "credential in " . $where);
                }
            }
            return;
        }
        $this->fail("expected " . $expected);
    }

    /**
     * Collects every string reachable from $value, private and protected properties and message
     * bodies included (what a consumer that dumps frame arguments would print). Test framework
     * objects are skipped.
     */
    private function collectStrings($value, array &$seen, array &$strings, int $depth)
    {
        if ($depth > 10) {
            return;
        }
        if (is_string($value)) {
            $strings[] = $value;
            return;
        }
        if (is_object($value)) {
            if (isset($seen[spl_object_id($value)])
                || preg_match('/^(PHPUnit|Mockery|SebastianBergmann|Monolog|Closure)/', get_class($value)) === 1) {
                return;
            }
            $seen[spl_object_id($value)] = true;
            if ($value instanceof MessageInterface) {
                $strings[] = print_r($value->getHeaders(), true);
                $strings[] = (string)$value->getBody();
            }
            $value = (array)$value;
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $strings[] = (string)$key;
                $this->collectStrings($item, $seen, $strings, $depth + 1);
            }
        }
    }
}
