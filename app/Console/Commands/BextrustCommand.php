<?php

namespace App\Console\Commands;

use App\Bextrust\Problem;
use App\Bextrust\Protocol;
use App\Bextrust\System;
use Illuminate\Console\Command;
use JsonException;

/**
 * KUBO's command line binding of the Bextrust Action Protocol (bextrust/0): the call as the
 * argument, the request as JSON on standard input, the answer as JSON on standard output.
 *
 *   php artisan bextrust describe
 *   php artisan bextrust preview < request.json
 *   php artisan bextrust apply   < request.json
 *   php artisan bextrust state
 *
 * Checked with `bextrust protocol verify -- php artisan bextrust` (add --writes on a test
 * instance only: it applies every example).
 */
class BextrustCommand extends Command
{
    protected $signature = 'bextrust {call : describe, preview, apply or state}';

    protected $description = 'Speak the Bextrust Action Protocol: describe, preview, apply or state, JSON in and out.';

    public function handle(System $system): int
    {
        try {
            $answer = match ($this->argument('call')) {
                'describe' => $system->describe(),
                'state' => $system->state(),
                'preview' => $system->preview($this->request()),
                'apply' => $system->apply($this->request()),
                default => throw new Problem('invalid-input', 'No such call', 'The calls are describe, preview, apply and state.'),
            };
            $this->output->writeln(Protocol::encode($answer), \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        } catch (Problem $p) {
            $this->output->writeln(Protocol::encode($p->toArray()), \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);

            return $p->exitCode();
        }
    }

    private function request(): mixed
    {
        try {
            return Protocol::decode((string) file_get_contents('php://stdin'));
        } catch (JsonException) {
            throw new Problem('invalid-input', 'Not JSON', 'The request on standard input is one JSON object.');
        }
    }
}
