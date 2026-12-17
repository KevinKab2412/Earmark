<?php

namespace App\Mcp\Tools;

use App\Models\Household;
use App\Models\StagedTransaction;
use App\Models\StagedTransactionSplit;
use App\Models\StatementUpload;
use App\Models\User;
use App\Services\Import\CsvImportNormalizer;
use App\Services\Import\TransferMatchSuggestionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('imports_read')]
#[Description('Read statement imports. list: recent statement uploads with their status and counts. review: one upload\'s staged rows (date, payee, amount in cents, duplicate flags, category, accept/status, transfer match suggestions) by id. options: the accounts and CSV date formats imports_write accepts.')]
#[IsReadOnly]
class ImportsReadTool extends EarmarkTool
{
    public function __construct(private TransferMatchSuggestionService $transferMatches) {}

    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return match ($this->action($request)) {
            'list' => Response::structured(['uploads' => StatementUpload::query()
                ->where('household_id', $household->id)
                ->latest('created_at')
                ->limit($this->limit($request))
                ->get()
                ->map(fn (StatementUpload $upload): array => $this->upload($upload))
                ->all()]),
            'review' => $this->review($request, $household),
            'options' => Response::structured([
                'accounts' => $household->accounts()->where('archived', false)->orderBy('name')->get(['id', 'name'])
                    ->map(fn ($account): array => ['id' => $account->id, 'name' => $account->name])->all(),
                'date_formats' => array_keys(CsvImportNormalizer::DATE_FORMATS),
                'structured_sources' => ['ofx', 'qfx', 'qbo', 'qif'],
            ]),
            default => $this->unknownAction($request),
        };
    }

    private function review(Request $request, Household $household): ResponseFactory
    {
        $upload = $this->findInHousehold(StatementUpload::class, $request->get('id'), $household);
        $rows = $upload->stagedTransactions()->with('splits')->orderBy('date')->orderBy('created_at')->get();
        $matches = $this->transferMatches->forRows($rows);

        return Response::structured([
            'upload' => $this->upload($upload),
            'rows' => $rows->map(fn (StagedTransaction $row): array => [
                'id' => $row->id,
                'date' => $row->date->toDateString(),
                'payee' => $row->payee,
                'raw_payee' => $row->raw_payee,
                'amount_cents' => $row->amount,
                'status' => $row->status,
                'accept' => $row->accept,
                'is_possible_duplicate' => $row->is_possible_duplicate,
                'duplicate_reason' => $row->duplicate_reason,
                'final_category_id' => $row->final_category_id,
                'transfer_match_staged_transaction_id' => $row->transfer_match_staged_transaction_id,
                'transfer_match_transaction_id' => $row->transfer_match_transaction_id,
                'transfer_matches' => $matches[$row->id] ?? [],
                'splits' => $row->splits->map(fn (StagedTransactionSplit $split): array => [
                    'category_id' => $split->category_id,
                    'amount_cents' => $split->amount,
                    'memo' => $split->memo,
                ])->values()->all(),
            ])->values()->all(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function upload(StatementUpload $upload): array
    {
        return [
            'id' => $upload->id,
            'account_id' => $upload->account_id,
            'filename' => $upload->original_filename,
            'source' => $upload->source,
            'status' => $upload->status,
            'parsed_count' => $upload->parsed_transaction_count,
            'imported_count' => $upload->imported_transaction_count,
            'uploaded_at' => $upload->created_at?->toIso8601String(),
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'review', 'options'])->required(),
            'id' => $schema->string()->description('Upload id for review.'),
            'limit' => $schema->integer()->min(1)->max(200)->description('list: default 50.'),
        ];
    }
}
