<?php

declare(strict_types=1);

namespace App\Services\Cloudflare;

use App\Models\CloudflareAccount;
use App\Models\Site;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class CloudflareDnsService
{
    private const BASE_URL = 'https://api.cloudflare.com/client/v4';

    /**
     * Test if a Cloudflare API token is valid and has active zone permissions.
     *
     * @return array{success: bool, message: string}
     */
    public function testToken(string $apiToken): array
    {
        try {
            $verifyRes = Http::withToken($apiToken)
                ->timeout(10)
                ->get(self::BASE_URL.'/user/tokens/verify');

            if (! $verifyRes->successful() || ($verifyRes->json('success') !== true)) {
                $errors = collect($verifyRes->json('errors', []))
                    ->pluck('message')
                    ->implode(', ');

                return [
                    'success' => false,
                    'message' => 'Token verification failed: '.($errors ?: $verifyRes->body()),
                ];
            }

            $zoneRes = Http::withToken($apiToken)
                ->timeout(10)
                ->get(self::BASE_URL.'/zones', ['per_page' => 10]);

            if ($zoneRes->successful() && ($zoneRes->json('success') === true)) {
                $zones = $zoneRes->json('result', []);
                $count = count($zones);
                $zoneNames = collect($zones)->take(3)->pluck('name')->implode(', ');

                $msg = "Token is valid & permissions are active! Found {$count} accessible zone(s)";
                if ($zoneNames) {
                    $msg .= " (e.g. {$zoneNames})";
                }

                return [
                    'success' => true,
                    'message' => $msg,
                ];
            }

            return [
                'success' => true,
                'message' => 'Token is valid, but please ensure Zone:Read & DNS:Edit permissions are granted on your zones.',
            ];
        } catch (Throwable $e) {
            return [
                'success' => false,
                'message' => 'Connection error: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Extract the apex / root domain from any domain or subdomain.
     */
    public function extractRootDomain(string $domain): string
    {
        $domain = strtolower(trim($domain));
        $parts = explode('.', $domain);

        if (count($parts) <= 2) {
            return $domain;
        }

        $specialTlds = [
            'com.bd', 'edu.bd', 'gov.bd', 'org.bd', 'net.bd',
            'co.uk', 'org.uk', 'gov.uk', 'ac.uk',
            'com.au', 'net.au', 'org.au',
            'co.in', 'net.in', 'org.in',
        ];

        $lastTwo = implode('.', array_slice($parts, -2));
        if (in_array($lastTwo, $specialTlds, true) && count($parts) >= 3) {
            return implode('.', array_slice($parts, -3));
        }

        return implode('.', array_slice($parts, -2));
    }

    /**
     * Check if a domain is an apex / root domain rather than a subdomain.
     */
    public function isRootDomain(string $domain): bool
    {
        $domain = strtolower(trim($domain));

        return $domain === $this->extractRootDomain($domain);
    }

    /**
     * Find the Zone details for a domain, or auto-create it if it does not exist.
     *
     * @return array{id: string, name: string, status: string, name_servers: array<int, string>}|null
     */
    public function getOrCreateZone(CloudflareAccount $account, string $domain): ?array
    {
        $domain = strtolower(trim($domain));
        $parts = explode('.', $domain);

        while (count($parts) >= 2) {
            $candidateZone = implode('.', $parts);

            try {
                $response = Http::withToken($account->api_token)
                    ->timeout(10)
                    ->get(self::BASE_URL.'/zones', [
                        'name' => $candidateZone,
                    ]);

                if ($response->successful()) {
                    $results = $response->json('result', []);
                    if (! empty($results)) {
                        $zone = $results[0];

                        return [
                            'id' => $zone['id'],
                            'name' => $zone['name'],
                            'status' => $zone['status'] ?? 'unknown',
                            'name_servers' => $zone['name_servers'] ?? [],
                        ];
                    }
                }
            } catch (Throwable $e) {
                Log::warning('Error searching Cloudflare zone', [
                    'candidate' => $candidateZone,
                    'error' => $e->getMessage(),
                ]);
            }

            array_shift($parts);
        }

        $rootDomain = $this->extractRootDomain($domain);

        Log::info('Zone not found on Cloudflare. Creating new zone for root domain', [
            'domain' => $domain,
            'root_domain' => $rootDomain,
            'account' => $account->name,
        ]);

        try {
            $createRes = Http::withToken($account->api_token)
                ->timeout(15)
                ->post(self::BASE_URL.'/zones', [
                    'name' => $rootDomain,
                    'type' => 'full',
                ]);

            if ($createRes->successful() && ($createRes->json('success') === true)) {
                $zone = $createRes->json('result');
                Log::info('Successfully created new Cloudflare zone', [
                    'zone_id' => $zone['id'],
                    'name' => $zone['name'],
                    'name_servers' => $zone['name_servers'] ?? [],
                ]);

                return [
                    'id' => $zone['id'],
                    'name' => $zone['name'],
                    'status' => $zone['status'] ?? 'pending',
                    'name_servers' => $zone['name_servers'] ?? [],
                ];
            }

            Log::error('Failed to auto-create Cloudflare zone', [
                'root_domain' => $rootDomain,
                'response' => $createRes->body(),
            ]);
        } catch (Throwable $e) {
            Log::error('Exception while creating Cloudflare zone', [
                'root_domain' => $rootDomain,
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * Resolve the Cloudflare account associated with a site.
     */
    public function resolveAccount(Site $site): ?CloudflareAccount
    {
        $site->loadMissing('cloudflareAccount', 'hosting.server.cloudflareAccount', 'hosting.cloudflareAccount');
        $hosting = $site->hosting;

        if ($site->cloudflareAccount) {
            return $site->cloudflareAccount;
        }

        if ($hosting?->cloudflareAccount) {
            return $hosting->cloudflareAccount;
        }

        if ($hosting?->server?->cloudflareAccount) {
            return $hosting->server->cloudflareAccount;
        }

        $all = CloudflareAccount::all();
        if ($all->count() === 1) {
            return $all->first();
        }

        return null;
    }

    /**
     * Create or update the A record (and www CNAME for root domains) on Cloudflare.
     */
    public function syncSiteDns(Site $site, ?string $overrideIp = null): bool
    {
        $site->loadMissing('hosting.server', 'hosting.cloudflareAccount');
        $hosting = $site->hosting;

        $account = $this->resolveAccount($site);
        if (! $account) {
            Log::info('Cloudflare DNS sync skipped: No Cloudflare account configured or matched', [
                'domain' => $site->domain,
            ]);

            return false;
        }

        $targetIp = $overrideIp ?? $hosting?->ip;
        if (! $targetIp) {
            Log::warning('Cloudflare DNS sync failed: Target IP is empty', [
                'domain' => $site->domain,
            ]);

            return false;
        }

        $domain = strtolower(trim($site->domain));
        $zone = $this->getOrCreateZone($account, $domain);

        if (! $zone) {
            Log::warning('Cloudflare DNS sync failed: Could not find or create zone', [
                'domain' => $domain,
                'account' => $account->name,
            ]);

            return false;
        }

        $aRecordSynced = $this->upsertARecord($account, $zone['id'], $domain, $targetIp);

        if ($this->isRootDomain($domain)) {
            $this->upsertCnameRecord($account, $zone['id'], 'www.'.$domain, $domain);
        }

        if (function_exists('activity')) {
            activity('site')
                ->performedOn($site)
                ->causedBy(Auth::user())
                ->withProperties([
                    'event' => 'dns_synced',
                    'domain' => $domain,
                    'target_ip' => $targetIp,
                    'zone' => $zone['name'],
                    'cloudflare_account' => $account->name,
                ])
                ->log("Cloudflare DNS synced for {$domain} to IP {$targetIp}");
        }

        return $aRecordSynced;
    }

    /**
     * Upsert an A record: updates existing if found, or creates a new one.
     */
    public function upsertARecord(CloudflareAccount $account, string $zoneId, string $domain, string $ip): bool
    {
        return $this->upsertDnsRecord($account, $zoneId, 'A', $domain, $ip);
    }

    /**
     * Upsert a CNAME record: updates existing if found, or creates a new one.
     */
    public function upsertCnameRecord(CloudflareAccount $account, string $zoneId, string $name, string $target): bool
    {
        return $this->upsertDnsRecord($account, $zoneId, 'CNAME', $name, $target);
    }

    private function upsertDnsRecord(
        CloudflareAccount $account,
        string $zoneId,
        string $type,
        string $name,
        string $content,
    ): bool {
        try {
            $search = Http::withToken($account->api_token)
                ->timeout(10)
                ->get(self::BASE_URL."/zones/{$zoneId}/dns_records", [
                    'type' => $type,
                    'name' => $name,
                ]);

            $payload = [
                'type' => $type,
                'name' => $name,
                'content' => $content,
                'proxied' => (bool) $account->default_proxied,
                'ttl' => 1,
            ];

            if ($search->successful()) {
                $records = $search->json('result', []);
                if (! empty($records)) {
                    $recordId = $records[0]['id'];
                    $update = Http::withToken($account->api_token)
                        ->timeout(10)
                        ->put(self::BASE_URL."/zones/{$zoneId}/dns_records/{$recordId}", $payload);

                    if ($update->successful() && $update->json('success') === true) {
                        Log::info("Cloudflare {$type} record updated successfully", [
                            'name' => $name,
                            'content' => $content,
                            'record_id' => $recordId,
                        ]);

                        return true;
                    }

                    Log::error("Failed to update Cloudflare {$type} record", [
                        'name' => $name,
                        'response' => $update->body(),
                    ]);

                    return false;
                }
            }

            $create = Http::withToken($account->api_token)
                ->timeout(10)
                ->post(self::BASE_URL."/zones/{$zoneId}/dns_records", $payload);

            if ($create->successful() && $create->json('success') === true) {
                Log::info("Cloudflare {$type} record created successfully", [
                    'name' => $name,
                    'content' => $content,
                ]);

                return true;
            }

            Log::error("Failed to create Cloudflare {$type} record", [
                'name' => $name,
                'response' => $create->body(),
            ]);

            return false;
        } catch (Throwable $e) {
            Log::error("Exception during Cloudflare {$type} record upsert", [
                'name' => $name,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Delete A and CNAME records for a given site from Cloudflare.
     */
    public function deleteSiteDns(Site $site): bool
    {
        $account = $this->resolveAccount($site);
        if (! $account) {
            return false;
        }

        $domain = strtolower(trim($site->domain));
        $zone = $this->getOrCreateZone($account, $domain);

        if (! $zone) {
            return false;
        }

        try {
            $namesToDelete = $this->isRootDomain($domain) ? [$domain, 'www.'.$domain] : [$domain];

            foreach (['A', 'CNAME'] as $recordType) {
                foreach ($namesToDelete as $name) {
                    $search = Http::withToken($account->api_token)
                        ->timeout(10)
                        ->get(self::BASE_URL."/zones/{$zone['id']}/dns_records", [
                            'type' => $recordType,
                            'name' => $name,
                        ]);

                    if ($search->successful()) {
                        foreach ($search->json('result', []) as $record) {
                            $recordId = $record['id'];
                            Http::withToken($account->api_token)
                                ->timeout(10)
                                ->delete(self::BASE_URL."/zones/{$zone['id']}/dns_records/{$recordId}");

                            Log::info("Cloudflare {$recordType} record deleted", [
                                'name' => $name,
                                'record_id' => $recordId,
                            ]);
                        }
                    }
                }
            }

            return true;
        } catch (Throwable $e) {
            Log::error('Exception during Cloudflare record deletion', [
                'domain' => $domain,
                'error' => $e->getMessage(),
            ]);
        }

        return false;
    }
}
