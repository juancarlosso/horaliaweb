<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Services\StripeCardService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StripeMembershipDeclineTest extends TestCase
{
    public function test_specific_decline_code_is_preserved_for_payment_history(): void
    {
        config(['services.stripe.key' => 'test-key']);
        Http::fake([
            '*/payment_methods/*' => Http::response([
                'customer' => 'cus_test',
                'card' => ['brand' => 'visa', 'last4' => '7077'],
            ]),
            '*/payment_intents' => Http::response([
                'error' => [
                    'code' => 'card_declined',
                    'decline_code' => 'insufficient_funds',
                    'message' => 'Your card has insufficient funds.',
                    'payment_intent' => ['id' => 'pi_test', 'status' => 'requires_payment_method'],
                ],
            ], 402),
        ]);

        $company = new Empresa();
        $company->id = 30;
        $company->stripe_customer_id = 'cus_test';
        $result = app(StripeCardService::class)->chargeMembership($company, 'pm_test', '150.00', 'test-key', true);

        $this->assertSame('failed', $result['outcome']);
        $this->assertSame('insufficient_funds', $result['code']);
        $this->assertSame('pi_test', $result['transaction_id']);
    }

    public function test_general_error_code_is_preserved_when_no_decline_code_is_available(): void
    {
        config(['services.stripe.key' => 'test-key']);
        Http::fake([
            '*/payment_methods/*' => Http::response(['customer' => 'cus_test']),
            '*/payment_intents' => Http::response(['error' => ['code' => 'card_declined']], 402),
        ]);

        $company = new Empresa();
        $company->stripe_customer_id = 'cus_test';
        $result = app(StripeCardService::class)->chargeMembership($company, 'pm_test', '150.00', 'test-key', true);

        $this->assertSame('card_declined', $result['code']);
    }
}
