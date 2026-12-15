<script lang="ts">
    import { Link } from '@inertiajs/svelte';
    import ArrowLeft from '@lucide/svelte/icons/arrow-left';
    import ChevronLeft from '@lucide/svelte/icons/chevron-left';
    import ChevronRight from '@lucide/svelte/icons/chevron-right';
    import AppHead from '@/components/AppHead.svelte';
    import TransactionController from '@/actions/App/Http/Controllers/Household/TransactionController';
    import { index } from '@/routes/household/plan';
    import { show } from '@/routes/household/plan/categories';

    type Period = { year: number; month: number };
    type Transaction = {
        id: string;
        date: string;
        payee: string;
        account: string | null;
        amount: string;
        split: boolean;
    };

    let {
        category, period, monthLabel, previous, next, budget, transactions,
    }: {
        category: { id: string; name: string; icon: string | null };
        period: Period;
        monthLabel: string;
        previous: Period | null;
        next: Period | null;
        budget: { planned: string; activity: string; available: string } | null;
        transactions: { data: Transaction[]; current_page: number; prev_page_url: string | null; next_page_url: string | null };
    } = $props();

    const dateFormatter = new Intl.DateTimeFormat('en-CA', { dateStyle: 'medium', timeZone: 'UTC' });
    const monthButton = 'inline-flex size-9 items-center justify-center rounded-md border hover:bg-muted';
</script>

<AppHead title={category.name} />

<div class="mx-auto flex w-full max-w-5xl flex-col gap-5 p-4 sm:p-6">
    <Link href={index({ query: period }).url} class="inline-flex w-fit items-center gap-2 text-sm text-muted-foreground hover:text-foreground">
        <ArrowLeft class="size-4" aria-hidden="true" />
        Budget
    </Link>

    <header class="flex flex-wrap items-center justify-between gap-4">
        <h1 id="budget-category-name" class="flex min-w-0 items-center gap-2 text-2xl font-semibold">
            {#if category.icon}<span aria-hidden="true">{category.icon}</span>{/if}
            <span class="break-words">{category.name}</span>
        </h1>
        <nav aria-label="Category month" class="flex items-center gap-3">
            {#if previous}
                <Link href={show(category.id, { query: previous }).url} class={monthButton} aria-label="Previous month">
                    <ChevronLeft class="size-4" aria-hidden="true" />
                </Link>
            {/if}
            <span class="min-w-28 text-center text-sm font-medium tabular-nums">{monthLabel}</span>
            {#if next}
                <Link href={show(category.id, { query: next }).url} class={monthButton} aria-label="Next month">
                    <ChevronRight class="size-4" aria-hidden="true" />
                </Link>
            {/if}
        </nav>
    </header>

    {#if budget}
        <dl class="grid grid-cols-3 gap-3 rounded-xl border bg-card p-3 sm:p-4">
            {#each [['Planned', budget.planned], ['Activity', budget.activity], ['Available', budget.available]] as [label, amount] (label)}
                <div>
                    <dt class="text-xs text-muted-foreground">{label}</dt>
                    <dd class="mt-1 text-sm font-semibold tabular-nums sm:text-base">{amount}</dd>
                </div>
            {/each}
        </dl>
    {/if}

    <section class="rounded-xl border bg-card" aria-labelledby="category-transactions-heading">
        <h2 id="category-transactions-heading" class="border-b px-4 py-3 font-semibold">Transactions</h2>
        {#if transactions.data.length}
            <ul class="divide-y" aria-label="Transactions">
                {#each transactions.data as transaction (transaction.id)}
                    <li class="flex items-start justify-between gap-3 px-4 py-3 text-sm">
                    <Link
                        href={TransactionController.show(transaction.id, {
                            query: {
                                from_category_id: category.id,
                                year: period.year,
                                month: period.month,
                                page: transactions.current_page > 1 ? transactions.current_page : undefined,
                            },
                        }).url}
                        class="flex w-full items-start justify-between gap-3 rounded-md text-left outline-none hover:bg-muted/50 focus-visible:ring-2 focus-visible:ring-ring"
                        data-test="budget-transaction-link"
                    >
                        <span class="min-w-0">
                            <span class="block break-words font-medium">{transaction.payee}</span>
                            <span class="block text-xs text-muted-foreground">
                                <time datetime={transaction.date}>{dateFormatter.format(new Date(transaction.date))}</time>
                                {#if transaction.account} · {transaction.account}{/if}
                                {#if transaction.split} · Split{/if}
                            </span>
                        </span>
                        <span class="shrink-0 tabular-nums">{transaction.amount}</span>
                    </Link>
                    </li>
                {/each}
            </ul>
            {#if transactions.prev_page_url || transactions.next_page_url}
                <nav aria-label="Transaction pages" class="flex justify-end gap-4 border-t p-4 text-sm">
                    {#if transactions.prev_page_url}
                        <Link href={transactions.prev_page_url} class="underline">Previous page</Link>
                    {/if}
                    {#if transactions.next_page_url}
                        <Link href={transactions.next_page_url} class="underline">Next page</Link>
                    {/if}
                </nav>
            {/if}
        {:else}
            <p class="p-6 text-center text-sm text-muted-foreground">No transactions in {monthLabel}.</p>
        {/if}
    </section>
</div>
