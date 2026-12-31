<?php

namespace App\Console\Commands;

use App\Models\BiometricServer;
use App\Services\Biometric\BioTimeClient;
use App\Services\Biometric\BioTimeException;
use Illuminate\Console\Command;

class TestBiometricConnection extends Command
{
    protected $signature = 'biometric:test-connection {server? : Biometric server ID; uses the BIOTIME_* env values when omitted}';

    protected $description = 'Check that the BioTime API can be reached and list the fields it returns';

    public function handle(): int
    {
        $id = $this->argument('server');
        $server = $id ? BiometricServer::find($id) : new BiometricServer(config('services.biotime'));

        if (!$server) {
            $this->error("Biometric server {$id} was not found.");

            return self::FAILURE;
        }

        if (!$server->base_url || !$server->username || !$server->password) {
            $this->error('Set BIOTIME_URL, BIOTIME_USERNAME and BIOTIME_PASSWORD first.');

            return self::FAILURE;
        }

        try {
            $result = (new BioTimeClient($server))->testConnection();
        } catch (BioTimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Connected to BioTime.');
        $this->line('Transactions available: ' . ($result['total_transactions'] ?? 'unknown'));

        // Field names only: the values are employees' personal data.
        if ($result['sample']) {
            $this->line('Transaction fields: ' . implode(', ', array_keys($result['sample'])));
        }

        return self::SUCCESS;
    }
}
