<?php

namespace Checkout\Tests;

use Checkout\ApiClient;
use Checkout\CheckoutApiException;
use Checkout\CheckoutArgumentException;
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
use Checkout\PlatformType;
use Checkout\SdkAuthorization;
use Checkout\SdkCredentialsInterface;
use Checkout\Sessions\Channel\BrowserSession;
use Checkout\Sessions\ThreeDsMethodCompletionRequest;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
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
 * Errors and log lines of the SDK carry no credential.
 */
class CredentialHandlingTest extends MockeryTestCase
{
    const CLIENT_ID = "ack_zqclientidzqclientidzqcl";
    const CLIENT_SECRET = "zqcsecret-0123456789abcdef";
    const ACCESS_TOKEN = "zqtoken.0123456789abcdef";
    const SECRET_KEY = "sk_sbox_zqskeyzqskeyzqskeyzqskeyzqz";
    const PREVIOUS_SECRET_KEY = "sk_test_zqprev00-0000-0000-0000-000000000000";
    const SESSION_SECRET = "sek_zqsess0123456789abcdef";
    const CARDHOLDER_SECRET = "zqcard-0123456789abcdef";
    const FORWARD_SECRET = "zqfwd-0123456789abcdef";
    const INVALID_DEFAULT_KEY = "sk_sbox_zqbadzqbadzqbadzqbadzqbadzq";
    const INVALID_PREVIOUS_KEY = "sk_test_zqbad000-0000-0000-0000-000000000000";

    /**
     * Every credential above contains one of these within its first 15 characters, the length PHP
     * keeps of a string argument in getTraceAsString().
     */
    const TAGS = ["zqcsecret", "zqtoken", "zqskey", "zqprev", "zqsess", "zqcard", "zqfwd", "zqbad"];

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
    public function oauthTokenFailuresCarryNoCredential($response)
    {
        $builder = CheckoutSdk::builder()->oAuth()
            ->useLegacyDomain()
            ->clientCredentials(self::CLIENT_ID, self::CLIENT_SECRET)
            ->environment(Environment::sandbox())
            ->httpClientBuilder($this->httpClient([$response]))
            ->logger($this->logger());

        $this->assertNoCredential(function () use ($builder) {
            $builder->build();
        }, CheckoutException::class);
    }

