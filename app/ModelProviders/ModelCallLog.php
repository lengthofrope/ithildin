<?php

namespace App\ModelProviders;

use App\Models\ModelCall;
use App\Models\ProviderModel;
use App\Models\Realm;
use Closure;
use Throwable;

/**
 * Times a model call and writes one model_calls row for it, success or failure.
 */
class ModelCallLog
{
    /**
     * Run the call, log its outcome and return its result, rethrowing a failure unchanged.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $call
     * @return TResult
     */
    public function record(Realm $realm, ModelRole $role, ProviderModel $model, string $operation, Closure $call): mixed
    {
        $started = hrtime(true);

        try {
            $result = $call();
        } catch (Throwable $failure) {
            $this->write($realm, $role, $model, $operation, $started, $failure);

            throw $failure;
        }

        $this->write($realm, $role, $model, $operation, $started);

        return $result;
    }

    /**
     * Write the row for a call that started at the given hrtime, with the failure if there was one.
     */
    private function write(Realm $realm, ModelRole $role, ProviderModel $model, string $operation, int|float $started, ?Throwable $failure = null): void
    {
        ModelCall::query()->create([
            'realm_id' => $realm->id,
            'role' => $role,
            'operation' => $operation,
            'model_provider_id' => $model->model_provider_id,
            'provider_model_id' => $model->id,
            'duration_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
            'succeeded' => $failure === null,
            'error_class' => $failure === null ? null : $failure::class,
            'error_message' => $failure?->getMessage(),
        ]);
    }
}
