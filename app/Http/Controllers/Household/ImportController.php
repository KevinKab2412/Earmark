<?php

namespace App\Http\Controllers\Household;

use App\Actions\Import\PromoteStatementImport;
use App\Actions\Import\StageCsvStatementImport;
use App\Actions\Import\StageStructuredStatementImport;
use App\Actions\Import\UpdateStatementReview;
use App\Concerns\ResolvesHousehold;
use App\Http\Controllers\Controller;
use App\Http\Requests\Household\StoreStatementImportRequest;
use App\Http\Requests\Household\StoreStructuredStatementImportRequest;
use App\Http\Requests\Household\UpdateStatementReviewRequest;
use App\Models\StagedTransaction;
use App\Models\StatementUpload;
use App\Services\Import\CsvImportNormalizer;
use App\Services\Import\TransferMatchSuggestionService;
use App\Support\Import\NormalizationResult;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ImportController extends Controller
{
    use ResolvesHousehold;

    public function __construct(
        private TransferMatchSuggestionService $transferMatches,
    ) {}

    public function index(Request $request): Response
    {
        $household = $this->household($request);

        return Inertia::render('household/Import', [
            'accounts' => $household->accounts()->where('archived', false)->orderBy('name')->get(['id', 'name']),
            'dateFormats' => collect(array_keys(CsvImportNormalizer::DATE_FORMATS))
                ->map(fn (string $label): array => ['value' => $label, 'label' => $label])
                ->values(),
        ]);
    }

    public function store(StoreStatementImportRequest $request, StageCsvStatementImport $action): RedirectResponse
    {
        ['upload' => $upload, 'result' => $result] = $action->handle($request->validated(), $request->user(), $this->household($request));

        $this->flashStagingResult($upload, $result);

        return to_route('household.import.review', $upload);
    }

    public function storeStructured(StoreStructuredStatementImportRequest $request, StageStructuredStatementImport $action): RedirectResponse
    {
        ['upload' => $upload, 'result' => $result] = $action->handle($request->validated(), $request->user(), $this->household($request));

        $this->flashStagingResult($upload, $result);

        return to_route('household.import.review', $upload);
    }

    /**
     * One staged row as the review screen shows it.
     *
     * @param  list<array{id: string, type: 'staged'|'transaction', date: string, payee: string, amount: int, account: string, days_apart: int}>  $transferMatches
     * @return array<string, mixed>
     */
    private function reviewRow(StagedTransaction $row, array $transferMatches): array
    {
        return [
            'id' => $row->id,
            'date' => $row->date->toDateString(),
            'payee' => $row->payee,
            'raw_payee' => $row->raw_payee,
            'amount' => $row->amount,
            'amount_formatted' => Money::format($row->amount),
            'status' => $row->status,
            'accept' => $row->accept,
            'is_possible_duplicate' => $row->is_possible_duplicate,
            'duplicate_reason' => $row->duplicate_reason,
            'is_split' => $row->is_split,
            'final_category_id' => $row->final_category_id,
            'transfer_pair_id' => $row->transfer_pair_id,
            'transfer_match_staged_transaction_id' => $row->transfer_match_staged_transaction_id,
            'transfer_match_transaction_id' => $row->transfer_match_transaction_id,
            'transfer_matches' => $transferMatches,
            'splits' => $row->splits->map(fn ($split): array => [
                'category_id' => $split->category_id,
                'amount' => $split->amount,
                'memo' => $split->memo,
            ])->values(),
        ];
    }

    private function flashStagingResult(StatementUpload $upload, NormalizationResult $result): void
    {
        $duplicates = $upload->stagedTransactions()->where('is_possible_duplicate', true)->count();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __(':file — :staged staged, :duplicates possible duplicate(s), :skipped skipped.', [
                'file' => $upload->original_filename,
                'staged' => $upload->parsed_transaction_count,
                'duplicates' => $duplicates,
                'skipped' => count($result->skipped),
            ]),
        ]);
    }

    public function review(Request $request, StatementUpload $statementUpload): Response
    {
        $household = $this->household($request);
        abort_unless($statementUpload->household_id === $household->id, 404);

        $stagedRows = $statementUpload->stagedTransactions()
            ->with('splits')
            ->orderBy('date')
            ->orderBy('created_at')
            ->get();
        $transferMatches = $this->transferMatches->forRows($stagedRows);

        $rows = $stagedRows->map(fn (StagedTransaction $row): array => $this->reviewRow($row, $transferMatches[$row->id] ?? []));

        return Inertia::render('household/ImportReview', [
            'upload' => [
                'id' => $statementUpload->id,
                'filename' => $statementUpload->original_filename,
                'status' => $statementUpload->status,
                'parsed_count' => $statementUpload->parsed_transaction_count,
                'imported_count' => $statementUpload->imported_transaction_count,
            ],
            'rows' => $rows,
            'categories' => $household->categories()->where('archived', false)->with('group:id,direction')->orderBy('name')->get(['id', 'name', 'category_group_id']),
            'categoryGroups' => $household->categoryGroups()->where('archived', false)->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'direction']),
        ]);
    }

    public function updateStaged(UpdateStatementReviewRequest $request, StatementUpload $statementUpload, UpdateStatementReview $action): RedirectResponse
    {
        $action->handle($statementUpload, $request->validated('rows'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Corrections saved.')]);

        return to_route('household.import.review', $statementUpload);
    }

    public function promote(Request $request, StatementUpload $statementUpload, PromoteStatementImport $action): RedirectResponse
    {
        $household = $this->household($request);
        abort_unless($statementUpload->household_id === $household->id, 404);

        $counts = $action->handle($statementUpload, $request->user(), $household);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __(':promoted promoted, :rejected rejected, :failed failed, :pending still pending.', $counts),
        ]);

        return to_route('household.import.review', $statementUpload);
    }
}
