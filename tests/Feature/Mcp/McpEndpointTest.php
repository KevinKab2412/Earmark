<?php

use App\Mcp\Servers\EarmarkServer;
use App\Models\User;

function mcpInitialize(): array
{
    return [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => ['protocolVersion' => '2025-11-25', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1']],
    ];
}

beforeEach(function (): void {
    config()->set('access.mcp_bearer_token', 'private-mcp-token');
    config()->set('access.mcp_user_email', allowlistedEmail());
    $this->owner = User::factory()->create(['email' => allowlistedEmail()]);
});

test('the endpoint refuses a request without a bearer token', function () {
    $this->postJson('/mcp/earmark', mcpInitialize())
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthorized.']);
});

test('the endpoint refuses a wrong bearer token', function () {
    $this->withToken('wrong-token')->postJson('/mcp/earmark', mcpInitialize())->assertUnauthorized();
});

test('the endpoint refuses every token while none is configured', function () {
    config()->set('access.mcp_bearer_token', '');

    $this->withToken('')->postJson('/mcp/earmark', mcpInitialize())->assertUnauthorized();
    $this->withToken('private-mcp-token')->postJson('/mcp/earmark', mcpInitialize())->assertUnauthorized();
});

test('the endpoint refuses the right token when the account is not on the sign-in allowlist', function () {
    config()->set('access.mcp_user_email', 'not-allowed@example.test');
    User::factory()->create(['email' => 'not-allowed@example.test']);

    $this->withToken('private-mcp-token')->postJson('/mcp/earmark', mcpInitialize())->assertUnauthorized();
});

test('the endpoint initializes and lists its tools with the right token', function () {
    $this->withToken('private-mcp-token')->postJson('/mcp/earmark', mcpInitialize())
        ->assertOk()
        ->assertJsonPath('result.protocolVersion', '2025-11-25')
        ->assertJsonPath('result.serverInfo.name', 'Earmark');

    $response = $this->withToken('private-mcp-token')
        ->withHeader('MCP-Protocol-Version', '2025-11-25')
        ->postJson('/mcp/earmark', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])
        ->assertOk();

    $registered = (new ReflectionClass(EarmarkServer::class))->getProperty('tools')->getDefaultValue();
    $toolFiles = collect(glob(app_path('Mcp/Tools/*Tool.php')))->reject(fn (string $path): bool => str_ends_with($path, '/EarmarkTool.php'));

    expect($registered)->toHaveCount($toolFiles->count())
        ->and($response->json('result.tools'))->toHaveCount(count($registered))
        ->and($response->json('result.nextCursor'))->toBeNull()
        ->and(collect($response->json('result.tools'))->pluck('name'))->toContain('accounts_read', 'household_data_wipe', 'transfers_delete');
});

test('a tool call over HTTP acts as the configured account', function () {
    $this->withToken('private-mcp-token')
        ->withHeader('MCP-Protocol-Version', '2025-11-25')
        ->postJson('/mcp/earmark', [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => 'accounts_write', 'arguments' => [
                'action' => 'create', 'name' => 'Everyday chequing', 'type' => 'chequing',
                'starting_balance' => 12_500, 'starting_balance_date' => '2026-12-01',
            ]],
        ])
        ->assertOk()
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.account.name', 'Everyday chequing');

    expect($this->owner->household()->accounts()->where('name', 'Everyday chequing')->exists())->toBeTrue();
});
