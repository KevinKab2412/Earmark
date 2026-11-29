<script module lang="ts">
    import { index } from '@/routes/household/transfers';

    export const layout = {
        breadcrumbs: [
            {
                title: 'Transfers',
                href: index(),
            },
        ],
    };
</script>

<script lang="ts">
    import { Form, router } from '@inertiajs/svelte';
    import TransferController from '@/actions/App/Http/Controllers/Household/TransferController';
    import ActionableEmptyState from '@/components/ActionableEmptyState.svelte';
    import AppHead from '@/components/AppHead.svelte';
    import ErrorSummary from '@/components/ErrorSummary.svelte';
    import Heading from '@/components/Heading.svelte';
    import InputError from '@/components/InputError.svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { Label } from '@/components/ui/label';

    type Transfer = {
        id: string;
        date: string;
        from: string | null;
        to: string;
        from_account_id: string | null;
        to_account_id: string | null;
        amount: number;
        amount_formatted: string;
        category_id: string | null;
        category: string | null;
        memo: string | null;
        goal_id: string | null;
        goal: string | null;
    };

    type SavingsGoal = { id: string; name: string; linked_account_id: string | null; status: string };

    let {
        transfers,
        accounts,
        categories,
        savingsGoals,
        defaults,
    }: {
        transfers: Transfer[];
        accounts: { id: string; name: string }[];
        categories: { id: string; name: string }[];
        savingsGoals: SavingsGoal[];
        defaults: { date: string; transfer_category_id: string | null };
    } = $props();

    let showForm = $state(false);
    let editingId = $state<string | null>(null);
    let newTransferDestinationId = $state('');
    let editErrors = $state<Record<string, string>>({});
    let editForm = $state({
        date: '',
        from_account_id: '',
        to_account_id: '',
        category_id: '',
        goal_id: '',
        amount: 0,
        memo: '',
    });

    const selectClass =
        'flex h-9 w-full rounded-md border border-input bg-background px-3 py-1 text-sm shadow-sm';

    function goalsForDestination(destinationAccountId: string, selectedGoalId = ''): SavingsGoal[] {
        return savingsGoals.filter((goal) =>
            (goal.status === 'active' || goal.id === selectedGoalId) &&
            (goal.linked_account_id === null || goal.linked_account_id === destinationAccountId),
        );
    }

    function startEdit(transfer: Transfer): void {
        editingId = transfer.id;
        editErrors = {};
        editForm = {
            date: transfer.date,
            from_account_id: transfer.from_account_id ?? '',
            to_account_id: transfer.to_account_id ?? '',
            category_id: transfer.category_id ?? defaults.transfer_category_id ?? '',
            goal_id: transfer.goal_id ?? '',
            amount: transfer.amount,
            memo: transfer.memo ?? '',
        };
    }

    function changeEditDestination(destinationAccountId: string): void {
        editForm.to_account_id = destinationAccountId;

        const selectedGoal = savingsGoals.find((goal) => goal.id === editForm.goal_id);

        if (selectedGoal?.linked_account_id && selectedGoal.linked_account_id !== destinationAccountId) {
            editForm.goal_id = '';
        }
    }

    function saveEdit(): void {
        if (editingId === null) {
            return;
        }

        router.patch(
            TransferController.update(editingId).url,
            {
                date: editForm.date,
                from_account_id: editForm.from_account_id,
                to_account_id: editForm.to_account_id,
                category_id: editForm.category_id,
                goal_id: editForm.goal_id || null,
                amount: Number(editForm.amount),
                memo: editForm.memo || null,
            },
            {
                preserveScroll: true,
                onError: (errors) => (editErrors = errors),
                onSuccess: () => {
                    editingId = null;
                    editErrors = {};
                },
            },
        );
    }
</script>

<AppHead title="Transfers" />

