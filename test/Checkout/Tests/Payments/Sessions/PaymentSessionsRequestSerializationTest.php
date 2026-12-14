<?php

namespace Checkout\Tests\Payments\Sessions;

use Checkout\Common\AccountHolder;
use Checkout\Common\AccountHolderIdentification;
use Checkout\Common\Address;
use Checkout\Common\AmountAllocations;
use Checkout\Common\Commission;
use Checkout\Common\Phone;
use Checkout\JsonSerializer;
use Checkout\Payments\AccommodationAddress;
use Checkout\Payments\AccommodationData;
use Checkout\Payments\AccommodationGuest;
use Checkout\Payments\AccommodationRoom;
use Checkout\Payments\Aggregator;
use Checkout\Payments\AirlineData;
use Checkout\Payments\BillingDescriptor;
use Checkout\Payments\BillingInformation;
use Checkout\Payments\CustomerSummary;
use Checkout\Payments\FlightLegDetails;
use Checkout\Payments\PartnerCustomerRiskData;
use Checkout\Payments\Passenger;
use Checkout\Payments\PassengerAddress;
use Checkout\Payments\PaymentCustomerRequest;
use Checkout\Payments\PaymentPlan;
use Checkout\Payments\PaymentRecipient;
use Checkout\Payments\ProcessingSettings;
use Checkout\Payments\Product;
use Checkout\Payments\Request\CustomerRetry;
use Checkout\Payments\Request\PaymentInstruction;
use Checkout\Payments\RiskRequest;
use Checkout\Payments\Sender\PaymentIndividualSender;
use Checkout\Payments\Sessions\ApplePay;
use Checkout\Payments\Sessions\Card;
use Checkout\Payments\Sessions\GooglePay;
use Checkout\Payments\Sessions\PaymentMethodConfiguration;
use Checkout\Payments\Sessions\PaymentMethodsType;
use Checkout\Payments\Sessions\PaymentSessionsRequest;
use Checkout\Payments\Sessions\StoredCard;
use Checkout\Payments\ShippingDetails;
use Checkout\Payments\Ticket;
use Checkout\Payments\ThreeDsRequest;
use DateTime;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Serialization tests for PaymentSessionsRequest: every property with nested objects populated, the
 * required-only body, and the payment method lists (enabled_payment_methods and disabled_payment_methods)
 * with the PaymentMethodsType values they take. Values are the field examples of the API reference where one
 * exists.
 */
class PaymentSessionsRequestSerializationTest extends TestCase
{
    /**
     * Every value the API accepts for enabled_payment_methods and disabled_payment_methods.
     */
    private static $specValues = array(
        "alipay_cn", "alipay_hk", "alma", "applepay", "bancontact", "benefit", "bizum", "blik", "card",
        "dana", "eps", "gcash", "googlepay", "ideal", "kakaopay", "klarna", "knet", "mbway", "mobilepay",
        "multibanco", "octopus", "p24", "paynow", "paypal", "plaid", "qpay", "sepa", "stcpay", "stored_card",
        "swish", "tabby", "tamara", "tng", "truemoney", "twint", "vipps", "wechatpay",
    );

    /**
     * Values kept outside the published list: remember_me is supported but unlisted, giropay and sofort
     * are deprecated.
     */
    private static $keptValues = array("remember_me", "giropay", "sofort");

    public function testPaymentMethodsTypeCoversEveryAcceptedValue()
    {
        $values = array_values(get_object_vars(new PaymentMethodsType()));

        $expected = array_merge(self::$specValues, self::$keptValues);
        sort($expected);
        sort($values);

        $this->assertSame($expected, $values);
    }

    public function testPaymentMethodsTypeBlikAndSwishValues()
    {
        $types = new PaymentMethodsType();

        $this->assertSame("blik", $types->BLIK);
        $this->assertSame("swish", $types->SWISH);
    }

    public function testSerializesBlikAndSwishInEnabledPaymentMethods()
    {
        $types = new PaymentMethodsType();
        $request = new PaymentSessionsRequest();
        $request->enabled_payment_methods = array($types->BLIK, $types->SWISH, $types->CARD);

        $decoded = json_decode((new JsonSerializer())->serialize($request), true);

        $this->assertSame(array("blik", "swish", "card"), $decoded['enabled_payment_methods']);
        $this->assertArrayNotHasKey('disabled_payment_methods', $decoded);
    }

