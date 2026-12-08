<?php

namespace App\Console\Commands;

use App\Services\PlatformFeeService;
use Illuminate\Console\Command;

/**
 * Every 10 minutes: records platform fee payments QPay has confirmed but the platform never heard
 * about (the payer's session expired and the webhook did not arrive).
 */
class ReconcileFeePayments extends Command
{
    protected $signature = 'fees:reconcile';

    protected $description = 'Check open QPay platform fee payments with QPay and record the completed ones';

    public function handle(PlatformFeeService $fees): int
    {
        $this->info('Payments recorded: '.$fees->reconcileOpenGatewayPayments().'.');

        return 0;
    }
}
