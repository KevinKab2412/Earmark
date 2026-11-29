<script lang="ts">
    let {
        class: className = '',
        ...rest
    }: {
        class?: string;
        [key: string]: unknown;
    } = $props();
</script>

<svg
    xmlns="http://www.w3.org/2000/svg"
    viewBox="0 0 120 120"
    class={className}
    aria-hidden="true"
    {...rest}
>
    <rect class="mark-tile" x="4" y="4" width="112" height="112" rx="30" />
    <g transform="rotate(12 80 35)">
        <rect class="mark-cash-back" x="64" y="15" width="29" height="42" rx="3" />
        <path class="mark-cash-detail" d="M70 25h17M70 31h17" />
        <circle class="mark-cash-detail" cx="78.5" cy="42" r="5" />
    </g>
    <g transform="rotate(-8 66 39)">
        <rect class="mark-cash-front" x="47" y="22" width="37" height="41" rx="3" />
        <path class="mark-cash-detail" d="M53 30h16M53 35h16" />
        <circle class="mark-cash-detail" cx="71" cy="47" r="6" />
    </g>
    <path class="mark-envelope" d="M17 51h86v46a8 8 0 0 1-8 8H25a8 8 0 0 1-8-8z" />
    <path class="mark-envelope-fold" d="m18 55 42 29 42-29" />
    <path class="mark-envelope-edge" d="m19 98 28-22m54 22L73 76" />
</svg>

<style>
    .mark-tile {
        fill: #2c765e;
    }

    .mark-cash-back {
        fill: #f5d28a;
        stroke: #fffefa;
        stroke-width: 2.4px;
    }

    .mark-cash-front {
        fill: #dce9e0;
        stroke: #fffefa;
        stroke-width: 2.4px;
    }

    .mark-cash-detail {
        fill: none;
        stroke: #235d49;
        stroke-linecap: round;
        stroke-width: 2px;
    }

    .mark-envelope {
        fill: #fffefa;
        stroke: #235d49;
        stroke-linejoin: round;
        stroke-width: 2.5px;
    }

    .mark-envelope-fold {
        fill: none;
        stroke: #2c765e;
        stroke-linecap: round;
        stroke-linejoin: round;
        stroke-width: 4px;
    }

    .mark-envelope-edge {
        fill: none;
        stroke: #adc8b8;
        stroke-linecap: round;
        stroke-width: 3px;
    }

    :global(.dark) .mark-tile {
        fill: #1b5946;
    }

    :global(.dark) .mark-cash-back,
    :global(.dark) .mark-cash-front {
        stroke: #f2f7f4;
    }

    :global(.dark) .mark-cash-detail,
    :global(.dark) .mark-envelope-fold {
        stroke: #1b5946;
    }

    :global(.dark) .mark-envelope {
        fill: #e8f0eb;
        stroke: #1b5946;
    }

    :global(.dark) .mark-envelope-edge {
        stroke: #94b7a5;
    }
</style>