    public function testSerializesBlikAndSwishInDisabledPaymentMethods()
    {
        $types = new PaymentMethodsType();
        $request = new PaymentSessionsRequest();
        $request->disabled_payment_methods = array($types->BLIK, $types->SWISH);

        $decoded = json_decode((new JsonSerializer())->serialize($request), true);

        $this->assertSame(array("blik", "swish"), $decoded['disabled_payment_methods']);
        $this->assertArrayNotHasKey('enabled_payment_methods', $decoded);
    }

    public function testSerializesEveryAcceptedValueInBothLists()
    {
        $request = new PaymentSessionsRequest();
        $request->enabled_payment_methods = self::$specValues;
        $request->disabled_payment_methods = self::$specValues;

        $decoded = json_decode((new JsonSerializer())->serialize($request), true);

        $this->assertSame(self::$specValues, $decoded['enabled_payment_methods']);
        $this->assertSame(self::$specValues, $decoded['disabled_payment_methods']);
    }

    public function testSerializesEveryPropertyWithLiteralWireKeys()
    {
        $request = self::buildFullRequest();

        $decoded = json_decode((new JsonSerializer())->serialize($request), true);

        $this->assertSame(self::sortKeys(self::expectedFullBody()), self::sortKeys($decoded));
        $this->assertCount(33, $decoded);
        $this->assertArrayHasKey('3ds', $decoded);
        $this->assertArrayNotHasKey('three_ds', $decoded);
    }

    public function testSerializesOnlyRequiredProperties()
    {
        $address = new Address();
        $address->country = "GB";
        $billing = new BillingInformation();
        $billing->address = $address;

        $request = new PaymentSessionsRequest();
        $request->amount = 1000;
        $request->currency = "USD";
        $request->billing = $billing;
        $request->success_url = "https://example.com/payments/success";
        $request->failure_url = "https://example.com/payments/failure";

        $decoded = json_decode((new JsonSerializer())->serialize($request), true);

        $this->assertSame(
            array(
                "amount" => 1000,
                "currency" => "USD",
                "billing" => array("address" => array("country" => "GB")),
                "success_url" => "https://example.com/payments/success",
                "failure_url" => "https://example.com/payments/failure",
            ),
            $decoded
        );
    }

    private static function buildFullRequest()
    {
        $request = new PaymentSessionsRequest();
        $request->amount = 1000;
        $request->currency = "USD";
        $request->payment_type = "Regular";
        $request->billing = self::billing();
        $request->billing_descriptor = self::billingDescriptor();
        $request->reference = "ORD-123A";
        $request->description = "Payment for gold necklace";
        $request->customer = self::customer();
        $request->shipping = self::shipping();
        $request->recipient = self::recipient();
        $request->processing = self::processing();
        $request->processing_channel_id = "pc_ovo75iz4hdyudnx6tu74mum3fq";
        $request->expires_on = new DateTime("2024-01-01T09:15:30", new DateTimeZone("UTC"));
        $request->payment_method_configuration = self::paymentMethodConfiguration();
        $request->enabled_payment_methods = array("card", "applepay", "googlepay");
        $request->disabled_payment_methods = array("eps", "ideal", "knet");
        $request->items = array(self::item());
        $request->amount_allocations = array(self::amountAllocation());
        $request->risk = self::risk();
        $request->customer_retry = self::customerRetry();
        $request->instruction = self::instruction();
        $request->display_name = "Example Store";
        $request->success_url = "https://example.com/payments/success";
        $request->failure_url = "https://example.com/payments/failure";
        $request->metadata = array("coupon_code" => "NY2018");
        $request->locale = "en-GB";
        $request->three_ds = self::threeDs();
        $request->sender = self::sender();
        $request->capture = true;
        $request->capture_on = new DateTime("2024-01-01T09:15:30", new DateTimeZone("UTC"));
        $request->ip_address = "90.197.169.245";
        $request->authorization_type = "Estimated";
        $request->payment_plan = self::paymentPlan();
        return $request;
    }

    private static function address()
    {
        $address = new Address();
        $address->address_line1 = "123 High St.";
        $address->address_line2 = "Flat 456";
        $address->city = "London";
        $address->state = "CA";
        $address->zip = "SW1A 1AA";
        $address->country = "GB";
        return $address;
    }

    private static function phone()
    {
        $phone = new Phone();
        $phone->country_code = "+1";
        $phone->number = "415 555 2671";
        return $phone;
    }

