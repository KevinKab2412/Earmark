<?php

namespace App\Actions\Import;

use App\Models\Household;
use App\Models\StatementUpload;
use App\Models\User;
use App\Services\Import\CsvImportNormalizer;
use App\Support\Import\NormalizationResult;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Normalizes mapped CSV rows and stages them for review.
 */
class StageCsvStatementImport
{
    use AsAction;

    public function __construct(
        private CsvImportNormalizer $normalizer,
        private StageStatementImport $stage,
    ) {}

    /**
     * @param  array<string, mixed>  $validated  Validated StoreStatementImportRequest data.
     * @return array{upload: StatementUpload, result: NormalizationResult}
     */
    public function handle(array $validated, User $user, Household $household): array
    {
        $result = $this->normalizer->normalize($validated['rows'], $validated['mapping']);

        $upload = $this->stage->handle([
            'account_id' => $validated['account_id'],
            'source' => $validated['source'],
            'original_filename' => $validated['file']['name'],
            'file_sha256' => $validated['file']['sha256'],
            'file_size_bytes' => $validated['file']['size'],
            'parser_version' => CsvImportNormalizer::PARSER_VERSION,
        ], $result->drafts, $user, $household);

        return ['upload' => $upload, 'result' => $result];
    }
}
