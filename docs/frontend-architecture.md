# Earmark frontend architecture

Use this guide to choose a frontend for an Earmark feature and wire it to the shared Laravel backend. [Frontend state patterns](./frontend-state-patterns.md) covers state ownership and Svelte class stores.

## Current stack and adoption direction

Earmark currently ships Laravel 13, Inertia v3, and Svelte 5. Livewire is a proposed addition. The Livewire examples use v4 syntax and apply once the package and its layout are in place. Existing Inertia pages can stay in service as individual features adopt the hybrid setup.

| Feature | Default |
|---|---|
| Read-only detail or summary | A Blade view when the page can render from saved Laravel data. Pass data explicitly to reusable Blade components. |
| Server-driven forms, settings, and tables | Livewire + Blade. Keep form inputs, validation, filtering, and pagination close to the Laravel component. |
| Browser-only behavior on a Blade or Livewire page | Alpine for dialogs, keyboard shortcuts, and local drafts or previews. Reuse state and behavior through `Alpine.data()` and markup through Blade components. |
| Screen with a substantial browser-side workflow | Svelte + Inertia when multiple interactive components share a draft, derived views, or a local workflow. Consider Earmark's transaction entry and statement review screens as examples of that shape. |

Choose at the route level by default. Adding, removing, or reordering rows alone can fit comfortably in Alpine. A separate Svelte route earns its place when keeping the whole interaction and its reusable views in Svelte makes the workflow easier to maintain.

## How the frontends fit together

- **Laravel owns routes, authentication, authorization, validation, and persistence.** Both frontends use the same web session, household scoping, policies, services, and Laravel Actions. The UI sends proposed changes and Laravel decides what can be saved.
- **Blade and Livewire** serve HTML. Keep the Blade layout separate from the Inertia root view in `resources/views/app.blade.php`. Load Livewire and its bundled Alpine where needed. A read-only Blade layout can render without JavaScript. Pass saved data through Blade props and attach live bindings where the editor needs them.
- **Svelte pages** use `Inertia::render('Page', $props)` on the Laravel route. Svelte 5 uses TypeScript and runes for client state. The Inertia entry remains `resources/js/app.ts`. Laravel owns URLs for these pages too.
- **Navigation** uses ordinary named-route links across the Blade/Livewire and Inertia boundary so the browser loads the destination layout. Use Inertia `<Link>` or `router` for navigation inside Inertia and `wire:navigate` within the Livewire area where appropriate. Use `route()` from Blade and Wayfinder helpers from Svelte.
- **A Svelte widget inside Livewire** is another option for a self-contained interaction. Mount it inside `wire:ignore`, unmount it when its host is removed, and pass data or events across an explicit interface. Decide who owns the draft before connecting it to a Livewire form. Load the widget's Vite entry on its host page and keep the Inertia bootstrap in the Inertia layout.
- **Assets and UI** can share the Tailwind v4 stylesheet and design tokens through Vite. The existing Svelte screens use bits-ui, `@lucide/svelte`, and `svelte-sonner`. Use Blade components for Blade markup.