    private static function billing()
    {
        $billing = new BillingInformation();
        $billing->address = self::address();
        $billing->phone = self::phone();
        return $billing;
    }

    private static function billingDescriptor()
    {
        $descriptor = new BillingDescriptor();
        $descriptor->name = "Example Store";
        $descriptor->city = "London";
        $descriptor->reference = "ORD-123A";
        return $descriptor;
    }

    private static function customer()
    {
        $summary = new CustomerSummary();
        $summary->registration_date = new DateTime("2023-05-01", new DateTimeZone("UTC"));
        $summary->first_transaction_date = new DateTime("2023-07-01", new DateTimeZone("UTC"));
        $summary->last_payment_date = new DateTime("2023-08-01", new DateTimeZone("UTC"));
        $summary->total_order_count = 15;
        $summary->last_payment_amount = 500.5;
        $summary->is_premium_customer = true;
        $summary->is_returning_customer = true;
        $summary->lifetime_value = 500.5;

        $customer = new PaymentCustomerRequest();
        $customer->email = "jia.tsang@example.com";
        $customer->name = "Jia Tsang";
        $customer->id = "cus_y3oqhf46pyzuxjbcn2giaqnb44";
        $customer->phone = self::phone();
        $customer->tax_number = "1350693505279";
        $customer->summary = $summary;
        return $customer;
    }

    private static function shipping()
    {
        $shipping = new ShippingDetails();
        $shipping->address = self::address();
        $shipping->phone = self::phone();
        return $shipping;
    }

    private static function recipient()
    {
        $recipient = new PaymentRecipient();
        $recipient->dob = "1985-05-15";
        $recipient->account_number = "5555554444";
        $recipient->address = self::address();
        $recipient->first_name = "Jia";
        $recipient->last_name = "Tsang";
        return $recipient;
    }

    private static function processing()
    {
        $riskData = new PartnerCustomerRiskData();
        $riskData->key = "customer_tier";
        $riskData->value = "gold";

        $ticket = new Ticket();
        $ticket->number = "045-21351455613";
        $ticket->issue_date = new DateTime("2023-05-20", new DateTimeZone("UTC"));
        $ticket->issuing_carrier_code = "AI";
        $ticket->travel_package_indicator = "B";
        $ticket->travel_agency_name = "World Tours";
        $ticket->travel_agency_code = "01";

        $passengerAddress = new PassengerAddress();
        $passengerAddress->country = "US";
        $passenger = new Passenger();
        $passenger->first_name = "John";
        $passenger->last_name = "White";
        $passenger->date_of_birth = new DateTime("1990-05-26", new DateTimeZone("UTC"));
        $passenger->address = $passengerAddress;

        $leg = new FlightLegDetails();
        $leg->flight_number = "101";
        $leg->carrier_code = "BA";
        $leg->class_of_travelling = "J";
        $leg->departure_airport = "LHR";
        $leg->departure_date = new DateTime("2023-06-19", new DateTimeZone("UTC"));
        $leg->departure_time = "15:30";
        $leg->arrival_airport = "LAX";
        $leg->stop_over_code = "x";
        $leg->fare_basis_code = "SPRSVR";

        $airline = new AirlineData();
        $airline->ticket = $ticket;
        $airline->passenger = $passenger;
        $airline->flight_leg_details = array($leg);

        $accommodationAddress = new AccommodationAddress();
        $accommodationAddress->address_line1 = "123 Beach Road";
        $accommodationAddress->zip = "10001";
        $guest = new AccommodationGuest();
        $guest->first_name = "Jane";
        $guest->last_name = "Doe";
        $guest->date_of_birth = new DateTime("1985-07-14", new DateTimeZone("UTC"));
        $room = new AccommodationRoom();
        $room->rate = "70";
        $room->number_of_nights_at_room_rate = "3";

        $accommodation = new AccommodationData();
        $accommodation->name = "The Sea View Hotel";
        $accommodation->booking_reference = "HOTEL123";
        $accommodation->check_in_date = new DateTime("2023-06-20", new DateTimeZone("UTC"));
        $accommodation->check_out_date = new DateTime("2023-06-23", new DateTimeZone("UTC"));
        $accommodation->address = $accommodationAddress;
        $accommodation->state = "FL";
        $accommodation->country = "USA";
        $accommodation->city = "Los Angeles";
        $accommodation->number_of_rooms = 2;
        $accommodation->guests = array($guest);
        $accommodation->room = array($room);

        $aggregator = new Aggregator();
        $aggregator->sub_merchant_id = "9cf70789ba90123";

        $processing = new ProcessingSettings();
        $processing->aft = true;
        $processing->discount_amount = 0;
        $processing->shipping_amount = 300;
        $processing->tax_amount = 3000;
        $processing->invoice_id = "INV-0001";
        $processing->brand_name = "Example Store";
        $processing->locale = "en-US";
        $processing->partner_customer_risk_data = $riskData;
        $processing->custom_payment_method_ids = array("cpm_1");
        $processing->airline_data = array($airline);
        $processing->accommodation_data = array($accommodation);
        $processing->order_id = "123456789";
        $processing->surcharge_amount = 200;
        $processing->duty_amount = 0;
        $processing->shipping_tax_amount = 100;
        $processing->affiliate_id = "AFF1";
        $processing->affiliate_url = "www.mycrypto.com";
        $processing->purchase_country = "GB";
        $processing->merchant_initiated_reason = "Delayed_charge";
        $processing->campaign_id = 12345;
        $processing->original_order_amount = 10;
        $processing->receipt_id = "10";
        $processing->merchant_callback_url = "https://example.com/callback";
        $processing->line_of_business = "Flights";
        $processing->pan_preference = "fpan";
        $processing->provision_network_token = true;
        $processing->reconciliation_id = "4123495123";
        $processing->aggregator = $aggregator;
        return $processing;
    }

