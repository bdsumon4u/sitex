<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Site;
use App\Services\Cloudflare\CloudflareDnsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncCloudflareDnsRecord implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public Site $site,
        public ?string $overrideIp = null,
    ) {}

    public function handle(CloudflareDnsService $service): void
    {
        try {
            Log::info('Dispatching Cloudflare DNS sync job', [
                'site_id' => $this->site->id,
                'domain' => $this->site->domain,
                'overrideIp' => $this->overrideIp,
            ]);

            $service->syncSiteDns($this->site, $this->overrideIp);
        } catch (Throwable $e) {
            Log::error('Cloudflare DNS sync job failed', [
                'site_id' => $this->site->id,
                'domain' => $this->site->domain,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
