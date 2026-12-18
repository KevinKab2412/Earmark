<?php

namespace App\Mcp\Tools;

use App\Actions\Import\StageCsvStatementImport;
use App\Actions\Import\StageStructuredStatementImport;
use App\Actions\Import\UpdateStatementReview;
use App\Http\Requests\Household\StoreStatementImportRequest;
use App\Http\Requests\Household\StoreStructuredStatementImportRequest;
use App\Http\Requests\Household\UpdateStatementReviewRequest;
use App\Models\Household;
use App\Models\StatementUpload;
use App\Models\User;
use App\Services\Import\CsvImportNormalizer;
use App\Support\Import\NormalizationResult;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('imports_write')]
#[Description('Stage a bank statement for review, or correct staged rows. Nothing reaches the ledger until imports_promote. stage_csv: account_id, filename, content (the CSV text, first line headers), columns naming the header for date, payee and either amount or debit and credit, date_format, amount_mode (single or debit_credit) and sign for single. stage_rows: the same but with rows [{date, payee, amount | debit, credit}] already mapped. stage_structured: account_id, source (ofx, qfx, qbo or qif), filename and content. update_rows: id (upload) and rows [{id, date, payee, amount (cents), final_category_id, accept, status (pending or rejected), transfer_match_type, transfer_match_id, splits}]. A file already imported is refused.')]
class ImportsWriteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return match ($this->action($request)) {
            'stage_csv' => $this->stageCsv($request, $user, $household),
            'stage_rows' => $this->stageRows($request, $user, $household),
            'stage_structured' => $this->staged(...app(StageStructuredStatementImport::class)->handle(
                $this->validated(StoreStructuredStatementImportRequest::class, $this->formInput($request), $user),
                $user,
                $household,
            )),
            'update_rows' => $this->updateRows($request, $user, $household),
            default => $this->unknownAction($request),
        };
    }

    private function stageCsv(Request $request, User $user, Household $household): ResponseFactory
    {
        $content = $request->get('content');
        $columns = $request->get('columns');

        if (! is_string($content) || ! is_array($columns)) {
            throw ValidationException::withMessages(['content' => 'Provide the CSV text as content and the header mapping as columns.']);
        }

        $records = $this->parseCsv($content);
        $headers = array_map('trim', array_shift($records) ?? []);
        $indexes = [];

        foreach (['date', 'payee', 'amount', 'debit', 'credit'] as $field) {
            if (isset($columns[$field]) && is_string($columns[$field])) {
                $index = array_search(trim($columns[$field]), $headers, true);

                if ($index === false) {
                    throw ValidationException::withMessages(["columns.{$field}" => sprintf('The CSV has no "%s" column. Its headers are: %s.', $columns[$field], implode(', ', $headers))]);
                }

                $indexes[$field] = $index;
            }
        }

        $rows = array_map(fn (array $cells): array => array_map(
            fn (int $index): string => $cells[$index] ?? '',
            $indexes,
        ), $records);

        return $this->stageMappedRows($request, $user, $household, $rows, $content);
    }

    private function stageRows(Request $request, User $user, Household $household): ResponseFactory
    {
        $rows = $request->get('rows');

        return $this->stageMappedRows($request, $user, $household, is_array($rows) ? $rows : [], (string) json_encode($rows));
    }

    /**
     * Stage mapped rows through the same request and action as the web CSV import.
     * The file fingerprint is the SHA-256 of the content, so the same statement
     * cannot be staged twice.
     *
     * @param  array<int, mixed>  $rows
     */
    private function stageMappedRows(Request $request, User $user, Household $household, array $rows, string $content): ResponseFactory
    {
        $input = [
            'account_id' => $request->get('account_id'),
            'source' => 'csv',
            'file' => [
                'name' => $request->get('filename'),
                'size' => strlen($content),
                'sha256' => hash('sha256', $content),
            ],
            'mapping' => [
                'date_format' => $request->get('date_format'),
                'amount_mode' => $request->get('amount_mode') ?? 'single',
                'sign' => $request->get('sign'),
            ],
            'rows' => $rows,
        ];

        return $this->staged(...app(StageCsvStatementImport::class)->handle(
            $this->validated(StoreStatementImportRequest::class, $input, $user),
            $user,
            $household,
        ));
    }

    private function updateRows(Request $request, User $user, Household $household): ResponseFactory
    {
        $upload = $this->findInHousehold(StatementUpload::class, $request->get('id'), $household);
        $rows = $this->validated(UpdateStatementReviewRequest::class, $this->formInput($request), $user, ['statementUpload' => $upload], 'PATCH')['rows'];

        app(UpdateStatementReview::class)->handle($upload, $rows);

        return Response::structured(['upload_id' => $upload->id, 'updated_rows' => count($rows)]);
    }

    private function staged(StatementUpload $upload, NormalizationResult $result): ResponseFactory
    {
        return Response::structured([
            'upload' => [
                'id' => $upload->id,
                'filename' => $upload->original_filename,
                'status' => $upload->status,
                'staged' => $upload->parsed_transaction_count,
                'possible_duplicates' => $upload->stagedTransactions()->where('is_possible_duplicate', true)->count(),
            ],
            'skipped' => $result->skipped,
        ]);
    }

    /**
     * Split CSV text into records the way the web import's parser does: quoted
     * fields, doubled quotes, LF or CRLF line endings, and blank lines dropped.
     *
     * @return list<list<string>>
     */
    private function parseCsv(string $text): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);
        $records = [];
        $record = [];
        $field = '';
        $inQuotes = false;
        $length = strlen($normalized);

        for ($i = 0; $i < $length; $i++) {
            $char = $normalized[$i];

            if ($inQuotes) {
                if ($char === '"' && ($normalized[$i + 1] ?? '') === '"') {
                    $field .= '"';
                    $i++;
                } elseif ($char === '"') {
                    $inQuotes = false;
                } else {
                    $field .= $char;
                }

                continue;
            }

            if ($char === '"') {
                $inQuotes = true;
            } elseif ($char === ',') {
                $record[] = $field;
                $field = '';
            } elseif ($char === "\n") {
                $record[] = $field;
                $records[] = $record;
                $record = [];
                $field = '';
            } else {
                $field .= $char;
            }
        }

        if ($field !== '' || $record !== []) {
            $record[] = $field;
            $records[] = $record;
        }

        return array_values(array_filter($records, fn (array $cells): bool => ! (count($cells) === 1 && trim($cells[0]) === '')));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['stage_csv', 'stage_rows', 'stage_structured', 'update_rows'])->required(),
            'id' => $schema->string()->description('update_rows: the upload id.'),
            'account_id' => $schema->string(),
            'filename' => $schema->string(),
            'content' => $schema->string()->description('stage_csv and stage_structured: the file\'s text.'),
            'source' => $schema->string()->enum(['ofx', 'qfx', 'qbo', 'qif'])->description('stage_structured only.'),
            'columns' => $schema->object([
                'date' => $schema->string(),
                'payee' => $schema->string(),
                'amount' => $schema->string(),
                'debit' => $schema->string(),
                'credit' => $schema->string(),
            ])->description('stage_csv: which CSV header holds each field.'),
            'date_format' => $schema->string()->enum(array_keys(CsvImportNormalizer::DATE_FORMATS)),
            'amount_mode' => $schema->string()->enum(['single', 'debit_credit']),
            'sign' => $schema->string()->enum(['negative_is_outflow', 'positive_is_outflow']),
            'rows' => $schema->array()->items($schema->object())->description('stage_rows: mapped CSV rows; update_rows: staged row corrections.'),
        ];
    }
}