    private static function accountHolder()
    {
        $holder = new AccountHolder();
        $holder->type = "individual";
        $holder->first_name = "Jia";
        $holder->middle_name = "Mei";
        $holder->last_name = "Tsang";
        $holder->account_name_inquiry = true;
        return $holder;
    }

    private static function paymentMethodConfiguration()
    {
        $applePay = new ApplePay();
        $applePay->store_payment_details = "enabled";
        $applePay->account_holder = self::accountHolder();

        $card = new Card();
        $card->store_payment_details = "collect_consent";
        $card->account_holder = self::accountHolder();

        $googlePay = new GooglePay();
        $googlePay->store_payment_details = "disabled";
        $googlePay->account_holder = self::accountHolder();

        $storedCard = new StoredCard();
        $storedCard->customer_id = "cus_y3oqhf46pyzuxjbcn2giaqnb44";
        $storedCard->instrument_ids = array("src_wmlfc3zyhqzehihu7giusaaawu");
        $storedCard->default_instrument_id = "src_wmlfc3zyhqzehihu7giusaaawu";

        $configuration = new PaymentMethodConfiguration();
        $configuration->applepay = $applePay;
        $configuration->card = $card;
        $configuration->googlepay = $googlePay;
        $configuration->stored_card = $storedCard;
        return $configuration;
    }

    private static function item()
    {
        $item = new Product();
        $item->reference = "858818ac";
        $item->commodity_code = "71021000";
        $item->unit_of_measure = "each";
        $item->total_amount = 1000;
        $item->tax_amount = 1000;
        $item->discount_amount = 1000;
        $item->url = "https://example.com/products/gold-necklace";
        $item->image_url = "https://example.com/images/gold-necklace.jpg";
        $item->name = "Gold Necklace";
        $item->quantity = 1;
        $item->unit_price = 1000;
        return $item;
    }

    private static function amountAllocation()
    {
        $commission = new Commission();
        $commission->amount = 10;
        $commission->percentage = 12.5;

        $allocation = new AmountAllocations();
        $allocation->id = "ent_w4jelhppmfiufdnatam37wrfc4";
        $allocation->amount = 1;
        $allocation->reference = "ORD-123A";
        $allocation->commission = $commission;
        return $allocation;
    }

    private static function risk()
    {
        $risk = new RiskRequest();
        $risk->enabled = false;
        return $risk;
    }

    private static function customerRetry()
    {
        $retry = new CustomerRetry();
        $retry->max_attempts = 2;
        return $retry;
    }

    private static function instruction()
    {
        $instruction = new PaymentInstruction();
        $instruction->purpose = "donations";
        return $instruction;
    }

    private static function threeDs()
    {
        $threeDs = new ThreeDsRequest();
        $threeDs->enabled = true;
        $threeDs->challenge_indicator = "no_preference";
        return $threeDs;
    }

