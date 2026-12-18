<?php

namespace App\Actions\Import;

use App\Models\Household;
use App\Models\StatementUpload;
use App\Models\User;
use App\Services\Import\OfxImportNormalizer;
use App\Services\Import\QifImportNormalizer;
use App\Support\Import\NormalizationResult;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Parses an OFX/QFX/QBO/QIF statement server-side and stages its rows for review.
 */
class StageStructuredStatementImport
{
    use AsAction;

    public function __construct(
        private OfxImportNormalizer $ofx,
        private QifImportNormalizer $qif,
        private StageStatementImport $stage,
    ) {}

    /**
     * @param  array<string, mixed>  $validated  Validated StoreStructuredStatementImportRequest data.
     * @return array{upload: StatementUpload, result: NormalizationResult}
     */
    public function handle(array $validated, User $user, Household $household): array
    {
        $source = $validated['source'];

        $result = $source === 'qif'
            ? $this->qif->normalize($validated['content'])
            : $this->ofx->normalize($validated['content']);

        if ($result->drafts === []) {
            throw ValidationException::withMessages([
                'content' => __('No transactions found in this file. Check that it is a valid :source export.', ['source' => strtoupper($source)]),
            ]);
        }

        $parserVersion = $source === 'qif'
            ? QifImportNormalizer::PARSER_VERSION
            : OfxImportNormalizer::PARSER_VERSION;

        $upload = $this->stage->handle([
            'account_id' => $validated['account_id'],
            'source' => $source,
            'original_filename' => $validated['filename'],
            'file_sha256' => $validated['file_sha256'],
            'file_size_bytes' => strlen($validated['content']),
            'parser_version' => $parserVersion,
        ], $result->drafts, $user, $household);

        return ['upload' => $upload, 'result' => $result];
    }
}
