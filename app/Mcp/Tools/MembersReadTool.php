<?php

namespace App\Mcp\Tools;

use App\Enums\HouseholdRole;
use App\Models\Household;
use App\Models\HouseholdInvitation;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('members_read')]
#[Description('The household, its members with their roles, your own role, and pending invitations (email, role and expiry only; invite links are never returned). Inviting and removing people is done in the web app only.')]
#[IsReadOnly]
class MembersReadTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return Response::structured([
            'household' => ['id' => $household->id, 'name' => $household->name],
            'your_role' => $user->householdRole($household)?->value,
            'members' => $household->members()->orderBy('name')->get()->map(function (User $member): array {
                $role = $member->getRelationValue('pivot')?->getAttribute('role');

                return [
                    'id' => $member->id,
                    'name' => $member->name,
                    'email' => $member->email,
                    'role' => $role instanceof HouseholdRole ? $role->value : (is_string($role) ? $role : null),
                ];
            })->all(),
            'pending_invitations' => $household->invitations()
                ->whereNull('accepted_at')
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>=', now()))
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(fn (HouseholdInvitation $invitation): array => [
                    'id' => $invitation->id,
                    'email' => $invitation->email,
                    'role' => $invitation->role->value,
                    'expires_at' => $invitation->expires_at?->toIso8601String(),
                ])->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
