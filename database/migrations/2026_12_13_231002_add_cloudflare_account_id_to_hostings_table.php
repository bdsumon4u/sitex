<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hostings', function (Blueprint $table) {
            $table->foreignId('cloudflare_account_id')
                ->nullable()
                ->after('server_id')
                ->constrained('cloudflare_accounts')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('hostings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cloudflare_account_id');
        });
    }
};
