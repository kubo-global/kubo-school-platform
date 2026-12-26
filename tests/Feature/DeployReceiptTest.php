<?php

namespace Tests\Feature;

use App\Models\OperationReceipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeployReceiptTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_deploy_leaves_a_receipt_with_its_approval(): void
    {
        \App\Support\Server::fake('rpi-kubo-riverside');

        $this->artisan('kubo:deployed', [
            'from' => 'aaaa111', 'to' => 'bbbb222', '--digest' => str_repeat('d', 64),
            '--by' => 'shane@mac', '--approval' => 'bextrust:ask-3',
        ])->expectsOutputToContain('Receipt 1.')->assertSuccessful();

        $receipt = OperationReceipt::sole();
        $this->assertSame('app.deploy', $receipt->operation);
        $this->assertSame(str_repeat('d', 64), $receipt->digest);
        $this->assertSame(['operation' => 'app.deploy', 'server' => 'rpi-kubo-riverside', 'from' => 'aaaa111', 'to' => 'bbbb222'], $receipt->effect);
        $this->assertSame('shane@mac', $receipt->actor);
        $this->assertSame('bextrust:ask-3', $receipt->approval);

        \App\Support\Server::fake(null);
    }
}
