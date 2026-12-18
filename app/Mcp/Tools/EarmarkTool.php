<?php

namespace App\Mcp\Tools;

use App\Enums\HouseholdPermission;
use App\Models\Household;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Base for every Earmark MCP tool. It applies the same household rules as the web
 * app in one place: the caller acts within their own household (HouseholdPolicy
 * view), an advisor may only use read-only tools (the web app enforces this in
 * EnsureAdvisorReadOnly, which MCP requests never pass through), and records are
 * looked up within that household only. Input is validated by the same
 * FormRequest the matching web route uses, so the rules cannot drift apart.
 */
abstract class EarmarkTool extends Tool
{
    /**
     * Arguments that steer the tool itself and are never passed on as form input.
     */
    protected const CONTROL_ARGUMENTS = ['action', 'id', 'confirm', 'limit'];

    /**
     * MCP arguments skip the web middleware that trims strings and turns empty strings into null,
     * so apply the same clean-up before validation.
     *
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    private function cleanInput(array $input): array
    {
        foreach ($input as $key => $value) {
            if (is_array($value)) {
                $input[$key] = $this->cleanInput($value);
            } elseif (is_string($value)) {
                $value = trim($value);
                $input[$key] = $value === '' ? null : $value;
            }
        }

        return $input;
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return Response::error('An authorized Earmark account is required.');
        }

        $household = $user->household();

        if (! $household instanceof Household || Gate::forUser($user)->denies('view', $household)) {
            return Response::error('You must belong to a household.');
        }

        if (! $this->isReadOnly() && ($user->householdRole($household)?->isReadOnly() ?? true)) {
            return Response::error('Advisors have read-only access to this household.');
        }

        $request->setArguments($this->cleanInput($request->all()));

        try {
            return $this->run($request, $user, $household);
        } catch (ModelNotFoundException) {
            return Response::error('That record was not found in this household.');
        } catch (HttpExceptionInterface $exception) {
            return Response::error($this->httpErrorMessage($exception));
        }
    }

    abstract protected function run(Request $request, User $user, Household $household): Response|ResponseFactory;

    /**
     * Tools are closed-world: Earmark never calls an outside service.
     *
     * @return array<string, mixed>
     */
    public function annotations(): array
    {
        return ['openWorldHint' => false, ...parent::annotations()];
    }

    protected function isReadOnly(): bool
    {
        return (parent::annotations()['readOnlyHint'] ?? false) === true;
    }

    /**
     * Validate input with the web route's FormRequest: its authorize(),
     * prepareForValidation(), rules() and after-hooks all run, exactly as they
     * do over HTTP. Route-bound models are passed as route parameters.
     *
     * @param  class-string<FormRequest>  $formRequest
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $routeParameters
     * @return array<string, mixed>
     */
    protected function validated(string $formRequest, array $input, User $user, array $routeParameters = [], string $method = 'POST'): array
    {
        /** @var FormRequest $formRequestInstance */
        $formRequestInstance = $formRequest::create('/mcp', $method, $input);
        $formRequestInstance->setContainer(app())->setRedirector(app(Redirector::class));
        $formRequestInstance->setUserResolver(static fn (): User => $user);

        $route = new Route($method, '/mcp', []);
        $route->bind($formRequestInstance);

        foreach ($routeParameters as $name => $value) {
            $route->setParameter($name, $value);
        }

        $formRequestInstance->setRouteResolver(static fn (): Route => $route);
        $formRequestInstance->validateResolved();

        return $formRequestInstance->validated();
    }

    /**
     * The tool's arguments without its own control arguments, as form input.
     *
     * @return array<string, mixed>
     */
    protected function formInput(Request $request): array
    {
        return Arr::except($request->all(), static::CONTROL_ARGUMENTS);
    }

    /**
     * Find a record that belongs to the household, or fail as not found.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @return TModel
     */
    protected function findInHousehold(string $model, mixed $id, Household $household): Model
    {
        if (! is_string($id) && ! is_int($id)) {
            throw (new ModelNotFoundException)->setModel($model);
        }

        $record = $model::query()->where('household_id', $household->id)->whereKey($id)->first();

        if (! $record instanceof $model) {
            throw (new ModelNotFoundException)->setModel($model, [$id]);
        }

        return $record;
    }

    protected function action(Request $request): string
    {
        $action = $request->get('action');

        return is_string($action) ? $action : '';
    }

    protected function unknownAction(Request $request): Response
    {
        return Response::error(sprintf('Unknown action "%s".', $this->action($request)));
    }

    protected function confirmed(Request $request): bool
    {
        return $request->get('confirm') === true;
    }

    /**
     * Refuse a destructive or bulk call that was not confirmed, saying exactly
     * what it would do. Nothing is changed.
     */
    protected function confirmationRequired(string $wouldDo): Response
    {
        return Response::error($wouldDo.' Nothing was changed. Ask the user, then call again with confirm=true to proceed.');
    }

    protected function requirePermission(User $user, Household $household, HouseholdPermission $permission): void
    {
        abort_unless($user->hasHouseholdPermission($household, $permission), 403, 'Your household role does not allow this action.');
    }

    protected function limit(Request $request): int
    {
        $limit = $request->get('limit');

        return is_int($limit) ? max(1, min(200, $limit)) : 50;
    }

    protected function stringArgument(Request $request, string $key): ?string
    {
        $value = $request->get($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    protected function intArgument(Request $request, string $key): ?int
    {
        $value = $request->get($key);

        return is_int($value) ? $value : null;
    }

    private function httpErrorMessage(HttpExceptionInterface $exception): string
    {
        if ($exception->getMessage() !== '') {
            return $exception->getMessage();
        }

        return match ($exception->getStatusCode()) {
            404 => 'That record was not found in this household.',
            403 => 'This action is not allowed for that record.',
            default => 'The request could not be completed.',
        };
    }
}
