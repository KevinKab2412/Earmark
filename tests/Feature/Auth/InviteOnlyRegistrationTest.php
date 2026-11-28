<?php

use App\Enums\HouseholdRole;
use App\Models\HouseholdInvitation;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

test('register screen is closed without an invite', function () {
    $response = $this->get(route('register'));

    $response->assertForbidden();
});

test('register POST is closed without an invite', function () {
    $response = $this->post(route('register.store'), [
        'name' => 'Anyone',
        'email' => 'anyone@example.com',
        'password' => 'password-secret',
        'password_confirmation' => 'password-secret',
    ]);

    $response->assertForbidden();
});

test('register screen opens for a valid invite code', function () {
    $owner = User::factory()->create();
    $household = $owner->household();

    $invitation = HouseholdInvitation::factory()->create([
        'household_id' => $household->id,
        'email' => 'invited@example.com',
        'role' => HouseholdRole::Member,
        'invited_by' => $owner->id,
    ]);

    $response = $this->get(route('register', ['invite' => $invitation->code]));

    $response->assertOk();
});

test('register screen rejects an expired invite', function () {
    $owner = User::factory()->create();
    $household = $owner->household();

    $invitation = HouseholdInvitation::factory()->expired()->create([
        'household_id' => $household->id,
        'invited_by' => $owner->id,
    ]);

    $response = $this->get(route('register', ['invite' => $invitation->code]));

    $response->assertForbidden();
});

test('register screen rejects an already-accepted invite', function () {
    $owner = User::factory()->create();
    $household = $owner->household();

    $invitation = HouseholdInvitation::factory()->accepted()->create([
        'household_id' => $household->id,
        'invited_by' => $owner->id,
    ]);

    $response = $this->get(route('register', ['invite' => $invitation->code]));

    $response->assertForbidden();
});

test('valid invite remembers itself in the session for the POST', function () {
    $owner = User::factory()->create();
    $household = $owner->household();

    $invitation = HouseholdInvitation::factory()->create([
        'household_id' => $household->id,
        'invited_by' => $owner->id,
    ]);

    $this->get(route('register', ['invite' => $invitation->code]));

    $response = $this->post(route('register.store'), [
        'name' => 'Invited User',
        'email' => allowlistedEmail(),
        'password' => 'password-secret',
        'password_confirmation' => 'password-secret',
    ]);

    $response->assertSessionHasNoErrors();
    $this->assertDatabaseHas('users', ['email' => allowlistedEmail()]);
});

test('a third user cannot register through a valid invite', function () {
    config()->set('access.auth_allowlist', [
        'first@example.test',
        'second@example.test',
        'third@example.test',
    ]);

    $owner = User::factory()->create(['email' => 'first@example.test']);
    User::factory()->create(['email' => 'second@example.test']);

    $invitation = HouseholdInvitation::factory()->create([
        'household_id' => $owner->household()->id,
        'email' => 'third@example.test',
        'invited_by' => $owner->id,
    ]);

    $this->get(route('register', ['invite' => $invitation->code]))->assertOk();

    $this->post(route('register.store'), [
        'name' => 'Third User',
        'email' => 'third@example.test',
        'password' => 'password-secret',
        'password_confirmation' => 'password-secret',
    ])->assertSessionHasErrors([
        'email' => 'This Earmark installation is limited to two user accounts.',
    ]);

    $this->assertDatabaseMissing('users', ['email' => 'third@example.test']);
    expect(User::count())->toBe(2);
});

test('the database rejects a third account even when it bypasses the user model', function () {
    $users = User::factory()->count(2)->create();

    expect(fn () => DB::table('users')->insert([
        'name' => 'Third User',
        'email' => 'third@example.test',
        'password' => 'hashed-test-password',
        'account_slot_id' => $users->first()->account_slot_id,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    expect(User::count())->toBe(2);
});
