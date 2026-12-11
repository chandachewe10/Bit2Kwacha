<?php

namespace Tests\Unit;

use App\Support\LightningInvoice;
use PHPUnit\Framework\TestCase;

class LightningInvoiceTest extends TestCase
{
    public function test_decodes_bolt11_amount_multipliers_to_sats(): void
    {
        $pad = str_repeat('a', 60);

        $this->assertSame(4348, LightningInvoice::amountSats('lnbc43480n1' . $pad));
        $this->assertSame(43, LightningInvoice::amountSats('lnbc430n1' . $pad));
        $this->assertSame(2500, LightningInvoice::amountSats('lnbc25u1' . $pad));
        $this->assertSame(100000, LightningInvoice::amountSats('lnbc1m1' . $pad));
        $this->assertSame(100000000, LightningInvoice::amountSats('lnbc11' . $pad)); // 1 BTC
        $this->assertSame(1, LightningInvoice::amountSats('lnbc10n1' . $pad));
        $this->assertSame(1, LightningInvoice::amountSats('lnbc10000p1' . $pad));
    }

    public function test_rejects_amountless_and_non_whole_sat_amounts(): void
    {
        $pad = str_repeat('a', 60);

        $this->assertNull(LightningInvoice::amountSats('lnbc1' . $pad));
        $this->assertNull(LightningInvoice::amountSats('lnbc5n1' . $pad)); // 0.5 sat
        $this->assertNull(LightningInvoice::amountSats('lnbc15p1' . $pad)); // not multiple of 10 picos
        $this->assertNull(LightningInvoice::amountSats('not-an-invoice'));
    }

    public function test_assert_exact_sats_requires_perfect_match(): void
    {
        $invoice = 'lnbc43480n1' . str_repeat('b', 60);

        $ok = LightningInvoice::assertExactSats($invoice, 4348);
        $this->assertTrue($ok['ok']);
        $this->assertSame(4348, $ok['invoice_sats']);

        $mismatch = LightningInvoice::assertExactSats($invoice, 43);
        $this->assertFalse($mismatch['ok']);
        $this->assertSame(4348, $mismatch['invoice_sats']);
        $this->assertSame('Paste the exact Lightning invoice of 43 sats.', $mismatch['message']);

        $amountless = LightningInvoice::assertExactSats('lnbc1' . str_repeat('c', 60), 43);
        $this->assertFalse($amountless['ok']);
        $this->assertStringContainsString('Amountless invoices are not accepted', $amountless['message']);
    }
}
