<?php

namespace App\Console\Commands;

use App\Models\Hospital;
use App\Services\IntegrationCredentialAudit;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('integrations:audit {slug?}')]
#[Description('Audit tenant integration credential sources and formats')]
class AuditIntegrations extends Command
{
    public function handle(IntegrationCredentialAudit $audit): int
    {
        $query = Hospital::withoutGlobalScopes()->orderBy('slug');
        if ($this->argument('slug')) {
            $query->where('slug', $this->argument('slug'));
        }

        $hospitals = $query->get();
        if ($hospitals->isEmpty()) {
            $this->error('No hospital matched the requested audit scope.');

            return self::FAILURE;
        }

        $rows = [];
        $failed = false;
        foreach ($hospitals as $hospital) {
            foreach ($audit->reportFor($hospital) as $provider => $result) {
                $failed = $failed
                    || $result['unreadable']
                    || ! $result['valid']
                    || $result['sources_agree'] === false;

                $rows[] = [
                    $hospital->slug,
                    $provider,
                    $result['integration_present'] ? 'POPULATED' : 'EMPTY',
                    $result['legacy_present'] ? 'POPULATED' : 'EMPTY',
                    $result['sources_agree'] === null
                        ? 'N/A'
                        : ($result['sources_agree'] ? 'YES' : 'NO'),
                    $result['valid'] ? 'YES' : 'NO',
                    $result['errors'] === [] ? 'N/A' : implode(', ', $result['errors']),
                ];
            }
        }

        $this->table([
            'Hospital',
            'Provider',
            'Integration source',
            'Legacy source',
            'Sources agree',
            'Values valid',
            'Issues',
        ], $rows);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
