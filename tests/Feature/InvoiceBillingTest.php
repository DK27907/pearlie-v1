<?php

namespace Tests\Feature;

use App\Mail\SubscriptionInvoiceMail;
use App\Models\Hospital;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class InvoiceBillingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_super_admin_can_generate_invoice_and_email_a_signed_payment_details_link(): void
    {
        Mail::fake();
        $hospital = Hospital::factory()->create([
            'slug' => 'invoice-mail-hospital',
            'subscription_status' => 'active',
        ]);
        $facilityAdmin = User::factory()->for($hospital)->create([
            'email' => 'facility-admin@example.test',
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        $superAdmin = User::factory()->create([
            'is_admin' => true,
            'is_super_admin' => true,
            'role' => 'super_admin',
        ]);

        $response = $this->actingAs($superAdmin)->post(
            route('superadmin.hospitals.invoices.store', $hospital),
            [
                'description' => 'Annual subscription',
                'amount' => '12500.00',
                'due_date' => today()->addDays(14)->toDateString(),
            ],
        );

        $response->assertRedirect(route('superadmin.hospitals.show', $hospital))
            ->assertSessionHas('status');
        $invoice = $hospital->invoices()->firstOrFail();
        $this->assertSame('12500.00', $invoice->amount);
        $this->assertSame([
            ['description' => 'Annual subscription', 'amount' => '12500.00'],
        ], $invoice->line_items);
        $this->assertSame(Invoice::STATUS_UNPAID, $invoice->status);

        $sentMail = null;
        Mail::assertSent(SubscriptionInvoiceMail::class, function (SubscriptionInvoiceMail $mail) use (&$sentMail, $invoice): bool {
            $sentMail = $mail;

            return $mail->invoice->is($invoice);
        });
        $this->assertSame('facility-admin@example.test', $sentMail->to[0]['address']);

        $paymentUrl = $sentMail->content()->with['paymentUrl'];
        $this->get($paymentUrl)
            ->assertOk()
            ->assertSee($invoice->invoice_number)
            ->assertSee('Annual subscription')
            ->assertSee('KES 12,500.00');
        $this->get($paymentUrl.'&tamper=1')->assertForbidden();
    }

    public function test_facility_admin_only_sees_and_prints_invoices_for_their_hospital(): void
    {
        $hospital = Hospital::factory()->create([
            'subscription_status' => 'active',
        ]);
        $otherHospital = Hospital::factory()->create([
            'subscription_status' => 'active',
        ]);
        $admin = User::factory()->for($hospital)->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        $invoice = Invoice::factory()->for($hospital)->create([
            'invoice_number' => 'INV-OWNED-0001',
        ]);
        $otherInvoice = Invoice::factory()->for($otherHospital)->create([
            'invoice_number' => 'INV-OTHER-0001',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.billing.index'))
            ->assertOk()
            ->assertSee($invoice->invoice_number)
            ->assertDontSee($otherInvoice->invoice_number);
        $this->get(route('admin.billing.invoices.print', $invoice))
            ->assertOk()
            ->assertSee($invoice->invoice_number);
        $this->get(route('admin.billing.invoices.print', $otherInvoice))
            ->assertNotFound();
    }

    public function test_only_super_admin_can_change_invoice_status(): void
    {
        $hospital = Hospital::factory()->create([
            'subscription_status' => 'active',
        ]);
        $invoice = Invoice::factory()->for($hospital)->create();
        $admin = User::factory()->for($hospital)->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        $superAdmin = User::factory()->create([
            'is_admin' => true,
            'is_super_admin' => true,
            'role' => 'super_admin',
        ]);

        $this->actingAs($admin)->patch(route('superadmin.invoices.status.update', $invoice), [
            'status' => Invoice::STATUS_PAID,
        ])->assertForbidden();
        $this->assertSame(Invoice::STATUS_UNPAID, $invoice->refresh()->status);

        $this->actingAs($superAdmin)->patch(route('superadmin.invoices.status.update', $invoice), [
            'status' => Invoice::STATUS_PAID,
        ])->assertRedirect(route('superadmin.hospitals.show', $hospital));
        $this->assertSame(Invoice::STATUS_PAID, $invoice->refresh()->status);
    }

    public function test_invalid_invoice_amount_does_not_create_or_email_an_invoice(): void
    {
        Mail::fake();
        $hospital = Hospital::factory()->create();
        User::factory()->for($hospital)->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        $superAdmin = User::factory()->create([
            'is_admin' => true,
            'is_super_admin' => true,
            'role' => 'super_admin',
        ]);

        $this->actingAs($superAdmin)->post(route('superadmin.hospitals.invoices.store', $hospital), [
            'description' => 'Invalid invoice',
            'amount' => '-1',
            'due_date' => today()->addDay()->toDateString(),
        ])->assertSessionHasErrors('amount');

        $this->assertDatabaseCount('invoices', 0);
        Mail::assertNothingOutgoing();
    }
}
