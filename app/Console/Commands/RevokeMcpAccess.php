<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Laravel\Passport\Passport;

class RevokeMcpAccess extends Command
{
    protected $signature = 'mcp:revoke {--force : Revoke without asking}';

    protected $description = 'Disconnect every agent from the MCP server: revoke all OAuth clients and tokens';

    public function handle(): int
    {
        if (! $this->option('force') && ! $this->confirm('Disconnect every agent? Each one must be approved again in the browser.')) {
            return self::FAILURE;
        }

        $clients = Passport::client()->newQuery()->where('revoked', false)->update(['revoked' => true]);
        $tokens = Passport::token()->newQuery()->where('revoked', false)->update(['revoked' => true]);
        Passport::refreshToken()->newQuery()->where('revoked', false)->update(['revoked' => true]);
        Passport::authCode()->newQuery()->where('revoked', false)->update(['revoked' => true]);

        $this->info("Revoked {$clients} agent connection(s) and {$tokens} access token(s).");

        return self::SUCCESS;
    }
}
