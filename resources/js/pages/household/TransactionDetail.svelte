<script module lang="ts">
    import { index } from '@/routes/household/transactions';

    export const layout = {
        breadcrumbs: [
            {
                title: 'Transactions',
                href: index(),
            },
        ],
    };
</script>

<script lang="ts">
    import { Link, router } from '@inertiajs/svelte';
    import { untrack } from 'svelte';
    import ArrowLeft from '@lucide/svelte/icons/arrow-left';
    import AppHead from '@/components/AppHead.svelte';
    import ErrorSummary from '@/components/ErrorSummary.svelte';
    import InputError from '@/components/InputError.svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { Label } from '@/components/ui/label';
    import PayeeRuleController from '@/actions/App/Http/Controllers/Household/PayeeRuleController';
    import TransactionController from '@/actions/App/Http/Controllers/Household/TransactionController';
    import TransferController from '@/actions/App/Http/Controllers/Household/TransferController';

    type CategoryOption = { id: string; name: string; direction: string | null };
    type Split = { categoryId: string | null; amount: number; memo: string | null };
    type Transaction = {
        id: string;
        date: string;
        accountId: string | null;
        account: string | null;
        payee: string;
        categoryId: string | null;
        amount: number;
        amountFormatted: string;
        memo: string | null;
        cleared: boolean;
        reviewed: boolean;
        isSplit: boolean;
        splits: Split[];
    };
    type Transfer = {
        id: string;
        date: string;
        from: string | null;
        to: string | null;
        fromAccountId: string;
        toAccountId: string;
        amount: number;
        categoryId: string | null;
        memo: string | null;
        goalId: string | null;
    };
    type MatchingRule = {
        id: string;
        name: string | null;
        label: string;
        pattern: string;
        enabled: boolean;
        categoryId: string | null;
        renameTo: string | null;
        hideFromReports: boolean;
        markForReview: boolean;
        autoApply: boolean;
    };
    type RuleDraft = {
        id: string | null;
        name: string;
        pattern: string;
        enabled: boolean;
        categoryId: string;
        renameTo: string;
        hideFromReports: boolean;
        markForReview: boolean;
        autoApply: boolean;
    };

    let {
        transaction,
        transfer,
        matchingRule,
        categories,
        transferCategories,
        backHref,
    }: {
        transaction: Transaction;
        transfer: Transfer | null;
        matchingRule: MatchingRule | null;
        categories: CategoryOption[];
        transferCategories: CategoryOption[];
        backHref: string;
    } = $props();

    const selectClass = 'flex h-9 w-full rounded-md border border-input bg-background px-3 py-1 text-sm shadow-sm';
    const dateFormatter = new Intl.DateTimeFormat('en-CA', { dateStyle: 'medium', timeZone: 'UTC' });
    let categoryId = $state(untrack(() => transaction.categoryId ?? ''));
    let categoryErrors = $state<Record<string, string>>({});
    let transferCategoryId = $state(untrack(() => transfer?.categoryId ?? ''));
    let transferErrors = $state<Record<string, string>>({});
    let splitDraft = $state(untrack(() => transaction.splits.map((split) => ({ ...split }))));
    let splitErrors = $state<Record<string, string>>({});
    let showRuleEditor = $state(false);
    let savingRule = $state(false);
    let ruleErrors = $state<Record<string, string>>({});
    let ruleDraft = $state<RuleDraft>(untrack(() => ({
        id: null,
        name: '',
        pattern: transaction.payee,
        enabled: true,
        categoryId: '',
        renameTo: '',
        hideFromReports: false,
        markForReview: false,
        autoApply: true,
    })));

    function saveCategory(): void {
        router.patch(
            TransactionController.update(transaction.id).url,
            {
                date: transaction.date,
                account_id: transaction.accountId,
                payee: transaction.payee,
                category_id: categoryId || null,
                amount: transaction.amount,
                memo: transaction.memo,
                cleared: transaction.cleared,
                reviewed: transaction.reviewed,
            },
            {
                preserveScroll: true,
                onError: (errors) => (categoryErrors = errors),
                onSuccess: () => (categoryErrors = {}),
            },
        );
    }

    function saveTransferCategory(): void {
        if (transfer === null) {
            return;
        }

        router.patch(
            TransferController.update(transfer.id).url,
            {
                date: transfer.date,
                from_account_id: transfer.fromAccountId,
                to_account_id: transfer.toAccountId,
                category_id: transferCategoryId,
                amount: transfer.amount,
                memo: transfer.memo,
                goal_id: transfer.goalId,
            },
            {
                preserveScroll: true,
                onError: (errors) => (transferErrors = errors),
                onSuccess: () => (transferErrors = {}),
            },
        );
    }

    function addSplit(): void {
        splitDraft = [...splitDraft, { categoryId: null, amount: 0, memo: null }];
    }

    function removeSplit(index: number): void {
        splitDraft = splitDraft.filter((_, splitIndex) => splitIndex !== index);
    }

    function saveSplits(): void {
        router.post(
            TransactionController.split(transaction.id).url,
            {
                splits: splitDraft.map((split) => ({
                    category_id: split.categoryId || null,
                    amount: Number(split.amount),
                    memo: split.memo || null,
                })),
            },
            {
                preserveScroll: true,
                onError: (errors) => (splitErrors = errors),
                onSuccess: () => (splitErrors = {}),
            },
        );
    }

    function startRuleEdit(): void {
        ruleErrors = {};
        ruleDraft = matchingRule
            ? {
                  id: matchingRule.id,
                  name: matchingRule.name ?? '',
                  pattern: matchingRule.pattern,
                  enabled: matchingRule.enabled,
                  categoryId: matchingRule.categoryId ?? '',
                  renameTo: matchingRule.renameTo ?? '',
                  hideFromReports: matchingRule.hideFromReports,
                  markForReview: matchingRule.markForReview,
                  autoApply: matchingRule.autoApply,
              }
            : {
                  id: null,
                  name: '',
                  pattern: transaction.payee,
                  enabled: true,
                  categoryId: categoryId,
                  renameTo: '',
                  hideFromReports: false,
                  markForReview: false,
                  autoApply: true,
              };
        showRuleEditor = true;
    }

    function saveRule(): void {
        savingRule = true;
        const payload = {
            name: ruleDraft.name || null,
            pattern: ruleDraft.pattern,
            enabled: ruleDraft.enabled,
            category_id: ruleDraft.categoryId || null,
            rename_to: ruleDraft.renameTo || null,
            hide_from_reports: ruleDraft.hideFromReports,
            mark_for_review: ruleDraft.markForReview,
            auto_apply: ruleDraft.autoApply,
        };
        const options = {
            preserveScroll: true,
            onError: (errors: Record<string, string>) => (ruleErrors = errors),
            onSuccess: () => {
                showRuleEditor = false;
                ruleErrors = {};
            },
            onFinish: () => (savingRule = false),
        };

        if (ruleDraft.id) {
            router.patch(PayeeRuleController.update(ruleDraft.id).url, payload, options);
        } else {
            router.post(PayeeRuleController.storeInline.url(), payload, options);
        }
    }
