<?php

namespace App\Providers;

use App\Domain\Receipts\ClaudeReceiptReader;
use App\Domain\Receipts\FakeReceiptReader;
use App\Domain\Receipts\ReceiptReader;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Lector del valor de los comprobantes de pago de suscripción.
        $this->app->bind(ReceiptReader::class, function () {
            $config = config('vendora.subscriptions');
            return $config['receipt_reader'] === 'fake'
                ? new FakeReceiptReader()
                : new ClaudeReceiptReader((string) $config['anthropic_api_key'], (string) $config['anthropic_model']);
        });
    }

    public function boot(): void
    {
        //
    }
}
