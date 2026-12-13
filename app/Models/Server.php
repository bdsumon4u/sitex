<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Server extends Model
{
    protected $hidden = [
        // 'password',
        // 'token',
    ];

    protected function casts(): array
    {
        return [
            'cloudflare_account_id' => 'integer',
            'password' => 'encrypted',
            'token' => 'encrypted',
            'ftp_port' => 'integer',
            'ssh_port' => 'integer',
        ];
    }

    public function cloudflareAccount(): BelongsTo
    {
        return $this->belongsTo(CloudflareAccount::class);
    }

    public function hostings(): HasMany
    {
        return $this->hasMany(Hosting::class);
    }
}
