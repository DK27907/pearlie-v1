<?php

namespace App\Console\Commands;

use App\Models\Hospital;
use App\Services\IntegrationHealthCheck;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('integrations:health {slug}')]
#[Description('Probe configured provider credentials for one hospital')]
class IntegrationsHealth extends Command
{
    public function handle(IntegrationHealthCheck $healthCheck): int
    {
        $hospital = Hospital::withoutGlobalScopes()
            ->where('slug', $this->argument('slug'))
            ->first();

        if ($hospital === null) {
            $this->error('No hospital matched the requested health check.');

            return self::FAILURE;
        }

        $checks = $healthCheck->check($hospital);
        $rows = [];
        $failed = false;
        foreach ($checks as $provider => $result) {
            $failed = $failed || $result['status'] === 'FAIL';
            $rows[] = [$hospital->slug, $provider, $result['status'], $result['detail']];
        }

        $this->table(['Hospital', 'Provider', 'Status', 'Details'], $rows);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
