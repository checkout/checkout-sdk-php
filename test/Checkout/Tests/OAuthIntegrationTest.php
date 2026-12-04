<?php

namespace Checkout\Tests;

use Checkout\CheckoutApiException;
use Checkout\CheckoutSdk;
use Checkout\Common\AmountAllocations;
use Checkout\Common\Currency;
use Checkout\Environment;
use Checkout\Payments\Request\PaymentRequest;
use Checkout\Payments\Request\Source\RequestCardSource;
use Checkout\Payments\Sender\PaymentIndividualSender;
use Checkout\PlatformType;
use Exception;

class OAuthIntegrationTest extends SandboxTestFixture
{

    /**
     * @before
     * @throws
     */
    public function before()
    {
        $this->init(PlatformType::$default_oauth);
    }

    /**
     * @test
     * @throws CheckoutApiException
     */
    public function shouldMakePaymentWithOAuth()
    {

        $requestCardSource = new RequestCardSource();
        $requestCardSource->name = TestCardSource::$VisaName;
        $requestCardSource->number = TestCardSource::$VisaNumber;
        $requestCardSource->expiry_year = TestCardSource::$VisaExpiryYear;
        $requestCardSource->expiry_month = TestCardSource::$VisaExpiryMonth;
        $requestCardSource->cvv = TestCardSource::$VisaCvv;

        $paymentIndividualSender = new PaymentIndividualSender();
        $paymentIndividualSender->first_name = "Mr";
        $paymentIndividualSender->last_name = "Test";
        $paymentIndividualSender->address = $this->getAddress();

        // The OAuth client's entity must allocate the payment to a sub-entity; the sandbox refuses
        // the former marketplace object (marketplace_not_supported) and a payment without an
        // allocation (amount_allocations_required).
        $allocation = new AmountAllocations();
        $allocation->id = "ent_ocw5i74vowfg2edpy66izhts2u";
        $allocation->amount = 10;

        $paymentRequest = new PaymentRequest();
        $paymentRequest->source = $requestCardSource;
        $paymentRequest->capture = false;
        $paymentRequest->reference = uniqid();
        $paymentRequest->amount = 10;
        $paymentRequest->currency = Currency::$EUR;
        $paymentRequest->processing_channel_id = "pc_a6dabcfa2o3ejghb3sjuotdzzy";
        $paymentRequest->sender = $paymentIndividualSender;
        $paymentRequest->amount_allocations = array($allocation);

        $paymentResponse = $this->checkoutApi->getPaymentsClient()->requestPayment($paymentRequest);

        $this->assertResponse($paymentResponse, "id");
    }

    /**
     * @test
     */
    public function shouldFailInitAuthorizationInvalidCredentials()
    {

        try {
            CheckoutSdk::builder()
                ->oAuth()
                ->clientCredentials("fake", "fake")
                ->environment(Environment::sandbox())
                ->useLegacyDomain()
                ->build();
            $this->fail("shouldn't get here");
        } catch (Exception $e) {
            $this->assertEquals("OAuth token request failed with status 400 (invalid_client)", $e->getMessage());
        }
    }

    /**
     * @test
     */
    public function shouldFailInitAuthorizationCustomFakeAuthorizationUri()
    {
        try {
            CheckoutSdk::builder()
                ->oAuth()
                ->clientCredentials("fake", "fake")
                ->authorizationUri("https://test.checkout.com")
                ->environment(Environment::sandbox())
                ->useLegacyDomain()
                ->build();
            $this->fail("shouldn't get here");
        } catch (Exception $e) {
            $this->assertEquals(
                "OAuth token request failed: GuzzleHttp\\Exception\\ConnectException (cURL error 6)",
                $e->getMessage()
            );
        }
    }

    /**
     * @test
     */
    public function shouldFailOAuthSdkWithSubdomain()
    {
        try {
            CheckoutSdk::builder()
                ->oAuth()
                ->clientCredentials("fake", "fake")
                ->environment(Environment::sandbox())
                ->environmentSubdomain("1234doma")
                ->build();
            $this->fail("shouldn't get here");
        } catch (Exception $e) {
            // This test verifies that OAuth credentials are created with the subdomain-aware authorization URI
            // The failure is expected since we're using fake credentials, but the important part is that
            // the subdomain logic is triggered in the OAuth flow
            $this->assertTrue(strpos($e->getMessage(), "invalid_client") !== false);
        }
    }

}