    public static function tokenFailures()
    {
        $token = self::ACCESS_TOKEN;
        return [
            "status 401" => [new Response(401, [], '{"error":"invalid_client"}')],
            "unreachable" => [new ConnectException("Connection refused", new Request("POST", "https://x"))],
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
    public function requestFailuresWithOAuthCarryNoCredential($response)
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

        $this->assertNoCredential(function () use ($api) {
            $api->getCustomersClient()->get("cus_123");
        }, CheckoutApiException::class);
    }

    /**
     * @test
     * @dataProvider apiFailures
     */
    public function requestFailuresWithSecretKeyCarryNoCredential($response)
    {
        $api = $this->staticKeysApi([$response]);

        $this->assertNoCredential(function () use ($api) {
            $api->getCustomersClient()->get("cus_123");
        }, CheckoutApiException::class);
    }

    /**
     * @test
     * @dataProvider apiFailures
     */
    public function requestFailuresWithPreviousSecretKeyCarryNoCredential($response)
    {
        $api = CheckoutSdk::builder()->previous()->staticKeys()
            ->secretKey(self::PREVIOUS_SECRET_KEY)
            ->environment(Environment::sandbox())
            ->httpClientBuilder($this->httpClient([$response]))
            ->logger($this->logger())
            ->build();

        $this->assertNoCredential(function () use ($api) {
            $api->getCustomersClient()->get("cus_123");
        }, CheckoutApiException::class);
    }

    /**
     * @test
     * @dataProvider sessionRequestFailures
     */
    public function sessionRequestFailuresCarryNoCredential(string $method, $response)
    {
        $sessions = $this->staticKeysApi([$response])->getSessionsClient();

        $this->assertNoCredential(function () use ($sessions, $method) {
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
     * Each session secret shape ends in an error (refused before sending, or the API answers 401)
     * that carries no part of it.
     *
     * @test
     * @dataProvider sessionSecretShapes
     */
    public function sessionSecretsOfAnyShapeLeaveNoCredentialInErrors(string $case)
    {
        $secret = self::sessionSecrets()[$case];
        $sessions = $this->staticKeysApi([new Response(401, [], "")])->getSessionsClient();

        $this->assertNoCredential(function () use ($sessions, $secret) {
            $sessions->getSessionDetails("sid_123", $secret);
        }, CheckoutApiException::class);
    }

    public static function sessionSecretShapes()
    {
        return self::caseNames(self::sessionSecrets());
    }

    private static function sessionSecrets()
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
    public function cardholderTokenRequestFailuresCarryNoCredential($response)
    {
        $issuing = $this->staticKeysApi([$response])->getIssuingClient();
        $request = new CardholderAccessTokenRequest();
        $request->grant_type = "client_credentials";
        $request->client_id = self::CLIENT_ID;
        $request->client_secret = self::CARDHOLDER_SECRET;
        $request->cardholder_id = "crh_123";

        $this->assertNoCredential(function () use ($issuing, $request) {
            $issuing->requestCardholderAccessToken($request);
        }, CheckoutApiException::class);
    }

    /**
     * @test
     */
    public function cardholderTokenRequestThatCannotBeEncodedCarriesNoCredential()
    {
        $issuing = $this->staticKeysApi([new Response(200, [], "{}")])->getIssuingClient();
        $request = new CardholderAccessTokenRequest();
        $request->client_secret = self::CARDHOLDER_SECRET;
        $request->single_use = new \stdClass();

        $this->assertNoCredential(function () use ($issuing, $request) {
            $issuing->requestCardholderAccessToken($request);
        }, \Error::class);
    }

    /**
     * @test
     * @dataProvider forwardRequestFailures
     */
    public function forwardRequestFailuresCarryNoCredential(string $method, $response)
    {
        $forward = $this->staticKeysApi([$response])->getForwardClient();

        $this->assertNoCredential(function () use ($forward, $method) {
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
    public function forwardRequestThatCannotBeSerializedCarriesNoCredential()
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

        $this->assertNoCredential(function () use ($forward, $request) {
            $forward->createSecret($request);
        }, CheckoutApiException::class);
    }

    /**
     * @test
     * @dataProvider invalidDefaultSecretKeys
     */
    public function invalidSecretKeyErrorsCarryNoCredential(string $case)
    {
        $key = self::invalidKeys(self::INVALID_DEFAULT_KEY, self::INVALID_PREVIOUS_KEY)[$case];
        $builder = CheckoutSdk::builder()->staticKeys()
            ->useLegacyDomain()
            ->secretKey($key)
            ->environment(Environment::sandbox())
            ->logger($this->logger());

        $this->assertNoCredential(function () use ($builder) {
            $builder->build();
        }, CheckoutArgumentException::class);
    }

    /**
     * @test
     * @dataProvider invalidPreviousSecretKeys
     */
    public function invalidPreviousSecretKeyErrorsCarryNoCredential(string $case)
    {
        $key = self::invalidKeys(self::INVALID_PREVIOUS_KEY, self::INVALID_DEFAULT_KEY)[$case];
        $builder = CheckoutSdk::builder()->previous()->staticKeys()
            ->secretKey($key)
            ->environment(Environment::sandbox())
            ->logger($this->logger());

        $this->assertNoCredential(function () use ($builder) {
            $builder->build();
        }, CheckoutArgumentException::class);
    }

    public static function invalidDefaultSecretKeys()
    {
        return self::caseNames(self::invalidKeys(self::INVALID_DEFAULT_KEY, self::INVALID_PREVIOUS_KEY));
    }

    public static function invalidPreviousSecretKeys()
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
            "NUL" => $key . "\0",
            "other platform" => $otherPlatform,
            "one character too long" => $key . "a",
            "array" => [$key],
        ];
    }

    /**
     * @test
     */
    public function secretKeyRefusedWhenTheRequestIsBuiltLeavesNoCredentialInErrors()
    {
        $api = $this->staticKeysApi([new Response(200, [], "{}")], self::SECRET_KEY . "\n");

        $this->assertNoCredential(function () use ($api) {
            $api->getCustomersClient()->get("cus_123");
        }, CheckoutApiException::class);
    }

    /**
     * @test
     */
    public function stringableSecretKeyLeavesNoCredentialInErrors()
    {
        $key = new class {
            public function __toString()
            {
                return CredentialHandlingTest::SECRET_KEY . "\n";
            }
        };
        $api = $this->staticKeysApi([new Response(200, [], "{}")], $key);

        $this->assertNoCredential(function () use ($api) {
            $api->getCustomersClient()->get("cus_123");
        }, CheckoutApiException::class);
    }

    /**
     * The header is built from the same text that was checked.
     *
     * @test
     */
    public function headerIsBuiltFromTheCheckedCredentialText()
    {
        $key = new class {
            private $reads = 0;

            public function __toString()
            {
                return CredentialHandlingTest::SECRET_KEY . ($this->reads++ < 2 ? "" : "\r\nX: y");
            }
        };
        $api = $this->staticKeysApi([new Response(401, [], "")], $key);

        $this->assertNoCredential(function () use ($api) {
            $api->getCustomersClient()->get("cus_123");
        }, CheckoutApiException::class);
    }

    /**
     * @test
     * @dataProvider credentialValuesThatCannotBeSent
     */
    public function credentialValuesThatCannotBeSentLeaveNoCredentialInErrors(string $platform, string $case)
    {
        $configuration = new CheckoutConfiguration(
            $this->createMock(SdkCredentialsInterface::class),
            Environment::sandbox(),
            $this->httpClient([new Response(200, [], "{}")]),
            $this->logger()
        );
        $apiClient = new ApiClient($configuration);

        $this->assertNoCredential(function () use ($apiClient, $platform, $case) {
            $apiClient->get(
                "/customers/cus_123",
                new SdkAuthorization(
                    PlatformType::$$platform,
                    CredentialHandlingTest::credentialValues()[$case]
                )
            );
        }, CheckoutApiException::class);
    }

    public static function credentialValuesThatCannotBeSent()
    {
        $cases = [];
        foreach (["default", "default_oauth", "previous", "custom"] as $platform) {
            foreach (array_keys(self::credentialValues()) as $name) {
                $cases[$platform . ", " . $name] = [$platform, $name];
            }
        }
        return $cases;
    }

    public static function credentialValues()
    {
        return [
            "array with a line break" => [self::SESSION_SECRET . "\r\nX: y"],
            "array of two" => [self::SESSION_SECRET, self::SESSION_SECRET . "\n"],
            "object" => (object)["secret" => self::SESSION_SECRET],
        ];
    }

    /**
     * @test
     */
    public function buildFailureCarriesNoCredential()
    {
        $sdk = CheckoutSdk::builder()->staticKeys()
            ->useLegacyDomain()
            ->secretKey(self::SECRET_KEY)
            ->environment(Environment::sandbox())
            ->httpClientBuilder($this->failingHttpClientBuilder(0))
            ->logger($this->logger());

        $this->assertNoCredential(function () use ($sdk) {
            $sdk->build();
        }, \RuntimeException::class);
    }

    /**
     * @test
     */
    public function previousBuildFailureCarriesNoCredential()
    {
        $sdk = CheckoutSdk::builder()->previous()->staticKeys()
            ->secretKey(self::PREVIOUS_SECRET_KEY)
            ->environment(Environment::sandbox())
            ->httpClientBuilder($this->failingHttpClientBuilder(0))
            ->logger($this->logger());

        $this->assertNoCredential(function () use ($sdk) {
            $sdk->build();
        }, \RuntimeException::class);
    }

    /**
     * @test
     */
    public function oauthBuildFailureAfterTheTokenCarriesNoCredential()
    {
        $sdk = CheckoutSdk::builder()->oAuth()
            ->useLegacyDomain()
            ->clientCredentials(self::CLIENT_ID, self::CLIENT_SECRET)
            ->environment(Environment::sandbox())
            ->httpClientBuilder($this->failingHttpClientBuilder(1, [
                new Response(200, [], '{"access_token":"' . self::ACCESS_TOKEN . '","expires_in":3600}')
            ]))
            ->logger($this->logger());

        $this->assertNoCredential(function () use ($sdk) {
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
            $this->assertSame("GuzzleHttp\\Exception\\ConnectException: Connection refused", $e->getMessage());
        }
    }

    /**
     * Every SDK parameter that receives a credential, or an object that carries one, is marked
     * SensitiveParameter. Reads the attribute by name, so it runs on every supported PHP version.
     *
     * @test
     */
    public function everyCredentialParameterIsMarkedSensitive()
    {
        $carrierTypes = [
            "Checkout\\SdkAuthorization",
            "Checkout\\SdkCredentialsInterface",
            "Checkout\\OAuthAccessToken",
            "Checkout\\Issuing\\CardholderAccessTokens\\CardholderAccessTokenRequest",
            "GuzzleHttp\\Exception\\RequestException",
            "Checkout\\Forward\\Requests\\CreateSecretRequest",
            "Checkout\\Forward\\Requests\\UpdateSecretRequest",
            "Checkout\\Forward\\Requests\\ForwardRequest",
        ];
        // Objects that reach the credentials, in the methods where building the HTTP client can throw.
        $configurationTypes = ["Checkout\\CheckoutConfiguration", "Checkout\\HttpClientBuilderInterface"];
        // Parameters whose name does not say what they carry.
        $byPosition = [
            "Checkout\\AbstractStaticKeysCheckoutSdkBuilder::validateSecretKey" => ["key"],
            "Checkout\\AbstractStaticKeysCheckoutSdkBuilder::validKey" => ["key"],
            "Checkout\\SdkAuthorization::__construct" => ["credential"],
            "Checkout\\SdkAuthorization::asText" => ["value"],
            "Checkout\\ApiClient::post" => ["requestBody"],
            "Checkout\\ApiClient::put" => ["requestBody"],
            "Checkout\\ApiClient::patch" => ["requestBody"],
            "Checkout\\ApiClient::invoke" => ["requestBody"],
            "Checkout\\ApiClient::isFormUrlEncodedContent" => ["requestBody"],
            "Checkout\\ApiClient::isMultipartFormData" => ["requestBody"],
            "Checkout\\Client::createFormUrlEncodedContent" => ["request"],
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
        ];

        $unmarked = [];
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
                $required = $this->carriesCredentialByName($parameter)
                    || $this->hasType($parameter, $carrierTypes)
                    || ($httpClientBuilt && $this->hasType($parameter, $configurationTypes))
                    || in_array($parameter->getName(), $byPosition[$id] ?? [], true)
                    || in_array($parameter->getName(), $named[$id] ?? [], true);
                if (!$required) {
                    continue;
                }
                $checked[$id . " $" . $parameter->getName()] = true;
                if (empty($parameter->getAttributes("SensitiveParameter"))) {
                    $unmarked[] = $id . " $" . $parameter->getName();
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
        $this->assertSame([], $unmarked, "credential parameters without #[\\SensitiveParameter]");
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
        $type = $parameter->getType();
        if ($type === null || !method_exists($type, "getName")) {
            return false;
        }
        foreach ($types as $carrier) {
            if ($type->getName() === $carrier || is_subclass_of($type->getName(), $carrier)) {
                return true;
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
     * @return ReflectionMethod[] every method declared in lib/
     */
    private function libraryMethods()
    {
        $root = realpath(__DIR__ . "/../../../lib");
        $methods = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($files as $file) {
            if ($file->getExtension() !== "php") {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            if (!preg_match('/^namespace\s+([^;]+);/m', $source, $namespace)
                || !preg_match(
                    '/^(?:(?:abstract|final|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)/m',
                    $source,
                    $class
                )) {
                continue;
            }
            $reflection = new ReflectionClass($namespace[1] . "\\" . $class[1]);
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
            "unreachable" => [new ConnectException("Connection refused", new Request("GET", "https://x"))],
            "error in the HTTP client" => [self::errorInTheHttpClient()],
        ];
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
     * Reads the secret itself, so the arguments of the test frames hold no credential.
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
     * the string form and the trace from PHP 8.2, where SensitiveParameter applies.
     */
    private function assertNoCredential(callable $call, string $expected)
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