[Livewire page components](https://livewire.laravel.com/docs/4.x/pages) · [Alpine.data](https://alpinejs.dev/globals/alpine-data) · [Inertia routing](https://inertiajs.com/docs/v3/the-basics/routing) · [Livewire wire:ignore](https://livewire.laravel.com/docs/4.x/wire-ignore) · [Svelte mount and unmount](https://svelte.dev/docs/svelte/imperative-component-api)

---

## Backend Rules

Controllers and Livewire components are Laravel entry points. They authorize the operation, validate submitted data, and delegate to the same domain services or Actions. Inertia writes use Laravel Form Requests. Livewire writes validate component fields or a Livewire Form object inside the component action.

### Thin controllers (the entry point)

A controller action is your routing entry point. Treat it like a thin dispatcher: authorize, gather view data (delegated to services/computed sources), and hand off. An action should rarely exceed ~10 lines — a delegate plus a `render`/`redirect`.

**Conventions:**

- **Naming mirrors the resource, resourceful verbs.** `ProfileController@edit`, `ProfileController@update`, `ProjectController@index/show/create/store`.
- **No business logic in the controller.** No multi-step orchestration, no complex queries inline, no business rules. Those live in services and actions.
- **Reads delegate to a service; writes delegate to a service or action.** The controller assembles the prop bag and returns it.
- **Inject dependencies, don't resolve them.** Constructor-inject services used across several actions; method-inject the ones a single action needs. Never reach for `app(...)`/`resolve(...)` inside the controller body.
- **Return the minimum props the page needs** (see [Minimize what crosses the wire](#minimize-what-crosses-the-wire)).
- **After a write, redirect** (`to_route(...)`) — Inertia turns the redirect into a client visit. Flash feedback via `Inertia::flash(...)`.
- **Give reads a deterministic order.** Without an explicit `ORDER BY`, row order is undefined; default to `latest()` (created_at desc) in the service so paginated props are stable.

```php
<?php // app/Http/Controllers/ProjectController.php

namespace App\Http\Controllers;

use App\Services\Project\ProjectService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ProjectController extends Controller
{
    public function index(Request $request, ProjectService $projects): Response
    {
        return Inertia::render('projects/Index', [
            'projects' => $projects->listForUser($request->user()),
        ]);
    }
}
```

```php
<?php // app/Http/Controllers/ProjectController.php (write)

use App\Actions\Project\CreateProject;
use App\Http\Requests\StoreProjectRequest;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

public function store(StoreProjectRequest $request, CreateProject $action): RedirectResponse
{
    $action->handle($request->validated(), $request->user());

    Inertia::flash('toast', ['type' => 'success', 'message' => __('Project created.')]);

    return to_route('projects.index');
}
```

Note the controller does **not** query ad hoc, authorize inline, or write to the database itself. It delegates reads to a service and the write to an action, and the `StoreProjectRequest` has already validated + authorized before the method body runs.

### Form Requests for controller writes

Use a Laravel Form Request to validate controller writes and check the relevant policy. Inertia exposes validation errors in Svelte as `errors` (see [Inertia forms](#forms-inertia-form--useform)).

**Create it:** `php artisan make:request StoreProjectRequest`.

```php
<?php

namespace App\Http\Requests;

use App\Enums\ProjectStatus;
use App\Models\Project;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class StoreProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Project::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('projects')],
            'status' => ['required', new Enum(ProjectStatus::class)],
        ];
    }
}
```

- `authorize()` is the permission gate; `rules()` is the shape gate. **You need both** — validation is not authorization. When authorization depends on the resolved route model rather than the incoming payload, `Gate::authorize('update', $post)` at the top of the controller action is the equivalent gate — pick one and use it consistently.
- `$request->validated()` returns only the validated bag — hand that straight to your service/action. **Never** pass `$request->all()` into a mass-assignment, and every model still defines `$fillable` as a second line of defense.
- Prefer **array rule notation** (`['required', 'string', Rule::unique('projects')]`) in new requests — it composes with `Rule::` objects — but match the notation the neighbouring requests already use.
- Cross-field or stateful checks go in the request's `after()` method (or `Rule::when(...)` for conditional rules), not in the controller.
- Reuse a `rules()` array across store/update by extracting to a shared method or a base request when the sets overlap — one source of truth.

When a Form Request and a Livewire Form object accept the same input, share the relevant rules in PHP. Both entry points call the same action with validated data.

### Domain Service Classes

Reusable business logic lives in service classes grouped by domain — plain PHP resolved from the container. They encapsulate queries, orchestration, and business rules, and are called from controllers, actions, jobs, or commands alike.

```
app/
  Services/
    Project/
      ProjectService.php
    Billing/
      BillingService.php
```

```php
// app/Services/Project/ProjectService.php
class ProjectService
{
    public function listForUser(User $user): Collection
    {
        return $user->projects()->with('tasks')->latest()->get();
    }

    public function create(array $data, User $user): Project
    {
        return $user->projects()->create($data);
    }
}
```

### Laravel Actions (for bespoke operations)

Use `lorisleiva/laravel-actions` when an operation is a self-contained task that should also be runnable as a job, listener, or command — or when it bundles its own authorization, validation, and execution. Don't use actions for trivial CRUD a service already handles.

```php
// app/Actions/Project/ArchiveCompletedProjects.php
class ArchiveCompletedProjects
{
    use AsAction;

    public function handle(User $user): int
    {
        return $user->projects()
            ->where('status', 'completed')
            ->where('completed_at', '<', now()->subMonths(3))
            ->update(['archived' => true]);
    }

    public function asCommand(Command $command): void
    {
        $count = $this->handle(User::find($command->argument('user')));
        $command->info("Archived {$count} projects.");
    }
}
```

A controller invokes it by type-hinting it on the action method (as in `store` above) or calling `ArchiveCompletedProjects::run($user)`.

### Decision: Service vs Action

| Situation | Use |
|---|---|
| Standard domain logic (queries, CRUD orchestration, business rules) | Service class |
| Bespoke task that should also run as a job, command, or listener | Laravel Action |
| Operation with its own auth + validation that runs from multiple entry points | Laravel Action |
| Logic reused across multiple services or contexts | Extract to a Laravel Action, call via `MyAction::run(...)` |
| Complex multi-step operation or pipeline | Laravel Action wrapping a `Pipeline` or `DB::transaction` |
| A service class is growing too large | Extract cohesive chunks into Actions the service orchestrates |
| Trivial one-liner | Keep it in the service or the controller method |

Multi-step writes wrap a `Pipeline` in `DB::transaction` so any failing stage rolls everything back:

```php
class OrderService
{
    public function checkout(Cart $cart, User $user): Order
    {
        return DB::transaction(function () use ($cart, $user) {
            $order = CreateOrderFromCart::run($cart, $user);
            ApplyDiscountCodes::run($order, $cart->discountCodes);
            ChargePaymentMethod::run($order, $user->defaultPaymentMethod());
            SendOrderConfirmation::run($order);
            return $order;
        });
    }
}
```

### JSON endpoints and other responses

Use the shared Laravel controller conventions for APIs, webhooks, downloads, and standalone JSON requests. A first-party form can use its own Livewire action or Inertia controller route.

### Testing (every seam is a test seam)

- **Inertia feature tests** assert the controller response, page name, and props with Inertia's testing helpers:

```php
use Inertia\Testing\AssertableInertia as Assert;

$this->actingAs($user)
    ->get(route('projects.index'))
    ->assertInertia(fn (Assert $page) => $page
        ->component('projects/Index')
        ->has('projects', 3)
    );

$this->actingAs($user)
    ->post(route('projects.store'), ['name' => 'Launch', 'status' => 'active'])
    ->assertRedirect(route('projects.index'));
```

- **Unit tests** cover services, actions, and policies directly — the pure business logic, no HTTP round-trip.
- **Controller forms** exercise important Form Request rules through the HTTP route.
- **Livewire forms** use `Livewire::test(...)` for successful submissions, validation errors, and refused actions. Verify household scope and the read-only advisor restriction on the save action itself. Use a route feature test for page access and any custom middleware that protects updates.
- Choose the smallest test that protects the contract — don't boot Laravel for a calculation, don't mock away the thing you're actually verifying.

Create with `php artisan make:test --pest {name}` (add `--unit` for unit tests); run with `php artisan test --compact --filter=...`.

---

## The Inertia Bridge (props, routing, reloads)

For Svelte screens, a Laravel controller returns a page name and view data. Inertia serializes the props and updates the page on subsequent visits.

### Routing

Routes live in Laravel (`routes/web.php`, `routes/settings.php`). Register resourceful controllers; use `Route::inertia()` for pages with no controller logic:

```php
Route::get('projects', [ProjectController::class, 'index'])->name('projects.index');
Route::post('projects', [ProjectController::class, 'store'])->name('projects.store');
Route::get('projects/{project}', [ProjectController::class, 'show'])->name('projects.show');

// Page with no backend logic — no controller needed:
Route::inertia('settings/appearance', 'settings/Appearance')->name('appearance.edit');
```

Page names map to files under `resources/js/pages/`. `projects/Index` → `resources/js/pages/projects/Index.svelte`. Match the casing the neighbouring pages already use.

Use typed Wayfinder helpers for Svelte links. Inside the Inertia area, pass the helper to `<Link>`:

```svelte
<script lang="ts">
    import { Link } from '@inertiajs/svelte';
    import { index, show } from '@/routes/projects';
</script>

<Link href={index()}>All projects</Link>
<Link href={show(project.id)}>{project.name}</Link>
```

`<Link>` performs an Inertia visit to another Inertia page. When the destination renders Blade or Livewire, use a plain anchor with the generated URL, such as `<a href={index().url}>` for a route that now serves Livewire. Wayfinder keeps both link styles tied to named Laravel routes.

### Shared data (auth user, flash, etc.)

Shared props for Inertia pages come from `HandleInertiaRequests::share()`:

```php
// app/Http/Middleware/HandleInertiaRequests.php
public function share(Request $request): array
{
    return [
        ...parent::share($request),
        'auth' => ['user' => $request->user()],
        'sidebarOpen' => ! $request->hasCookie('sidebar_state')
            || $request->cookie('sidebar_state') === 'true',
    ];
}
```

Read shared props anywhere with the Inertia `page` store. In Svelte 5, wrap the read in `$derived` so it stays reactive across visits:

```svelte
<script lang="ts">
    import { page } from '@inertiajs/svelte';

    const user = $derived(page.props.auth.user);
</script>
```

Keep `share()` lean and place page-specific data in that page's response.

### Minimize what crosses the wire

Every serialized prop is visible to the client. Initial visits receive the page props, and partial reloads can request a subset.

- Shape props with **Eloquent API Resources** or explicit arrays — never return a raw model with 30 columns when the card shows 3. Select only the columns the page renders (`->select(...)`, and `:id,name` on eager loads — always include the foreign key).
- **Eager-load every relationship a prop touches** (`->with('author')`). Enable `Model::preventLazyLoading(! app()->isProduction())` in `AppServiceProvider::boot()` so it throws in dev instead of shipping.
- Use `withCount('comments')` instead of loading a whole relation just to send its size.
- Do array transforms (`sort`, `filter`, `map`) on the client, not by shipping a second derived copy of the same data.
- Use **partial reloads** (`only` / `except`) so a re-visit re-fetches just the props that changed:

```svelte
<script lang="ts">
    import { router } from '@inertiajs/svelte';

    function refreshProjects() {
        router.reload({ only: ['projects'] });
    }
</script>
```

- For genuinely slow props, use **deferred props** (`Inertia::defer()`) so the page paints immediately and the heavy data streams in behind a skeleton.

```php
return Inertia::render('projects/Show', [
    'project' => $project,
    'activity' => Inertia::defer(fn () => $activityService->for($project)),
]);
```

```svelte
<script lang="ts">
    import { Deferred } from '@inertiajs/svelte';
</script>

<Deferred data="activity">
    {#snippet fallback()}
        <ActivitySkeleton />
    {/snippet}
    <ActivityFeed />
</Deferred>
```

- Assemble independent props in the controller without introducing a **server-side waterfall**. For genuinely independent, expensive reads, run them in parallel with `Concurrency::run([...])`.

> **Two different `defer`s — don't confuse them.** `Inertia::defer(fn () => ...)` is a *deferred prop* that streams to the client after first paint. Laravel's `defer(fn () => ...)` helper runs fire-and-forget work after the HTTP response is sent — reach for it instead of a queued job when the work is trivial and needn't survive a crash.

### Inertia v3 conveniences (reach for these before hand-rolling)

The protocol already solves most "make it feel fast" problems — don't rebuild them with `$effect` + `fetch`:

- **Prefetch on intent**: `<Link href={show(id)} prefetch>` warms the next page on hover/focus.
- **Instant visits**: render the target immediately with shared props while page props load behind it.
- **Optimistic updates**: `router.optimistic(...)` (also a prop on `<Form>` / `useForm`) applies the change locally and rolls back automatically if the request fails.
- **Below-the-fold data**: `<WhenVisible data="stats">` lazy-loads a prop when it scrolls into view; `<InfiniteScroll data="users">` paginates on scroll (server uses `Inertia::scroll()`).
- **Live data**: `usePoll(5000, { only: ['stats'] })` refreshes a prop on an interval and handles cleanup + inactive-tab throttling for you.
- **Layout data that changes per page**: export a `layout` object from a `<script module>` on the page (breadcrumbs, title) — see [Page components](#page-components-thin-like-the-controller).

---

## Blade, Livewire, and Alpine

### Livewire forms

Use `wire:submit="save"` for the form action and `wire:model` for ordinary inputs. Plain `wire:model` sends input values with the next action. Use `.live` when the server needs to respond during typing, such as a database search. For server validation on blur, use `.blur.live` with a field configured for live validation, such as a `#[Validate]` field.

- Keep a small, one-off form on the component. Extract a `Livewire\Form` under `app/Livewire/Forms` when fields and rules benefit from grouping or are reused.
- Authorize each write in the component action with the relevant policy or gate. Resolve the current user and household server-side. Earmark's HTTP advisor middleware checks request methods, so enforce the read-only role on the Livewire mutation itself and verify which custom middleware applies to updates.
- Validate in the action before calling the domain service or Laravel Action. Pass only the validated fields it needs. Keep submitted values available for correction after validation errors. Reset after a successful inline create, or redirect with Laravel session flash when leaving the page.
- Bind nested fields with `wire:model="form.name"` and show field errors with `@error('form.name')`. Scope save feedback with `wire:target="save"`.
- Keep persisted values authoritative on the server. Local totals, undo history, and other Alpine state can provide instant feedback. When Alpine owns an editable draft, pass it to the Livewire action at the submit boundary and validate it there. Give each editable field one owner.

This Livewire v4 example uses the same illustrative project action as the controller example above. Register the page inside the applicable authenticated route group:

```php
Route::livewire('/projects/create', \App\Livewire\CreateProject::class)
    ->name('projects.create');
```

```php
<?php // app/Livewire/Forms/ProjectForm.php

namespace App\Livewire\Forms;

use App\Enums\ProjectStatus;
use Illuminate\Validation\Rule;
use Livewire\Form;

class ProjectForm extends Form
{
    public string $name = '';

    public string $status = 'active';

    /** @return array<string, mixed> */
    protected function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('projects')],
            'status' => ['required', Rule::enum(ProjectStatus::class)],
        ];
    }
}
```

```php
<?php // app/Livewire/CreateProject.php

namespace App\Livewire;

use App\Actions\Project\CreateProject as CreateProjectAction;
use App\Livewire\Forms\ProjectForm;
use App\Models\Project;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

class CreateProject extends Component
{
    public ProjectForm $form;

    public function save(CreateProjectAction $createProject): void
    {
        Gate::authorize('create', Project::class);

        $createProject->handle($this->form->validate(), auth()->user());

        session()->flash('status', __('Project created.'));
        $this->redirectRoute('projects.index');
    }

    public function render(): View
    {
        return view('livewire.create-project');
    }
}
```

```blade
{{-- resources/views/livewire/create-project.blade.php --}}
<form wire:submit="save">
    <label for="project-name">Name</label>
    <input id="project-name" type="text" wire:model="form.name" required>

    @error('form.name')
        <p>{{ $message }}</p>
    @enderror

    <label for="project-status">Status</label>
    <select id="project-status" wire:model="form.status">
        @foreach (\App\Enums\ProjectStatus::cases() as $status)
            <option value="{{ $status->value }}">{{ $status->name }}</option>
        @endforeach
    </select>

    @error('form.status')
        <p>{{ $message }}</p>
    @enderror

    <button type="submit">Create project</button>
    <p role="status" wire:loading wire:target="save">Saving…</p>
</form>
```

[Livewire forms](https://livewire.laravel.com/docs/4.x/forms) · [Input update timing](https://livewire.laravel.com/docs/4.x/wire-model#customizing-update-timing) · [Livewire security](https://livewire.laravel.com/docs/4.x/security#middleware)

### Reusing a live preview

Give the saved Blade view explicit props such as `:lines` and `:totals`. Give a live browser preview the editor's current draft through Alpine. For a list that can add, remove, and move rows, use a stable row ID in Alpine's `x-for`. Svelte's keyed `{#each}` does the same job. When a shared Blade preview keeps a JavaScript-free saved page, it can use Blade's `@foreach` for saved rows and Alpine's `x-for` for live rows. A Svelte preview can take the same props from an Inertia editor or an Inertia saved page.

[Alpine keyed lists](https://alpinejs.dev/directives/for#keys) · [Svelte keyed lists](https://svelte.dev/docs/svelte/each#Keyed-each-blocks)

---

## Frontend / Svelte Rules

This is the core of the boundary: **Inertia props are server-owned truth; Svelte `$state` is client-owned.** Choosing the wrong side is the main source of stale UIs (treating a prop as mutable) or untrustworthy state (keeping something client-side that the backend must validate).

Use Svelte 5 runes in new Svelte code:

| Don't | Do |
|---|---|
| `export let project` | `let { project } = $props()` |
| `on:click={...}` | `onclick={...}` |
| `$: doubled = count * 2` | `const doubled = $derived(count * 2)` |
| `<slot name="foo" />` | `{#snippet foo()}...{/snippet}` + `{@render foo()}` |
| `writable` / `readable` for new work | `$state` on a class (see below) |

### The state decision: Inertia prop vs Svelte `$state`

Use an **Inertia prop** (server round-trip via a visit) when the state:
- must persist or hit the database
- involves auth, validation, or business rules
- must be trusted by the backend
- is the source of truth for what's saved

You never mutate a prop in place. You change server state by **visiting a route** (a form submit, a `router` visit, a `<Link>`), and the fresh prop comes back down.

Use **Svelte `$state`** (zero round-trip) when the state is:
- ephemeral and presentational — dropdown open/closed, active tab, modal visibility, hover, "show password"
- a mid-interaction transient — drag position, in-progress reorder, unsaved input keystrokes
- something a server request per change would make feel laggy

Use **both, bridged**, when an interaction needs instant local feedback *and* must eventually reach the server: drive the input with local `$state` (or `useForm`) and submit to a route on save. For instant-feeling writes, Inertia v3 **optimistic updates** apply the change locally and roll back automatically if the request fails.

**Rule of thumb:** if losing the value on refresh is fine and the backend doesn't care about it, it's `$state`. If the value is meaningful to the server, it's an Inertia prop changed via a visit.

### Where `$state` lives — three scopes, one primitive

`$state`, `$derived`, `$effect`, and `$inspect` work in `.svelte` *and* in `.svelte.ts`. That is the whole trick. A class field initialized with `$state` is the same reactive variable you'd write in a page script. The class is just a box.

Pick the smallest scope that fits. Details and the mental model are in the [pattern doc](./frontend-state-patterns.md).

| Scope | When | How |
|---|---|---|
| **Inline rune** | One or two fields, used only in this file | `let open = $state(false)` in the page/component script |
| **Local class instance** | The script is getting fat — D3, multi-step UI, fake/async client work, a page that shouldn't share | `FooState.svelte.ts` + `const foo = new FooState()` in that page |
| **Context store** | Descendants need the same instance across a component subtree | `setFooState()` in the nearest common ancestor. Use a persistent Inertia layout when the instance must survive Inertia visits. |

Create each mutable store inside its owning component tree so SSR requests get separate instances. Pass it as a prop to direct children or use context for a shared subtree. See [the SSR leak](./frontend-state-patterns.md#the-ssr-leak--never-export-a-module-level-instance).

Existing starter files (`theme.svelte.ts`, `twoFactorAuth.svelte.ts`, `currentUrl.svelte.ts`) are factory functions around module-level `$state`. Leave them. **New shared client state is a class + context.** Do not add another module-level `$state` singleton.

### Page components (thin, like the controller)

Page components live in `resources/js/pages/` and map 1:1 to `Inertia::render('...')` names. Keep them thin — they receive typed props, compose UI components, and wire up forms/visits. Push complex client logic into a `.svelte.ts` class, exactly as the controller pushes logic into services.

```svelte
<!-- resources/js/pages/projects/Index.svelte -->
<script module lang="ts">
    import { index } from '@/routes/projects';

    export const layout = {
        breadcrumbs: [{ title: 'Projects', href: index() }],
    };
</script>

<script lang="ts">
    import { Link } from '@inertiajs/svelte';
    import AppHead from '@/components/AppHead.svelte';
    import ProjectCard from '@/components/ProjectCard.svelte';
    import { create } from '@/routes/projects';
    import type { Project } from '@/types';

    let { projects }: { projects: Project[] } = $props();
</script>

<AppHead title="Projects" />

<div class="grid gap-4 md:grid-cols-3">
    {#each projects as project (project.id)}
        <ProjectCard {project} />
    {/each}
</div>

<Link href={create()}>New project</Link>
```

**Layouts** are assigned by the resolver in `resources/js/app.ts` (page-name prefix → `AppLayout` / `AuthLayout` / `[AppLayout, SettingsLayout]`). A page declares breadcrumbs and other layout props via a `<script module>` `layout` export — not by importing the layout into the page.

The persistent layout **is** the Svelte tree's parent. Pages swap underneath it on Inertia visits. That is why shared class stores are set in the layout, not in a page — a page-scoped `new FooState()` dies when you navigate away.

### Local class instance (the script got fat)

When a page has complex client-side state that never needs the server (a chat transcript, a wizard, drag-and-drop, a D3 chart, a canvas), extract it into a class in a colocated `.svelte.ts` file. Define the public shape first, then implement it.

```ts
// resources/js/pages/projects/BoardState.svelte.ts
interface BoardState {
    selectedId: string | null;
    query: string;
    select: (id: string) => void;
    clear: () => void;
}

export class BoardState implements BoardState {
    selectedId = $state<string | null>(null);
    query = $state('');

    readonly filteredCount = $derived.by(() => {
        // derived from other fields — not stored, not synced by $effect
        return this.query.length;
    });

    select = (id: string) => {
        this.selectedId = id;
    };

    clear = () => {
        this.selectedId = null;
        this.query = '';
    };
}
```

```svelte
<script lang="ts">
    import { BoardState } from './BoardState.svelte';

    const board = new BoardState();
</script>

<input bind:value={board.query} />
<button onclick={() => board.select(project.id)}>Select</button>
<p>{board.selectedId}</p>
```

Access fields on the instance. **Don't destructure reactive fields** (`const { query } = board`) — that snapshots the value and drops reactivity. Methods are fine to pass as `onclick={board.select}` because they're arrow functions on the class.

This instance is **page-local**. The board on `/projects` is not the board on `/projects/1`. If a sibling page or the layout needs the same object, that's a context store, not a second `new`.

### Shared client state — context (the store)

When descendants share the same client-only state, create it in their nearest common ancestor with `setContext` and read it below with `getContext`. A page can provide context to its editor and preview. A persistent Inertia layout is appropriate when the state should outlive an Inertia page visit. Use distinct keys where independent instances of the same type share a tree.

```ts
// resources/js/lib/stores/toastState.svelte.ts
import { getContext, setContext } from 'svelte';

type Toast = { id: string; msg: string; type: 'success' | 'error' };

interface ToastState {
    messages: Toast[];
    open: (msg: string, type?: Toast['type']) => void;
    dismiss: (id: string) => void;
}

class ToastStateClass implements ToastState {
    messages = $state<Toast[]>([]);

    open = (msg: string, type: Toast['type'] = 'success') => {
        this.messages.push({ id: crypto.randomUUID(), msg, type });
    };

    dismiss = (id: string) => {
        this.messages = this.messages.filter((t) => t.id !== id);
    };
}

const DEFAULT_KEY = '$_toast_state';

export const setToastState = (key = DEFAULT_KEY) => {
    return setContext(key, new ToastStateClass());
};

export const getToastState = (key = DEFAULT_KEY) => {
    return getContext<ToastState>(key);
};
```

```svelte
<!-- resources/js/layouts/AppLayout.svelte, the parent of authenticated Inertia pages -->
<script lang="ts">
    import { setToastState } from '@/lib/stores/toastState.svelte';

    setToastState();
</script>
```

```svelte
<!-- any descendant: a page, a card, a modal -->
<script lang="ts">
    import { getToastState } from '@/lib/stores/toastState.svelte';

    const toast = getToastState();
</script>

<button onclick={() => toast.open('Saved')}>Save</button>
```

Mount the toast *UI* in the same layout that sets the store, so `open()` has somewhere to render. Server-originated flash still flows through `initializeFlashToast()` → sonner; reuse that path for server flash. The toast class is for **client-originated** "I just did a thing locally" toasts.

Reserve context for genuinely client-originated shared state. **Server-originated shared state (auth user, flash) comes from Inertia shared props via `page.props`, not a class store.**

bits-ui primitives already use `setContext` / `getContext` internally (`components/ui/sidebar/context.ts`, dropdown, sheet). Don't fight those. Don't wrap them in a second parallel store.

### Forms (Inertia `<Form>` / `useForm`)

Forms submit to a Laravel route; validation errors come back from the Form Request and surface as `errors`. Prefer the `<Form>` component wired to a Wayfinder helper — it manages `processing`, `errors`, and reset for you. In Svelte 5 the default slot is a snippet:

```svelte
<script lang="ts">
    import { Form } from '@inertiajs/svelte';
    import ProjectController from '@/actions/App/Http/Controllers/ProjectController';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import InputError from '@/components/InputError.svelte';
</script>

<Form {...ProjectController.store.form()} options={{ preserveScroll: true }}>
    {#snippet children({ processing, errors })}
        <Input name="name" value="" required />
        <InputError message={errors.name} />
        <Button disabled={processing}>Create</Button>
    {/snippet}
</Form>
```

For programmatic control (multi-step, conditional fields, transforms before submit), use `useForm`:

```svelte
<script lang="ts">
    import { useForm } from '@inertiajs/svelte';
    import { store } from '@/routes/projects';

    const form = useForm({ name: '', status: 'active' });

    function submit(e: SubmitEvent) {
        e.preventDefault();
        form.post(store().url, { preserveScroll: true });
    }
</script>

<form onsubmit={submit}>
    <input bind:value={form.name} />
    {#if form.errors.name}<p>{form.errors.name}</p>{/if}
    <button disabled={form.processing}>Create</button>
</form>
```

- **The server is the validator.** Client-side `required`/`type` attributes are UX niceties; the Form Request is the gate.
- Bind the action with Wayfinder (`ProjectController.store.form()` or `store.form()`) so the method + URL stay typed.
- `errors` keys match the Form Request field names — render them with the shared `InputError` component.
- The `<Form>` snippet exposes more than `processing`/`errors`: `wasSuccessful`, `recentlySuccessful`, `isDirty`, `progress`, `defaults`, `reset`, `clearErrors`. Use the declarative reset props — `resetOnSuccess`, `resetOnError`, `setDefaultsOnSuccess` — instead of resetting by hand.
- For a request that must **not** trigger a page visit (typeahead, a background lookup hitting a JSON endpoint), use `useHttp` — same ergonomics as `useForm`, but it returns JSON instead of swapping props.

A class store can *call* `useHttp` / `router` from a method when the client work is complex enough to extract. It must not become a second place that owns server truth. After a write that matters, you still visit or reload so the prop comes back down.

### Component structure

- **One concept per component.** Compose pages from small components under `resources/js/components/` and primitives under `resources/js/components/ui/`.
- **Reuse the UI kit before writing new markup.** Buttons, inputs, dialogs, selects, etc. already exist. Extend them; don't copy-paste.
- **Offload complex logic, don't spawn components to hide it.** Server logic → controllers/services/actions. Client logic → a `.svelte.ts` class. Creating another `.svelte` file purely to split a script is the one-component-per-file tax the class pattern exists to avoid.
- **Svelte 5 runes everywhere in new code.** `$props()`, `onclick`, `$derived`, snippets.

### Side effects — `$effect` and Inertia router events

Setup/teardown for client systems (WebSockets, timers, DOM/canvas APIs, global listeners) belongs in `$effect` with a cleanup return, or in `onMount` when the work must not run on the server.

```ts
$effect(() => {
    const stop = router.on('flash', (event) => {
        const data = (event as CustomEvent).detail?.flash?.toast;
        if (data) toast[data.type](data.message);
    });

    return () => stop();
});
```

The existing `initializeFlashToast()` in `app.ts` shows how to register subscriptions at Inertia boot.

- **Don't use `$effect` to sync derived state.** If you can write `$derived`, write `$derived`. Storing a derivable value in `$state` and keeping it in sync with `$effect` is the #1 source of state drift.
- **Use `$effect` sparingly** — the same way you'd use `useEffect` sparingly. If a method can do the work at the call site (`sendMessage`, `select`), do it there.
- Guard `window` / `document` — SSR runs this code. `typeof window === 'undefined'` returns early.

### Bundle size (Vite)

- **Import icons and components directly, not from barrel files that re-export a kit.** Named icons from `@lucide/svelte/icons/...` as the existing pages already do.
- **Import Wayfinder helpers by name**, not as a namespace (`import { show, store } from '@/actions/...'`) — named imports tree-shake; a namespace import drags every route into the bundle.
- **Don't import a page-local class store from a distant page.** If two pages need the same *instance*, that's context, set in a layout. If they need the same *shape*, they can both `new` the class.

---

## Security Mandates

Treat Inertia props and Livewire public state as browser-visible. Authorize protected reads and writes through Laravel.

- **Never send a prop the user shouldn't see.** Props are embedded in the page HTML and readable in the browser. Shape reads with API Resources; omit internal columns, tokens, other users' data, and admin-only fields.
- **Validate input and authorize each write.** Controller writes use a Form Request and the relevant policy or gate. Livewire actions apply the policy or gate and validate their fields or Form object on the server.
- **Pass intended, validated fields to persistence.** Use `$request->validated()`, `$this->form->validate()`, or an explicit selection from the validated data. Keep Eloquent's mass-assignment protection in place.
- **Treat all submitted form values as untrusted.** Client-side HTML validation is UX only; the server rules run regardless.
- **Authorize page reads.** Check the resource and household before rendering protected state in an Inertia response, Blade page, or Livewire component.
- **Rate-limit auth and sensitive routes** with `throttle` middleware.
- **Encrypt secrets at rest**: tokens/API keys use the `encrypted` cast and sit in the model's `$hidden` array so they never serialize into a prop.
- Keep Laravel's web CSRF middleware. Inertia and Livewire handle their own request tokens. A traditional Blade POST form includes `@csrf`.
- **A class store is not a trust boundary.** Anything it holds can be edited in the browser. Never put a price, an ownership id, or a permission flag in `$state` and treat it as authoritative on the next request.

---

## Full-Stack Decision Tree

| What you're deciding | Answer |
|---|---|
| Which frontend fits? | Blade for read-only HTML, Livewire for routine server-driven forms and tables, Alpine for local behavior, Svelte + Inertia for substantial browser-owned workflows. |
| Where does routing live? | Laravel (`routes/*.php`). A Blade controller route, `Route::livewire()`, or an Inertia controller route renders the page. |
| How do I navigate across frontends? | Use ordinary links to named Laravel routes. Use Wayfinder on the Svelte side and `route()` on the Blade side. |
| Where does auth, validation, and data fetching live? | Laravel policies, server-side validation, and services. |
| Where does business logic live? | Domain services and Laravel Actions shared by controllers and Livewire components. |
| Where does a form validate and authorize? | Inertia uses a Form Request and policy. A Livewire action authorizes and validates its component fields or `Livewire\Form`. |
| How do props reach Svelte? | Serialized by Inertia; per-page from the controller, cross-cutting from `HandleInertiaRequests::share()`. Read with `page.props` inside `$derived`. |
| Is this state a prop or `$state`? | Server-meaningful / persisted / validated → Inertia prop (changed by visiting a route). Ephemeral / presentational / instant → `$state`. Bridge via a form submit or optimistic update when it's both. |
| How do I change server state? | Submit a Livewire action or post to a Laravel route from Inertia. Refresh the browser view from the server result. |
| Inline `$state`, local class, or context? | Start inline, extract complex local behavior to a `.svelte.ts` class, and use context when descendants need one instance. Put cross-page state in a persistent Inertia layout. |
| Where should a shared Svelte store be instantiated? | In its owning component or layout. A module-level instance can leak across SSR requests. |
| When do I extract a `.svelte.ts` class? | When client-only logic is complex enough to clutter the `<script>`. |
| Context vs Inertia shared props? | Context = client-originated shared state. Shared props (`page.props`) = server-originated shared state (auth, flash). |
| A prop is slow to compute — what do I do? | `Inertia::defer()` + a `<Deferred>`/`<WhenVisible>` skeleton; partial reloads (`only`) for re-fetches; `Concurrency::run()` for parallel independent reads. |
| `Inertia::defer()` vs `defer()`? | `Inertia::defer()` = a prop that streams after paint. Laravel `defer()` = fire-and-forget work after the response. |
| A prop bag loops over relations — how do I avoid N+1? | Eager-load with `with()` / `withCount()`, select only needed columns, and turn on `preventLazyLoading` in dev. |
| I need a request that doesn't swap the page | `useHttp` (JSON endpoint), not `useForm`/`<Form>`. |
| Make navigation feel instant | `<Link prefetch>`, instant visits, or optimistic updates — not a hand-rolled loading flag in a class store. |
| When do I reach for a plain controller response? | Use Blade views for server-rendered pages and JSON for API or standalone data requests. Use the appropriate response for webhooks and downloads. |
| How do I test a page? | Use route feature tests for access, `assertInertia` for Inertia responses, and Livewire component tests for form actions. Test shared domain behavior in services, actions, or policies. |

---

## File Structure Reference

The Livewire entries illustrate where code goes when a feature adopts it.

```
app/
  Http/
    Controllers/               # Thin Laravel entry points for Blade and Inertia
      ProjectController.php
    Requests/                  # Form Requests (validation + authorization)
      StoreProjectRequest.php
    Middleware/
      HandleInertiaRequests.php # Shared Inertia props (auth, flash, sidebar)
  Livewire/
    CreateProject.php          # Livewire component (when adopted)
    Forms/
      ProjectForm.php          # Livewire form fields and validation
  Actions/                     # lorisleiva/laravel-actions (bespoke tasks)
    Project/
      ArchiveCompletedProjects.php
  Services/                    # Domain service classes (core business logic)
    Project/
      ProjectService.php
  Policies/                    # Authorization
    ProjectPolicy.php

resources/
  views/
    app.blade.php              # Inertia root view
    layouts/                   # Blade / Livewire layouts when adopted
    livewire/                  # Views for class-based Livewire components
  js/
    app.ts                     # createInertiaApp: layout resolver, boot theme/flash
    pages/                     # One file per Inertia::render('...') page
      projects/
        Index.svelte
        Show.svelte
        Create.svelte
        BoardState.svelte.ts   # Page-local class store (colocated)
      settings/
        Profile.svelte
    layouts/                   # Persistent Inertia layouts — setContext lives here
      AppLayout.svelte
      AuthLayout.svelte
      app/
        AppSidebarLayout.svelte
    components/                # Reusable components
      ProjectCard.svelte
      InputError.svelte
      ui/                      # bits-ui primitives
        button/
        input/
        dialog/
    lib/
      stores/                  # Context-shared class stores (get/set + class)
        toastState.svelte.ts
        commandPaletteState.svelte.ts
      theme.svelte.ts          # Starter leftover — don't copy this shape for new stores
      flash-toast.ts           # Server flash → sonner
    routes/                    # Wayfinder named-route helpers (generated)
    actions/                   # Wayfinder controller-action helpers (generated)
    types/                     # Shared TS types (Auth, models, props)

routes/
  web.php
  settings.php
```

---

## Common Pitfalls

- Sending an Inertia visit to a Blade or Livewire page. Use an ordinary link at the route boundary.
- Assuming a Livewire action inherits the controller's Form Request or that an initial page access check authorizes later writes.
- Rendering a deferred / `WhenVisible` prop without handling its `undefined` state and skeleton first.
- Mutating a prop object in Svelte and expecting it to persist — props are server-owned; change them via a visit.
- Building a prop bag over lazy relations (N+1) — eager-load first.
- Sending a whole model as a prop when the page shows three fields — shape it, and remember the client can read all of it.
- v3 renames: use `router.cancelAll()` (not `router.cancel()`), and listen for `httpException` / `networkError` (not `invalid` / `exception`).
- Writing Svelte 4 syntax (`export let`, `on:click`, `$:`) in new files.
- Leaving a fat `<script>` in a page instead of extracting a class — the one-component-per-file rule is not a reason to dump D3 or a wizard into the page.
- `export const store = new FooState()` at module scope — SSR leak. Use `setContext` in a persistent layout.
- Instantiating a shared store in a *page* instead of a layout — the next Inertia visit destroys it; siblings never saw it.
- Destructuring `$state` fields off a class (`const { count } = counter`) — you snapshot the value and lose reactivity.
- Using Svelte 4 `writable`/`readable` for new client state. `$state` on a class is the house pattern. bits-ui internals may still use the old stores; leave those alone.
- Putting auth/flash into a class store. Those are Inertia shared props.
- Reaching for `$effect` to keep a stored value in sync with something you could `$derived`.

---

## Key Mental Model

1. **Laravel owns the saved state** and shares policies, services, and Actions across UI entry points.
2. **Blade renders saved data. Livewire handles server-driven interactions.** Alpine handles local interactions on those screens.
3. **Svelte + Inertia fits browser-heavy screens.** Inertia delivers Laravel data to the page, and Svelte owns the editable local draft.
4. **Every write is authorized and validated server-side.** Use the relevant policy and a Form Request, component rules, or a Livewire Form object.
5. **Scope client state to the screen that owns it.** Lift shared state to the nearest common ancestor and use a persistent Inertia layout only for state that lives across its visits.
