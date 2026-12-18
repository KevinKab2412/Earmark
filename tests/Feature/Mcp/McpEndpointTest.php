<?php

use App\Mcp\Servers\EarmarkServer;
use App\Models\User;
use Laravel\Passport\Passport;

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
    config()->set('access.mcp_user_email', allowlistedEmail());
    $this->owner = User::factory()->create(['email' => allowlistedEmail()]);
});

test('the endpoint asks an agent without a token to sign in, and says where', function () {
    $response = $this->postJson('/mcp/earmark', mcpInitialize())->assertUnauthorized();

    expect($response->headers->get('WWW-Authenticate'))
        ->toContain('Bearer')
        ->toContain('resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp/earmark').'"');
});

test('the endpoint refuses a token that is not a Passport token', function () {
    $this->withToken('another-token')->postJson('/mcp/earmark', mcpInitialize())->assertUnauthorized();
});

test('the endpoint refuses a token that was not approved for MCP use', function () {
    Passport::actingAs($this->owner, [], 'api');

    $this->postJson('/mcp/earmark', mcpInitialize())->assertForbidden();
});

test('the endpoint refuses every account but the configured owner', function () {
    Passport::actingAs(User::factory()->create(['email' => allowlistedEmail(1)]), ['mcp:use'], 'api');

    $this->postJson('/mcp/earmark', mcpInitialize())->assertForbidden();
});

test('the endpoint stays closed while no owner is configured', function () {
    config()->set('access.mcp_user_email', '');
    Passport::actingAs($this->owner, ['mcp:use'], 'api');

    $this->postJson('/mcp/earmark', mcpInitialize())->assertForbidden();
});

test('the endpoint refuses the owner once they are off the sign-in allowlist', function () {
    config()->set('access.mcp_user_email', 'not-allowed@example.test');
    Passport::actingAs(User::factory()->create(['email' => 'not-allowed@example.test']), ['mcp:use'], 'api');

    $this->postJson('/mcp/earmark', mcpInitialize())->assertForbidden();
});

test('the endpoint matches the owner email regardless of case', function () {
    config()->set('access.mcp_user_email', mb_strtoupper(allowlistedEmail()));
    Passport::actingAs($this->owner, ['mcp:use'], 'api');

    $this->postJson('/mcp/earmark', mcpInitialize())->assertOk();
});

test('the endpoint initializes and lists its tools for the owner', function () {
    Passport::actingAs($this->owner, ['mcp:use'], 'api');

    $this->postJson('/mcp/earmark', mcpInitialize())
        ->assertOk()
        ->assertJsonPath('result.protocolVersion', '2025-11-25')
        ->assertJsonPath('result.serverInfo.name', 'Earmark');

    $response = $this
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

test('a tool call over HTTP acts as the owner', function () {
    Passport::actingAs($this->owner, ['mcp:use'], 'api');

    $this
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

test('the endpoint refuses the owner\'s browser session cookie, so only an approved agent can call it', function () {
    $owner = $this->owner;

    $this->actingAs($owner)->withSession(['_token' => 'session-csrf']);
    $cookie = collect($this->post('/oauth/token/refresh', ['_token' => 'session-csrf'])->assertOk()->headers->getCookies())
        ->first(fn ($cookie) => $cookie->getName() === 'laravel_token');
    expect($cookie)->not->toBeNull();

    auth()->forgetGuards();
    $this->call('POST', '/mcp/earmark', [], ['laravel_token' => $cookie->getValue()], [], [
        'HTTP_X_CSRF_TOKEN' => 'session-csrf',
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json, text/event-stream',
    ], (string) json_encode(mcpInitialize()))->assertForbidden();
});
