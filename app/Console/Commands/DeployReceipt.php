<?php

namespace App\Console\Commands;

use App\Models\OperationReceipt;
use App\Support\Server;
use Illuminate\Console\Command;

/**
 * The receipt of a deploy. `kubo deploy` previews it (from, to, this server,
 * with a digest), someone says yes, deploy.sh puts exactly that commit live,
 * and this records it: who, and the approval it carried out.
 */
class DeployReceipt extends Command
{
    public const OPERATION = 'app.deploy';

    protected $signature = 'kubo:deployed
        {from : The commit before}
        {to : The commit now live}
        {--digest= : The digest of the deploy preview}
        {--by= : Who deployed, kept on the receipt}
        {--approval= : The approval this deploy carried out (e.g. a Bextrust ask), kept on the receipt}';

    protected $description = 'Leave a receipt for a deploy (called by kubo deploy after deploy.sh).';

    public function handle(): int
    {
        $receipt = OperationReceipt::create([
            'operation' => self::OPERATION,
            'digest' => (string) ($this->option('digest') ?: hash('sha256', $this->argument('from').' '.$this->argument('to'))),
            'effect' => [
                'operation' => self::OPERATION,
                'server' => Server::name(),
                'from' => $this->argument('from'),
                'to' => $this->argument('to'),
            ],
            'actor' => $this->option('by') ?: null,
            'approval' => $this->option('approval') ?: null,
        ]);
        $this->line("Receipt {$receipt->id}.");

        return self::SUCCESS;
    }
}
