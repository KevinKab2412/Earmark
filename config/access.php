<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Email Allowlist
    |--------------------------------------------------------------------------
    |
    | Only these email addresses may sign up or sign in; every other address is
    | redirected home. Provide a comma-separated list via the AUTH_ALLOWLIST
    | environment variable so real addresses stay out of version control and
    | can be set per deployment. An empty list denies everyone (fail closed).
    |
    */

    'auth_allowlist' => array_values(array_filter(array_map(
        fn (string $email): string => mb_strtolower(trim($email)),
        explode(',', (string) env('AUTH_ALLOWLIST', '')),
    ))),

    'first_user_password' => env('EARMARK_FIRST_USER_PASSWORD'),

    /*
    |--------------------------------------------------------------------------
    | MCP Server Access
    |--------------------------------------------------------------------------
    |
    | The /mcp/earmark endpoint accepts one static bearer token and acts as the
    | account with MCP_USER_EMAIL, which must also be on the allowlist above.
    | An empty token rejects every request (fail closed).
    |
    */

    'mcp_bearer_token' => (string) env('MCP_BEARER_TOKEN', ''),

    'mcp_user_email' => mb_strtolower(trim((string) env('MCP_USER_EMAIL', ''))),

];
