<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CloudflareAccount extends Model
{
    protected $fillable = [
        'name',
        'api_token',
        'default_proxied',
    ];

    protected function casts(): array
    {
        return [
            'api_token' => 'encrypted',
            'default_proxied' => 'boolean',
        ];
    }

    public function servers(): HasMany
    {
        return $this->hasMany(Server::class);
    }

    public function hostings(): HasMany
    {
        return $this->hasMany(Hosting::class);
    }

    public function sites(): HasMany
    {
        return $this->hasMany(Site::class);
    }
}
