<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Account;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;

beforeEach(function (): void {
    config()->set('access.mcp_user_email', allowlistedEmail());
});

/**
 * Walks the sign-in an agent such as Hermes runs: register itself, send the owner to approve it in the
 * browser, swap the returned code for a token, then call the MCP server with that token.
 *
 * @return array{access_token: string, refresh_token: string}
 */
function connectAgent(User $approver, string $redirectUri = 'http://127.0.0.1:53682/callback'): array
{
    $test = test();

    $clientId = $test->postJson('/oauth/register', ['client_name' => 'Hermes', 'redirect_uris' => [$redirectUri]])
        ->assertCreated()
        ->json('client_id');

    $verifier = Str::random(64);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $query = http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'state' => 'state-1',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'resource' => url('/mcp/earmark'),
    ]);

    $approvalPage = $test->actingAs($approver)->get('/oauth/authorize?'.$query)->assertOk();
    $authToken = $approvalPage->viewData('authToken');

    $redirect = $test->actingAs($approver)
        ->post('/oauth/authorize', ['state' => 'state-1', 'client_id' => $clientId, 'auth_token' => $authToken])
        ->assertRedirect()
        ->headers->get('Location');

    parse_str((string) parse_url((string) $redirect, PHP_URL_QUERY), $returned);
    expect($returned['state'])->toBe('state-1');

    // The agent exchanges the code on its own, without the owner's browser session.
    auth()->forgetGuards();

    return $test->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'code_verifier' => $verifier,
        'code' => $returned['code'],
        'resource' => url('/mcp/earmark'),
    ])->assertOk()->json();
}

/**
 * @param  array<string, mixed>  $params
 */
function mcpRequest(string $accessToken, string $method, array $params = []): TestResponse
{
    auth()->forgetGuards();

    return test()->withToken($accessToken)
        ->withHeader('MCP-Protocol-Version', '2025-11-25')
        ->postJson('/mcp/earmark', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
}

test('the server publishes where an agent signs in', function () {
    $this->getJson('/.well-known/oauth-protected-resource/mcp/earmark')
        ->assertOk()
        ->assertJsonPath('resource', url('/mcp/earmark'))
        ->assertJsonPath('authorization_servers.0', url('/'));

    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertOk()
        ->assertJsonPath('registration_endpoint', url('/oauth/register'))
        ->assertJsonPath('code_challenge_methods_supported', ['S256']);
});

test('the owner approves an agent that then acts as them', function () {
    $owner = User::factory()->create(['email' => allowlistedEmail()]);
    $account = Account::factory()->create(['household_id' => $owner->household()->id, 'name' => 'Joint chequing']);

    $tokens = connectAgent($owner);

    expect($tokens)->toHaveKeys(['access_token', 'refresh_token']);
    mcpRequest($tokens['access_token'], 'tools/call', ['name' => 'accounts_read', 'arguments' => []])
        ->assertOk()
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.accounts.0.id', $account->id);
});

test('a signed-out owner is sent to the login page before they approve', function () {
    $clientId = $this->postJson('/oauth/register', ['client_name' => 'Hermes', 'redirect_uris' => ['http://127.0.0.1:53682/callback']])
        ->json('client_id');

    $this->get('/oauth/authorize?'.http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => 'http://127.0.0.1:53682/callback',
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'state' => 'state-1',
        'code_challenge' => str_repeat('a', 43),
        'code_challenge_method' => 'S256',
    ]))->assertRedirect(route('login'));
});

test('the approval page opens as a full page when Inertia asks for it after login', function () {
    $owner = User::factory()->create(['email' => allowlistedEmail()]);
    $clientId = $this->postJson('/oauth/register', ['client_name' => 'Hermes', 'redirect_uris' => ['http://127.0.0.1:53682/callback']])
        ->json('client_id');
    $url = url('/oauth/authorize').'?'.http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => 'http://127.0.0.1:53682/callback',
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'state' => 'state-1',
        'code_challenge' => str_repeat('a', 43),
        'code_challenge_method' => 'S256',
    ]);

    // Signed out: the login page remembers where to come back to.
    $this->get($url)->assertRedirect(route('login'));
    expect(session('url.intended'))->toStartWith(url('/oauth/authorize').'?')->toContain('client_id='.$clientId);

    // After the Inertia login form, Inertia loads that page in the background. A plain HTML answer would
    // land in Inertia's sandboxed pop-up, where the Authorize button cannot submit.
    $response = $this->actingAs($owner)
        ->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            'X-Requested-With' => 'XMLHttpRequest',
        ])
        ->get($url)
        ->assertStatus(409);

    parse_str((string) parse_url((string) $response->headers->get('X-Inertia-Location'), PHP_URL_QUERY), $location);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $expected);
    expect($response->headers->get('X-Inertia-Location'))->toStartWith(url('/oauth/authorize').'?')
        ->and($location)->toEqualCanonicalizing($expected);
});

test('the agent stays signed in with its refresh token', function () {
    $tokens = connectAgent(User::factory()->create(['email' => allowlistedEmail()]));
    $clientId = Passport::client()->newQuery()->value('id');

    auth()->forgetGuards();
    $refreshed = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $tokens['refresh_token'],
        'client_id' => $clientId,
        'scope' => 'mcp:use',
    ])->assertOk()->json();

    mcpRequest($refreshed['access_token'], 'tools/list')->assertOk();
});

test('an agent that another account approved is refused', function () {
    User::factory()->create(['email' => allowlistedEmail()]);
    $tokens = connectAgent(User::factory()->create(['email' => allowlistedEmail(1)]));

    mcpRequest($tokens['access_token'], 'tools/list')->assertForbidden();
});

test('only agents that receive the callback on this machine can register', function (string $redirectUri) {
    $this->postJson('/oauth/register', ['client_name' => 'Elsewhere', 'redirect_uris' => [$redirectUri]])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_redirect_uri');
})->with([
    'another site' => 'https://attacker.example/callback',
    'a lookalike host' => 'http://127.0.0.1.attacker.example/callback',
    'credentials in the address' => 'http://user@127.0.0.1/callback',
]);

test('agent registration is rate limited', function () {
    foreach (range(1, 10) as $attempt) {
        $this->postJson('/oauth/register', ['client_name' => 'Hermes', 'redirect_uris' => ['http://127.0.0.1:53682/callback']])->assertCreated();
    }

    $this->postJson('/oauth/register', ['client_name' => 'Hermes', 'redirect_uris' => ['http://127.0.0.1:53682/callback']])
        ->assertTooManyRequests();
});

test('mcp:revoke disconnects every agent', function () {
    $tokens = connectAgent(User::factory()->create(['email' => allowlistedEmail()]));

    $this->artisan('mcp:revoke', ['--force' => true])->assertSuccessful();

    mcpRequest($tokens['access_token'], 'tools/list')->assertUnauthorized();
});

test('turns off the device sign-in flow', function () {
    $this->get('/oauth/device')->assertNotFound();
});

test('counts agent registrations apart from token requests', function () {
    foreach (range(1, 10) as $attempt) {
        $this->postJson('/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => 'unknown']);
    }

    $this->postJson('/oauth/register', ['client_name' => 'Hermes', 'redirect_uris' => ['http://127.0.0.1:53682/callback']])
        ->assertCreated();
});
