<?php

declare(strict_types=1);

namespace App\Services\HostingProviders;

use App\Enums\SiteStatus;
use App\Models\Hosting;
use App\Models\Site;
use App\Services\HostingProviders\Contracts\HasEmailSupport;
use App\Services\HostingProviders\Contracts\HostingProvider;
use App\Services\HostingProviders\Contracts\NeedsSshAuthorization;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CpanelProvider implements HasEmailSupport, HostingProvider, NeedsSshAuthorization
{
    public function createNewDomain(Site $site): void
    {
        if ($site->directory === 'public_html') {
            return;
        }

        $data = $this->cpanelApiCall($site->hosting, 'AddonDomain', 'addaddondomain', [
            'dir' => $site->directory,
            'newdomain' => $site->domain,
            'subdomain' => Str::beforeLast($site->domain, '.'),
        ], 'cpanelresult');

        if (array_key_exists('error', $data) && ! str($data['error'])->contains('already exists')) {
            $site->update(['status' => SiteStatus::DEPLOY_FAILED]);
            throw new \Exception($data['error']);
        }
    }

    public function createOrUpdateEmailAccount(Site $site): void
    {
        $data = $this->cpanelApiCall($site->hosting, 'Email', 'addpop', [
            'domain' => $site->domain,
            'email' => $site->email_username,
            'password' => $site->email_password,
        ], 'cpanelresult');

        if (array_key_exists('error', $data)) {
            throw_unless(Str::endsWith($data['error'], 'already exists!'), $data['error']);

            $data = $this->cpanelApiCall($site->hosting, 'Email', 'passwdpop', [
                'domain' => $site->domain,
                'email' => $site->email_username,
                'password' => $site->email_password,
            ], 'cpanelresult');
        }

        if (array_key_exists('error', $data)) {
            $site->update(['status' => SiteStatus::DEPLOY_FAILED]);
            throw new \Exception($data['error']);
        }
    }

    public function createOrUpdateDatabaseAndUser(Site $site): void
    {
        $data = $this->cpanelApiCall($site->hosting, 'MysqlFE', 'createdb', [
            'db' => $site->prefixed_database_name,
        ], 'cpanelresult');

        if (array_key_exists('error', $data)) {
            throw_unless(Str::contains($data['error'], 'already exists.'), $data['error']);
        }

        $data = $this->cpanelApiCall($site->hosting, 'MysqlFE', 'createdbuser', [
            'dbuser' => $site->prefixed_database_user,
            'password' => $site->database_pass,
        ], 'cpanelresult');

        if (array_key_exists('error', $data)) {
            throw_unless(Str::contains($data['error'], 'already exists.'), $data['error']);

            $data = $this->cpanelApiCall($site->hosting, 'MysqlFE', 'changedbuserpassword', [
                'dbuser' => $site->prefixed_database_user,
                'password' => $site->database_pass,
            ], 'cpanelresult');

            if (array_key_exists('error', $data)) {
                $site->update(['status' => SiteStatus::DEPLOY_FAILED]);
                throw new \Exception($data['error']);
            }
        }

        $data = $this->cpanelApiCall($site->hosting, 'MysqlFE', 'setdbuserprivileges', [
            'db' => $site->prefixed_database_name,
            'dbuser' => $site->prefixed_database_user,
            'privileges' => 'ALL PRIVILEGES',
        ], 'cpanelresult');

        if (array_key_exists('error', $data)) {
            $site->update(['status' => SiteStatus::DEPLOY_FAILED]);
            throw new \Exception('Failed to set privileges on database');
        }
    }

    public function deleteDomain(Site $site): void
    {
        $subdomain = Str::of($site->domain)
            ->beforeLast('.')
            ->append('.')
            ->append($site->hosting->domain);

        $data = $this->cpanelApiCall($site->hosting, 'AddonDomain', 'deladdondomain', [
            'domain' => $site->domain,
            'subdomain' => $subdomain,
        ], 'cpanelresult');

        if (array_key_exists('error', $data) && ! Str::contains($data['error'], 'does not correspond to')) {
            throw new \Exception('Failed to delete site from hosting server: '.$data['error']);
        }
    }

    public function authorizeSshKey(Hosting $hosting): void
    {
        try {
            $keyName = Hosting::sshKeyName();
            $privateKeyPath = Hosting::sshPrivateKeyPath();
            $publicKey = Hosting::sshPublicKey();

            if (! $privateKeyPath || ! $publicKey || ! file_exists($privateKeyPath)) {
                Log::warning('SSH private or public key for '.$keyName.' was not found, skipping cPanel SSH key authorization.');

                return;
            }

            $key = (string) file_get_contents($privateKeyPath);
            if (trim($key) === '' || trim($publicKey) === '') {
                Log::warning('SSH key content is empty, skipping cPanel SSH key authorization.');

                return;
            }

            if (filled($hosting->password)) {
                $ftp = $hosting->ftp();
                $ftp->put('.ssh/'.$keyName, $key, 'private');
                $ftp->put('.ssh/'.$keyName.'.pub', $publicKey, 'private');
            } else {
                $this->cpanelApiCall($hosting, 'Fileman', 'mkdir', [
                    'path' => '.',
                    'name' => '.ssh',
                ], 'cpanelresult', usePost: true);

                $this->cpanelApiCall($hosting, 'Fileman', 'savefile', [
                    'dir' => '.ssh',
                    'file' => $keyName,
                    'content' => $key,
                ], 'cpanelresult', usePost: true);

                $this->cpanelApiCall($hosting, 'Fileman', 'savefile', [
                    'dir' => '.ssh',
                    'file' => $keyName.'.pub',
                    'content' => $publicKey,
                ], 'cpanelresult', usePost: true);
            }

            Log::info('Importing SSH key for '.$hosting->domain);
            $importResponse = $this->cpanelApiCall($hosting, 'SSH', 'importkey', [
                'name' => $keyName,
                'key' => $publicKey,
                'type' => 'public',
            ], 'cpanelresult');

            if (array_key_exists('error', $importResponse)) {
                Log::error('Failed to import SSH key: '.$importResponse['error']);
            }

            Log::info('Authorizing SSH key for '.$hosting->domain);
            $authorizeResponse = $this->cpanelApiCall($hosting, 'SSH', 'authkey', [
                'key' => $keyName,
                'action' => 'authorize',
            ], 'cpanelresult');

            if (array_key_exists('error', $authorizeResponse)) {
                Log::error('Failed to authorize SSH key: '.$authorizeResponse['error']);
            }
        } catch (\Throwable $e) {
            Log::error('Failed to authorize SSH key: '.$e->getMessage());
        }
    }

    public function cpanelApiCall(
        Hosting $hosting,
        string $module,
        string $action,
        array $params = [],
        ?string $key = null,
        bool $usePost = false,
    ): array {
        $hosting->loadMissing('server');

        if (filled($hosting->token)) {
            $endpoint = "https://{$hosting->connectionIp()}:2083/json-api/cpanel";
            $authHeader = "cpanel {$hosting->username}:{$hosting->token}";
        } elseif (filled($hosting->server?->token)) {
            $whmUser = $hosting->server->username ?: 'root';
            $endpoint = "https://{$hosting->connectionIp()}:2087/json-api/cpanel";
            $authHeader = "whm {$whmUser}:{$hosting->server->token}";
        } else {
            throw new \RuntimeException('No cPanel API token or WHM server token configured for hosting '.$hosting->domain);
        }

        $payload = [
            'api.version' => 1,
            'cpanel_jsonapi_func' => $action,
            'cpanel_jsonapi_user' => $hosting->username,
            'cpanel_jsonapi_module' => $module,
            'cpanel_jsonapi_apiversion' => 2,
        ] + $params;

        $request = Http::withHeader('Authorization', $authHeader)
            ->acceptJson()
            ->withoutVerifying()
            ->timeout(90);

        $response = ($usePost
            ? $request->asForm()->post($endpoint, $payload)
            : $request->get($endpoint, $payload))
            ->throw();

        return optional($response)->json($key, []);
    }
}
