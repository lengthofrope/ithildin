<?php

namespace App\Enrichment;

use App\Models\EnrichmentCall;
use App\Models\Realm;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Writes one enrichment_calls row per request sent to a source, success or failure, without ever throwing.
 */
class EnrichmentCallLog
{
    /**
     * Write the row inside its own transaction (a savepoint when nested), so a failing write is rolled back and reported, never thrown.
     */
    public function write(
        Realm $realm,
        EnrichmentSource $source,
        string $operation,
        string $externalId,
        ?int $statusCode,
        int $durationMs,
        ?Throwable $failure = null,
    ): void {
        try {
            DB::transaction(fn () => EnrichmentCall::query()->create([
                'realm_id' => $realm->id,
                'source' => $source,
                'operation' => $operation,
                'external_id' => $externalId,
                'status_code' => $statusCode,
                'duration_ms' => $durationMs,
                'succeeded' => $failure === null,
                'error_class' => $failure === null ? null : $failure::class,
                'error_message' => $failure?->getMessage(),
            ]));
        } catch (Throwable $writeFailure) {
            report($writeFailure);
        }
    }
}