    private static function sender()
    {
        $identification = new AccountHolderIdentification();
        $identification->type = "driving_licence";
        $identification->number = "1234";
        $identification->issuing_country = "GT";

        $sender = new PaymentIndividualSender();
        $sender->reference = "8285282045818";
        $sender->first_name = "John";
        $sender->last_name = "Jones";
        $sender->dob = "1985-05-15";
        $sender->date_of_birth = "1985-05-15";
        $sender->address = self::address();
        $sender->identification = $identification;
        return $sender;
    }

    private static function paymentPlan()
    {
        $plan = new PaymentPlan();
        $plan->amount_variability = "Variable";
        $plan->days_between_payments = 28;
        $plan->total_number_of_payments = 5;
        $plan->current_payment_number = 3;
        $plan->expiry = "20251031";
        $plan->name = "Subscription 1234";
        $plan->start_date = "20260507";
        $plan->amount = 1234;
        return $plan;
    }

    private static function expectedFullBody()
    {
        $address = array(
            "address_line1" => "123 High St.",
            "address_line2" => "Flat 456",
            "city" => "London",
            "state" => "CA",
            "zip" => "SW1A 1AA",
            "country" => "GB",
        );
        $phone = array("country_code" => "+1", "number" => "415 555 2671");
        $accountHolder = array(
            "type" => "individual",
            "first_name" => "Jia",
            "middle_name" => "Mei",
            "last_name" => "Tsang",
            "account_name_inquiry" => true,
        );

        return array(
            "amount" => 1000,
            "currency" => "USD",
            "payment_type" => "Regular",
            "billing" => array("address" => $address, "phone" => $phone),
            "billing_descriptor" => array("name" => "Example Store", "city" => "London", "reference" => "ORD-123A"),
            "reference" => "ORD-123A",
            "description" => "Payment for gold necklace",
            "customer" => array(
                "id" => "cus_y3oqhf46pyzuxjbcn2giaqnb44",
                "email" => "jia.tsang@example.com",
                "name" => "Jia Tsang",
                "tax_number" => "1350693505279",
                "phone" => $phone,
                "summary" => array(
                    "registration_date" => "2023-05-01",
                    "first_transaction_date" => "2023-07-01",
                    "last_payment_date" => "2023-08-01",
                    "total_order_count" => 15,
                    "last_payment_amount" => 500.5,
                    "is_premium_customer" => true,
                    "is_returning_customer" => true,
                    "lifetime_value" => 500.5,
                ),
            ),
            "shipping" => array("address" => $address, "phone" => $phone),
            "recipient" => array(
                "dob" => "1985-05-15",
                "account_number" => "5555554444",
                "address" => $address,
                "first_name" => "Jia",
                "last_name" => "Tsang",
            ),
            "processing" => array(
                "aft" => true,
                "discount_amount" => 0,
                "shipping_amount" => 300,
                "tax_amount" => 3000,
                "invoice_id" => "INV-0001",
                "brand_name" => "Example Store",
                "locale" => "en-US",
                "partner_customer_risk_data" => array("key" => "customer_tier", "value" => "gold"),
                "custom_payment_method_ids" => array("cpm_1"),
                "airline_data" => array(array(
                    "ticket" => array(
                        "number" => "045-21351455613",
                        "issue_date" => "2023-05-20",
                        "issuing_carrier_code" => "AI",
                        "travel_package_indicator" => "B",
                        "travel_agency_name" => "World Tours",
                        "travel_agency_code" => "01",
                    ),
                    "passenger" => array(
                        "first_name" => "John",
                        "last_name" => "White",
                        "date_of_birth" => "1990-05-26",
                        "address" => array("country" => "US"),
                    ),
                    "flight_leg_details" => array(array(
                        "flight_number" => "101",
                        "carrier_code" => "BA",
                        "class_of_travelling" => "J",
                        "departure_date" => "2023-06-19",
                        "departure_time" => "15:30",
                        "departure_airport" => "LHR",
                        "arrival_airport" => "LAX",
                        "stop_over_code" => "x",
                        "fare_basis_code" => "SPRSVR",
                    )),
                )),
                "accommodation_data" => array(array(
                    "name" => "The Sea View Hotel",
                    "booking_reference" => "HOTEL123",
                    "check_in_date" => "2023-06-20",
                    "check_out_date" => "2023-06-23",
                    "address" => array("address_line1" => "123 Beach Road", "zip" => "10001"),
                    "state" => "FL",
                    "country" => "USA",
                    "city" => "Los Angeles",
                    "number_of_rooms" => 2,
                    "guests" => array(array(
                        "first_name" => "Jane",
                        "last_name" => "Doe",
                        "date_of_birth" => "1985-07-14",
                    )),
                    "room" => array(array("rate" => "70", "number_of_nights_at_room_rate" => "3")),
                )),
                "order_id" => "123456789",
                "surcharge_amount" => 200,
                "duty_amount" => 0,
                "shipping_tax_amount" => 100,
                "purchase_country" => "GB",
                "merchant_initiated_reason" => "Delayed_charge",
                "campaign_id" => 12345,
                "original_order_amount" => 10,
                "receipt_id" => "10",
                "merchant_callback_url" => "https://example.com/callback",
                "line_of_business" => "Flights",
                "pan_preference" => "fpan",
                "provision_network_token" => true,
                "aggregator" => array("sub_merchant_id" => "9cf70789ba90123"),
                "affiliate_id" => "AFF1",
                "affiliate_url" => "www.mycrypto.com",
                "reconciliation_id" => "4123495123",
            ),
            "processing_channel_id" => "pc_ovo75iz4hdyudnx6tu74mum3fq",
            "expires_on" => "2024-01-01T09:15:30+0000",
            "payment_method_configuration" => array(
                "applepay" => array("store_payment_details" => "enabled", "account_holder" => $accountHolder),
                "card" => array("store_payment_details" => "collect_consent", "account_holder" => $accountHolder),
                "googlepay" => array("store_payment_details" => "disabled", "account_holder" => $accountHolder),
                "stored_card" => array(
                    "customer_id" => "cus_y3oqhf46pyzuxjbcn2giaqnb44",
                    "instrument_ids" => array("src_wmlfc3zyhqzehihu7giusaaawu"),
                    "default_instrument_id" => "src_wmlfc3zyhqzehihu7giusaaawu",
                ),
            ),
            "enabled_payment_methods" => array("card", "applepay", "googlepay"),
            "disabled_payment_methods" => array("eps", "ideal", "knet"),
            "items" => array(array(
                "name" => "Gold Necklace",
                "quantity" => 1,
                "unit_price" => 1000,
                "reference" => "858818ac",
                "commodity_code" => "71021000",
                "unit_of_measure" => "each",
                "total_amount" => 1000,
                "tax_amount" => 1000,
                "discount_amount" => 1000,
                "image_url" => "https://example.com/images/gold-necklace.jpg",
                "url" => "https://example.com/products/gold-necklace",
            )),
            "amount_allocations" => array(array(
                "id" => "ent_w4jelhppmfiufdnatam37wrfc4",
                "amount" => 1,
                "reference" => "ORD-123A",
                "commission" => array("amount" => 10, "percentage" => 12.5),
            )),
            "risk" => array("enabled" => false),
            "customer_retry" => array("max_attempts" => 2),
            "instruction" => array("purpose" => "donations"),
            "display_name" => "Example Store",
            "success_url" => "https://example.com/payments/success",
            "failure_url" => "https://example.com/payments/failure",
            "metadata" => array("coupon_code" => "NY2018"),
            "locale" => "en-GB",
            "3ds" => array("enabled" => true, "challenge_indicator" => "no_preference"),
            "sender" => array(
                "type" => "individual",
                "reference" => "8285282045818",
                "first_name" => "John",
                "last_name" => "Jones",
                "dob" => "1985-05-15",
                "address" => $address,
                "identification" => array(
                    "type" => "driving_licence",
                    "number" => "1234",
                    "issuing_country" => "GT",
                ),
                "date_of_birth" => "1985-05-15",
            ),
            "capture" => true,
            "capture_on" => "2024-01-01T09:15:30+0000",
            "ip_address" => "90.197.169.245",
            "authorization_type" => "Estimated",
            "payment_plan" => array(
                "amount_variability" => "Variable",
                "days_between_payments" => 28,
                "total_number_of_payments" => 5,
                "current_payment_number" => 3,
                "expiry" => "20251031",
                "name" => "Subscription 1234",
                "start_date" => "20260507",
                "amount" => 1234,
            ),
        );
    }

    private static function sortKeys($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::sortKeys($item);
        }
        ksort($value);
        return $value;
    }
}
