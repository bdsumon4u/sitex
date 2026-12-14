<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\HostingProvider;
use App\Enums\SiteStatus;
use App\Models\Hosting;
use App\Models\Site;
use App\Services\Cloudflare\CloudflareDnsService;
use App\Services\HostingProviders\HostingProviderResolver;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Spatie\Ssh\Ssh;

class MigrateSite implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public function __construct(
        private Site $site,
        private Hosting $targetHosting,
    ) {}

    public function handle(): void
    {
        $sourceHosting = $this->site->hosting;

        if ($sourceHosting->id === $this->targetHosting->id) {
            Log::info('Migration skipped — site is already on target hosting server', [
                'site_id' => $this->site->id,
                'hosting_id' => $this->targetHosting->id,
            ]);

            $this->site->update(['status' => SiteStatus::SITE_ACTIVE]);

            return;
        }

        Log::info('Starting migration for site '.$this->site->domain, [
            'site_id' => $this->site->id,
            'source_hosting_id' => $sourceHosting->id,
            'target_hosting_id' => $this->targetHosting->id,
        ]);

        $this->site->update(['status' => SiteStatus::MIGRATING]);

        $siteOnTarget = $this->site->replicate();
        $siteOnTarget->id = $this->site->id;
        $siteOnTarget->hosting_id = $this->targetHosting->id;
        $siteOnTarget->setRelation('hosting', $this->targetHosting);

        if ($this->targetHosting->provider() === HostingProvider::CloudPanel) {
            $siteOnTarget->directory = $this->site->domain;
        }

        try {
            $this->targetHosting->copySshKey();
            $resolver = app(HostingProviderResolver::class);
            $resolver->resolve($this->targetHosting)->createNewDomain($siteOnTarget);
            $resolver->resolve($this->targetHosting)->createOrUpdateDatabaseAndUser($siteOnTarget);
        } catch (\Throwable $e) {
            $this->site->update(['status' => SiteStatus::MIGRATE_FAILED]);
            Log::error('Failed to provision on target server — old site is untouched', [
                'site_id' => $this->site->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        $sourceHosting->copySshKey();

        $keyPath = Hosting::sshPrivateKeyPath() ?? Storage::disk('local')->path('HOTASH');
        $keyName = basename($keyPath);
        $keyContent = file_exists($keyPath) ? (string) file_get_contents($keyPath) : '';
        $base64Key = base64_encode($keyContent);

        $sourceUsername = $this->site->username;
        $sourceIp = $sourceHosting->connectionIp();
        $sourcePort = $sourceHosting->sshPort();

        $config = [
            '-s' => $this->site->name,
            '-d' => $this->site->domain,
            '-h' => $this->targetHosting->connectionIp(),
            '-u' => $siteOnTarget->username,
            '-su' => $siteOnTarget->username,
            '-db' => $siteOnTarget->effective_database_name,
            '-dbu' => $siteOnTarget->effective_database_user,
            '-dbp' => $this->site->database_pass,
            '-mu' => $this->site->email_username ?? 'sites@hotash.tech',
            '-mp' => $this->site->email_password ?? 'sites@hotash.tech',
            '-r' => $siteOnTarget->full_directory,
        ];

        $commands = [
            'cd '.$this->site->full_directory,
            'mkdir -p ~/.ssh && chmod 700 ~/.ssh',
            'echo "'.$base64Key.'" | base64 -d > ~/.ssh/'.$keyName,
            'chmod 600 ~/.ssh/'.$keyName,
            'export SSH_KEY="$HOME/.ssh/'.$keyName.'"',
            './copy.sh '.collect($config)
                ->flatMap(fn ($val, $key) => [$key, '"'.$val.'"'])
                ->implode(' '),
        ];

        $process = Ssh::create($sourceUsername, $sourceIp)
            ->usePrivateKey($keyPath)
            ->disablePasswordAuthentication()
            ->disableStrictHostKeyChecking()
            ->usePort($sourcePort)
            ->setTimeout(1600)
            ->execute($commands);

        $output = $process->getOutput();
        $isSuccessful = $process->isSuccessful()
            || str_contains($output, 'Copy completed successfully')
            || str_contains($output, 'Deployment completed successfully');

        Log::info('Migration copy process output:', [
            'source_username' => $sourceUsername,
            'source_ip' => $sourceIp,
            'target_hosting' => $this->targetHosting->name_with_ip,
            ...$config,
            'stdout' => $output,
            'stderr' => $process->getErrorOutput(),
            'successful' => $isSuccessful,
        ]);

        if (! $isSuccessful) {
            $this->site->update(['status' => SiteStatus::MIGRATE_FAILED]);
            Log::error('Migration copy failed for site '.$this->site->domain.' — old site is untouched', [
                'error' => $process->getErrorOutput(),
                'output' => $output,
            ]);

            throw new \RuntimeException('Migration copy failed: '.$process->getErrorOutput());
        }

        if ($this->targetHosting->provider() === HostingProvider::Cpanel) {
            try {
                Ssh::create($siteOnTarget->username, $this->targetHosting->connectionIp())
                    ->usePrivateKey($keyPath)
                    ->disablePasswordAuthentication()
                    ->disableStrictHostKeyChecking()
                    ->usePort($this->targetHosting->sshPort())
                    ->setTimeout(30)
                    ->execute(['chmod 755 '.escapeshellarg($siteOnTarget->full_directory)]);
            } catch (\Throwable $e) {
                Log::warning('Could not enforce 755 permission on cPanel target directory', [
                    'domain' => $this->site->domain,
                    'directory' => $siteOnTarget->full_directory,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        try {
            $provider = app(HostingProviderResolver::class)->resolve($sourceHosting);
            $provider->deleteDomain($this->site);
        } catch (\Throwable $e) {
            Log::warning('Could not delete old domain from source after migration', [
                'domain' => $this->site->domain,
                'error' => $e->getMessage(),
            ]);
        }

        $updateData = [
            'hosting_id' => $this->targetHosting->id,
            'status' => SiteStatus::SITE_ACTIVE,
        ];

        if ($this->targetHosting->provider() === HostingProvider::CloudPanel) {
            $updateData['directory'] = $this->site->domain;
            $updateData['site_user'] = $siteOnTarget->username;
        }

        $this->site->update($updateData);

        try {
            $this->site->refresh();
            app(CloudflareDnsService::class)->syncSiteDns($this->site, $this->targetHosting->connectionIp());
        } catch (\Throwable $e) {
            Log::warning('Direct Cloudflare DNS sync failed after migration, queuing retry', [
                'domain' => $this->site->domain,
                'error' => $e->getMessage(),
            ]);

            SyncCloudflareDnsRecord::dispatch($this->site, $this->targetHosting->connectionIp())->onQueue('high');
        }

        if (function_exists('activity')) {
            activity('site')
                ->performedOn($this->site)
                ->withProperties([
                    'event' => 'migrated',
                    'domain' => $this->site->domain,
                    'source_hosting' => $sourceHosting->name_with_ip,
                    'target_hosting' => $this->targetHosting->name_with_ip,
                    'target_ip' => $this->targetHosting->connectionIp(),
                ])
                ->log("Migrated site {$this->site->domain} to server {$this->targetHosting->name_with_ip}");
        }
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [120, 600];
    }
}
