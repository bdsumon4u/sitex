<?php

use App\Enums\HostingProvider;
use App\Enums\SiteStatus;
use App\Models\CloudflareAccount;
use App\Models\Hosting;
use App\Models\Site;
use App\Services\Cloudflare\CloudflareDnsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

it('extracts root domain and identifies apex domains accurately', function () {
    $service = app(CloudflareDnsService::class);

    expect($service->extractRootDomain('example.com'))->toBe('example.com');
    expect($service->extractRootDomain('shop.example.com'))->toBe('example.com');
    expect($service->extractRootDomain('dreamstore.com.bd'))->toBe('dreamstore.com.bd');
    expect($service->extractRootDomain('test.dreamstore.com.bd'))->toBe('dreamstore.com.bd');

    expect($service->isRootDomain('example.com'))->toBeTrue();
    expect($service->isRootDomain('dreamstore.com.bd'))->toBeTrue();
    expect($service->isRootDomain('shop.example.com'))->toBeFalse();
    expect($service->isRootDomain('test.dreamstore.com.bd'))->toBeFalse();
});

it('syncs cloudflare A and www CNAME records for a root domain', function () {
    Http::fake([
        'https://api.cloudflare.com/client/v4/zones?name=example.com' => Http::response([
            'success' => true,
            'result' => [
                ['id' => 'zone-123', 'name' => 'example.com', 'status' => 'active', 'name_servers' => []],
            ],
        ]),
        'https://api.cloudflare.com/client/v4/zones/zone-123/dns_records?type=A&name=example.com' => Http::response([
            'success' => true,
            'result' => [],
        ]),
        'https://api.cloudflare.com/client/v4/zones/zone-123/dns_records?type=CNAME&name=www.example.com' => Http::response([
            'success' => true,
            'result' => [],
        ]),
        'https://api.cloudflare.com/client/v4/zones/zone-123/dns_records' => Http::response([
            'success' => true,
            'result' => ['id' => 'rec-1'],
        ]),
    ]);

    $account = new CloudflareAccount([
        'name' => 'Primary',
        'api_token' => 'cf-test-token',
        'default_proxied' => true,
    ]);

    $hosting = new Hosting([
        'ip' => '203.0.113.50',
        'domain' => 'vps.example.com',
    ]);

    $site = new Site([
        'domain' => 'example.com',
    ]);
    $site->setRelation('hosting', $hosting);
    $site->setRelation('cloudflareAccount', $account);

    $result = app(CloudflareDnsService::class)->syncSiteDns($site);

    expect($result)->toBeTrue();

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request->url() === 'https://api.cloudflare.com/client/v4/zones/zone-123/dns_records'
        && $request['type'] === 'A'
        && $request['name'] === 'example.com'
        && $request['content'] === '203.0.113.50'
        && $request['proxied'] === true
    );

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request->url() === 'https://api.cloudflare.com/client/v4/zones/zone-123/dns_records'
        && $request['type'] === 'CNAME'
        && $request['name'] === 'www.example.com'
        && $request['content'] === 'example.com'
    );
});

it('exposes migration statuses and non-root cloudpanel site paths', function () {
    expect(SiteStatus::MIGRATING->getLabel())->toBe('Migrating');
    expect(SiteStatus::MIGRATE_FAILED->getLabel())->toBe('Migrate Failed');

    $hosting = new Hosting([
        'provider' => HostingProvider::CloudPanel,
        'ip' => '198.51.100.42',
        'domain' => 'cp.example.com',
        'username' => 'sitex',
    ]);

    expect($hosting->name_with_ip)->toBe('cp.example.com (198.51.100.42)');

    $site = new Site([
        'domain' => 'shop.example.com',
        'site_user' => 'shopuser1',
    ]);
    $site->setRelation('hosting', $hosting);

    expect($site->username)->toBe('shopuser1');
    expect($site->full_directory)->toBe('/home/shopuser1/htdocs/shop.example.com');
});