<div class="flex flex-col gap-4 px-6 py-5">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <Heading title="Transfers" />
        <Button
            type="button"
            data-test="open-create-transfer"
            onclick={() => (showForm = true)}
        >
                New transfer
            </Button>
    </div>

    {#if transfers.length === 0 && !showForm}
        <ActionableEmptyState
            title="No transfers yet"
            description="Use this to move money between accounts without affecting category budgets."
        >
            {#snippet action()}
                <Button
                    type="button"
                    data-test="empty-create-transfer"
                    onclick={() => (showForm = true)}
                >
                    New transfer
                </Button>
            {/snippet}
        </ActionableEmptyState>
    {:else if transfers.length > 0}
        <div class="overflow-x-auto rounded-xl border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left">
                    <tr>
                        <th class="px-4 py-3 font-medium">Date</th>
                        <th class="px-4 py-3 font-medium">From</th>
                        <th class="px-4 py-3 font-medium">To</th>
                        <th class="px-4 py-3 font-medium">Category</th>
                        <th class="px-4 py-3 text-right font-medium">Amount</th>
                        <th class="px-4 py-3"></th>
                    </tr>
                </thead>
                <tbody>
                    {#each transfers as transfer (transfer.id)}
                        <tr class="border-t">
                            <td class="px-4 py-3">{transfer.date}</td>
                            <td class="px-4 py-3">{transfer.from}</td>
                            <td class="px-4 py-3">{transfer.to}</td>
                            <td class="px-4 py-3">
                                {transfer.category ?? 'Transfer'}
                                {#if transfer.goal}
                                    <span class="block text-xs text-muted-foreground">Goal: {transfer.goal}</span>
                                {/if}
                            </td>
                            <td class="px-4 py-3 text-right font-mono">
                                {transfer.amount_formatted}
                            </td>
                            <td class="px-4 py-3 text-right">
                                <div class="flex justify-end gap-2">
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        onclick={() => startEdit(transfer)}
                                    >
                                        Edit
                                    </Button>
                                    <Form
                                        {...TransferController.destroy.form(
                                            transfer.id,
                                        )}
                                    >
                                        {#snippet children({ processing })}
                                            <Button
                                                type="submit"
                                                variant="destructive"
                                                size="sm"
                                                disabled={processing}
                                                data-test="destroy-transfer-{transfer.id}"
                                            >
                                                Delete
                                            </Button>
                                        {/snippet}
                                    </Form>
                                </div>
                            </td>
                        </tr>
                    {/each}
                </tbody>
            </table>
        </div>
    {/if}

    {#if editingId !== null}
        <div class="max-w-lg space-y-4 rounded-xl border p-4" data-test="edit-transfer">
            <h2 class="font-semibold">Edit transfer</h2>
            <ErrorSummary
                errors={Object.entries(editErrors).map(([fieldId, message]) => ({ fieldId, message }))}
            />
            <div class="grid gap-2">
                <Label for="edit-date">Date</Label>
                <Input id="edit-date" type="date" bind:value={editForm.date} />
                <InputError message={editErrors.date} />
            </div>
            <div class="grid gap-2">
                <Label for="edit-from">From account</Label>
                <select id="edit-from" class={selectClass} bind:value={editForm.from_account_id}>
                    {#each accounts as account (account.id)}
                        <option value={account.id}>{account.name}</option>
                    {/each}
                </select>
                <InputError message={editErrors.from_account_id} />
            </div>
            <div class="grid gap-2">
                <Label for="edit-to">To account</Label>
                <select id="edit-to" class={selectClass} value={editForm.to_account_id} onchange={(event) => changeEditDestination(event.currentTarget.value)}>
                    {#each accounts as account (account.id)}
                        <option value={account.id}>{account.name}</option>
                    {/each}
                </select>
                <InputError message={editErrors.to_account_id} />
            </div>
            <div class="grid gap-2">
                <Label for="edit-category">Category</Label>
                <select id="edit-category" class={selectClass} bind:value={editForm.category_id}>
                    {#each categories as category (category.id)}
                        <option value={category.id}>{category.name}</option>
                    {/each}
                </select>
                <InputError message={editErrors.category_id} />
            </div>
            <div class="grid gap-2">
                <Label for="edit-goal">Counts toward savings goal</Label>
                <select id="edit-goal" class={selectClass} bind:value={editForm.goal_id}>
                    <option value="">None</option>
                    {#each goalsForDestination(editForm.to_account_id, editForm.goal_id) as goal (goal.id)}
                        <option value={goal.id}>{goal.name}{goal.status !== 'active' ? ` (${goal.status})` : ''}</option>
                    {/each}
                </select>
                <InputError message={editErrors.goal_id} />
                <p class="text-xs text-muted-foreground">Account-linked goals use the destination balance. Category-linked goals add this transfer to the category amount.</p>
            </div>
            <div class="grid gap-2">
                <Label for="edit-amount">Amount (cents)</Label>
                <Input id="edit-amount" type="number" min="1" step="1" bind:value={editForm.amount} />
                <InputError message={editErrors.amount} />
            </div>
            <div class="grid gap-2">
                <Label for="edit-memo">Memo (optional)</Label>
                <Input id="edit-memo" bind:value={editForm.memo} />
            </div>
            <div class="flex justify-end gap-2">
                <Button type="button" variant="ghost" onclick={() => (editingId = null)}>Cancel</Button>
                <Button type="button" onclick={saveEdit} data-test="save-transfer">Save</Button>
            </div>
        </div>
    {/if}

    {#if showForm}
        <Form
            {...TransferController.store.form()}
            class="max-w-lg space-y-4 rounded-xl border p-4"
        >
            {#snippet children({ errors, processing })}
                <h2 class="font-semibold">Transfer funds</h2>
                <ErrorSummary
                    errors={Object.entries(errors).map(([fieldId, message]) => ({
                        fieldId,
                        message,
                    }))}
                />

                <div class="grid gap-2">
                    <Label for="date">Date</Label>
                    <Input
                        id="date"
                        name="date"
                        type="date"
                        required
                        value={defaults.date}
                    />
                    <InputError message={errors.date} />
                </div>

                <div class="grid gap-2">
                    <Label for="from_account_id">From account</Label>
                    <select
                        id="from_account_id"
                        name="from_account_id"
                        required
                        class={selectClass}
                    >
                        <option value="">Select source</option>
                        {#each accounts as account (account.id)}
                            <option value={account.id}>{account.name}</option>
                        {/each}
                    </select>
                    <InputError message={errors.from_account_id} />
                </div>

                <div class="grid gap-2">
                    <Label for="to_account_id">To account</Label>
                    <select
                        id="to_account_id"
                        name="to_account_id"
                        required
                        class={selectClass}
                        bind:value={newTransferDestinationId}
                    >
                        <option value="">Select destination</option>
                        {#each accounts as account (account.id)}
                            <option value={account.id}>{account.name}</option>
                        {/each}
                    </select>
                    <InputError message={errors.to_account_id} />
                </div>

                <div class="grid gap-2">
                    <Label for="category_id">Transfer category</Label>
                    <select id="category_id" name="category_id" required class={selectClass} value={defaults.transfer_category_id ?? ''}>
                        <option value="">Select transfer type</option>
                        {#each categories as category (category.id)}
                            <option value={category.id}>{category.name}</option>
                        {/each}
                    </select>
                    <InputError message={errors.category_id} />
                </div>

                <div class="grid gap-2">
                    <Label for="goal_id">Counts toward savings goal</Label>
                    <select id="goal_id" name="goal_id" class={selectClass}>
                        <option value="">None</option>
                        {#each goalsForDestination(newTransferDestinationId) as goal (goal.id)}
                            <option value={goal.id}>{goal.name}</option>
                        {/each}
                    </select>
                    <InputError message={errors.goal_id} />
                    <p class="text-xs text-muted-foreground">Account-linked goals use the destination balance. Category-linked goals add this transfer to the category amount.</p>
                </div>

                <div class="grid gap-2">
                    <Label for="amount">Amount (cents)</Label>
                    <Input
                        id="amount"
                        name="amount"
                        type="number"
                        min="1"
                        step="1"
                        required
                    />
                    <InputError message={errors.amount} />
                </div>

                <div class="grid gap-2">
                    <Label for="memo">Memo (optional)</Label>
                    <Input id="memo" name="memo" />
                    <InputError message={errors.memo} />
                </div>

                <div class="flex justify-end gap-2">
                    <Button
                        type="button"
                        variant="ghost"
                        onclick={() => (showForm = false)}
                    >
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        disabled={processing}
                        data-test="submit-create-transfer"
                    >
                        Transfer
                    </Button>
                </div>
            {/snippet}
        </Form>
    {/if}
</div>