</script>

<AppHead title={`Transaction · ${transaction.payee}`} />

<div class="mx-auto flex w-full max-w-3xl flex-col gap-5 p-4 sm:p-6">
    <Link href={backHref} class="inline-flex w-fit items-center gap-2 text-sm text-muted-foreground hover:text-foreground">
        <ArrowLeft class="size-4" aria-hidden="true" />
        Back
    </Link>

    <header class="rounded-xl border bg-card p-5">
        <p class="text-sm text-muted-foreground">{transfer ? 'Transfer' : 'Transaction'}</p>
        <h1 class="mt-1 break-words text-2xl font-semibold">{transaction.payee}</h1>
        <div class="mt-2 flex flex-wrap items-center justify-between gap-3 text-sm">
            <span class="text-muted-foreground">
                <time datetime={transaction.date}>{dateFormatter.format(new Date(transaction.date))}</time>
                {#if transfer}
                    · {transfer.from ?? '—'} to {transfer.to ?? '—'}
                {:else if transaction.account}
                    · {transaction.account}
                {/if}
            </span>
            <span class="font-semibold tabular-nums">{transaction.amountFormatted}</span>
        </div>
        {#if transaction.memo}
            <p class="mt-3 text-sm text-muted-foreground">{transaction.memo}</p>
        {/if}
    </header>

    {#if transfer}
        <section class="rounded-xl border bg-card p-5" aria-labelledby="transfer-category-heading">
            <h2 id="transfer-category-heading" class="font-semibold">Transfer category</h2>
            <p class="mt-1 text-sm text-muted-foreground">This category is shared by both sides of the transfer.</p>
            <div class="mt-4 grid gap-3 sm:grid-cols-[1fr_auto] sm:items-end">
                <div class="grid gap-2">
                    <Label for="transfer-category">Category</Label>
                    <select id="transfer-category" class={selectClass} bind:value={transferCategoryId}>
                        {#each transferCategories as category (category.id)}
                            <option value={category.id}>{category.name}</option>
                        {/each}
                    </select>
                    <InputError message={transferErrors.category_id} />
                </div>
                <Button type="button" onclick={saveTransferCategory} data-test="save-transaction-category">Save category</Button>
            </div>
        </section>
    {:else if transaction.isSplit}
        <section class="rounded-xl border bg-card p-5" aria-labelledby="split-category-heading">
            <h2 id="split-category-heading" class="font-semibold">Split categories</h2>
            <p class="mt-1 text-sm text-muted-foreground">Edit the category and amount for each part of this transaction. Amounts are in cents and must add up to {transaction.amountFormatted}.</p>
            <ErrorSummary errors={Object.entries(splitErrors).map(([fieldId, message]) => ({ fieldId, message }))} />
            <div class="mt-4 space-y-3">
                {#each splitDraft as split, index (index)}
                    <div class="grid gap-2 rounded-lg border p-3 sm:grid-cols-[1fr_140px_auto] sm:items-end">
                        <div class="grid gap-2">
                            <Label for={`split-category-${index}`}>Category</Label>
                            <select id={`split-category-${index}`} class={selectClass} bind:value={split.categoryId}>
                                <option value="">(none)</option>
                                {#each categories as category (category.id)}
                                    <option value={category.id}>{category.name}</option>
                                {/each}
                            </select>
                        </div>
                        <div class="grid gap-2">
                            <Label for={`split-amount-${index}`}>Amount (cents)</Label>
                            <Input id={`split-amount-${index}`} type="number" step="1" bind:value={split.amount} />
                            <InputError message={splitErrors[`splits.${index}.amount`]} />
                        </div>
                        <Button type="button" variant="ghost" onclick={() => removeSplit(index)} aria-label={`Remove split ${index + 1}`}>Remove</Button>
                    </div>
                {/each}
            </div>
            <div class="mt-4 flex flex-wrap justify-end gap-2">
                <Button type="button" variant="outline" onclick={addSplit}>Add category</Button>
                <Button type="button" onclick={saveSplits} data-test="save-transaction-category">Save categories</Button>
            </div>
        </section>
    {:else}
        <section class="rounded-xl border bg-card p-5" aria-labelledby="transaction-category-heading">
            <h2 id="transaction-category-heading" class="font-semibold">Transaction category</h2>
            <div class="mt-4 grid gap-3 sm:grid-cols-[1fr_auto] sm:items-end">
                <div class="grid gap-2">
                    <Label for="transaction-category">Category</Label>
                    <select id="transaction-category" class={selectClass} bind:value={categoryId}>
                        <option value="">(none)</option>
                        {#each categories.filter((category) => category.direction !== 'transfer' || category.id === transaction.categoryId) as category (category.id)}
                            <option value={category.id}>{category.name}</option>
                        {/each}
                    </select>
                    <InputError message={categoryErrors.category_id} />
                </div>
                <Button type="button" onclick={saveCategory} data-test="save-transaction-category">Save category</Button>
            </div>
        </section>

        <section class="rounded-xl border bg-card p-5" aria-labelledby="matching-rule-heading">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 id="matching-rule-heading" class="font-semibold">Payee rule</h2>
                    {#if matchingRule}
                        <p class="mt-1 text-sm text-muted-foreground">Active rule “{matchingRule.label}” currently matches this payee.</p>
                    {:else}
                        <p class="mt-1 text-sm text-muted-foreground">No active payee rule currently matches this payee.</p>
                    {/if}
                </div>
                <Button type="button" variant="outline" onclick={startRuleEdit} data-test="edit-matching-rule">
                    {matchingRule ? 'Edit matching rule' : 'Create a rule'}
                </Button>
            </div>
            {#if showRuleEditor}
                <div class="mt-5 space-y-4 border-t pt-4" data-test="payee-rule-editor">
                    <p class="text-sm text-muted-foreground">Change this transaction with the category above. Rule changes affect future payee matches.</p>
                    <ErrorSummary errors={Object.entries(ruleErrors).map(([fieldId, message]) => ({ fieldId, message }))} />
                    <div class="grid gap-2">
                        <Label for="rule-name">Name (optional)</Label>
                        <Input id="rule-name" bind:value={ruleDraft.name} />
                    </div>
                    <div class="grid gap-2">
                        <Label for="rule-pattern">Matches payee containing</Label>
                        <Input id="rule-pattern" bind:value={ruleDraft.pattern} />
                        <InputError message={ruleErrors.pattern} />
                    </div>
                    <div class="grid gap-2">
                        <Label for="rule-rename">Rename to (optional)</Label>
                        <Input id="rule-rename" bind:value={ruleDraft.renameTo} />
                    </div>
                    <div class="grid gap-2">
                        <Label for="rule-category">Set category</Label>
                        <select id="rule-category" class={selectClass} bind:value={ruleDraft.categoryId}>
                            <option value="">(no change)</option>
                            {#each categories as category (category.id)}
                                <option value={category.id}>{category.name}</option>
                            {/each}
                        </select>
                    </div>
                    <div class="flex flex-col gap-2 text-sm">
                        <label class="flex items-center gap-2"><input type="checkbox" bind:checked={ruleDraft.hideFromReports} /> Hide matches from reports</label>
                        <label class="flex items-center gap-2"><input type="checkbox" bind:checked={ruleDraft.markForReview} /> Mark matches for review</label>
                        <label class="flex items-center gap-2"><input type="checkbox" bind:checked={ruleDraft.enabled} /> Enabled</label>
                        <label class="flex items-center gap-2"><input type="checkbox" bind:checked={ruleDraft.autoApply} /> Suggest automatically on new entries</label>
                    </div>
                    <div class="flex justify-end gap-2">
                        <Button type="button" variant="ghost" onclick={() => (showRuleEditor = false)} disabled={savingRule}>Cancel</Button>
                        <Button type="button" onclick={saveRule} disabled={savingRule} data-test="save-payee-rule">{savingRule ? 'Saving…' : 'Save rule'}</Button>
                    </div>
                </div>
            {/if}
        </section>
    {/if}
</div>
